<?php

namespace Tests\Feature;

use App\Enums\EngagementState;
use App\Enums\ParticipantRole;
use App\Models\Amendment;
use App\Models\Contract;
use App\Models\Engagement;
use App\Models\EngagementApproval;
use App\Models\EngagementParticipant;
use App\Models\SigningEnvelope;
use App\Models\SigningSigner;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\BuildsEngagements;
use Tests\TestCase;

/**
 * Digital office O5: each company linked to InfoDot gets one complete report of what in Dot.Engage waits for its own people (approvals,
 * signatures, changes to review, engagements about to expire) with the figures for its card. What waits on an outside party is theirs,
 * so it is never sent, and nothing comes from a closed engagement or another company.
 */
class ReportActivityToInfoDotTest extends TestCase
{
    use BuildsEngagements;
    use RefreshDatabase;

    private const HUB = 'https://hub.test';

    private const COMPANY = '22222222-2222-4222-8222-222222222222';

    private const OWNER = '33333333-3333-4333-8333-333333333333';

    private const LINDI = '44444444-4444-4444-8444-444444444444';

    /** @var list<array<string, mixed>> */
    private array $reports = [];

    private bool $hubDown = false;

    private User $owner;

    private Team $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        config(['dotconnect.enabled' => true, 'dotconnect.platform' => 'engage', 'dotconnect.hub' => self::HUB, 'dotconnect.secret' => Str::random(40)]);

        Http::fake([self::HUB.'/api/connect/v1/activity' => function (Request $request) {
            if ($this->hubDown) {
                return Http::response(null, 500);
            }
            $this->reports[] = $request->data();

            return Http::response(['saved' => count($request['items'])]);
        }]);

