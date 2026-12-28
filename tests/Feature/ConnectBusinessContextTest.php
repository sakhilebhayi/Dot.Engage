<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureCompanyHoldsPlatform;
use App\Http\Middleware\FollowBusinessContext;
use App\Listeners\ApplyConnectEvent;
use App\Models\Contract;
use App\Models\Engagement;
use App\Models\SigningEnvelope;
use App\Models\Team;
use App\Models\User;
use App\Services\Engage\EngagementAccess;
use App\Services\Engage\MeetingService;
use App\Services\Engage\NegotiationService;
use App\Services\Engage\SigningService;
use App\Sso\EngageProvisioner;
use App\Support\Engage\Actor;
use Dot\Connect\Events\ConnectEventReceived;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Livewire\Mechanisms\PersistentMiddleware\PersistentMiddleware;
use Tests\Support\BuildsEngagements;
use Tests\Support\KnowsTheDatabase;
use Tests\TestCase;

/**
 * R-81: with Dot Connect on, a person's companies and roles in Dot.Engage follow InfoDot while they work, and InfoDot's
 * changes arrive as events that make this app ask InfoDot again. Joining and leaving both go through the sync the
 * older sign-in uses (SyncTeamsFromInfoDot), so a company is left exactly one way and its owner never is. Outside
 * parties (an invited guest, a signer, a meeting guest, a signed-in person from another business), the public pages
 * and the calls an open page makes by itself never follow, and a signing request is not touched when a member leaves.
 * With Connect off (the default) nothing is read and nothing changes.
 */
class ConnectBusinessContextTest extends TestCase
{
    use BuildsEngagements;
    use KnowsTheDatabase;
    use RefreshDatabase;

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private const GLOBEX = '22222222-2222-4222-8222-222222222222';

    private FakeHub $hub;

    private User $user;

    /** @var list<string> every statement that changed the database while counting */
    private array $writes = [];

    private bool $counting = false;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Notification::fake();

        config([
            // The older company check and the shell's platform switcher are not what is tested here.
            'ecosystem.infodot.entitlement_check' => false,
            'ecosystem.infodot.platform' => 'engage',
            'ecosystem.infodot.secret' => Str::random(40),
            'ecosystem.infodot.redeem_url' => 'https://infodot.test/api/ecosystem/redeem',
            'dotconnect.enabled' => true,
            'dotconnect.platform' => 'engage',
            'dotconnect.hub' => FakeHub::URL,
            'dotconnect.secret' => Str::random(40),
        ]);

        $this->hub = (new FakeHub)->install();
        // Anything else this app asks InfoDot (the shell's platform switcher) gets no answer, and nothing leaves the machine.
        Http::fake(['*' => Http::response('', 503)]);

