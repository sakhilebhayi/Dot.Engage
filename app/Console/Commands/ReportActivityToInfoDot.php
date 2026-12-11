<?php

namespace App\Console\Commands;

use App\Enums\EngagementState;
use App\Models\Amendment;
use App\Models\Engagement;
use App\Models\EngagementApproval;
use App\Models\EngagementParticipant;
use App\Models\SigningEnvelope;
use App\Models\SigningSigner;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Dot\Connect\Hub\Hub;
use Dot\Connect\Support\Connect;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Digital office, O5: tells InfoDot, for each company linked to it, what in Dot.Engage waits for the company's own people, and the
 * figures for the company's Dot.Engage card. The rules are the dashboard's own "what waits for you": an approval asked of one of the
 * company's people, an agreement sent to one of them for signature, and proposed changes for an engagement's owner to review. On top
 * of those, an open engagement that expires within a week goes to the company's owners and admins.
 *
 * What waits on an outside party (a customer or supplier invited into the engagement) is theirs to do, not the company's, so it is
 * never sent. Each report is the company's whole current set ("complete"), so anything done drops out on the next run. Nothing runs
 * while Dot Connect is off.
 */
class ReportActivityToInfoDot extends Command
{
    protected $signature = 'engage:report-activity';

    protected $description = 'Send each linked company\'s waiting approvals, signatures, changes and expiring engagements to its InfoDot office.';

    /** InfoDot takes at most this many items in one report. */
    private const LIMIT = 100;

    /** An open engagement this many days or fewer from its expiry is reported. */
    private const EXPIRY_DAYS = 7;

    public function handle(Hub $hub): int
    {
        if (! Connect::enabled()) {
            $this->info('Dot Connect is off; nothing sent.');

            return self::SUCCESS;
        }

        $sent = 0;
        $failed = 0;

        Team::query()->whereNotNull('infodot_team_uuid')->where('personal_team', false)->orderBy('id')
            ->each(function (Team $team) use ($hub, &$sent, &$failed) {
                try {
                    $response = $hub->request()->post('/activity', [
                        'company' => $team->infodot_team_uuid,
                        'items' => $this->items($team),
                        'complete' => true,
                        'summary' => $this->summary($team),
                    ]);
                } catch (\Throwable $e) {
                    report($e);
                    $failed++;

                    return;
                }

                // 404: the company no longer holds Dot.Engage on InfoDot, or does not exist there. Nothing to tell it.
                $response->successful() || $response->status() === 404 ? $sent++ : $failed++;
            });

        $this->info("Reported for {$sent} companies, {$failed} not reached.");

        return self::SUCCESS;
    }

    /**
     * The company's figures for its Dot.Engage card. A figure with nothing in it is still sent, so the card can say none.
     *
     * @return list<array{label: string, count: int, tone: string, url: string}>
     */
    private function summary(Team $team): array
    {
        $open = $this->openEngagements($team);
        $ids = (clone $open)->pluck('id');
        $list = route('engagements.index');

        $count = $ids->count();
        $signatures = SigningEnvelope::query()->whereIn('engagement_id', $ids)->where('status', 'sent')->count();
        $changes = Amendment::query()->whereIn('engagement_id', $ids)->where('status', 'proposed')->count();
        $expiring = (clone $open)->whereNotNull('expires_at')->where('expires_at', '<=', $this->now()->addDays(self::EXPIRY_DAYS))->count();

        return [
            ['label' => 'Open engagements', 'count' => $count, 'tone' => 'normal', 'url' => $list],
            ['label' => 'Waiting for signatures', 'count' => $signatures, 'tone' => $signatures > 0 ? 'warning' : 'normal', 'url' => $list],
            ['label' => 'Changes to review', 'count' => $changes, 'tone' => $changes > 0 ? 'warning' : 'normal', 'url' => $list],
            ['label' => 'Expiring this week', 'count' => $expiring, 'tone' => $expiring > 0 ? 'attention' : 'normal', 'url' => $list],
        ];
    }

    /** @return list<array<string, string>> */
    private function items(Team $team): array
    {
        $people = $this->people($team);
        $engagements = (clone $this->openEngagements($team))->get()->keyBy('id');

        // The company's own people taking part, keyed by participant id, so an approval or a signature can find whose it is.
        $participants = EngagementParticipant::query()
            ->whereIn('engagement_id', $engagements->keys())
            ->whereIn('user_id', $people->keys())
            ->whereNull('revoked_at')
            ->get()->keyBy('id');

        $items = collect()
            ->concat($this->approvals($engagements, $participants, $people))
            ->concat($this->signatures($engagements, $participants, $people))
            ->concat($this->changes($engagements, $people))
            ->concat($this->expiring($engagements));

        return $items->sortBy([['priority', 'asc'], ['at', 'asc']])->take(self::LIMIT)
            ->map(fn (array $item) => array_filter($item, fn ($v) => $v !== null))
            ->values()->all();
    }

    /**
     * @param  Collection<int, Engagement>  $engagements
     * @param  Collection<int, EngagementParticipant>  $participants
     * @param  Collection<int, User>  $people
     * @return list<array<string, string|null>>
     */
    private function approvals(Collection $engagements, Collection $participants, Collection $people): array
    {
        return EngagementApproval::query()->with('version')
            ->whereIn('participant_id', $participants->keys())->where('status', 'pending')
            ->orderBy('id')->get()
            ->map(function (EngagementApproval $approval) use ($engagements, $participants, $people) {
                $engagement = $engagements->get($approval->engagement_id);
                $user = $people->get((int) $participants->get($approval->participant_id)?->user_id);
                if ($engagement === null || $user === null) {
                    return null;
                }
                $since = $approval->requested_at ?? $approval->created_at;

                return $this->item('approval-'.$approval->id, 'Approve version '.($approval->version->version_number ?? '').': '.$engagement->title,
                    'Waiting since '.$since->format('j M'), 'approval', route('engagements.show', $engagement).'#approvals', $since, 'high', $user);
            })->filter()->values()->all();
    }

