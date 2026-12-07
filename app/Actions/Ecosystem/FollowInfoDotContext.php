<?php

namespace App\Actions\Ecosystem;

use App\Http\Middleware\EnsureCompanyHoldsPlatform;
use App\Models\User;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\PersonContext;
use Dot\Connect\Support\Connect;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps a person's companies here in step with InfoDot while they work, not only when they sign in (R-81).
 *
 * The central sign-in says who the person is and nothing about their companies. This reads the rest from InfoDot (the
 * package keeps the answer for a minute) and, when the answer differs from the one applied last, hands it to the same
 * sync the older sign-in uses (SyncTeamsFromInfoDot), in the shape that sync already reads. So there is one set of
 * rules and one way in and out:
 * - the person joins the companies InfoDot lists, with InfoDot's role and name (an owner or administrator creates the
 *   company's team here; a member joins one that exists); a company that may not use Dot.Engage is left as it is;
 * - a company they hold here that InfoDot no longer lists is left by that sync's own revocation, exactly as at the
 *   older sign-in: the membership row goes, a current team that was it is cleared, and a company the person owns
 *   here is never detached (it is logged instead). It is the only removal in Dot.Engage that needs no acting person
 *   (Jetstream's RemoveTeamMember is the team owner's or the member's own act, and nothing listens to its event).
 *   What the person could open through that company ends with the membership, because EngagementAccess, the team
 *   scope and the channels answer from team_user on every request, open workspaces and meeting rooms included.
 *
 * Nothing else is touched by a removal. The engagements, documents, signing requests and meetings the person made
 * stay with the company under their name. A signing request, sent or still being signed, keeps its signers, its
 * fields, its audit trail and its seal exactly as they are; one the person was preparing stays a draft the company's
 * other people can finish or cancel. If the person was one of its signers their place stays open until the company
 * reassigns it. Their participant record on an engagement is not revoked, and an invitation they hold as an outside
 * party of another business's engagement is not a membership and is not affected.
 *
 * An ordinary page load costs two cache reads and no write: the sync runs only when the answer changed.
 *
 * The business InfoDot says is active becomes the current team at sign-in only. During a session the person stays
 * where they are unless they lose that company.
 */
class FollowInfoDotContext
{
    /** Connect is off, the account is not linked to InfoDot, or InfoDot does not know the person: nothing was read or changed. */
    public const SKIPPED = 'skipped';

    public const UNCHANGED = 'unchanged';

    public const APPLIED = 'applied';

    /** InfoDot says the person is suspended or unverified: the caller ends the session. */
    public const ENDED = 'ended';

    /** How long an applied answer is remembered. A different answer is applied whenever it arrives. */
    private const APPLIED_SECONDS = 86400;

    public function __construct(private PersonContext $context, private SyncTeamsFromInfoDot $sync) {}

    /**
     * @throws ConnectUnavailable when InfoDot cannot be reached and no recent answer is held
     */
    public function __invoke(User $user, bool $atSignIn = false): string
    {
        $uuid = (string) $user->infodot_user_uuid;

        if (! Connect::enabled() || $uuid === '') {
            return self::SKIPPED;
        }

        $context = $this->context->for($uuid);

        if ($context === null) {
            return self::SKIPPED;
        }

        if (($context['person']['status'] ?? null) !== 'active') {
            return self::ENDED;
        }

        $identity = self::identity($context);
        $fingerprint = hash('sha256', (string) json_encode($identity));
        $key = self::appliedKey($user);

        if (! $atSignIn && Cache::get($key) === $fingerprint) {
            return self::UNCHANGED;
        }

        ($this->sync)($user, $identity, followActive: $atSignIn);

        // What InfoDot says about the personal workspace is kept for the session, as the older sign-in keeps it.
        if (request()->hasSession()) {
            $personal = self::personalAnswer($identity);

            if ($personal === null) {
                request()->session()->forget(EnsureCompanyHoldsPlatform::PERSONAL_KEY);
            } else {
                request()->session()->put(EnsureCompanyHoldsPlatform::PERSONAL_KEY, $personal);
            }
        }

        Cache::put($key, $fingerprint, self::APPLIED_SECONDS);

        return self::APPLIED;
    }

    /** Where the fingerprint of the answer applied last for a person is kept. */
    public static function appliedKey(User $user): string
    {
        return 'dotconnect:applied:'.$user->getKey();
    }

    /**
     * InfoDot's answer about the person's personal workspace: true only when it may use Dot.Engage, null when the
     * answer lists no personal workspace.
     *
     * @param  array{teams: list<array{uuid: string, name: string, personal: bool, role: string, entitled: bool, access: ?string}>, current_team_uuid: ?string}  $identity
     */
    private static function personalAnswer(array $identity): ?bool
    {
        foreach ($identity['teams'] as $team) {
            if ($team['personal']) {
                return $team['entitled'];
            }
        }

        return null;
    }

    /**
     * The context in the shape the sign-in sync already reads: one entry per company with the role older platforms
     * understand and whether the company may use Dot.Engage.
     *
     * @param  array<string, mixed>  $context
     * @return array{teams: list<array{uuid: string, name: string, personal: bool, role: string, entitled: bool, access: ?string}>, current_team_uuid: ?string}
     */
    private static function identity(array $context): array
    {
        $teams = [];

        foreach ((array) ($context['companies'] ?? []) as $company) {
            if (! is_array($company) || blank($company['uuid'] ?? null)) {
                continue;
            }

            $teams[] = [
                'uuid' => (string) $company['uuid'],
                'name' => (string) ($company['name'] ?? ''),
                'personal' => (bool) ($company['personal'] ?? false),
                'role' => (string) ($company['role'] ?? ''),
                'entitled' => ($company['access']['allowed'] ?? false) === true,
                'access' => is_string($company['access']['reason'] ?? null) ? $company['access']['reason'] : null,
            ];
        }

        $active = $context['active_company_uuid'] ?? null;

        return ['teams' => $teams, 'current_team_uuid' => is_string($active) && $active !== '' ? $active : null];
    }
}
