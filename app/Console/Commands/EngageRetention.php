<?php

namespace App\Console\Commands;

use App\Models\Engagement;
use App\Services\Engage\EngagementPurger;
use App\Support\Engage\Actor;
use Illuminate\Console\Command;

/**
 * POPIA retention (EA-4, P-04). Removes engagements whose purpose has ended:
 *  - closed without a signed agreement (cancelled, declined, expired) more than ENGAGE_CLOSED_RETENTION_MONTHS ago;
 *  - completed with a signed agreement more than ENGAGE_RETENTION_YEARS ago.
 * Everything goes: documents, signed files, people, messages, meetings and the history (see EngagementPurger).
 */
class EngageRetention extends Command
{
    protected $signature = 'engage:retention {--dry-run : list what would be removed, remove nothing}';

    protected $description = 'Remove engagements past their retention period (documents, people and history included).';

    public function handle(EngagementPurger $purger): int
    {
        $closedBefore = now()->subMonths((int) config('engage.closed_retention_months'));
        $completedBefore = now()->subYears((int) config('engage.retention_years'));

        $due = Engagement::withoutGlobalScopes()->withTrashed()
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->whereNull('completed_at')->where(fn ($q) => $q
                    ->where('cancelled_at', '<', $closedBefore)->orWhere('declined_at', '<', $closedBefore)->orWhere('expired_at', '<', $closedBefore)
                    ->orWhere(fn ($q) => $q->whereNotNull('deleted_at')->where('deleted_at', '<', $closedBefore))))
                ->orWhere('completed_at', '<', $completedBefore))
            ->orderBy('id')->get();

        $files = 0;
        foreach ($due as $engagement) {
            if ($this->option('dry-run')) {
                $this->line('would remove '.$engagement->reference.' ('.($engagement->completed_at ? 'completed '.$engagement->completed_at->toDateString() : 'closed').')');

                continue;
            }
            $files += $purger->purge($engagement, 'retention period ended', Actor::system('retention'));
            $this->line('removed '.$engagement->reference);
        }

        $this->info(($this->option('dry-run') ? 'Would remove ' : 'Removed ').$due->count().' engagement(s)'.($this->option('dry-run') ? '.' : ' and '.$files.' file(s).'));

        return self::SUCCESS;
    }
}
