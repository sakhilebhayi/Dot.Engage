<?php

namespace Tests\Feature\Engage;

use App\Actions\Jetstream\DeleteUser;
use App\Models\Contract;
use App\Models\ContractVersion;
use App\Models\Engagement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\BuildsEngagements;
use Tests\TestCase;

/** EA-1, D-01: deleting a person never deletes the business's engagements, documents or signed agreements. */
class AccountDeletionRetentionTest extends TestCase
{
    use BuildsEngagements, RefreshDatabase;

    public function test_a_members_engagements_and_documents_stay_with_the_business(): void
    {
        $owner = $this->makeOwner();
        $member = $this->addTeamMember($owner->currentTeam, 'admin');
        $engagement = $this->makeEngagement($member);
        $document = $this->addDocument($engagement);
        $engagement->forceFill(['completed_at' => now()])->saveQuietly();

        app(DeleteUser::class)->delete($member->fresh());

        $this->assertNull($member->fresh());
        $kept = Engagement::withoutGlobalScopes()->find($engagement->id);
        $this->assertNotNull($kept, 'the engagement went with the person');
        $this->assertSame($owner->id, (int) $kept->owner_id);
        $this->assertSame($owner->id, (int) Contract::withoutGlobalScopes()->find($document->id)->created_by);
        $this->assertSame(0, ContractVersion::where('created_by', $member->id)->count());
        $this->assertGreaterThan(0, $kept->auditEvents()->count());
    }

    public function test_a_person_who_left_the_business_can_still_delete_their_account_without_taking_its_work(): void
    {
        $owner = $this->makeOwner();
        $member = $this->addTeamMember($owner->currentTeam, 'editor');
        $engagement = $this->makeEngagement($member);
        $owner->currentTeam->removeUser($member);

        app(DeleteUser::class)->delete($member->fresh());

        $this->assertSame($owner->id, (int) Engagement::withoutGlobalScopes()->find($engagement->id)->owner_id);
    }

    public function test_a_direct_delete_is_refused_while_business_records_would_cascade(): void
    {
        $owner = $this->makeOwner();
        $member = $this->addTeamMember($owner->currentTeam, 'admin');
        $engagement = $this->makeEngagement($member);

        try {
            $member->fresh()->delete();
            $this->fail('The user was deleted while an engagement still pointed at them.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('account', $e->errors());
        }
        $this->assertNotNull(Engagement::withoutGlobalScopes()->find($engagement->id));
    }

    public function test_an_owner_of_a_business_with_signed_agreements_inside_retention_cannot_delete(): void
    {
        $owner = $this->makeOwner();
        $engagement = $this->makeEngagement($owner);
        $engagement->forceFill(['completed_at' => now()])->saveQuietly();

        $this->expectException(ValidationException::class);
        try {
            app(DeleteUser::class)->delete($owner->fresh());
        } finally {
            $this->assertNotNull($owner->fresh());
            $this->assertSame(1, DB::table('engagements')->where('id', $engagement->id)->count());
        }
    }
}