        DB::listen(function ($query): void {
            if ($this->counting && preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) === 1) {
                $this->writes[] = $query->sql;
            }
        });

        $this->user = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::PERSON]);
    }

    // ---- helpers ---------------------------------------------------------------------------------

    /**
     * One company in InfoDot's answer about a person.
     *
     * @return array<string, mixed>
     */
    private function company(string $uuid, string $name, string $role, bool $allowed = true, bool $personal = false): array
    {
        return [
            'uuid' => $uuid, 'name' => $name, 'personal' => $personal, 'role' => $role, 'infodot_role' => $role === 'editor' ? 'member' : $role,
            'access' => ['allowed' => $allowed, 'reason' => $allowed ? null : 'not_activated'],
        ];
    }

    /**
     * What InfoDot says about a person from now on.
     *
     * @param  list<array<string, mixed>>  $companies
     */
    private function infodotSays(array $companies, ?string $active = null, string $status = 'active', string $person = self::PERSON): void
    {
        $this->hub->people[$person] = [
            'contract' => 1,
            'platform' => 'engage',
            'person' => ['uuid' => $person, 'status' => $status, 'name' => 'Ada'],
            'active_company_uuid' => $active,
            'companies' => $status === 'active' ? $companies : [],
        ];
    }

    private function open(): TestResponse
    {
        return $this->actingAs($this->user->fresh())->get(route('dashboard'));
    }

    /** A company that already exists here, owned by someone else. */
    private function companyHere(string $uuid, string $name): Team
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $team = Team::forceCreate(['user_id' => $owner->id, 'name' => $name, 'personal_team' => false, 'infodot_team_uuid' => $uuid]);
        $owner->switchTeam($team);

        return $team;
    }

    /** A company that already exists here, owned by someone else, with the person in it. */
    private function memberOf(string $uuid, string $name, string $role = 'editor'): Team
    {
        $team = $this->companyHere($uuid, $name);
        $team->users()->attach($this->user->id, ['role' => $role]);

        return $team;
    }

    private function role(Team $team): ?string
    {
        return DB::table('team_user')->where('team_id', $team->id)->where('user_id', $this->user->id)->value('role');
    }

    /** An engagement that belongs to the company, opened by its owner. */
    private function engagementIn(Team $team): Engagement
    {
        return $this->makeEngagement(User::findOrFail($team->user_id));
    }

    /** Refused: the workspace answers a signed-in person who is not (or no longer) in the business with 403 or 404. */
    private function assertClosed(TestResponse $response): void
    {
        $this->assertContains($response->getStatusCode(), [403, 404]);
    }

    /** The snapshot of one Livewire component on a page, as the browser holds it. */
    private function snapshot(TestResponse $page, string $component): string
    {
        preg_match_all('/wire:snapshot="([^"]+)"/', (string) $page->getContent(), $all);

        foreach ($all[1] as $candidate) {
            $decoded = html_entity_decode($candidate, ENT_QUOTES);

            if ((json_decode($decoded, true)['memo']['name'] ?? null) === $component) {
                return $decoded;
            }
        }

        $this->fail("the $component component is not on the page");
    }

    /** The chat page's conversation list, as the browser holds it (opened with Connect out of the way). */
    private function openConversationList(): string
    {
        config(['dotconnect.enabled' => false]);
        $snapshot = $this->snapshot($this->actingAs($this->user->fresh())->get(route('chat.index'))->assertOk(), 'chat.conversation-list');
        config(['dotconnect.enabled' => true]);

        return $snapshot;
    }

    /**
     * A real Livewire update request (the test harness skips persistent middleware). With no method and no changed
     * field it is exactly what the conversation list's 5-second timer sends.
     *
     * @param  array<string, mixed>  $updates
     */
    private function update(string $snapshot, ?string $method = null, array $updates = []): TestResponse
    {
        return $this->actingAs($this->user->fresh())->postJson(Livewire::getUpdateUri(), ['components' => [[
            'snapshot' => $snapshot,
            'updates' => $updates,
            'calls' => $method === null ? [] : [['path' => '', 'method' => $method, 'params' => []]],
        ]]], ['X-Livewire' => 'true']);
    }

    /**
     * Every Dot Connect cache key read or written while $work ran.
     *
     * @return list<string>
     */
    private function connectCacheKeys(callable $work): array
    {
        $keys = [];
        $note = function ($event) use (&$keys): void {
            if (str_starts_with($event->key, 'dotconnect:')) {
                $keys[] = $event->key;
            }
        };
        Event::listen([CacheHit::class, CacheMissed::class, KeyWritten::class], $note);
        $work();

        return $keys;
    }

    /** @param  array<string, mixed>  $data */
    private function deliver(string $type, ?string $company, ?string $person, array $data = [], ?string $id = null): TestResponse
    {
        return $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'engage']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', [
                'id' => $id ?? (string) Str::uuid(), 'type' => $type, 'version' => 1, 'sequence' => (int) (microtime(true) * 1_000_000),
                'company_uuid' => $company, 'person_uuid' => $person, 'occurred_at' => now()->toIso8601String(), 'data' => $data,
            ]);
    }

    /** @return list<string> the statements that removed a membership row while $work ran */
    private function membershipRemovals(callable $work): array
    {
        $this->writes = [];
        $this->counting = true;
        $work();
        $this->counting = false;

        return array_values(array_filter($this->writes, fn (string $sql) => preg_match('/^\s*delete from "team_user"/i', self::plainSql($sql)) === 1));
    }

    /**
     * Everything a signing request is made of, row for row.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function signingRecords(Engagement $engagement): array
    {
        $rows = fn (string $table, string $column, mixed $value) => DB::table($table)->where($column, $value)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $envelopes = DB::table('signing_envelopes')->where('engagement_id', $engagement->id)->pluck('id');

        return [
            'envelopes' => $rows('signing_envelopes', 'engagement_id', $engagement->id),
            'signers' => DB::table('signing_signers')->whereIn('envelope_id', $envelopes)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            'fields' => DB::table('signing_fields')->whereIn('envelope_id', $envelopes)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            'audit' => $rows('engagement_audit_events', 'engagement_id', $engagement->id),
            'participants' => $rows('engagement_participants', 'engagement_id', $engagement->id),
            'documents' => $rows('contracts', 'engagement_id', $engagement->id),
        ];
    }

    // ---- off by default --------------------------------------------------------------------------

    public function test_the_switch_is_off_by_default_and_engage_names_itself_as_it_already_does_with_infodot(): void
    {
        $shipped = require base_path('packages/dot-connect/config/dotconnect.php');
        $own = require config_path('dotconnect.php');

        $this->assertFalse($shipped['enabled']);
        $this->assertArrayNotHasKey('enabled', $own);
        $this->assertSame('engage', $own['platform']);
        $this->assertStringContainsString('DOTCONNECT_ENABLED=false', (string) file_get_contents(base_path('.env.example')));
    }

    public function test_with_connect_off_infodot_is_never_asked_and_events_are_not_received(): void
    {
        config(['dotconnect.enabled' => false]);
        $team = $this->memberOf(self::ACME, 'Acme');
        $engagement = $this->engagementIn($team);
        $this->infodotSays([]);

        $keys = $this->connectCacheKeys(function () use ($engagement): void {
            $this->open()->assertOk();
            $this->actingAs($this->user->fresh())->get(route('engagements.show', $engagement))->assertOk();
        });

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->deliver('member.removed', self::ACME, self::PERSON)->assertNotFound();
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertFalse(Cache::has('dotconnect:applied:'.$this->user->id));
    }

    public function test_with_connect_off_the_central_sign_in_reads_no_context_and_joins_no_company(): void
    {
        config(['dotconnect.enabled' => false]);
        $this->companyHere(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'admin')], self::ACME);

        app(EngageProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $this->assertSame(0, $this->hub->hits['context']);
        $this->assertSame(0, $this->user->fresh()->teams()->count());
    }

    public function test_an_account_not_linked_to_infodot_is_left_alone(): void
    {
        $local = User::factory()->withPersonalTeam()->create();

        $this->actingAs($local)->get(route('dashboard'))->assertOk();

        $this->assertSame(0, $this->hub->hits['context']);
    }

    public function test_a_guest_is_left_alone(): void
    {
        $this->get(route('login'))->assertOk();

        $this->assertSame(0, $this->hub->hits['context']);
    }

    public function test_a_person_infodot_does_not_know_is_left_alone(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->open()->assertOk();

        $this->assertSame(1, $this->hub->hits['context']);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    // ---- where the follow sits -------------------------------------------------------------------

    public function test_the_follow_sits_one_place_ahead_of_the_company_check_wherever_that_check_is_and_nowhere_else(): void
    {
        $router = app('router');
        $follow = FollowBusinessContext::class;
        $check = EnsureCompanyHoldsPlatform::class;

        // Not in the web group and not global: invitation, verification and sign-in pages are in that group.
        $this->assertNotContains($follow, $router->getMiddlewareGroups()['web']);
        $this->assertNotContains($follow, app(Kernel::class)->getGlobalMiddleware());

        // The signed-in area: the person's current company.
        foreach (['dashboard', 'agreements.index', 'meetings.index', 'engagements.index', 'engagements.create', 'engagements.store', 'chat.index', 'chat.show', 'notifications.index', 'contracts.templates', 'operator.dependency-patches.index'] as $name) {
            $stack = $router->gatherRouteMiddleware($router->getRoutes()->getByName($name));

            $this->assertContains($follow, $stack, $name);
            $this->assertSame(array_search($check, $stack, true) - 1, array_search($follow, $stack, true), $name);
        }

        // The routes outside parties also use: only a signed-in member of the business that owns the engagement.
        foreach (['engagements.show', 'engagements.post', 'engagements.invite', 'documents.upload', 'documents.comment', 'engagements.signing', 'engagements.sign', 'signing.submit', 'signing.send', 'signing.download', 'meetings.store', 'meetings.room', 'meetings.enter', 'meetings.join', 'meetings.host'] as $name) {
            $stack = $router->gatherRouteMiddleware($router->getRoutes()->getByName($name));

            $this->assertContains($follow.':workspace', $stack, $name);
            $this->assertSame(array_search($check.':workspace', $stack, true) - 1, array_search($follow.':workspace', $stack, true), $name);
        }

        // Every route that carries the company check carries the follow in the same use, and the other way round.
        $carrying = 0;

        foreach ($router->getRoutes() as $route) {
            $stack = array_values(array_filter($router->gatherRouteMiddleware($route), 'is_string'));
            $follows = array_values(array_filter($stack, fn (string $m) => Str::before($m, ':') === $follow));
            $checks = array_values(array_filter($stack, fn (string $m) => Str::before($m, ':') === $check));

            $this->assertSame(array_map(fn (string $m) => Str::after($m, $check), $checks), array_map(fn (string $m) => Str::after($m, $follow), $follows), $route->uri());
            $carrying += $follows === [] ? 0 : 1;
        }

        $this->assertGreaterThan(60, $carrying);

        // Livewire runs a page's persistent middleware in the page's own order, so the follow is first there too.
        $persistent = app(PersistentMiddleware::class)->getPersistentMiddleware();
        $this->assertContains($follow, $persistent);
        $this->assertContains($check, $persistent);
    }

    public function test_public_and_machine_routes_do_not_carry_the_follow(): void
    {
        $router = app('router');
        $livewire = collect($router->getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with($route->uri(), 'livewire'))->map->getName()->filter()->values()->all();
        $this->assertNotEmpty($livewire);

        $public = [
            'join.show', 'join.code', 'join.verify', 'join.decline', 'guest.sign-out', 'verify.show', 'verify.check', 'legal.signatures',
            'external.contracts.retired', 'login', 'logout', 'cookies', 'terms.show', 'policy.show', 'csp.report', 'ecosystem.auth',
            'up.scheduler', 'guardian.health', 'dotconnect.events', 'user.data-export', 'profile.show', 'teams.show', 'current-team.update',
        ];

        foreach ([...$public, ...$livewire] as $name) {
            $route = $router->getRoutes()->getByName($name);

            $this->assertNotNull($route, $name);
            $this->assertSame([], array_filter($router->gatherRouteMiddleware($route), fn ($m) => is_string($m) && str_starts_with($m, FollowBusinessContext::class)), $name);
        }

        $broadcasting = collect($router->getRoutes()->getRoutes())->first(fn ($route) => $route->uri() === 'broadcasting/auth');
        $this->assertNotNull($broadcasting);
        $this->assertNotContains(FollowBusinessContext::class, $router->gatherRouteMiddleware($broadcasting));
    }

    // ---- following InfoDot during a session ------------------------------------------------------

    public function test_a_company_the_person_owns_in_infodot_appears_here_without_a_new_sign_in(): void
    {
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'owner')], self::ACME);

        $this->open()->assertOk();

        $team = Team::where('infodot_team_uuid', self::ACME)->first();
        $this->assertNotNull($team);
        $this->assertSame($this->user->id, $team->user_id);
        // During a session the person stays in the workspace they are working in.
        $this->assertTrue($this->user->fresh()->currentTeam->personal_team);
    }

    public function test_someone_added_to_an_existing_company_joins_it_with_the_role_infodot_gives(): void
    {
        $team = $this->companyHere(self::ACME, 'Acme');
        $engagement = $this->engagementIn($team);
        $this->assertClosed($this->actingAs($this->user->fresh())->get(route('engagements.show', $engagement)));
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'admin')]);

        $this->open()->assertOk();

        $this->assertSame('admin', $this->role($team));
        $this->actingAs($this->user->fresh())->get(route('engagements.show', $engagement))->assertOk();
    }

    public function test_an_ordinary_member_never_creates_someone_elses_company(): void
    {
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        $this->open()->assertOk();

        $this->assertSame(0, Team::where('infodot_team_uuid', self::ACME)->count());
    }

    public function test_a_company_that_may_not_use_engage_is_not_created_and_keeps_its_members_where_they_are(): void
    {
        config(['ecosystem.infodot.entitlement_check' => true, 'ecosystem.entitlement.url' => 'https://infodot.test/api/ecosystem/teams/{uuid}/entitlement']);
        $globex = $this->memberOf(self::GLOBEX, 'Globex');
        $this->user->switchTeam($globex);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'owner', allowed: false), $this->company(self::GLOBEX, 'Globex', 'viewer', allowed: false)]);

        // The older company check gets no answer here (503), so it lets the person carry on.
        $this->open()->assertOk();

        $this->assertSame(0, Team::where('infodot_team_uuid', self::ACME)->count());
        $this->assertSame('editor', $this->role($globex));
        // Nobody is moved during a session: the company check says what happened to this workspace.
        $this->assertSame($globex->id, $this->user->fresh()->current_team_id);
    }

    public function test_someone_removed_in_infodot_loses_the_company_within_a_minute_and_lands_in_their_own_workspace(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $engagement = $this->engagementIn($team);
        $this->user->switchTeam($team);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->open()->assertOk();
        $this->assertSame($team->id, $this->user->fresh()->current_team_id);
        $this->actingAs($this->user->fresh())->get(route('engagements.show', $engagement))->assertOk();

        $this->infodotSays([]);
        $this->travel(61)->seconds();
        $this->open()->assertOk();

        $person = $this->user->fresh();
        $this->assertFalse($person->belongsToTeam($team));
        $this->assertTrue($person->currentTeam->personal_team);
        $this->assertClosed($this->actingAs($person)->get(route('engagements.show', $engagement)));
        // Nothing but the membership went: the engagement stays with the company and its owner still opens it.
        $this->assertSame($team->id, Engagement::withoutGlobalScopes()->findOrFail($engagement->id)->team_id);
        $this->actingAs(User::findOrFail($team->user_id))->get(route('engagements.show', $engagement))->assertOk();
    }

    public function test_a_member_working_inside_an_engagement_is_followed_there_too(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $engagement = $this->engagementIn($team);
        $this->infodotSays([]);

        // The workspace is where a member spends the day: the follow acts on it, ahead of the page's own check.
        $this->assertClosed($this->actingAs($this->user->fresh())->get(route('engagements.show', $engagement)));

        $this->assertSame(1, $this->hub->hits['context']);
        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_removal_goes_through_the_sign_in_syncs_own_revocation_exactly_once(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $globex = $this->memberOf(self::GLOBEX, 'Globex');
        $engagement = $this->engagementIn($globex);
        $this->infodotSays([$this->company(self::GLOBEX, 'Globex', 'editor')]);

        $removals = $this->membershipRemovals(function () use ($engagement): void {
            $this->open()->assertOk();
            $this->actingAs($this->user->fresh())->get(route('engagements.show', $engagement))->assertOk();
            $this->travel(61)->seconds();
            $this->open()->assertOk();
            $this->actingAs($this->user->fresh())->get(route('engagements.show', $engagement))->assertOk();
        });

        $this->assertCount(1, $removals);
        $this->assertFalse($this->user->fresh()->belongsToTeam($acme));
        $this->assertTrue($this->user->fresh()->belongsToTeam($globex));
        // Nothing but the membership goes: the company, its link to InfoDot and its other people stay.
        $this->assertSame(self::ACME, $acme->fresh()->infodot_team_uuid);
    }

    public function test_a_company_the_person_owns_here_is_never_left(): void
    {
        $team = Team::forceCreate(['user_id' => $this->user->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->user->switchTeam($team);
        $this->infodotSays([]);
        // The sync's own words for it: the existing path was taken, and it refused.
        Log::shouldReceive('warning')->once()->with('InfoDot no longer lists a company this person owns locally.', ['team_id' => $team->id, 'user_id' => $this->user->id]);

        $removals = $this->membershipRemovals(function (): void {
            $this->open()->assertOk();
            $this->open()->assertOk();
        });

        $this->assertSame([], $removals);
        $this->assertSame($this->user->id, $team->fresh()->user_id);
        $this->assertSame($team->id, $this->user->fresh()->current_team_id);
    }

    public function test_a_role_changed_in_infodot_is_followed_and_an_unknown_role_only_reads(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme', 'admin');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'something_new')]);

        $this->open()->assertOk();

        $this->assertSame('viewer', $this->role($team));
    }

    public function test_a_renamed_company_is_renamed_here(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme Holdings', 'editor')]);

        $this->open()->assertOk();

        $this->assertSame('Acme Holdings', $team->fresh()->name);
    }

    public function test_infodot_is_asked_once_a_minute_and_an_unchanged_answer_is_not_applied_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        $this->open()->assertOk();
        $this->open()->assertOk();
        $this->assertSame(1, $this->hub->hits['context']);

        // A change made here by hand survives an unchanged answer: the sync did not run again.
        $team->users()->updateExistingPivot($this->user->id, ['role' => 'admin']);
        $this->travel(61)->seconds();
        $this->open()->assertOk();

        $this->assertSame(2, $this->hub->hits['context']);
        $this->assertSame('admin', $this->role($team));
    }

    public function test_an_unchanged_answer_writes_nothing_to_the_database_or_the_session(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $engagement = $this->engagementIn($team);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $pages = function () use ($engagement): void {
            $this->open()->assertOk();
            $this->actingAs($this->user->fresh())->get(route('engagements.show', $engagement))->assertOk();
        };
        $pages();
        $session = session()->all();

        // The pages' own writes, with Connect out of the way...
        config(['dotconnect.enabled' => false]);
        $this->writes = [];
        $this->counting = true;
        $pages();
        $without = $this->writes;

        // ...and the same pages with Connect following an answer it has already applied.
        config(['dotconnect.enabled' => true]);
        $this->writes = [];
        $keys = $this->connectCacheKeys($pages);
        $this->counting = false;

        $this->assertSame($without, $this->writes);
        $this->assertSame($session, session()->all());
        $this->assertSame(1, $this->hub->hits['context']);
        // Three reads a page (was InfoDot unreachable just now, its answer held for a minute, the one applied last) and nothing written.
        $this->assertCount(6, $keys);
        $this->assertSame(['dotconnect:applied:'.$this->user->id, 'dotconnect:context:'.hash('sha256', self::PERSON), 'dotconnect:unreachable:'.$this->user->id], array_values(array_unique(Arr::sort($keys))));
    }

    public function test_what_infodot_says_about_the_personal_workspace_is_kept_for_the_session(): void
    {
        $this->infodotSays([$this->company('99999999-9999-4999-8999-999999999999', 'Ada', 'owner', allowed: true, personal: true)]);

        $this->open()->assertOk()->assertSessionHas(EnsureCompanyHoldsPlatform::PERSONAL_KEY, true);
    }

    public function test_when_infodot_cannot_be_reached_the_person_carries_on_and_it_is_logged_once_a_minute(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $engagement = $this->engagementIn($team);
        $this->user->switchTeam($team);
        $this->hub->down = true;
        $warnings = 0;
        Log::listen(function ($logged) use (&$warnings): void {
            $warnings += $logged->level === 'warning' && str_starts_with($logged->message, 'Dot Connect: the business context could not be read') ? 1 : 0;
        });

        $this->open()->assertOk();
        $this->actingAs($this->user->fresh())->get(route('engagements.show', $engagement))->assertOk();
        $this->open()->assertOk();

        // One attempt and one line, not one per page.
        $this->assertCount(1, $this->hub->requests);
        $this->assertSame(1, $warnings);

        $this->travel(20)->minutes();
        $this->actingAs($this->user->fresh())->get(route('engagements.show', $engagement))->assertOk();

        $this->assertCount(2, $this->hub->requests);
        $person = $this->user->fresh();
        $this->assertTrue($person->belongsToTeam($team));
        $this->assertSame($team->id, $person->current_team_id);
    }

    public function test_once_infodot_is_back_its_answer_is_followed_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->hub->down = true;
        $this->open()->assertOk();

        $this->hub->down = false;
        $this->infodotSays([]);
        $this->open()->assertOk();
        $this->assertTrue($this->user->fresh()->belongsToTeam($team), 'InfoDot is left alone for a minute after it could not be reached');

        $this->travel(FollowBusinessContext::UNREACHABLE_SECONDS + 1)->seconds();
        $this->open()->assertOk();

        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_person_infodot_has_suspended_is_signed_out(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([], null, 'suspended');

        $this->open()->assertRedirect(route('login'));

        $this->assertGuest('web');
        $this->assertTrue($this->user->fresh()->belongsToTeam($team), 'suspension ends the session, it does not rewrite the company');
    }

    public function test_a_suspended_member_inside_an_engagement_is_signed_out_there_too(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $engagement = $this->engagementIn($team);
        $this->infodotSays([], null, 'suspended');

        $this->actingAs($this->user->fresh())->get(route('engagements.show', $engagement))->assertRedirect(route('login'));

        $this->assertGuest('web');
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_suspended_person_working_through_livewire_is_told_they_are_signed_out(): void
    {
        $this->memberOf(self::ACME, 'Acme');
        $list = $this->openConversationList();
        $this->infodotSays([], null, 'unverified');

        $response = $this->update($list, null, ['search' => 'supply']);

        $response->assertUnauthorized();
        $this->assertArrayNotHasKey('components', (array) $response->json());
        $this->assertGuest('web');
    }

    // ---- Livewire and the pages' own timers ------------------------------------------------------

    public function test_a_livewire_action_follows_before_the_action_runs(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $list = $this->openConversationList();
        $this->infodotSays([]);

        $this->update($list, null, ['search' => 'supply'])->assertOk();

        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
        $this->assertSame(1, $this->hub->hits['context']);
    }

    public function test_the_livewire_timers_never_follow(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $list = $this->openConversationList();
        $this->infodotSays([]); // InfoDot no longer lists the company: a followed request would remove the person

        $keys = $this->connectCacheKeys(function () use ($list): void {
            foreach (range(1, 5) as $_) {
                $this->update($list)->assertOk();
            }
        });

        $this->assertSame([], $keys, 'no cache read or write');
        $this->assertSame([], $this->hub->requests);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_livewire_timer_does_not_wait_on_an_infodot_that_is_down(): void
    {
        $this->memberOf(self::ACME, 'Acme');
        $list = $this->openConversationList();
        $this->hub->down = true;

        $this->update($list)->assertOk();

        $this->assertSame([], $this->hub->requests);
        $this->assertFalse(Cache::has(FollowBusinessContext::unreachableKey($this->user)));
    }

    public function test_the_timers_are_only_the_calls_the_pages_make_by_themselves(): void
    {
        $this->assertSame(['refresh', 'refreshFromPoll'], FollowBusinessContext::POLL_METHODS);

        foreach (['chat/unread-badge' => 'wire:poll.10s="refresh"', 'notifications/notification-bell' => 'wire:poll.15s="refresh"', 'chat/conversation-thread' => 'wire:poll.5s.visible="refreshFromPoll"', 'chat/conversation-list' => 'wire:poll.5s.visible @endif'] as $view => $timer) {
            $this->assertStringContainsString($timer, (string) file_get_contents(resource_path("views/livewire/$view.blade.php")));
        }

        // The routes passed through are the ones the meeting room, the viewer and the signing page call by themselves.
        $this->assertSame(['meetings.poll', 'meetings.state', 'meetings.signal', 'meetings.ice', 'documents.state', 'signing.state', 'documents.file'], FollowBusinessContext::MACHINE_PATHS);

        foreach (FollowBusinessContext::MACHINE_PATHS as $name) {
            $this->assertNotNull(app('router')->getRoutes()->getByName($name), $name);
        }
    }

    // ---- the meeting room, the viewer and the signing page ---------------------------------------

    public function test_the_calls_an_open_meeting_room_viewer_or_signing_page_makes_never_follow_and_still_close_to_a_removed_member(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme', 'admin');
        $engagement = $this->engagementIn($team);
        $document = $this->addDocument($engagement);
        $owner = User::findOrFail($team->user_id);
        $meeting = app(MeetingService::class)->create($engagement, EngagementAccess::forUser($engagement, $owner), 'Kick-off', null, 30);
        $envelope = $this->draftEnvelope($engagement, $document, $this->user);

        // The member walks into the room with Connect out of the way, so only the machine calls are measured.
        config(['dotconnect.enabled' => false]);
        $this->actingAs($this->user->fresh())->postJson(route('meetings.enter', $meeting->room_key), ['client_id' => 'browser-1'])->assertOk();
        config(['dotconnect.enabled' => true]);
        $this->infodotSays([]); // a followed request would remove the person
        $this->hub->down = true; // and one that asked InfoDot would wait on it

        $calls = function () use ($engagement, $document, $meeting, $envelope): array {
            $this->actingAs($this->user->fresh());

            return [
                'meetings.poll' => $this->getJson(route('meetings.poll', $meeting->room_key))->getStatusCode(),
                'meetings.state' => $this->postJson(route('meetings.state', $meeting->room_key), ['mic' => true])->getStatusCode(),
                'meetings.signal' => $this->postJson(route('meetings.signal', $meeting->room_key), ['type' => 'offer', 'payload' => 'x'])->getStatusCode(),
                'meetings.ice' => $this->getJson(route('meetings.ice', $meeting->room_key))->getStatusCode(),
                'documents.state' => $this->getJson(route('documents.state', [$engagement, $document]))->getStatusCode(),
                'documents.file' => $this->get(route('documents.file', [$engagement, $document]))->getStatusCode(),
                'signing.state' => $this->getJson(route('signing.state', [$engagement, $envelope]))->getStatusCode(),
            ];
        };

        $answers = [];
        $keys = $this->connectCacheKeys(function () use ($calls, &$answers): void {
            $answers = $calls();
        });

        $this->assertSame([], $keys, 'no cache read or write');
        $this->assertSame([], $this->hub->requests);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertSame(FollowBusinessContext::MACHINE_PATHS, array_values(array_intersect(FollowBusinessContext::MACHINE_PATHS, array_keys($answers))));
        // Answered as a member: the roster, the document and the signing state all open (a signal before joining is refused by the room itself).
        foreach (['meetings.poll', 'meetings.state', 'documents.state', 'documents.file', 'signing.state'] as $name) {
            $this->assertSame(200, $answers[$name], $name);
        }

        // InfoDot's event removes the person; nothing was opened in between, and every one of those calls now refuses
        // from the database.
        $this->hub->down = false;
        $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk();
        $this->flushHeaders();
        $this->assertFalse($this->user->fresh()->belongsToTeam($team));

        foreach ($calls() as $name => $status) {
            $this->assertContains($status, [403, 404], $name);
        }
    }

    // ---- outside parties and public pages --------------------------------------------------------

    public function test_an_invited_guest_a_signer_and_a_meeting_guest_are_never_looked_at(): void
    {
        $team = $this->companyHere(self::ACME, 'Acme');
        $engagement = $this->engagementIn($team);
        $document = $this->addDocument($engagement);
        [$participant, $token] = $this->inviteExternal($engagement);
        $participant = $this->verifyParticipant($participant);
        $meeting = app(MeetingService::class)->create($engagement, EngagementAccess::forUser($engagement, User::findOrFail($team->user_id)), 'Kick-off', null, 30);
        $this->hub->down = true; // a request that asked InfoDot would be seen, and would leave a mark
        $held = [EngagementAccess::SESSION_KEY => [$engagement->id => $participant->id]];

        $keys = $this->connectCacheKeys(function () use ($engagement, $document, $meeting, $token, $held): void {
            $this->withSession($held)->get(route('engagements.show', $engagement))->assertOk();
            $this->withSession($held)->get(route('engagements.signing', $engagement))->assertOk();
            $this->withSession($held)->get(route('engagements.sign', $engagement))->assertRedirect();
            $this->withSession($held)->get(route('engagements.meetings', $engagement))->assertOk();
            $this->withSession($held)->get(route('meetings.room', $meeting->room_key))->assertOk();
            $this->withSession($held)->postJson(route('meetings.enter', $meeting->room_key), ['client_id' => 'guest-1'])->assertOk();
            $this->withSession($held)->getJson(route('documents.state', [$engagement, $document]))->assertOk();
            $this->withSession($held)->post(route('engagements.post', $engagement), ['body' => 'Thank you, received.'])->assertRedirect();

            // The invitation, verification and legal pages.
            $this->assertLessThan(400, $this->get(route('join.show', (string) $token))->getStatusCode());
            $this->get(route('join.show', 'not-a-real-token'));
            $this->get(route('verify.show'))->assertOk();
            $this->get(route('legal.signatures'))->assertOk();
            $this->get(route('terms.show'))->assertOk();
            $this->get(route('policy.show'))->assertOk();
            $this->get(route('cookies'))->assertOk();
        });

        $this->assertSame([], $keys, 'no cache read or write');
        $this->assertSame([], $this->hub->requests);
        $this->assertGuest('web');
    }

    public function test_a_signed_in_person_from_another_business_is_an_outside_party_and_is_not_followed_there(): void
    {
        // The person belongs to Globex and is an invited party of an Acme engagement, under their sign-in.
        $globex = $this->memberOf(self::GLOBEX, 'Globex');
        $acme = $this->companyHere(self::ACME, 'Acme');
        $engagement = $this->engagementIn($acme);
        [$participant] = $this->inviteExternal($engagement, $this->user->email);
        $participant = $this->verifyParticipant($participant);
        $meeting = app(MeetingService::class)->create($engagement, EngagementAccess::forUser($engagement, User::findOrFail($acme->user_id)), 'Kick-off', null, 30);
        $this->infodotSays([]); // a followed request would take Globex from them
        $held = [EngagementAccess::SESSION_KEY => [$engagement->id => $participant->id]];

        $keys = $this->connectCacheKeys(function () use ($engagement, $meeting, $held): void {
            $this->actingAs($this->user->fresh())->withSession($held)->get(route('engagements.show', $engagement))->assertOk();
            $this->actingAs($this->user->fresh())->withSession($held)->get(route('engagements.signing', $engagement))->assertOk();
            $this->actingAs($this->user->fresh())->withSession($held)->get(route('engagements.sign', $engagement))->assertRedirect();
            $this->actingAs($this->user->fresh())->withSession($held)->get(route('meetings.room', $meeting->room_key))->assertOk();
            $this->actingAs($this->user->fresh())->get(route('legal.signatures'))->assertOk();
            $this->actingAs($this->user->fresh())->get(route('verify.show'))->assertOk();
        });

        $this->assertSame([], $keys, 'no cache read or write');
        $this->assertSame([], $this->hub->requests);
        $this->assertTrue($this->user->fresh()->belongsToTeam($globex));

        // Their own signed-in area is where they are followed.
        $this->open()->assertOk();
        $this->assertFalse($this->user->fresh()->belongsToTeam($globex));
    }

    public function test_a_remembered_browser_is_not_looked_up_for_the_follow_on_a_page_outside_parties_use(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $engagement = $this->engagementIn($team);
        $this->infodotSays([]); // a followed request would remove the person
        $this->user->forceFill(['remember_token' => Str::random(60)])->save();
        $recaller = $this->user->id.'|'.$this->user->remember_token.'|'.$this->user->password;

        // A browser that carries a "remember me" cookie from this site and no session: the follow does not resolve it.
        $keys = $this->connectCacheKeys(function () use ($engagement, $recaller): void {
            $this->withCookie(Auth::guard('web')->getRecallerName(), $recaller)->get(route('join.show', 'not-a-real-token'));
            $this->withCookie(Auth::guard('web')->getRecallerName(), $recaller)->get(route('legal.signatures'))->assertOk();
            $this->assertFalse(Auth::guard('web')->hasUser(), 'nobody was looked up on the public pages');
            // The page itself knows its member (EngagementAccess), exactly as it does with Connect off.
            $this->withCookie(Auth::guard('web')->getRecallerName(), $recaller)->get(route('engagements.show', $engagement))->assertOk();
        });

        $this->assertSame([], $keys, 'no cache read or write');
        $this->assertSame([], $this->hub->requests);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_request_with_an_api_token_does_not_follow(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);
        $token = $this->user->createToken('reader', ['read'])->plainTextToken;

        $this->withToken($token)->get(route('dashboard'));

        $this->assertSame([], $this->hub->requests);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    // ---- signing requests when a member leaves ---------------------------------------------------

    /** A signing request the given member prepares: the company's owner and an outside party sign. */
    private function draftEnvelope(Engagement $engagement, Contract $document, User $preparedBy): SigningEnvelope
    {
        $signing = app(SigningService::class);
        $owner = $engagement->participants()->where('role', 'owner')->firstOrFail();
        $owner->update(['capabilities' => ['host', 'sign']]);
        [$thandi] = $this->inviteExternal($engagement, 'thandi@supplier.example', ['sign', 'approve']);
        $thandi = $this->verifyParticipant($thandi);

        $envelope = $signing->saveDraft($engagement->fresh(), $document->fresh(), [
            'mode' => 'sequential',
            'signers' => [['participant_id' => $owner->id, 'order' => 1], ['participant_id' => $thandi->id, 'order' => 2]],
        ], Actor::user($preparedBy), $preparedBy->id);

        $fields = [];
        foreach ($envelope->signers as $i => $signer) {
            $fields[] = ['signer_id' => $signer->id, 'type' => 'signature', 'page' => 3, 'x' => 0.1 + $i * 0.28, 'y' => 0.80, 'w' => 0.25, 'h' => 0.06, 'required' => true];
            $fields[] = ['signer_id' => $signer->id, 'type' => 'date', 'page' => 3, 'x' => 0.1 + $i * 0.28, 'y' => 0.87, 'w' => 0.25, 'h' => 0.03, 'required' => true];
        }

        return $signing->saveFields($envelope, $fields, Actor::user($preparedBy));
    }

    public function test_a_signing_request_a_removed_member_sent_is_not_touched_and_stays_with_the_company(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme', 'admin');
        $engagement = $this->engagementIn($team);
        $document = $this->addDocument($engagement);
        $owner = User::findOrFail($team->user_id);

        // The member prepares the request and, once the other side has approved the document, sends it.
        $envelope = $this->draftEnvelope($engagement, $document, $this->user);
        $negotiation = app(NegotiationService::class);
        $negotiation->requestApproval($document->fresh(), EngagementAccess::forUser($engagement->fresh(), $owner));
        $thandi = $engagement->participants()->where('email', 'thandi@supplier.example')->firstOrFail();
        $negotiation->decideApproval($engagement->approvals()->firstOrFail(), EngagementAccess::forParticipant($engagement->fresh(), $thandi), 'approved');
        $envelope = app(SigningService::class)->send($envelope->fresh(), Actor::user($this->user));
        $this->assertSame('sent', $envelope->status);
        $this->assertSame($this->user->id, $envelope->created_by);
        $before = $this->signingRecords($engagement);
        $this->assertCount(1, $before['envelopes']);
        $this->assertCount(2, $before['signers']);

        $this->infodotSays([]);
        $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk();
        $this->flushHeaders();

        // The member is out, and the workspace and the signing tab are closed to them...
        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
        $this->assertClosed($this->actingAs($this->user->fresh())->get(route('engagements.signing', $engagement)));
        $this->assertClosed($this->actingAs($this->user->fresh())->post(route('signing.cancel', [$engagement, $envelope]), ['reason' => 'changed my mind']));
        // ...and not one row of the request, its signers, its fields, the audit trail or the documents changed.
        $this->assertSame($before, $this->signingRecords($engagement));
        // It stays with the company, still out for signature under the name of the person who sent it.
        $this->actingAs($owner)->get(route('engagements.signing', $engagement))->assertOk();
        $this->actingAs($owner)->getJson(route('signing.state', [$engagement, $envelope]))->assertOk();
        // The outside signer's link keeps working.
        $this->app['auth']->forgetGuards();
        $this->withSession([EngagementAccess::SESSION_KEY => [$engagement->id => $thandi->id]])->get(route('engagements.signing', $engagement))->assertOk();
    }

    public function test_a_draft_a_removed_member_was_preparing_stays_a_draft_the_company_can_finish(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme', 'admin');
        $engagement = $this->engagementIn($team);
        $envelope = $this->draftEnvelope($engagement, $this->addDocument($engagement), $this->user);
        $before = $this->signingRecords($engagement);
        $this->infodotSays([]);

        $this->open()->assertOk();

        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
        $this->assertSame($before, $this->signingRecords($engagement));
        $this->assertSame('draft', $envelope->fresh()->status);
        $this->actingAs(User::findOrFail($team->user_id))->getJson(route('signing.state', [$engagement, $envelope]))->assertOk();
    }

    // ---- central sign-in -------------------------------------------------------------------------

    public function test_at_sign_in_the_person_joins_the_companies_infodot_lists_and_opens_in_the_one_they_are_working_in(): void
    {
        $acme = $this->companyHere(self::ACME, 'Acme');
        $globex = $this->companyHere(self::GLOBEX, 'Globex');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor'), $this->company(self::GLOBEX, 'Globex', 'admin')], self::GLOBEX);

        app(EngageProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $this->assertSame('editor', $this->role($acme));
        $this->assertSame('admin', $this->role($globex));
        $this->assertSame($globex->id, $this->user->fresh()->current_team_id);
    }

    public function test_at_sign_in_the_answer_is_applied_even_when_it_is_the_one_applied_last(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')], self::ACME);
        $this->open()->assertOk();
        $this->assertTrue($this->user->fresh()->currentTeam->personal_team);

        app(EngageProvisioner::class)->afterSignIn($this->user->fresh(), ['sub' => self::PERSON]);

        $this->assertSame($acme->id, $this->user->fresh()->current_team_id);
    }

    public function test_sign_in_still_completes_when_infodot_cannot_be_asked(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->hub->down = true;

        app(EngageProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertTrue($this->user->fresh()->currentTeam->personal_team);
    }

    // ---- events from InfoDot ---------------------------------------------------------------------

    public function test_an_event_is_applied_once(): void
    {
        $listeners = Event::getRawListeners()[ConnectEventReceived::class] ?? [];

        $this->assertSame([ApplyConnectEvent::class.'@handle'], $listeners);
    }

    public function test_a_removal_event_asks_infodot_now_and_the_person_leaves_at_once(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $engagement = $this->engagementIn($team);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->actingAs($this->user->fresh())->get(route('engagements.show', $engagement))->assertOk();

        $this->infodotSays([]);
        $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk()->assertExactJson(['status' => 'accepted']);

        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
        // No page was opened in between: the open workspace's very next request is refused.
        $this->flushHeaders();
        $this->assertClosed($this->actingAs($this->user->fresh())->get(route('engagements.discussion', $engagement)));
    }

    public function test_an_event_delivered_twice_is_applied_once(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);
        $id = (string) Str::uuid();

        $removals = $this->membershipRemovals(function () use ($id): void {
            $this->deliver('member.removed', self::ACME, self::PERSON, id: $id)->assertOk()->assertExactJson(['status' => 'accepted']);
            $this->deliver('member.removed', self::ACME, self::PERSON, id: $id)->assertOk()->assertExactJson(['status' => 'duplicate']);
            // The same change under a new id (InfoDot sent it again after a failure it only thought it had).
            $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk();
        });

        $this->assertCount(1, $removals);
        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
        $this->assertSame(1, DB::table('dotconnect_events')->where('event_id', $id)->count());
    }

    public function test_a_removal_event_infodot_does_not_bear_out_removes_nobody(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_removal_event_never_detaches_the_companys_owner_here(): void
    {
        $team = Team::forceCreate(['user_id' => $this->user->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->infodotSays([]);

        $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk();

        $this->assertSame($this->user->id, $team->fresh()->user_id);
        $this->assertTrue($this->user->fresh()->ownsTeam($team->fresh()));
    }

    public function test_an_added_or_role_change_event_is_followed_at_once(): void
    {
        $team = $this->companyHere(self::ACME, 'Acme');

        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->deliver('member.added', self::ACME, self::PERSON, ['role' => 'editor'])->assertOk();
        $this->assertSame('editor', $this->role($team));

        $this->infodotSays([$this->company(self::ACME, 'Acme', 'admin')]);
        $this->deliver('member.role_changed', self::ACME, self::PERSON, ['role' => 'admin'])->assertOk();
        $this->assertSame('admin', $this->role($team));
    }

    public function test_an_event_that_cannot_be_checked_with_infodot_is_refused_so_it_is_sent_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $jwt = $this->hub->pass(['aud' => 'engage']);
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$jwt, 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => (string) Str::uuid(), 'type' => 'company.updated', 'version' => 1, 'sequence' => 1, 'company_uuid' => self::GLOBEX, 'occurred_at' => now()->toIso8601String()])
            ->assertOk(); // the signing key is now held

        $this->hub->down = true;
        $id = (string) Str::uuid();
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$jwt, 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => $id, 'type' => 'member.removed', 'version' => 1, 'sequence' => 2, 'company_uuid' => self::ACME, 'person_uuid' => self::PERSON, 'occurred_at' => now()->toIso8601String()])
            ->assertStatus(500);

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertDatabaseMissing('dotconnect_events', ['event_id' => $id]);
    }

    public function test_a_renamed_company_arrives_as_an_event(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->deliver('company.updated', self::ACME, null, ['name' => 'Acme Holdings', 'changed' => ['name']])->assertOk();

        $this->assertSame('Acme Holdings', $team->fresh()->name);
    }

    public function test_an_event_about_a_company_or_person_unknown_here_is_accepted_and_changes_nothing(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $engagement = $this->engagementIn($team);

        $this->deliver('member.removed', self::ACME, 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb')->assertOk();
        $this->deliver('company.updated', self::GLOBEX, null, ['name' => 'Globex'])->assertOk();
        $this->deliver('company.closed', self::ACME, null)->assertOk();

        $this->assertSame('editor', $this->role($team));
        $this->assertSame(self::ACME, $team->fresh()->infodot_team_uuid);
        $this->assertSame(0, Team::where('infodot_team_uuid', self::GLOBEX)->count());
        // A closed company's engagements stay where they are.
        $this->assertTrue(Engagement::withoutGlobalScopes()->whereKey($engagement->id)->exists());
    }

    public function test_only_infodot_may_deliver_events(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);

        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'engage', 'azp' => 'files']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => (string) Str::uuid(), 'type' => 'member.removed', 'version' => 1, 'sequence' => 1, 'company_uuid' => self::ACME, 'person_uuid' => self::PERSON, 'occurred_at' => now()->toIso8601String()])
            ->assertForbidden();
        $this->flushHeaders()->postJson('/api/connect/v1/events', [])->assertUnauthorized();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }
}
