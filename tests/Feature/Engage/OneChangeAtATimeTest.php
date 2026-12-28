<?php

namespace Tests\Feature\Engage;

use App\Enums\EngagementState;
use App\Models\Engagement;
use App\Services\Engage\AuditTrail;
use App\Services\Engage\EngagementLock;
use App\Services\Engage\EngagementStateMachine;
use App\Support\Engage\Actor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsEngagements;
use Tests\TestCase;

/**
 * What tests/Fixtures/signing-race.php proves with six processes on MariaDB, held in place here on every database.
 */
class OneChangeAtATimeTest extends TestCase
{
    use BuildsEngagements, RefreshDatabase;

    public function test_the_engagement_is_read_for_the_lock_before_the_last_line_of_its_history(): void
    {
        $engagement = $this->makeEngagement();

        DB::enableQueryLog();
        app(AuditTrail::class)->record($engagement, 'message.posted', Actor::system());
        $asked = array_map(fn (array $q): string => str_replace('`', '"', $q['query']), DB::getQueryLog());

        $this->assertStringContainsString('from "engagements"', $asked[0]);
        $this->assertStringContainsString('from "engagement_audit_events"', $asked[1]);
        $this->assertStringStartsWith('insert into "engagement_audit_events"', $asked[2]);
    }

    public function test_a_change_sees_what_was_saved_while_it_waited(): void
    {
        $engagement = $this->makeEngagement();
        $stale = Engagement::withoutGlobalScopes()->findOrFail($engagement->id);
        DB::table('engagements')->where('id', $engagement->id)->update(['agreed_version_id' => 7]);

        EngagementLock::run($stale, function () use ($stale): void {
            $this->assertSame(7, (int) $stale->agreed_version_id);
            $stale->forceFill(['agreed_version_id' => null])->save();
        });

        $this->assertNull($engagement->fresh()->agreed_version_id, 'without the fresh copy nothing looked different and nothing was saved');
    }

    public function test_a_late_look_at_the_state_does_not_bring_an_old_state_back(): void
    {
        $engagement = $this->makeEngagement();
        $late = Engagement::withoutGlobalScopes()->findOrFail($engagement->id);
        $engagement->forceFill(['cancelled_at' => now()])->save();
        app(EngagementStateMachine::class)->sync($engagement);

        $this->assertSame(EngagementState::Cancelled, app(EngagementStateMachine::class)->sync($late));
        $this->assertSame(EngagementState::Cancelled, $engagement->fresh()->state);
        $this->assertSame(1, $engagement->auditEvents()->where('event', 'engagement.state_changed')->count());
    }

    public function test_the_next_reference_follows_the_highest_number_and_not_the_newest_row(): void
    {
        $prefix = 'ENG-'.now()->format('Y').'-';
        $first = $this->makeEngagement();
        $second = $this->makeEngagement();
        DB::table('engagements')->where('id', $first->id)->update(['reference' => $prefix.'100000']);
        DB::table('engagements')->where('id', $second->id)->update(['reference' => $prefix.'99999']);

        $this->assertSame($prefix.'100001', Engagement::nextReference());
    }
}
