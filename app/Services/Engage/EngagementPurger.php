<?php

namespace App\Services\Engage;

use App\Models\Contract;
use App\Models\ContractVersion;
use App\Models\Engagement;
use App\Models\SigningEnvelope;
use App\Models\SigningSigner;
use App\Support\Engage\Actor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/**
 * Removes an engagement completely: its rows, its documents and signed files, and its history (EA-4, P-04).
 *
 * The history is evidence, so this is the only way it can go: an engagement_purges row is written first (reference,
 * reason, the last hash and length of the chain; no names, no addresses), which is what the database trigger checks
 * before it lets the events be deleted. A signed agreement inside the retention period is never purged.
 */
class EngagementPurger
{
    public function __construct(private readonly AuditTrail $audit) {}

    public function isRetained(Engagement $engagement): bool
    {
        return $engagement->completed_at !== null
            && $engagement->completed_at->gt(now()->subYears((int) config('engage.retention_years')));
    }

    /** @return int number of files removed */
    public function purge(Engagement $engagement, string $reason, Actor $actor): int
    {
        if ($this->isRetained($engagement)) {
            throw new InvalidArgumentException($engagement->reference.' holds a signed agreement inside the retention period and cannot be removed.');
        }

        $contractIds = Contract::withoutGlobalScopes()->withTrashed()->where('engagement_id', $engagement->id)->pluck('id');
        $envelopes = SigningEnvelope::where('engagement_id', $engagement->id)->get();
        $files = [
            DocumentService::DISK => array_merge(
                ContractVersion::whereIn('contract_id', $contractIds)->pluck('file_path')->all(),
                Contract::withoutGlobalScopes()->withTrashed()->whereIn('id', $contractIds)->pluck('file_path')->all(),
                $envelopes->pluck('final_path')->all(),
                $envelopes->pluck('certificate_path')->all(),
                $envelopes->map(fn ($e) => 'signed/env'.$e->id.'-evidence.json')->all(),
            ),
            'signatures' => SigningSigner::whereIn('envelope_id', $envelopes->pluck('id'))->get(['signature_path', 'initials_path'])
                ->flatMap(fn ($s) => [$s->signature_path, $s->initials_path])->all(),
        ];
        $chain = $this->audit->verify($engagement);

        EngagementLock::run($engagement, function () use ($engagement, $reason, $actor, $contractIds, $chain) {
            DB::table('engagement_purges')->insert([
                'engagement_id' => $engagement->id, 'reference' => $engagement->reference, 'team_id' => $engagement->team_id,
                'reason' => mb_substr($reason, 0, 64), 'chain_head' => $this->audit->head($engagement), 'chain_length' => $chain['count'],
                'chain_ok' => $chain['ok'], 'purged_by' => mb_substr($actor->label, 0, 160), 'purged_at' => now(),
            ]);
            // Contracts only lose their engagement link on delete, so they are removed explicitly (versions cascade).
            Contract::withoutGlobalScopes()->withTrashed()->whereIn('id', $contractIds)->forceDelete();
            // Allowed now that the purge row exists (the trigger checks for it). Explicit: the history has no cascade.
            DB::table('engagement_audit_events')->where('engagement_id', $engagement->id)->delete();
            Engagement::withoutGlobalScopes()->withTrashed()->whereKey($engagement->id)->forceDelete();
        });

        $removed = 0;
        foreach ($files as $disk => $paths) {
            foreach (array_unique(array_filter($paths)) as $path) {
                if (Storage::disk($disk)->exists($path) && Storage::disk($disk)->delete($path)) {
                    $removed++;
                }
            }
        }

        return $removed;
    }
}
