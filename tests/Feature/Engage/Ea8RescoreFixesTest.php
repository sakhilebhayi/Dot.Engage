<?php

namespace Tests\Feature\Engage;

use App\Models\SigningEnvelope;
use App\Services\Engage\EngagementService;
use App\Services\Engage\ParticipantAccess;
use App\Support\Engage\MailText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsEngagements;
use Tests\TestCase;

/**
 * EA-8: the fixes for what the independent re-score reproduced.
 */
class Ea8RescoreFixesTest extends TestCase
{
    use BuildsEngagements;
    use RefreshDatabase;

    public function test_a_fully_signed_agreement_waiting_to_be_sealed_is_not_expired_by_housekeeping(): void
    {
        $engagement = $this->makeEngagement();
        $document = $this->addDocument($engagement);
        SigningEnvelope::create([
            'engagement_id' => $engagement->id, 'contract_id' => $document->id, 'contract_version_id' => $document->versions()->first()->id,
            'document_sha256' => str_repeat('a', 64), 'status' => 'sent', 'all_signed_at' => now()->subHour(),
        ]);
        $engagement->forceFill(['expires_at' => now()->subMinute()])->save();

        app(EngagementService::class)->expire($engagement->fresh());

        $this->assertNull($engagement->fresh()->expired_at);
        $this->assertSame('sent', SigningEnvelope::where('engagement_id', $engagement->id)->value('status'));
    }

    public function test_an_unsigned_engagement_past_its_date_still_expires(): void
    {
        $engagement = $this->makeEngagement();
        $engagement->forceFill(['expires_at' => now()->subMinute()])->save();

        app(EngagementService::class)->expire($engagement->fresh());

        $this->assertNotNull($engagement->fresh()->expired_at);
    }

    public function test_an_emailed_link_survives_a_dozen_later_notices(): void
    {
        $engagement = $this->makeEngagement();
        [$participant, $first] = $this->inviteExternal($engagement);
        $access = app(ParticipantAccess::class);

        for ($i = 0; $i < 12; $i++) {
            $access->issueToken($participant->fresh());
        }

        $this->assertNotNull($access->findByToken($first), 'the first emailed link must still open the join page');
    }

    public function test_user_typed_text_cannot_become_a_link_in_a_notice_mail(): void
    {
        $plain = MailText::plain("[Re-verify](https://evil.example)\nnext line");

        $this->assertStringNotContainsString("\n", $plain);
        $this->assertSame('\[Re-verify\]\(https://evil.example\) next line', $plain);
    }

    public function test_the_discussion_tab_shows_the_newest_messages_oldest_first(): void
    {
        $engagement = $this->makeEngagement();
        for ($i = 1; $i <= 502; $i++) {
            $engagement->messages()->create(['user_id' => $engagement->owner_id, 'author_name' => 'Owner', 'body' => "m$i"]);
        }

        $html = $this->actingAs($engagement->owner)->get(route('engagements.discussion', $engagement))->assertOk()->getContent();

        $this->assertStringContainsString('m502', $html);
        $this->assertStringNotContainsString('>m1<', $html);
        $this->assertLessThan(strpos($html, 'm502'), strpos($html, 'm400'));
    }
}
