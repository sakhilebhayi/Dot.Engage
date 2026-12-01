<?php

namespace Tests\Feature\Engage;

use App\Enums\ParticipantRole;
use App\Livewire\Chat\NewConversation;
use App\Models\Meeting;
use App\Models\MeetingAttendee;
use App\Models\MeetingSignal;
use App\Models\SigningEnvelope;
use App\Models\SigningSigner;
use App\Models\User;
use App\Notifications\EngagementNotice;
use App\Notifications\VerificationCodeNotification;
use App\Services\Engage\EngagementAccess;
use App\Services\Engage\EngagementService;
use App\Services\Engage\IceConfig;
use App\Services\Engage\MeetingService;
use App\Services\Engage\ParticipantAccess;
use App\Services\Engage\SigningService;
use App\Support\Engage\Actor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\Support\BuildsEngagements;
use Tests\TestCase;

/** EA-2 regression tests: who can reach an engagement, a meeting and a signature, and for how long. */
class AccessControlTest extends TestCase
{
    use BuildsEngagements, RefreshDatabase;

    private function sessionFor($engagement, $participant, ?int $at = null): array
    {
        return [EngagementAccess::SESSION_KEY => [$engagement->id => $participant->id], EngagementAccess::SESSION_KEY.'_at.'.$engagement->id => $at ?? now()->getTimestamp()];
    }

