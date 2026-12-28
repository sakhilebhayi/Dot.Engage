<?php

namespace App\Services\Engage;

use App\Models\Engagement;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * One change at a time in one engagement.
 *
 * SQLite lets one person write at a time, in the whole database. MariaDB does not: two people could read the same last line of the history, or
 * decide on the same signature, together. So every change that reads before it writes waits here for its turn. The engagement is always locked
 * before anything inside it (contract, signing request, meeting), so two changes can never wait for each other.
 */
final class EngagementLock
{
    /**
     * @template T
     *
     * @param  Engagement|int|null  $engagement  a model is brought up to date once it is its turn; it must hold no unsaved changes
     * @param  Closure(): T  $change
     * @return T
     */
    public static function run(Engagement|int|null $engagement, Closure $change): mixed
    {
        return DB::transaction(function () use ($engagement, $change) {
            $id = $engagement instanceof Engagement ? $engagement->getKey() : $engagement;
            $now = $id === null ? null : Engagement::withoutGlobalScopes()->whereKey($id)->lockForUpdate()->first();

            if ($engagement instanceof Engagement && $now !== null) {
                $engagement->setRawAttributes($now->getAttributes(), true);
            }

            return $change();
        });
    }
}
