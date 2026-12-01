<?php

namespace App\Actions\Jetstream;

use App\Models\Team;
use App\Models\User;
use App\Support\Engage\RetainedRecords;
use Illuminate\Support\Facades\DB;
use Laravel\Jetstream\Contracts\DeletesTeams;
use Laravel\Jetstream\Contracts\DeletesUsers;

class DeleteUser implements DeletesUsers
{
    /**
     * Create a new action instance.
     */
    public function __construct(protected DeletesTeams $deletesTeams) {}

    /**
     * Delete the given user.
     *
     * Engagements, documents and agreements the person created in a business they do not own stay with that business:
     * they move to its owner first (EA-1, D-01). A business the person owns goes through DeleteTeam, which refuses while it
     * holds signed agreements inside the retention period. User::deleting re-checks that nothing would cascade.
     */
    public function delete(User $user): void
    {
        DB::transaction(function () use ($user) {
            RetainedRecords::reassign($user);
            $this->deleteTeams($user);
            $user->deleteProfilePhoto();
            $user->tokens->each->delete();
            $user->delete();
        });
    }

    /**
     * Delete the teams and team associations attached to the user.
     */
    protected function deleteTeams(User $user): void
    {
        $user->teams()->detach();

        $user->ownedTeams->each(function (Team $team) {
            $this->deletesTeams->delete($team);
        });
    }
}
