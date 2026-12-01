<?php

namespace Tests\Feature\Engage;

use App\Jobs\AnnounceAgreementCompleted;
use App\Jobs\FinaliseEnvelope;
use App\Models\Contract;
use App\Models\Engagement;
use App\Models\EngagementAuditEvent;
use App\Models\EngagementParticipant;
use App\Models\SigningEnvelope;
use App\Models\SigningSigner;
use App\Notifications\EngagementNotice;
use App\Services\Engage\DocumentService;
use App\Services\Engage\EngagementAccess;
use App\Services\Engage\EnvelopeFinaliser;
use App\Services\Engage\EvidenceSeal;
use App\Services\Engage\NegotiationService;
use App\Services\Engage\SigningService;
use App\Support\Engage\Actor;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\Support\BuildsEngagements;
use Tests\TestCase;

/**
 * EA-1 regression tests: the signed record cannot be sent on a superseded version, changed after send, or vouched for
 * by /verify on anything but the sealed evidence and a platform key.
 */
class SigningIntegrityTest extends TestCase
{
    use BuildsEngagements, RefreshDatabase;

    private Engagement $engagement;

    private Contract $contract;

    private EngagementParticipant $thandi;

    private EngagementParticipant $pieter;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        $this->engagement = $this->makeEngagement();
        $this->contract = $this->addDocument($this->engagement);
        [$this->thandi] = $this->inviteExternal($this->engagement, 'thandi@acme.example', ['sign', 'approve']);
        [$this->pieter] = $this->inviteExternal($this->engagement, 'pieter@acme.example', ['sign']);
        $this->thandi = $this->verifyParticipant($this->thandi);
        $this->pieter = $this->verifyParticipant($this->pieter);