    private function request(): Request
    {
        $request = Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '203.0.113.5']);
        $request->setLaravelSession(new Store('test', new ArraySessionHandler(10)));

        return $request;
    }

    private function codeFor($participant, $engagement): string
    {
        Notification::fake();
        app(ParticipantAccess::class)->sendCode($participant->fresh(), $engagement);
        $code = null;
        Notification::assertSentOnDemand(VerificationCodeNotification::class, function ($n) use (&$code) {
            $code = $n->code;

            return true;
        });

        return $code;
    }

    public function test_a_removed_party_is_never_sent_a_new_link(): void
    {
        $engagement = $this->makeEngagement();
        [$p] = $this->inviteExternal($engagement);
        app(EngagementService::class)->revokeParticipant($engagement, $p->fresh(), Actor::user($engagement->owner));

        $this->expectException(InvalidArgumentException::class);
        try {
            app(ParticipantAccess::class)->issueToken($p->fresh());
        } finally {
            $this->assertNotNull($p->fresh()->revoked_at);
        }
    }

    public function test_a_reminder_does_not_bring_a_removed_signer_back(): void
    {
        $engagement = $this->makeEngagement();
        [$p] = $this->inviteExternal($engagement);
        $p = $this->verifyParticipant($p);
        $document = $this->addDocument($engagement);
        $envelope = SigningEnvelope::create([
            'engagement_id' => $engagement->id, 'contract_id' => $document->id, 'contract_version_id' => $document->currentVersionRecord()->id,
            'document_sha256' => str_repeat('a', 64), 'status' => 'sent', 'sent_at' => now(), 'expires_at' => now()->addDays(5), 'reminder_days' => 1,
        ]);
        $signer = SigningSigner::create(['envelope_id' => $envelope->id, 'participant_id' => $p->id, 'status' => 'notified', 'sign_order' => 1, 'notified_at' => now()->subDays(3)]);
        app(EngagementService::class)->revokeParticipant($engagement, $p->fresh(), Actor::user($engagement->owner));

        Notification::fake();
        $this->assertFalse(app(SigningService::class)->remind($signer->fresh(), Actor::user($engagement->owner)));
        $this->assertSame(0, app(SigningService::class)->remindDue());
        Notification::assertNothingSent();
        $this->assertNotNull($p->fresh()->revoked_at);
        $this->withSession($this->sessionFor($engagement, $p))->get(route('engagements.show', $engagement))->assertForbidden();
    }

    public function test_resending_to_a_removed_party_is_refused(): void
    {
        $engagement = $this->makeEngagement();
        [$p] = $this->inviteExternal($engagement);
        app(EngagementService::class)->revokeParticipant($engagement, $p->fresh(), Actor::user($engagement->owner));

        $this->actingAs($engagement->owner)->post(route('engagements.resend', [$engagement, $p]))->assertSessionHasErrors('people');
        $this->assertNotNull($p->fresh()->revoked_at);
    }

    public function test_a_signed_in_person_from_another_business_sees_shared_documents_and_can_reply(): void
    {
        $engagement = $this->makeEngagement();
        $document = $this->addDocument($engagement);
        [$p] = $this->inviteExternal($engagement, 'other@biz.example', ['sign']);
        $p = $this->verifyParticipant($p);
        $other = User::factory()->withPersonalTeam()->create(['email' => 'other@biz.example']);

        $this->actingAs($other)->withSession($this->sessionFor($engagement, $p))->get(route('documents.file', [$engagement, $document->id]))->assertOk();
        $comment = $this->actingAs($other)->withSession($this->sessionFor($engagement, $p))
            ->postJson(route('documents.comment', [$engagement, $document->id]), ['body' => 'First note'])->assertCreated()->json('id');
        $this->actingAs($other)->withSession($this->sessionFor($engagement, $p))
            ->postJson(route('comments.reply', [$engagement, $comment]), ['body' => 'A reply'])->assertCreated();
    }

    public function test_new_codes_do_not_reset_the_lifetime_limit_and_the_link_switches_off(): void
    {
        config(['engage.code_failures_max' => 6, 'engage.code_resend_seconds' => 0]);
        $engagement = $this->makeEngagement();
        [$p] = $this->inviteExternal($engagement);
        $access = app(ParticipantAccess::class);

        $results = [];
        for ($round = 0; $round < 3; $round++) {
            $real = $this->codeFor($p, $engagement);
            $wrong = $real === '000000' ? '111111' : '000000';
            for ($i = 0; $i < 2; $i++) {
                $results[] = $access->verifyCode($p->fresh(), $engagement, $wrong, $this->request());
            }
        }

        $this->assertSame('locked', end($results));
        $this->assertNull($p->fresh()->access_token_hash, 'the link still works after six wrong codes');
        Notification::assertSentTo($engagement->owner, EngagementNotice::class, fn ($n) => $n->type === 'access_locked');
    }

    public function test_declining_needs_the_emailed_code(): void
    {
        $engagement = $this->makeEngagement();
        [$p, $token] = $this->inviteExternal($engagement);

        $this->post(route('join.decline', $token), ['reason' => 'not me'])->assertSessionHasErrors('code');
        $this->post(route('join.decline', $token), ['reason' => 'not me', 'code' => '123456'])->assertSessionHasErrors('decline');
        $this->assertNull($p->fresh()->declined_at);

        $code = $this->codeFor($p, $engagement);
        $this->post(route('join.decline', $token), ['reason' => 'Wrong supplier', 'code' => $code])->assertRedirect(route('join.show', $token));
        $this->assertNotNull($p->fresh()->declined_at);
    }

    public function test_a_removed_or_waiting_attendee_gets_nothing_from_the_room(): void
    {
        $engagement = $this->makeEngagement();
        [$p] = $this->inviteExternal($engagement);
        $p = $this->verifyParticipant($p);
        $meeting = Meeting::create(['engagement_id' => $engagement->id, 'title' => 'Call', 'kind' => 'instant', 'status' => 'live', 'provider' => 'native',
            'room_key' => str_repeat('a', 32), 'scheduled_for' => now(), 'duration_minutes' => 45, 'waiting_room' => true]);
        $guest = MeetingAttendee::forceCreate(['meeting_id' => $meeting->id, 'participant_id' => $p->id, 'name' => 'Guest', 'state' => 'removed', 'last_seen_at' => now()]);
        $host = MeetingAttendee::forceCreate(['meeting_id' => $meeting->id, 'user_id' => $engagement->owner_id, 'name' => 'Host', 'state' => 'joined', 'is_host' => true, 'last_seen_at' => now()]);
        MeetingSignal::create(['meeting_id' => $meeting->id, 'from_attendee_id' => $host->id, 'to_attendee_id' => null, 'type' => 'chat', 'payload' => '{"text":"secret terms"}', 'created_at' => now()]);

        $this->withSession($this->sessionFor($engagement, $p))->getJson(route('meetings.poll', $meeting->room_key))->assertForbidden();

        $guest->forceFill(['state' => 'waiting'])->save();
        $waiting = $this->withSession($this->sessionFor($engagement, $p))->getJson(route('meetings.poll', $meeting->room_key))->assertOk();
        $this->assertStringNotContainsString('secret terms', $waiting->getContent());
        $this->assertSame([], $waiting->json('roster'));
        $this->assertSame('waiting', $waiting->json('me.state'));
    }

    public function test_a_non_host_cannot_send_a_command_even_escaped(): void
    {
        $engagement = $this->makeEngagement();
        $meeting = Meeting::create(['engagement_id' => $engagement->id, 'title' => 'Call', 'kind' => 'instant', 'status' => 'live', 'provider' => 'native',
            'room_key' => str_repeat('b', 32), 'scheduled_for' => now(), 'duration_minutes' => 45]);
        $me = MeetingAttendee::forceCreate(['meeting_id' => $meeting->id, 'user_id' => $engagement->owner_id, 'name' => 'A', 'state' => 'joined', 'is_host' => false, 'last_seen_at' => now()]);

        foreach (['{"command":"mute-all"}', '{"command":"mute-all"}', 'not json'] as $payload) {
            try {
                app(MeetingService::class)->signal($meeting, $me, null, 'state', $payload);
                $this->fail('A non-host sent: '.$payload);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertNotNull(app(MeetingService::class)->signal($meeting, $me, null, 'state', '{"mic":true}'));
    }

    public function test_relay_credentials_are_not_on_the_room_page_and_carry_no_name(): void
    {
        config(['engage.rtc.turn_urls' => ['turn:turn.example:3478'], 'engage.rtc.turn_secret' => 's3cret', 'engage.rtc.stun_urls' => ['stun:stun.example:3478']]);
        $engagement = $this->makeEngagement();
        $meeting = Meeting::create(['engagement_id' => $engagement->id, 'title' => 'Call', 'kind' => 'instant', 'status' => 'live', 'provider' => 'native',
            'room_key' => str_repeat('c', 32), 'scheduled_for' => now(), 'duration_minutes' => 45]);

        $page = $this->actingAs($engagement->owner)->get(route('meetings.room', $meeting->room_key))->assertOk()->getContent();
        $this->assertStringNotContainsString('credential', $page);
        $ice = app(IceConfig::class)->forUser($engagement->owner->name);
        $this->assertStringNotContainsString(str_replace(' ', '', $engagement->owner->name), $ice['servers'][1]['username']);
    }

    public function test_a_guest_on_the_host_side_cannot_be_given_an_internal_role(): void
    {
        $engagement = $this->makeEngagement();
        Notification::fake();
        $host = $engagement->parties()->where('is_host', true)->first();
        $p = app(EngagementService::class)->addParticipant($engagement, $host, 'Guest', 'guest@else.example', ParticipantRole::Admin, [], true, Actor::user($engagement->owner), $engagement->owner);

        $this->assertSame(ParticipantRole::External, $p->fresh()->role);
        $this->actingAs($engagement->owner)->patch(route('engagements.participant.update', [$engagement, $p]), ['role' => 'admin'])->assertRedirect();
        $this->assertSame(ParticipantRole::External, $p->fresh()->role);
    }

    public function test_the_guest_window_belongs_to_the_browser_session(): void
    {
        $engagement = $this->makeEngagement();
        [$p] = $this->inviteExternal($engagement);
        $p->forceFill(['verified_at' => now(), 'accepted_at' => now()])->save(); // verified again elsewhere just now
        $old = now()->subHours(20)->getTimestamp();

        $this->withSession($this->sessionFor($engagement, $p, $old))->get(route('engagements.show', $engagement))->assertForbidden();
        $this->withSession($this->sessionFor($engagement, $p))->get(route('engagements.show', $engagement))->assertOk();
    }

    public function test_a_guest_can_sign_out_on_this_computer(): void
    {
        $engagement = $this->makeEngagement();
        [$p] = $this->inviteExternal($engagement);
        $p = $this->verifyParticipant($p);

        $this->withSession($this->sessionFor($engagement, $p))->post(route('guest.sign-out'))->assertRedirect('/');
        $this->assertNull(session(EngagementAccess::SESSION_KEY));
        $this->get(route('engagements.show', $engagement))->assertForbidden();
    }

    public function test_the_verify_page_is_rate_limited(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->get('/verify/ENG-2026-'.str_pad((string) $i, 5, '0', STR_PAD_LEFT))->assertOk();
        }
        $this->get('/verify/ENG-2026-00099')->assertStatus(429);
    }

    public function test_team_chat_only_adds_people_from_the_business(): void
    {
        $owner = $this->makeOwner();
        $stranger = User::factory()->withPersonalTeam()->create();

        Livewire::actingAs($owner)->test(NewConversation::class)
            ->set('selectedUsers', [$stranger->id])->call('create')->assertHasErrors('selectedUsers');
        $this->assertDatabaseMissing('conversation_participants', ['user_id' => $stranger->id]);
    }
}
