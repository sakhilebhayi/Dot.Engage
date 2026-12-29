<?php

namespace Tests\Feature\Engage;

use App\Models\EngagementApproval;
use App\Models\Meeting;
use App\Models\MeetingAttendee;
use App\Models\MeetingSignal;
use App\Services\Engage\MeetingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsEngagements;
use Tests\Support\KnowsTheDatabase;
use Tests\TestCase;

/** EA-5: the meeting poll writes little, signalling stays small without the paused clean-up job, the desk is bounded. */
class PerformanceTest extends TestCase
{
    use BuildsEngagements, RefreshDatabase;
    use KnowsTheDatabase;

    private function room(): array
    {
        $engagement = $this->makeEngagement();
        $meeting = Meeting::create(['engagement_id' => $engagement->id, 'title' => 'Call', 'kind' => 'instant', 'status' => 'live', 'provider' => 'native',
            'room_key' => str_repeat('p', 32), 'scheduled_for' => now(), 'duration_minutes' => 45]);
        $me = MeetingAttendee::forceCreate(['meeting_id' => $meeting->id, 'user_id' => $engagement->owner_id, 'name' => 'Me', 'state' => 'joined', 'last_seen_at' => now()]);

        return [$engagement, $meeting, $me];
    }

    public function test_a_quiet_poll_does_not_write_the_attendee_again_within_seconds(): void
    {
        [, $meeting, $me] = $this->room();
        $writes = 0;
        DB::listen(function ($q) use (&$writes) {
            if (str_starts_with(strtolower(self::plainSql($q->sql)), 'update "meeting_attendees"')) {
                $writes++;
            }
        });

        app(MeetingService::class)->touch($me->fresh());
        app(MeetingService::class)->touch($me->fresh());
        $this->assertSame(0, $writes);

        app(MeetingService::class)->touch($me->fresh(), ['mic' => true]);
        $this->assertSame(1, $writes, 'a state change is always written');
    }

    public function test_polling_drops_signalling_older_than_an_hour(): void
    {
        [, $meeting, $me] = $this->room();
        MeetingSignal::forceCreate(['meeting_id' => $meeting->id, 'from_attendee_id' => $me->id, 'to_attendee_id' => null, 'type' => 'chat', 'payload' => '{}', 'created_at' => now()->subHours(2)]);
        MeetingSignal::forceCreate(['meeting_id' => $meeting->id, 'from_attendee_id' => $me->id, 'to_attendee_id' => null, 'type' => 'chat', 'payload' => '{}', 'created_at' => now()]);

        app(MeetingService::class)->snapshot($meeting, $me, 0);
        $this->assertSame(1, MeetingSignal::where('meeting_id', $meeting->id)->count());
    }

    public function test_the_desk_does_not_query_once_per_approval(): void
    {
        $count = function (int $approvals): int {
            DB::table('engagement_approvals')->delete();
            $owner = $this->makeOwner();
            for ($i = 0; $i < $approvals; $i++) {
                $engagement = $this->makeEngagement($owner);
                $document = $this->addDocument($engagement);
                $participant = $engagement->participants()->where('role', 'owner')->first();
                EngagementApproval::forceCreate(['engagement_id' => $engagement->id, 'contract_version_id' => $document->currentVersionRecord()->id, 'participant_id' => $participant->id, 'status' => 'pending', 'requested_at' => now()]);
            }
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->actingAs($owner)->get(route('dashboard'))->assertOk();

            return count(DB::getQueryLog());
        };

        $one = $count(1);
        $five = $count(5);
        $this->assertLessThanOrEqual($one + 2, $five, "desk queries grew from {$one} to {$five} with four more approvals");
    }
}
