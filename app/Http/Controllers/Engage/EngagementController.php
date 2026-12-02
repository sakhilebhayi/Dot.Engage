<?php

namespace App\Http\Controllers\Engage;

use App\Enums\EngagementKind;
use App\Enums\EngagementState;
use App\Enums\ParticipantRole;
use App\Http\Controllers\Controller;
use App\Models\Contract;
use App\Models\ContractTemplate;
use App\Models\Engagement;
use App\Models\EngagementParticipant;
use App\Services\Engage\AuditTrail;
use App\Services\Engage\DocumentService;
use App\Services\Engage\EngagementAccess;
use App\Services\Engage\EngagementService;
use App\Services\Engage\EngagementStateMachine;
use App\Services\Engage\Workspace;
use App\Support\Engage\Actor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class EngagementController extends Controller
{
    public function __construct(
        private readonly EngagementService $engagements,
        private readonly EngagementStateMachine $states,
    ) {}

    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless($user->currentTeam, 403, 'Pick or create a business first.');

        $query = Engagement::where('team_id', $user->currentTeam->id)->with('parties');
        $q = trim((string) $request->query('q', ''));
        $query->matching($q);

        $filter = $request->query('show', 'open');
        if ($filter === 'open') {
            $query->whereIn('state', array_map(fn ($s) => $s->value, EngagementState::open()));
        } elseif ($filter === 'closed') {
            $query->whereIn('state', ['completed', 'declined', 'cancelled', 'expired']);
        }

        return view('engagements.index', [
            'engagements' => $query->orderByDesc('updated_at')->paginate(25)->withQueryString(),
            'filter' => $filter,
            'q' => $q,
        ]);
    }

    public function create(Request $request)
    {
        abort_unless($request->user()->currentTeam, 403, 'Pick or create a business first.');
        Gate::authorize('create', Contract::class);

        $template = $request->integer('template') ? ContractTemplate::findOrFail($request->integer('template')) : null;
        if ($template) {
            Gate::authorize('view', $template);
        }

        return view('engagements.create', ['kinds' => EngagementKind::options(), 'template' => $template]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->currentTeam, 403);
        Gate::authorize('create', Contract::class);

        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'kind' => ['required', Rule::enum(EngagementKind::class)],
            'description' => ['nullable', 'string', 'max:2000'],
            'counterparty' => ['required', 'string', 'max:160'],
            'expires_at' => ['nullable', 'date', 'after:today'],
            'template' => ['nullable', 'integer'],
        ]);

        $template = ! empty($data['template']) ? ContractTemplate::findOrFail($data['template']) : null;
        if ($template) {
            Gate::authorize('view', $template);
        }

        $engagement = $this->engagements->create(
            $user->currentTeam, $user, $data['title'], EngagementKind::from($data['kind']), $data['description'] ?? null,
            $data['counterparty'], isset($data['expires_at']) ? Carbon::parse($data['expires_at'])->endOfDay() : null, Actor::user($user, $request),
        );

        if ($template?->file_path && Storage::disk('contracts')->exists($template->file_path)) {
            try {
                app(DocumentService::class)->uploadStored($engagement, $template->file_path, $template->title, Actor::user($user, $request), $user->id);
            } catch (InvalidArgumentException $e) {
                // The engagement still exists; the owner can upload the document by hand.
            }
        }

        return redirect()->route('engagements.people', $engagement)->with('status', 'Engagement created. Now add the people who need to take part.');
    }

    private function access(Request $request, Engagement $engagement, string $ability = 'view'): EngagementAccess
    {
        $access = EngagementAccess::resolve($request, $engagement);
        abort_if($access === null, $request->user() ? 404 : 403);
        abort_unless($access->can($ability), 403, 'Your role does not allow that.');

        if ($access->participant && $access->isExternal()) {
            $access->participant->forceFill(['last_seen_at' => now()])->saveQuietly();
        }

        return $access;
    }

    private function workspace(Request $request, Engagement $engagement, string $tab, string $view, array $data = [], string $ability = 'view')
    {
        $access = $this->access($request, $engagement, $ability);
        $engagement->load('parties');
        $workspace = new Workspace($engagement, $access);

        return view($view, array_merge($data, [
            'engagement' => $engagement,
            'access' => $access,
            'ws' => $workspace,
            'tab' => $tab,
        ]));
    }

    public function show(Request $request, Engagement $engagement)
    {
        $access = $this->access($request, $engagement);
        $docs = $access->documents();
        $contract = $request->integer('doc') ? ($docs->firstWhere('id', $request->integer('doc')) ?? $docs->last()) : $docs->last();

        return $this->workspace($request, $engagement, 'agreement', $request->boolean('embed') ? 'engagements.agreement-embed' : 'engagements.agreement', [
            'contract' => $contract,
            'docs' => $docs,
        ]);
    }

    public function discussion(Request $request, Engagement $engagement)
    {
        return $this->workspace($request, $engagement, 'discussion', 'engagements.discussion', [
            // The newest 500, oldest first: a long thread must show its latest messages, not its first.
            'messages' => $engagement->messages()->orderByDesc('id')->limit(500)->get()->reverse()->values(),
        ]);
    }

    public function post(Request $request, Engagement $engagement): RedirectResponse
    {
        $access = $this->access($request, $engagement, 'message');
        $data = $request->validate(['body' => ['required', 'string', 'max:4000']]);
        $this->engagements->postMessage($engagement, $access, trim($data['body']));

        return redirect()->route('engagements.discussion', $engagement)->withFragment('latest');
    }

    public function people(Request $request, Engagement $engagement)
    {
        return $this->workspace($request, $engagement, 'people', 'engagements.people', [
            'participants' => $engagement->participants()->with('party')->orderBy('id')->get(),
            'roles' => [
                ParticipantRole::Admin, ParticipantRole::Manager, ParticipantRole::Reviewer, ParticipantRole::Participant, ParticipantRole::External,
            ],
        ]);
    }

    public function invite(Request $request, Engagement $engagement): RedirectResponse
    {
        $access = $this->access($request, $engagement, 'manage_participants');

        $data = $request->validate([
            'party_id' => ['required', 'integer'],
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190'],
            'role' => ['required', Rule::in(array_map(fn ($r) => $r->value, [ParticipantRole::Admin, ParticipantRole::Manager, ParticipantRole::Reviewer, ParticipantRole::Participant, ParticipantRole::External]))],
            'capabilities' => ['nullable', 'array'],
            'capabilities.*' => ['in:approve,sign,host'],
            'required' => ['nullable', 'boolean'],
        ]);

        $party = $engagement->parties()->findOrFail($data['party_id']);
        $role = ParticipantRole::from($data['role']);

        // Outside the owning business, only the two outside roles make sense.
        if (! $party->is_host && $role->isInternalKind()) {
            $role = ParticipantRole::External;
        }

        try {
            $this->engagements->addParticipant(
                $engagement, $party, $data['name'], $data['email'], $role, $data['capabilities'] ?? [], (bool) ($data['required'] ?? true),
                $access->actor($request), $request->user(),
            );
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['email' => $e->getMessage()]);
        }

        return redirect()->route('engagements.people', $engagement)->with('status', $party->is_host ? $data['name'].' was added.' : 'Invitation queued for '.$data['email'].'. If it cannot be delivered, you will see it in your notifications.');
    }

    public function revoke(Request $request, Engagement $engagement, EngagementParticipant $participant): RedirectResponse
    {
        $access = $this->access($request, $engagement, 'manage_participants');
        abort_unless($participant->engagement_id === $engagement->id, 404);

        try {
            $this->engagements->revokeParticipant($engagement, $participant, $access->actor($request));
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['participant' => $e->getMessage()]);
        }

        return redirect()->route('engagements.people', $engagement)->with('status', $participant->name.' no longer has access.');
    }

    public function resend(Request $request, Engagement $engagement, EngagementParticipant $participant): RedirectResponse
    {
        $access = $this->access($request, $engagement, 'manage_participants');
        abort_unless($participant->engagement_id === $engagement->id && ! $participant->user_id, 404);

        try {
            $this->engagements->resendInvitation($engagement, $participant, $access->actor($request), $request->user()?->name ?? $access->name());
        } catch (InvalidArgumentException $e) {
            return redirect()->route('engagements.people', $engagement)->withErrors(['people' => $e->getMessage()]);
        }

        return redirect()->route('engagements.people', $engagement)->with('status', 'A fresh invitation is queued for '.$participant->email.'.');
    }

    public function meetings(Request $request, Engagement $engagement)
    {
        return $this->workspace($request, $engagement, 'meetings', 'engagements.meetings', [
            'meetings' => $engagement->meetings()->orderByRaw("case status when 'live' then 0 when 'scheduled' then 1 else 2 end")->orderByDesc('scheduled_for')->get(),
        ]);
    }

    public function activity(Request $request, Engagement $engagement)
    {
        $access = $this->access($request, $engagement, 'view');
        $canAudit = $access->can('view_audit');

        return $this->workspace($request, $engagement, 'activity', 'engagements.activity', [
            'events' => $canAudit ? $engagement->auditEvents()->orderByDesc('id')->limit(300)->get() : collect(),
            'canAudit' => $canAudit,
            'chain' => $canAudit ? app(AuditTrail::class)->verify($engagement) : null,
        ]);
    }

    public function cancel(Request $request, Engagement $engagement): RedirectResponse
    {
        $access = $this->access($request, $engagement, 'cancel');
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $this->engagements->cancel($engagement, $data['reason'], $access->actor($request));

        return redirect()->route('engagements.show', $engagement)->with('status', 'The engagement was cancelled. Everyone involved has been told.');
    }

    public function update(Request $request, Engagement $engagement): RedirectResponse
    {
        $access = $this->access($request, $engagement, 'manage_participants');
        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'kind' => ['required', Rule::enum(EngagementKind::class)],
            'description' => ['nullable', 'string', 'max:2000'],
            'expires_at' => ['nullable', 'date', 'after:today'],
        ]);

        $before = $engagement->only(['title', 'kind', 'expires_at']);
        $engagement->forceFill([
            'title' => $data['title'], 'kind' => EngagementKind::from($data['kind']), 'description' => $data['description'] ?? null,
            'expires_at' => isset($data['expires_at']) ? Carbon::parse($data['expires_at'])->endOfDay() : null,
        ])->save();
        app(AuditTrail::class)->record($engagement, 'engagement.updated', $access->actor($request), $engagement, ['title' => $data['title'], 'was' => $before['title']]);

        return redirect()->back()->with('status', 'Details saved.');
    }

    public function decline(Request $request, Engagement $engagement): RedirectResponse
    {
        $access = $this->access($request, $engagement, 'view');
        $participant = $access->participant;
        abort_unless($participant && $participant->role->value !== 'owner' && $access->can('comment'), 403, 'Only a party to the engagement can decline it.');
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $this->engagements->decline($engagement, $participant, $data['reason'], $access->actor($request));

        return redirect()->route('engagements.show', $engagement)->with('status', 'You declined. The owner has been told and the engagement is closed.');
    }

    public function updateParticipant(Request $request, Engagement $engagement, EngagementParticipant $participant): RedirectResponse
    {
        $access = $this->access($request, $engagement, 'manage_participants');
        abort_unless($participant->engagement_id === $engagement->id, 404);
        abort_if($participant->role === ParticipantRole::Owner, 422, 'The owner\'s role cannot be changed.');
        $data = $request->validate([
            'role' => ['required', Rule::in(array_map(fn ($r) => $r->value, [ParticipantRole::Admin, ParticipantRole::Manager, ParticipantRole::Reviewer, ParticipantRole::Participant, ParticipantRole::External]))],
            'capabilities' => ['nullable', 'array'],
            'capabilities.*' => ['in:approve,sign,host'],
            'required' => ['nullable', 'boolean'],
        ]);

        $role = ParticipantRole::from($data['role']);
        if ((! $participant->party?->is_host && $role->isInternalKind()) || (! $participant->user_id && $role->managesEngagement())) {
            $role = ParticipantRole::External;
        }
        $participant->forceFill(['role' => $role, 'capabilities' => array_values($data['capabilities'] ?? []), 'required' => (bool) ($data['required'] ?? false)])->save();
        app(AuditTrail::class)->record($engagement, 'participant.updated', $access->actor($request), $participant, ['email' => $participant->email, 'role' => $role->value, 'capabilities' => $participant->capabilities]);
        $this->states->sync($engagement, $access->actor($request));

        return redirect()->route('engagements.people', $engagement)->with('status', $participant->name.' was updated.');
    }
}
