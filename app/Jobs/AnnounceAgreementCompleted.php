<?php

namespace App\Jobs;

use App\Services\Engage\EnvelopeFinaliser;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Tells every participant that an agreement is signed and sealed. Runs after the finaliser has committed, so a mail
 * problem here can never mark a completed agreement as failed; each person is told once, retries skip them (EA-1, F-03).
 */
class AnnounceAgreementCompleted implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300, 900, 1800];
    }

    public function __construct(public readonly int $envelopeId)
    {
        $this->afterCommit();
    }

    public function handle(EnvelopeFinaliser $finaliser): void
    {
        $finaliser->announce($this->envelopeId);
    }
}
