<?php

namespace Tests\Feature\Engage;

use App\Actions\Jetstream\DeleteTeam;
use App\Models\Engagement;
use App\Models\EngagementAuditEvent;
use App\Services\Engage\DocumentService;
use App\Services\Engage\EngagementPurger;
use App\Services\Engage\EngagementService;
use App\Support\Engage\Actor;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tests\Support\BuildsEngagements;
use Tests\TestCase;

/** EA-4 regression tests: retention, removal, access requests, and a history that only a recorded purge can remove. */
class PrivacyRetentionTest extends TestCase
{
    use BuildsEngagements, RefreshDatabase;

    private function cancelledLongAgo(): Engagement
    {
        $engagement = $this->makeEngagement();
        $this->addDocument($engagement);
        app(EngagementService::class)->cancel($engagement, 'No longer needed', Actor::user($engagement->owner));
        DB::table('engagements')->where('id', $engagement->id)->update(['cancelled_at' => now()->subMonths(25)]);

        return $engagement->fresh();
    }

    public function test_a_business_with_engagements_can_be_deleted_and_its_files_go_with_it(): void
    {
        $owner = $this->makeOwner();
        $engagement = $this->makeEngagement($owner);
        $document = $this->addDocument($engagement);
        $path = $document->currentVersionRecord()->file_path;
        $this->assertTrue(Storage::disk(DocumentService::DISK)->exists($path));

        app(DeleteTeam::class)->delete($owner->currentTeam->fresh());

        $this->assertNull(Engagement::withoutGlobalScopes()->withTrashed()->find($engagement->id));
        $this->assertSame(0, EngagementAuditEvent::where('engagement_id', $engagement->id)->count());
        $this->assertFalse(Storage::disk(DocumentService::DISK)->exists($path));
        $this->assertDatabaseHas('engagement_purges', ['engagement_id' => $engagement->id, 'reference' => $engagement->reference, 'reason' => 'business deleted']);
    }

    public function test_a_business_with_a_signed_agreement_inside_retention_still_cannot_be_deleted(): void
    {
        $owner = $this->makeOwner();
        $engagement = $this->makeEngagement($owner);
        $engagement->forceFill(['completed_at' => now()->subYear()])->saveQuietly();

        $this->expectException(ValidationException::class);
        app(DeleteTeam::class)->delete($owner->currentTeam->fresh());
    }

    public function test_the_history_still_cannot_be_edited_or_deleted_row_by_row(): void
    {
        $engagement = $this->makeEngagement();
        $id = $engagement->auditEvents()->value('id');

        foreach ([fn () => DB::table('engagement_audit_events')->where('id', $id)->delete(), fn () => DB::table('engagement_audit_events')->where('id', $id)->update(['event' => 'x'])] as $attempt) {
            try {
                $attempt();
                $this->fail('An audit row changed outside a purge.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }
    }

    public function test_a_signed_agreement_inside_retention_is_never_purged(): void
    {
        $engagement = $this->makeEngagement();
        $engagement->forceFill(['completed_at' => now()->subYears(2)])->saveQuietly();

        $this->expectException(InvalidArgumentException::class);
        app(EngagementPurger::class)->purge($engagement->fresh(), 'test', Actor::system('test'));
    }

    public function test_retention_removes_what_is_due_and_keeps_the_rest(): void
    {
        $old = $this->cancelledLongAgo();
        $recent = $this->makeEngagement();
        app(EngagementService::class)->cancel($recent, 'Later', Actor::user($recent->owner));
        $signed = $this->makeEngagement();
        $signed->forceFill(['completed_at' => now()->subYears(3)])->saveQuietly();
        $ancient = $this->makeEngagement();
        $ancient->forceFill(['completed_at' => now()->subYears(8)])->saveQuietly();

        $this->artisan('engage:retention --dry-run')->expectsOutputToContain('Would remove 2')->assertSuccessful();
        $this->assertNotNull(Engagement::withoutGlobalScopes()->find($old->id));

        $this->artisan('engage:retention')->assertSuccessful();
        $this->assertNull(Engagement::withoutGlobalScopes()->withTrashed()->find($old->id));
        $this->assertNull(Engagement::withoutGlobalScopes()->withTrashed()->find($ancient->id));
        $this->assertNotNull(Engagement::withoutGlobalScopes()->find($recent->id));
        $this->assertNotNull(Engagement::withoutGlobalScopes()->find($signed->id));
    }

    public function test_a_person_is_erased_where_no_longer_needed_and_kept_where_the_business_needs_them(): void
    {
        $closed = $this->makeEngagement();
        [$gone] = $this->inviteExternal($closed, 'thandi@acme.example');
        app(EngagementService::class)->cancel($closed, 'No longer needed', Actor::user($closed->owner));
        $open = $this->makeEngagement();
        [$kept] = $this->inviteExternal($open, 'thandi@acme.example');

        $this->artisan('engage:person-data erase thandi@acme.example')->expectsOutputToContain('kept 1')->assertSuccessful();

        $this->assertSame('Removed person', $gone->fresh()->name);
        $this->assertStringEndsWith('@invalid.invalid', $gone->fresh()->email);
        $this->assertSame('thandi@acme.example', $kept->fresh()->email);
    }

    public function test_a_signed_in_person_can_download_what_is_held_about_them(): void
    {
        $engagement = $this->makeEngagement();
        $owner = $engagement->owner;

        $json = $this->actingAs($owner)->get(route('user.data-export'))->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="dot-engage-my-data.json"')->json();
        $this->assertSame($owner->email, $json['account']['email']);
        $this->assertContains($engagement->reference, array_column($json['engagements'], 'reference'));
    }

    public function test_the_operator_export_writes_a_file(): void
    {
        Storage::fake('local');
        $engagement = $this->makeEngagement();
        $this->inviteExternal($engagement, 'thandi@acme.example');

        $this->artisan('engage:person-data export thandi@acme.example')->assertSuccessful();
        $files = Storage::disk('local')->allFiles('private/popia');
        $this->assertCount(1, $files);
        $this->assertStringContainsString($engagement->reference, Storage::disk('local')->get($files[0]));
    }
}
