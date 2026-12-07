<?php

namespace Tests\Feature\Engage;

use App\Models\Contract;
use App\Models\Engagement;
use App\Models\EngagementParticipant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\BuildsEngagements;
use Tests\TestCase;

/**
 * EA-7 (C-02): every route, every kind of caller.
 *
 * Authorisation lives in EngagementAccess and ParticipantAccess, not in policies, so nothing else proves that a route added
 * later refuses an outsider. This sweep does three things:
 *
 *  1. Inventory: every application route is either on the public allowlist below or sits behind sign-in, the company
 *     entitlement or the guardian token. A new route that is neither fails here, so someone has to decide who may open it.
 *  2. Guests: no gated route answers a guest with a page or a server error.
 *  3. Outsiders: a signed-in person who is not on an engagement gets nothing from any of its routes, and nothing in the
 *     database changes whatever they post.
 */
class RouteAuthorisationSweepTest extends TestCase
{
    use BuildsEngagements;
    use RefreshDatabase;

    /** Routes that are public on purpose. Anything else must be gated. */
    private const PUBLIC_ROUTES = [
        '/', 'login', 'logout', 'forgot-password', 'reset-password/{token}', 'two-factor-challenge', 'terms-of-service', 'privacy-policy', 'up', 'register', 'cookies', 'how-signing-works', 'csp-report', 'up/scheduler', 'verify', 'verify/{reference?}',
        'join/{token}', 'join/{token}/code', 'join/{token}/verify', 'join/{token}/decline', 'guest/sign-out',
        'sign/{signer}/{rest?}', 'auth/ecosystem', 'sso/backchannel-logout',
        // The framework's own channel-auth route: it refuses a guest itself and authorises each channel in routes/channels.php.
        'broadcasting/auth',
    ];

    // RequirePass (R-81): the Dot Connect routes under api/connect/v1 open only to a pass InfoDot signed, and answer 404
    // while DOTCONNECT_ENABLED is off.
    private const GATES = ['Authenticate', 'EnsureCompanyHoldsPlatform', 'AuthenticateGuardian', 'RequireEnabled', 'RequirePass'];

    /** @return list<RoutingRoute> */
    private function appRoutes(): array
    {
        return array_values(array_filter(Route::getRoutes()->getRoutes(), function (RoutingRoute $r) {
            $uri = $r->uri();

            return ! str_starts_with($uri, 'livewire') && ! str_starts_with($uri, 'sanctum') && ! str_starts_with($uri, '_')
                && ! str_starts_with($uri, 'storage') && ! str_starts_with($uri, 'user/') || $uri === 'user/data-export';
        }));
    }

    private function isGated(RoutingRoute $route): bool
    {
        foreach (app('router')->gatherRouteMiddleware($route) as $m) {
            foreach (self::GATES as $gate) {
                if (is_string($m) && str_contains($m, $gate)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function test_every_route_is_public_on_purpose_or_gated(): void
    {
        $open = [];
        foreach ($this->appRoutes() as $route) {
            if (! in_array($route->uri(), self::PUBLIC_ROUTES, true) && ! $this->isGated($route)) {
                $open[] = implode('|', $route->methods()).' '.$route->uri();
            }
        }

        $this->assertSame([], $open, 'These routes are neither on the public allowlist nor gated. Gate them or add them to PUBLIC_ROUTES on purpose.');
    }

    public function test_the_public_allowlist_has_no_stale_rows(): void
    {
        $uris = array_map(fn (RoutingRoute $r) => $r->uri(), $this->appRoutes());

        foreach (self::PUBLIC_ROUTES as $uri) {
            $this->assertContains($uri, $uris, "PUBLIC_ROUTES lists '{$uri}' but no such route exists.");
        }
    }

    public function test_no_gated_route_serves_a_guest_a_page_or_an_error(): void
    {
        $bad = [];
        foreach ($this->appRoutes() as $route) {
            if (! $this->isGated($route) || in_array($route->uri(), self::PUBLIC_ROUTES, true)) {
                continue;
            }
            $method = $route->methods()[0];
            if (in_array($method, ['HEAD'], true)) {
                continue;
            }
            $status = $this->call($method, '/'.$this->fill($route->uri()))->getStatusCode();
            // The guardian endpoint answers 503 on purpose when no guardian token is configured.
            if ($status === 200 || ($status >= 500 && ! ($route->uri() === 'guardian/health' && $status === 503))) {
                $bad[] = "$method {$route->uri()} -> $status";
            }
        }

        $this->assertSame([], $bad);
    }

    public function test_an_outsider_gets_nothing_from_an_engagement_and_changes_nothing(): void
    {
        $owner = $this->makeOwner();
        $engagement = $this->makeEngagement($owner);
        $document = $this->addDocument($engagement);
        $outsider = User::factory()->withPersonalTeam()->create();
        $participant = $engagement->participants()->first();

        $fingerprint = fn () => [
            Engagement::withoutGlobalScopes()->count(),
            EngagementParticipant::withoutGlobalScopes()->count(),
            Contract::withoutGlobalScopes()->count(),
            DB::table('engagement_audit_events')->count(),
        ];
        $before = $fingerprint();

        $this->actingAs($outsider);
        $bad = [];
        foreach ($this->appRoutes() as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'e/{engagement}')) {
                continue;
            }
            $path = str_replace(
                ['{engagement}', '{document}', '{participant}'],
                [$engagement->reference, (string) $document->id, (string) $participant->id],
                $uri,
            );
            $path = '/'.$this->fill($path);

            foreach ($route->methods() as $method) {
                if ($method === 'HEAD') {
                    continue;
                }
                $status = $this->call($method, $path)->getStatusCode();
                if (! in_array($status, [302, 401, 403, 404, 405, 419, 422], true)) {
                    $bad[] = "$method $uri -> $status";
                }
            }
        }

        $this->assertSame([], $bad, 'An outsider must be refused by every engagement route.');
        $this->assertSame($before, $fingerprint(), 'Nothing an outsider posts may change the database.');
    }

    private function fill(string $uri): string
    {
        return preg_replace_callback('/\{[^}]+\}/', fn () => '999999', str_replace('?}', '}', $uri));
    }
}