        // The owner signs too.
        $owner = $this->engagement->participants()->where('role', 'owner')->first();
        $owner->update(['capabilities' => ['host', 'sign']]);
        Notification::fake();
    }

    private function ownerAccess(): EngagementAccess
    {
        return EngagementAccess::forUser($this->engagement->fresh(), $this->engagement->owner);
    }

    private function agree(): void
    {
        if ($this->engagement->fresh()->agreed_version_id) {
            return;
        }
        // Thandi must approve; she is the only approver.
        $nego = app(NegotiationService::class);
        $nego->requestApproval($this->contract->fresh(), $this->ownerAccess());
        $approval = $this->engagement->approvals()->first();
        $nego->decideApproval($approval, EngagementAccess::forParticipant($this->engagement->fresh(), $this->thandi->fresh()), 'approved');
    }

    private function draft(string $mode = 'sequential'): SigningEnvelope
    {
        $owner = $this->engagement->participants()->where('role', 'owner')->first();
        $svc = app(SigningService::class);
        $envelope = $svc->saveDraft($this->engagement->fresh(), $this->contract->fresh(), [
            'mode' => $mode,
            'signers' => [['participant_id' => $owner->id, 'order' => 1], ['participant_id' => $this->thandi->id, 'order' => 2], ['participant_id' => $this->pieter->id, 'order' => 3]],
        ], Actor::user($this->engagement->owner), $this->engagement->owner->id);

        $fields = [];
        foreach ($envelope->signers as $i => $s) {
            $fields[] = ['signer_id' => $s->id, 'type' => 'signature', 'page' => 3, 'x' => 0.1 + $i * 0.28, 'y' => 0.80, 'w' => 0.25, 'h' => 0.06, 'required' => true];
            $fields[] = ['signer_id' => $s->id, 'type' => 'date', 'page' => 3, 'x' => 0.1 + $i * 0.28, 'y' => 0.87, 'w' => 0.25, 'h' => 0.03, 'required' => true];
        }

        return $svc->saveFields($envelope, $fields, Actor::user($this->engagement->owner));
    }

    private function sendReady(string $mode = 'sequential'): SigningEnvelope
    {
        $this->agree();
        $envelope = $this->draft($mode);

        return app(SigningService::class)->send($envelope, Actor::user($this->engagement->owner));
    }

    private function signAs(SigningSigner $signer, string $key = 'k1'): array
    {
        $participant = $signer->participant;
        $internal = $participant->user_id !== null;
        $request = Request::create('/sign', 'POST', [], [], [], ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_USER_AGENT' => 'PHPUnit Browser']);

        return app(SigningService::class)->sign($signer->fresh(), [
            'signature' => $this->signatureDataUri(), 'method' => 'drawn', 'consent' => true, 'key' => $key, 'fields' => [],
        ], $internal ? Actor::user($participant->user) : Actor::participant($participant), $request, $internal);
    }

    private function signEveryone(string $mode = 'parallel'): SigningEnvelope
    {
        Bus::fake([FinaliseEnvelope::class]);
        $envelope = $this->sendReady($mode);
        foreach ($envelope->signers as $s) {
            $this->signAs($s->fresh());
            if ($mode === 'sequential') {
                $envelope = $envelope->fresh(['signers']);
            }
        }
        Bus::fake([]); // allow the real job to run below

        return $envelope->fresh();
    }

    private function finished(): SigningEnvelope
    {
        $envelope = $this->signEveryone();
        Bus::fake([AnnounceAgreementCompleted::class]);
        app(EnvelopeFinaliser::class)->finalise($envelope->id);

        return $envelope->fresh();
    }

    public function test_a_draft_prepared_on_an_earlier_version_cannot_be_sent(): void
    {
        $envelope = $this->draft('parallel');
        $bytes = Pdf::loadView('pdf.demo-agreement', ['title' => 'Second version', 'host' => 'H', 'other' => 'O'])->setPaper('a4')->output();
        app(DocumentService::class)->addVersion($this->contract->fresh(), UploadedFile::fake()->createWithContent('v2.pdf', $bytes), 'v2', Actor::user($this->engagement->owner), $this->engagement->owner->id);
        $this->agree();

        try {
            app(SigningService::class)->send($envelope->fresh(), Actor::user($this->engagement->owner));
            $this->fail('A request prepared on version 1 was sent after version 2 was agreed.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('current version', $e->getMessage());
        }
        $this->assertSame('draft', $envelope->fresh()->status);
        $this->assertNull($this->contract->fresh()->locked_at);
    }

    public function test_fields_cannot_be_replaced_after_the_request_was_sent(): void
    {
        $this->agree();
        $envelope = $this->draft('parallel');
        $stale = SigningEnvelope::find($envelope->id);
        app(SigningService::class)->send($envelope->fresh(), Actor::user($this->engagement->owner));
        $before = $envelope->fresh()->fields()->count();

        $this->expectException(InvalidArgumentException::class);
        try {
            app(SigningService::class)->saveFields($stale, [['signer_id' => $stale->signers()->first()->id, 'type' => 'text', 'page' => 1, 'x' => 0.1, 'y' => 0.1, 'w' => 0.2, 'h' => 0.05]], Actor::user($this->engagement->owner));
        } finally {
            $this->assertSame($before, $envelope->fresh()->fields()->count());
        }
    }

    public function test_verify_confirms_the_genuine_signed_copy(): void
    {
        $envelope = $this->finished();
        $final = Storage::disk(DocumentService::DISK)->get($envelope->final_path);

        $res = $this->post('/verify', ['file' => UploadedFile::fake()->createWithContent('signed.pdf', $final)]);
        $this->assertSame('final', $res->viewData('result')['match']);
        $this->assertTrue($res->viewData('record')['seal_ok']);
        $this->assertTrue($res->viewData('record')['history_ok']);
    }

    public function test_verify_does_not_vouch_for_a_file_whose_hash_was_written_into_the_database(): void
    {
        $envelope = $this->finished();
        $forged = '%PDF-1.4 forged';
        DB::table('signing_envelopes')->where('id', $envelope->id)->update(['final_sha256' => hash('sha256', $forged)]);

        $res = $this->post('/verify', ['file' => UploadedFile::fake()->createWithContent('f.pdf', $forged)]);
        $this->assertNull($res->viewData('result')['match']);
        $this->assertTrue($res->viewData('result')['unverified']);
        $this->assertFalse($res->viewData('record')['seal_ok']);
        $res->assertSee('Cannot be confirmed');
    }

    public function test_a_seal_made_with_a_key_that_is_not_the_platforms_does_not_verify(): void
    {
        $envelope = $this->finished();
        $evidence = str_replace('Thandi', 'Mallory', $envelope->evidence);
        $sha = hash('sha256', $evidence);
        $pair = sodium_crypto_sign_keypair();
        DB::table('signing_envelopes')->where('id', $envelope->id)->update([
            'evidence' => $evidence, 'evidence_sha256' => $sha,
            'evidence_seal' => base64_encode(sodium_crypto_sign_detached(hex2bin($sha), sodium_crypto_sign_secretkey($pair))),
            'seal_public_key' => bin2hex(sodium_crypto_sign_publickey($pair)),
        ]);

        $this->assertFalse($this->get('/verify/'.$this->engagement->reference)->viewData('record')['seal_ok']);
    }

    public function test_seals_made_before_a_move_to_a_dedicated_seed_keep_verifying(): void
    {
        $envelope = $this->finished();
        config(['engage.signing.seal_seed' => base64_encode(random_bytes(32))]);

        $this->assertNotSame($envelope->seal_public_key, app(EvidenceSeal::class)->publicKeyHex());
        $this->assertTrue($this->get('/verify/'.$this->engagement->reference)->viewData('record')['seal_ok']);

        config(['engage.signing.seal_trust_app_key' => false]);
        $this->assertFalse($this->get('/verify/'.$this->engagement->reference)->viewData('record')['seal_ok']);

        config(['engage.signing.seal_trusted_keys' => [$envelope->seal_public_key]]);
        $this->assertTrue($this->get('/verify/'.$this->engagement->reference)->viewData('record')['seal_ok']);
    }

    public function test_a_signed_copy_that_changed_on_disk_is_not_served(): void
    {
        $envelope = $this->finished();
        Storage::disk(DocumentService::DISK)->put($envelope->final_path, '%PDF-1.4 changed');

        $this->actingAs($this->engagement->owner)
            ->get(route('signing.download', [$this->engagement, $envelope, 'final']))
            ->assertStatus(409);
        $this->assertTrue(EngagementAuditEvent::where('engagement_id', $this->engagement->id)->where('event', 'document.integrity_failed')->exists());
    }

    public function test_completion_notices_go_out_in_their_own_job_after_the_seal(): void
    {
        $envelope = $this->finished();
        $this->assertSame('completed', $envelope->status);
        Bus::assertDispatched(AnnounceAgreementCompleted::class, fn ($job) => $job->envelopeId === $envelope->id);

        // A failing mail transport must not touch the sealed agreement.
        Notification::fake();
        app(EnvelopeFinaliser::class)->announce($envelope->id);
        app(EnvelopeFinaliser::class)->announce($envelope->id); // a retry tells nobody twice
        Notification::assertSentOnDemandTimes(EngagementNotice::class, 2);
        $this->assertSame('completed', $envelope->fresh()->status);
        $this->assertNull($envelope->fresh()->finalise_error);
    }

    public function test_expiry_does_not_overwrite_a_request_that_was_completed_in_the_meantime(): void
    {
        $envelope = $this->signEveryone();
        DB::table('signing_envelopes')->where('id', $envelope->id)->update(['expires_at' => now()->subMinute()]);

        $this->assertSame(0, app(SigningService::class)->expireDue());
        $this->assertNotSame('expired', $envelope->fresh()->status);
    }
}