        $this->owner = $this->makeOwner();
        $this->owner->forceFill(['infodot_user_uuid' => self::OWNER])->save();
        $this->company = $this->owner->currentTeam;
        $this->company->forceFill(['personal_team' => false, 'infodot_team_uuid' => self::COMPANY])->save();
    }

    private function internal(Engagement $engagement, User $user): EngagementParticipant
    {
        return EngagementParticipant::create([
            'engagement_id' => $engagement->id, 'user_id' => $user->id, 'name' => $user->name, 'email' => $user->email,
            'role' => ParticipantRole::Reviewer, 'capabilities' => ['approve', 'sign'], 'required' => true, 'accepted_at' => now(),
        ]);
    }

    private function approval(Engagement $engagement, Contract $doc, EngagementParticipant $participant, string $status = 'pending'): EngagementApproval
    {
        return EngagementApproval::create([
            'engagement_id' => $engagement->id, 'contract_version_id' => $doc->versions()->first()->id, 'participant_id' => $participant->id,
            'status' => $status, 'requested_at' => '2026-12-09 08:00:00',
        ]);
    }

    private function proposed(Engagement $engagement, Contract $doc): void
    {
        $amendment = new Amendment;
        $amendment->forceFill(['engagement_id' => $engagement->id, 'contract_id' => $doc->id, 'author_name' => 'Thandi Mokoena', 'type' => 'add', 'status' => 'proposed'])->save();
    }

    public function test_what_waits_for_the_companys_own_people_goes_to_them_and_nothing_of_outsiders(): void
    {
        $lindi = $this->addTeamMember($this->company);
        $lindi->forceFill(['infodot_user_uuid' => self::LINDI])->save();
        $sam = $this->addTeamMember($this->company);

        $deal = $this->makeEngagement($this->owner);
        $doc = $this->addDocument($deal);
        [$thandi] = $this->inviteExternal($deal, 'thandi@acme.example', ['approve', 'sign']);
        $lindiAt = $this->internal($deal, $lindi);
        $samAt = $this->internal($deal, $sam);
        $deal->forceFill(['state' => EngagementState::Negotiation, 'state_changed_at' => '2026-12-10 09:00:00', 'expires_at' => '2026-12-14 17:00:00'])->save();

        $askLindi = $this->approval($deal, $doc, $lindiAt);
        $this->approval($deal, $doc, $thandi);
        $this->approval($deal, $doc, $samAt, 'approved');

        $envelope = new SigningEnvelope;
        $envelope->forceFill(['engagement_id' => $deal->id, 'contract_id' => $doc->id, 'contract_version_id' => $doc->versions()->first()->id,
            'document_sha256' => str_repeat('a', 64), 'status' => 'sent', 'sent_at' => '2026-12-10 12:00:00'])->save();
        $samSigns = SigningSigner::create(['envelope_id' => $envelope->id, 'participant_id' => $samAt->id, 'sign_order' => 1, 'status' => 'notified', 'notified_at' => '2026-12-10 12:00:00']);
        SigningSigner::create(['envelope_id' => $envelope->id, 'participant_id' => $thandi->id, 'sign_order' => 2, 'status' => 'notified', 'notified_at' => '2026-12-10 12:00:00']);

        $this->proposed($deal, $doc);
        $this->proposed($deal, $doc);

        $closed = $this->makeEngagement($this->owner, 'Old Supplier CC');
        $closedDoc = $this->addDocument($closed);
        $this->approval($closed, $closedDoc, $this->internal($closed, $lindi));
        $closed->forceFill(['state' => EngagementState::Completed])->save();

        $this->artisan('engage:report-activity')->assertSuccessful();

        $this->assertCount(1, $this->reports);
        $report = $this->reports[0];
        $this->assertSame(self::COMPANY, $report['company']);
        $this->assertTrue($report['complete']);

        $items = collect($report['items'])->keyBy('id');
        $this->assertEqualsCanonicalizing(
            ['approval-'.$askLindi->id, 'sign-'.$samSigns->id, 'changes-'.$deal->id, 'expires-'.$deal->id],
            $items->keys()->all(),
            'Not the outsider\'s approval or signature, the decided approval, or anything from the closed engagement',
        );

        $ask = $items['approval-'.$askLindi->id];
        $this->assertSame(['approval', 'person', self::LINDI, 'Waiting since 9 Dec'], [$ask['kind'], $ask['audience'], $ask['person'], $ask['what']]);
        $this->assertStringContainsString('Supply agreement 2026', $ask['title']);
        $this->assertStringEndsWith('#approvals', $ask['url']);

        $sign = $items['sign-'.$samSigns->id];
        $this->assertSame(['approval', 'approvers'], [$sign['kind'], $sign['audience']], 'Sam did not sign in through InfoDot, so owners and admins see it');
        $this->assertArrayNotHasKey('person', $sign);
        $this->assertSame('Sign the agreement: Supply agreement 2026', $sign['title']);

        $changes = $items['changes-'.$deal->id];
        $this->assertSame(['review', 'person', self::OWNER], [$changes['kind'], $changes['audience'], $changes['person']]);
        $this->assertStringStartsWith('2 changes to review', $changes['title']);

        $expires = $items['expires-'.$deal->id];
        $this->assertSame(['due_soon', '2026-12-14', 'approvers', 'Expires on 14 Dec'], [$expires['kind'], $expires['due'], $expires['audience'], $expires['what']]);

        $figures = collect($report['summary'])->keyBy('label');
        $this->assertSame([1, 1, 2, 1], [$figures['Open engagements']['count'], $figures['Waiting for signatures']['count'], $figures['Changes to review']['count'], $figures['Expiring this week']['count']]);
    }

    public function test_a_company_with_nothing_waiting_still_reports_and_others_are_left_out(): void
    {
        $this->company->forceFill(['infodot_team_uuid' => null])->save();
        $this->artisan('engage:report-activity')->assertSuccessful();
        $this->assertSame([], $this->reports, 'A company not linked to InfoDot is not reported');

        $this->company->forceFill(['infodot_team_uuid' => self::COMPANY, 'personal_team' => true])->save();
        $this->artisan('engage:report-activity')->assertSuccessful();
        $this->assertSame([], $this->reports, 'A personal workspace is not a company');

        $this->company->forceFill(['personal_team' => false])->save();
        $this->artisan('engage:report-activity')->assertSuccessful();
        $this->assertSame([], $this->reports[0]['items']);
        $this->assertSame([0, 0, 0, 0], collect($this->reports[0]['summary'])->pluck('count')->all());
    }

    public function test_an_engagement_past_its_expiry_and_one_expiring_today_come_first(): void
    {
        $late = $this->makeEngagement($this->owner);
        $late->forceFill(['expires_at' => '2026-12-08 17:00:00'])->save();
        $today = $this->makeEngagement($this->owner, 'Beta Traders');
        $today->forceFill(['expires_at' => '2026-12-11 17:00:00'])->save();
        $later = $this->makeEngagement($this->owner, 'Gamma Ltd');
        $later->forceFill(['expires_at' => '2026-12-30 17:00:00'])->save();

        $this->artisan('engage:report-activity')->assertSuccessful();

        $items = collect($this->reports[0]['items'])->keyBy('id');
        $this->assertSame(['expires-'.$late->id, 'expires-'.$today->id], $items->keys()->all(), 'Not the one expiring after a week');
        $this->assertSame(['overdue', 'high', 'Expired on 8 Dec'], [$items['expires-'.$late->id]['kind'], $items['expires-'.$late->id]['priority'], $items['expires-'.$late->id]['what']]);
        $this->assertSame(['due_today', 'Expires today'], [$items['expires-'.$today->id]['kind'], $items['expires-'.$today->id]['what']]);
    }

    public function test_nothing_is_sent_while_connect_is_off_and_an_unreachable_hub_does_not_fail_the_run(): void
    {
        config(['dotconnect.enabled' => false]);
        $this->artisan('engage:report-activity')->assertSuccessful();
        $this->assertSame([], $this->reports);

        config(['dotconnect.enabled' => true]);
        $this->hubDown = true;
        $this->artisan('engage:report-activity')->expectsOutputToContain('1 not reached')->assertSuccessful();
    }
}
