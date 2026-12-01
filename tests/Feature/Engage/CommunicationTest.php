<?php

namespace Tests\Feature\Engage;

use App\Actions\Fortify\UpdateUserPassword;
use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Livewire\Notifications\NotificationTray;
use App\Notifications\EngagementNotice;
use App\Notifications\SecurityNotice;
use App\Notifications\VerificationCodeNotification;
use App\Services\Engage\EngagementAccess;
use App\Services\Engage\EngagementService;
use App\Services\Engage\ParticipantAccess;
use App\Support\Engage\JoinTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use RuntimeException;
use Tests\Support\BuildsEngagements;
use Tests\TestCase;

/** EA-3 regression tests: emails reach people with links that work, failures are visible, and security changes are told. */
class CommunicationTest extends TestCase
{
    use BuildsEngagements, RefreshDatabase;

    public function test_an_outside_party_gets_a_join_link_that_lands_on_the_page_the_notice_is_about(): void
    {
        $engagement = $this->makeEngagement();
        [$p] = $this->inviteExternal($engagement);
        $p = $this->verifyParticipant($p);

        Notification::fake();
        app(EngagementService::class)->notifyParticipant($engagement, $p, 'approval_requested', 'Please approve', route('engagements.show', $engagement).'#approvals');

        $url = null;
        Notification::assertSentOnDemand(EngagementNotice::class, function ($n) use (&$url) {
            $url = $n->url;

            return true;
        });
        $this->assertStringContainsString('/join/', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame(route('engagements.show', $engagement).'#approvals', JoinTarget::resolve($query['to'], $engagement));
    }

    public function test_a_join_target_never_leaves_the_engagement(): void
    {
        $engagement = $this->makeEngagement();
        $other = $this->makeEngagement();
        $home = route('engagements.show', $engagement);

        foreach (['path:https://evil.example/x', 'path://evil.example', 'path:/e/'.$other->reference, 'path:/e/'.$engagement->reference.'/../x', 'path:/e/'.$engagement->reference.'#"><script>', 'meeting:../../x'] as $to) {
            $this->assertSame($home, JoinTarget::resolve($to, $engagement), $to);
        }
        $this->assertSame(route('engagements.people', $engagement), JoinTarget::resolve('path:/e/'.$engagement->reference.'/people', $engagement));
    }

    public function test_a_code_email_that_fails_does_not_start_the_wait_and_says_so(): void
    {
        $engagement = $this->makeEngagement();
        [$p, $token] = $this->inviteExternal($engagement);
        Notification::shouldReceive('route')->andThrow(new RuntimeException('SMTP down'));

        $this->post(route('join.code', $token))->assertSessionHasErrors('code');
        $this->assertNull($p->fresh()->otp_sent_at);
        $this->assertNull($p->fresh()->otp_hash);
    }

    public function test_the_code_is_not_in_the_subject(): void
    {
        $engagement = $this->makeEngagement();
        $mail = (new VerificationCodeNotification($engagement, '123456', 10))->toMail(new \stdClass);
        $this->assertStringNotContainsString('123456', $mail->subject);
    }

    public function test_a_failed_notice_reaches_the_owner_and_the_history(): void
    {
        $engagement = $this->makeEngagement();
        Notification::fake();
        (new EngagementNotice($engagement, 'signature_requested', 'Please sign', route('engagements.show', $engagement), emailOnly: true))->failed(new RuntimeException('550 mailbox unavailable'));

        Notification::assertSentTo($engagement->owner, EngagementNotice::class, fn ($n) => $n->type === 'delivery_failed' && $n->via($engagement->owner) === ['database']);
        $this->assertTrue($engagement->auditEvents()->where('event', 'notice.delivery_failed')->exists());
    }

    public function test_security_changes_are_emailed(): void
    {
        Notification::fake();
        $user = $this->makeOwner();
        $user->forceFill(['password' => Hash::make('old-password-123')])->save();
        $this->actingAs($user);

        app(UpdateUserPassword::class)->update($user, ['current_password' => 'old-password-123', 'password' => 'New-password-456!', 'password_confirmation' => 'New-password-456!']);
        Notification::assertSentTo($user, SecurityNotice::class, fn ($n) => $n->event === 'password_changed');

        $old = $user->email;
        app(UpdateUserProfileInformation::class)->update($user->fresh(), ['name' => $user->name, 'email' => 'moved@example.test']);
        Notification::assertSentOnDemand(SecurityNotice::class, fn ($n, $channels, $notifiable) => $n->event === 'email_changed' && $notifiable->routes['mail'] === $old);
    }

    public function test_with_central_sign_in_the_email_cannot_be_changed_here(): void
    {
        config(['dotsso.enabled' => true]);
        $user = $this->makeOwner();
        app(UpdateUserProfileInformation::class)->update($user, ['name' => 'Renamed', 'email' => 'someone-else@acme.example']);

        $this->assertSame('Renamed', $user->fresh()->name);
        $this->assertNotSame('someone-else@acme.example', $user->fresh()->email);
    }

    public function test_a_colleague_cannot_take_over_an_outside_signer_by_using_their_email(): void
    {
        $engagement = $this->makeEngagement();
        [$p] = $this->inviteExternal($engagement, 'thandi@acme.example', ['sign']);
        $insider = $this->addTeamMember($engagement->team, 'editor');
        $insider->forceFill(['email' => 'thandi@acme.example'])->save();

        $access = EngagementAccess::forUser($engagement->fresh(), $insider->fresh());
        $this->assertNotSame($p->id, $access?->participant?->id);
        $this->assertFalse((bool) $access?->participant?->hasCapability('sign'));
    }

    public function test_opening_a_notice_marks_it_read_and_stays_on_this_site(): void
    {
        $engagement = $this->makeEngagement();
        $owner = $engagement->owner;
        $owner->notifyNow(new EngagementNotice($engagement, 'document_note', 'A note', route('engagements.show', $engagement)));
        $owner->notifyNow(new EngagementNotice($engagement, 'document_note', 'Elsewhere', 'https://evil.example/phish'));
        [$safe, $evil] = [$owner->notifications()->where('data->message', 'A note')->first(), $owner->notifications()->where('data->message', 'Elsewhere')->first()];

        Livewire::actingAs($owner)->test(NotificationTray::class)->call('open', $safe->id)->assertRedirect(route('engagements.show', $engagement));
        $this->assertNotNull($safe->fresh()->read_at);
        Livewire::actingAs($owner)->test(NotificationTray::class)->call('open', $evil->id)->assertNoRedirect();
    }

    public function test_links_in_earlier_emails_keep_working(): void
    {
        $engagement = $this->makeEngagement();
        [$p, $first] = $this->inviteExternal($engagement);
        $second = app(ParticipantAccess::class)->issueToken($p->fresh());

        $this->get(route('join.show', $first))->assertOk();
        $this->get(route('join.show', $second))->assertOk();
    }
}
