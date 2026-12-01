<?php

namespace App\Support\Engage;

use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Records that belong to a business, not to the person who happened to create them.
 *
 * Several tables point at the user who created a row with a foreign key that cascades on delete (engagements.owner_id,
 * contracts.created_by, contract_versions.created_by, ...). Deleting that user would therefore delete the business's
 * engagements, documents and signed agreements with them, audit trail included (EA-0 finding D-01). Rebuilding those
 * keys on SQLite means recreating live tables, so the protection lives here instead:
 *
 *  - before a person is deleted, every such row in a business they do not own moves to that business's owner;
 *  - nothing is deleted while a row would still cascade, or while the person's own signature on a retained agreement
 *    would go with them (User::deleting calls assertNoneFor for every path, not only the profile page).
 */
final class RetainedRecords
{
    /**
     * Tables whose rows carry the business's work and cascade when the referenced user is deleted.
     * Each entry: [table, user column, how to find the row's team].
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private static function owned(): array
    {
        return [
            ['engagements', 'owner_id', 'team_id'],
            ['contracts', 'created_by', 'team_id'],
            ['contract_templates', 'created_by', 'team_id'],
            ['contract_versions', 'created_by', 'contract'],
            ['contract_external_signers', 'invited_by', 'contract'],
        ];
    }

    /** Move every business-owned row of this person, in a business someone else owns, to that business's owner. */
    public static function reassign(User $user): int
    {
        $moved = 0;
        foreach (self::owned() as [$table, $column, $teamVia]) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach (self::teamsOf($table, $column, $teamVia, $user->id) as $teamId) {
                $owner = Team::query()->whereKey($teamId)->value('user_id');
                if (! $owner || (int) $owner === $user->id) {
                    continue; // the person's own business: deleting it is DeleteTeam's decision, with its retention check
                }
                $moved += self::rows($table, $column, $teamVia, $user->id, $teamId)->update([$column => $owner]);
            }
        }

        return $moved;
    }

    /**
     * Refuse to delete a person while anything of the business would still be deleted with them.
     *
     * @throws ValidationException
     */
    public static function assertNoneFor(User $user): void
    {
        $left = 0;
        foreach (self::owned() as [$table, $column]) {
            if (Schema::hasTable($table)) {
                $left += DB::table($table)->where($column, $user->id)->count();
            }
        }
        if ($left > 0) {
            throw ValidationException::withMessages([
                'account' => 'This account still holds '.$left.' '.str('record')->plural($left).' that belong to a business (engagements, documents or agreements). They were not removed, and neither was the account. Ask the business owner or the platform operator for help.',
            ]);
        }

        $years = (int) config('engage.retention_years');
        $signed = 0;
        foreach (['contract_signatures', 'video_session_signatures'] as $table) {
            if (Schema::hasTable($table)) {
                $signed += DB::table($table)->where('user_id', $user->id)->where('signed_at', '>', now()->subYears($years))->count();
            }
        }
        if ($signed > 0) {
            throw ValidationException::withMessages([
                'account' => 'Your signature is on '.$signed.' '.str('agreement')->plural($signed).' that must be kept for '.$years.' years, so this account cannot be deleted yet. Ask the platform operator to close it once the retention period allows.',
            ]);
        }
    }

    /** @return list<int> */
    private static function teamsOf(string $table, string $column, string $teamVia, int $userId): array
    {
        $query = $teamVia === 'team_id'
            ? DB::table($table)->where($column, $userId)->distinct()->pluck('team_id')
            : DB::table($table)->join('contracts', 'contracts.id', '=', $table.'.contract_id')
                ->where($table.'.'.$column, $userId)->distinct()->pluck('contracts.team_id');

        return $query->map(fn ($id) => (int) $id)->all();
    }

    private static function rows(string $table, string $column, string $teamVia, int $userId, int $teamId): Builder
    {
        $query = DB::table($table)->where($column, $userId);

        return $teamVia === 'team_id'
            ? $query->where('team_id', $teamId)
            : $query->whereIn('contract_id', DB::table('contracts')->select('id')->where('team_id', $teamId));
    }
}
