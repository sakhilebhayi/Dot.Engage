<?php

namespace App\Http\Middleware;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Models\Team;
use App\Models\User;
use Closure;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Support\Connect;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * R-81: while a person works here, their companies and roles follow InfoDot within about a minute, instead of only
 * at sign-in.
 *
 * Does nothing unless DOTCONNECT_ENABLED is on, the request has the browser session, carries no bearer token, someone
 * is signed in with that session and their account is linked to InfoDot.
 *
 * It sits exactly where EnsureCompanyHoldsPlatform sits, one place ahead of it each time, in the same two uses, so the
 * company check always reads a membership the person still has:
 *  - `follows` on the signed-in area (routes/web.php, routes/engage.php), beside `entitled`;
 *  - `follows:workspace` on the engagement, document, signing and meeting routes, beside `entitled:workspace`. Outside
 *    parties use those routes too, so there it acts only for a person who is signed in with this browser's session and
 *    reaches the engagement as a member of the business that owns it: the same question the company check asks, and
 *    answered by it (EnsureCompanyHoldsPlatform::owningTeam). An invited guest, a signer, a meeting guest or a
 *    signed-in person from another business is passed straight through: nothing is read from the cache, InfoDot is
 *    not asked and nothing is written. A browser that only carries a "remember me" cookie is not looked up here
 *    either; the page itself decides who that is, and the follow starts with the person's next request.
 * It is also among Livewire's persistent middleware (AppServiceProvider), so a component update from one of those
 * pages follows too. It is deliberately NOT in the web group: the invitation, verification and legal pages, sign-in
 * and the health checks are in that group and never reach it.
 *
 * The calls an open page makes by itself are passed through before anyone is looked up (MACHINE_PATHS, POLL_METHODS):
 * they must never wait on InfoDot or read or write anything for this. Nothing is missed by that: a lost membership is
 * applied by InfoDot's event and by the person's next ordinary request, and every one of those calls is answered by
 * EngagementAccess (or, for chat and notifications, by the person's own records) from the database each time, so an
 * open workspace or meeting room closes to a removed member as soon as the membership row is gone.
 *
 * When InfoDot cannot be reached the request carries on with what is already known here: Dot.Engage is not one of the
 * platforms that close when the answer is unknown (R-81 decision 4 names Finance, HR and Files). The failure is
 * logged once and InfoDot is not asked again for that person for a minute, so an outage costs one slow request a
 * minute and not every one. A person InfoDot has suspended is signed out.
 */
class FollowBusinessContext
{
    /**
     * Routes that never follow, called on a timer or in bursts by an open page:
     * - meetings.poll, meetings.state, meetings.signal, meetings.ice: the meeting room's roster poll, its quality
     *   report, the call's signalling and its relay settings, for as long as a meeting lasts;
     * - documents.state, signing.state: the document viewer's and the signing page's refresh;
     * - documents.file: the document itself, fetched by the viewer.
     */
    public const MACHINE_PATHS = ['meetings.poll', 'meetings.state', 'meetings.signal', 'meetings.ice', 'documents.state', 'signing.state', 'documents.file'];

    /**
     * Livewire calls a page makes by itself, on a timer, that never follow:
     * - refresh: the unread-chat badge (10 seconds) and the notification bell (15 seconds);
     * - refreshFromPoll: an open conversation (5 seconds).
     * The conversation list's 5-second timer calls nothing at all and is passed through the same way.
     *
     * A component update follows as usual when it carries anything else: another call, or a changed field.
     */
    public const POLL_METHODS = ['refresh', 'refreshFromPoll'];

    /** How long InfoDot is left alone for a person after it could not be reached. */
    public const UNREACHABLE_SECONDS = 60;

    public function __construct(private FollowInfoDotContext $follow, private EnsureCompanyHoldsPlatform $companyCheck) {}

    public function handle(Request $request, Closure $next, string $scope = 'current'): Response
    {
        if (! Connect::enabled() || ! $request->hasSession() || filled($request->bearerToken())
            || $request->routeIs(...self::MACHINE_PATHS) || $this->isPoll($request)) {
            return $next($request);
        }

        $user = $scope === 'workspace' ? $this->memberAtWork($request) : Auth::guard('web')->user();

        if (! $user instanceof User || blank($user->infodot_user_uuid)) {
            return $next($request);
        }

        $unreachable = self::unreachableKey($user);

        if (Cache::has($unreachable)) {
            return $next($request);
        }

        try {
            $outcome = ($this->follow)($user);
        } catch (ConnectUnavailable $e) {
            Cache::put($unreachable, true, self::UNREACHABLE_SECONDS);
            Log::warning('Dot Connect: the business context could not be read; carrying on with what is known here.', ['reason' => $e->reason]);

            return $next($request);
        }

        if ($outcome === FollowInfoDotContext::ENDED) {
            return $this->signOut($request);
        }

        if ($outcome === FollowInfoDotContext::APPLIED) {
            // The person may have just lost the company they were working in. The sync has cleared it as their
            // current team, and their own workspace opens the next time the current team is read.
            $user->unsetRelation('currentTeam');
        }

        return $next($request);
    }

    /** Where "InfoDot could not be reached just now" is kept for a person. */
    public static function unreachableKey(User $user): string
    {
        return 'dotconnect:unreachable:'.$user->getKey();
    }

    /**
     * On a route outside parties also use: the person signed in with this browser's session, and only when they reach
     * the engagement or meeting in the URL as a member of the business that owns it. Anyone else is an outside party.
     */
    private function memberAtWork(Request $request): ?User
    {
        $guard = Auth::guard('web');

        // Nobody has signed in with this session: a "remember me" cookie is not resolved for this.
        if (! $guard->hasUser() && ! ($guard instanceof SessionGuard && $request->session()->has($guard->getName()))) {
            return null;
        }

        $user = $guard->user();

        if (! $user instanceof User || blank($user->infodot_user_uuid)) {
            return null;
        }

        return $this->companyCheck->owningTeam($request, $user) instanceof Team ? $user : null;
    }

    /**
     * A Livewire update that is nothing but a page's own timer: every component in it changes no field and calls
     * only POLL_METHODS, or nothing. Read from the update itself, because every Livewire call arrives at one path.
     */
    private function isPoll(Request $request): bool
    {
        if (! $this->isLivewire($request)) {
            return false;
        }

        $components = request()->input('components');

        if (! is_array($components) || $components === []) {
            return false;
        }

        foreach ($components as $component) {
            $calls = is_array($component) ? ($component['calls'] ?? null) : null;

            if (! is_array($calls) || ! empty($component['updates'])) {
                return false;
            }

            foreach ($calls as $call) {
                if (! is_array($call) || ! in_array($call['method'] ?? null, self::POLL_METHODS, true)) {
                    return false;
                }
            }
        }

        return true;
    }

    /** As EnsureCompanyHoldsPlatform tells it: Livewire hands a persistent middleware a copy of the page's request. */
    private function isLivewire(Request $request): bool
    {
        return $request->headers->has('X-Livewire') || request()->headers->has('X-Livewire');
    }

    private function signOut(Request $request): Response
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // Livewire throws away any answer of a persistent middleware that is not a redirect (see
        // EnsureCompanyHoldsPlatform), so only an exception stops the update; a 401 tells it the session is over.
        if (app(HandleRequests::class)->isLivewireRoute()) {
            abort(401, 'Unauthenticated.');
        }

        if ($request->expectsJson() || $this->isLivewire($request)) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return redirect()->route('login');
    }
}
