<?php

namespace App\Console\Commands;

use App\Enums\EngagementState;
use App\Models\Engagement;
use App\Services\Engage\AuditTrail;
use App\Services\Engage\EngagementService;
use App\Services\Engage\SigningService;
use App\Support\Engage\Actor;
use Illuminate\Console\Command;
use Illuminate\Notifications\DatabaseNotification;

class EngageHousekeeping extends Command
{
    protected $signature = 'engage:housekeeping';

    protected $description = 'Expire overdue engagements and signing requests, send signing reminders and expiry warnings.';

    public function handle(SigningService $signing, EngagementService $engagements, AuditTrail $audit): int
    {
        $expiredSigning = $signing->expireDue();
        $reminded = $signing->remindDue();

        $expired = 0;
        $warned = 0;
        $open = array_map(fn ($s) => $s->value, EngagementState::open());

        foreach (Engagement::withoutGlobalScopes()->whereIn('state', $open)->whereNotNull('expires_at')->get() as $engagement) {
            if ($engagement->expires_at->isPast()) {
                $engagements->expire($engagement);
                $expired++;
            } elseif ($engagement->expires_at->lt(now()->addDays(3)) && ! $engagement->auditEvents()->where('event', 'engagement.expiry_warned')->exists()) {
                // Recorded in the engagement's history, so clearing the cache never sends the warning twice (EA-3, F-05).
                $audit->record($engagement, 'engagement.expiry_warned', Actor::system('scheduler'), null, ['expires_at' => $engagement->expires_at->toIso8601String()]);
                $engagements->notifyOthers($engagement, null, 'engagement_expiring', $engagement->title.' closes on '.$engagement->expires_at->format('j M Y').' if it is not signed', route('engagements.show', $engagement), 'Open the engagement');
                $warned++;
            }
        }

        // Read notices older than six months are dropped; unread ones are kept until read (EA-3, E-09).
        $pruned = DatabaseNotification::query()->whereNotNull('read_at')->where('created_at', '<', now()->subMonths(6))->delete();

        $this->info("signing requests expired: {$expiredSigning}, reminders sent: {$reminded}, engagements expired: {$expired}, expiry warnings: {$warned}, old notices removed: {$pruned}");

        return self::SUCCESS;
    }
}