    /**
     * @param  Collection<int, Engagement>  $engagements
     * @param  Collection<int, EngagementParticipant>  $participants
     * @param  Collection<int, User>  $people
     * @return list<array<string, string|null>>
     */
    private function signatures(Collection $engagements, Collection $participants, Collection $people): array
    {
        return SigningSigner::query()->with('envelope')
            ->whereIn('participant_id', $participants->keys())->whereIn('status', ['notified', 'viewed'])
            ->orderBy('id')->get()
            ->map(function (SigningSigner $signer) use ($engagements, $participants, $people) {
                $envelope = $signer->envelope;
                $engagement = $envelope ? $engagements->get($envelope->engagement_id) : null;
                $user = $people->get((int) $participants->get($signer->participant_id)?->user_id);
                if ($envelope === null || $envelope->status !== 'sent' || $engagement === null || $user === null) {
                    return null;
                }
                $since = $signer->notified_at ?? $envelope->sent_at ?? $signer->created_at;

                return $this->item('sign-'.$signer->id, 'Sign the agreement: '.$engagement->title, 'Waiting since '.$since->format('j M'),
                    'approval', route('engagements.signing', $engagement), $since, 'high', $user);
            })->filter()->values()->all();
    }

    /**
     * Proposed changes go to the engagement's owner, as on the dashboard.
     *
     * @param  Collection<int, Engagement>  $engagements
     * @param  Collection<int, User>  $people
     * @return list<array<string, string|null>>
     */
    private function changes(Collection $engagements, Collection $people): array
    {
        $inReview = $engagements->filter(fn (Engagement $e) => in_array($e->state, [EngagementState::Negotiation, EngagementState::AwaitingAmendments], true));
        $proposed = Amendment::query()->whereIn('engagement_id', $inReview->keys())->where('status', 'proposed')
            ->selectRaw('engagement_id, count(*) as proposed')->groupBy('engagement_id')->pluck('proposed', 'engagement_id');

        return $inReview->filter(fn (Engagement $e) => (int) ($proposed[$e->id] ?? 0) > 0)
            ->map(function (Engagement $engagement) use ($proposed, $people) {
                $n = (int) $proposed[$engagement->id];
                $since = $engagement->state_changed_at ?? $engagement->updated_at;

                return $this->item('changes-'.$engagement->id, $n.' '.str('change')->plural($n).' to review: '.$engagement->title,
                    'Proposed by the other side', 'review', route('engagements.show', $engagement), $since, 'normal', $people->get((int) $engagement->owner_id));
            })->values()->all();
    }

    /**
     * @param  Collection<int, Engagement>  $engagements
     * @return list<array<string, string|null>>
     */
    private function expiring(Collection $engagements): array
    {
        $today = $this->now()->startOfDay();
        $limit = $today->addDays(self::EXPIRY_DAYS)->endOfDay();

        return $engagements->filter(fn (Engagement $e) => $e->expires_at !== null && $e->expires_at->lte($limit))
            ->map(function (Engagement $engagement) use ($today) {
                $expires = CarbonImmutable::instance($engagement->expires_at);
                $days = (int) $today->diffInDays($expires->startOfDay(), false);
                [$kind, $what] = match (true) {
                    $days < 0 => ['overdue', 'Expired on '.$expires->format('j M')],
                    $days === 0 => ['due_today', 'Expires today'],
                    default => ['due_soon', 'Expires on '.$expires->format('j M')],
                };

                $item = $this->item('expires-'.$engagement->id, $engagement->title, $what, $kind, route('engagements.show', $engagement),
                    $days <= 0 ? $today : $expires->subDays(self::EXPIRY_DAYS), $days <= 0 ? 'high' : 'normal', null);
                $item['due'] = $expires->toDateString();

                return $item;
            })->values()->all();
    }

    /**
     * One item. With a person who signed in through InfoDot it goes to that person only; with one who did not, to the company's
     * owners and admins, who can see to it; with nobody, to the owners and admins too.
     *
     * @return array<string, string|null>
     */
    private function item(string $id, string $title, string $what, string $kind, string $url, \DateTimeInterface $at, string $priority, ?User $user): array
    {
        $person = $user?->infodot_user_uuid;

        return [
            'id' => $id,
            'title' => mb_substr($title, 0, 160),
            'what' => $what,
            'kind' => $kind,
            'url' => $url,
            'at' => CarbonImmutable::instance($at)->toIso8601String(),
            'priority' => $priority,
            'audience' => $person !== null ? 'person' : 'approvers',
            'person' => $person,
        ];
    }

    /**
     * The company's people: its owner and its members, keyed by user id.
     *
     * @return Collection<int, User>
     */
    private function people(Team $team): Collection
    {
        return $team->allUsers()->keyBy('id');
    }

    /** @return Builder<Engagement> */
    private function openEngagements(Team $team)
    {
        return Engagement::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('team_id', $team->id)
            ->whereIn('state', array_map(fn (EngagementState $s) => $s->value, EngagementState::open()));
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::now();
    }
}
