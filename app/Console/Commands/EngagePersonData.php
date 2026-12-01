<?php

namespace App\Console\Commands;

use App\Enums\EngagementState;
use App\Models\EngagementParticipant;
use App\Models\User;
use App\Support\Engage\PersonalData;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * POPIA requests from a person (EA-4, P-04), run by the Information Officer.
 *
 *  engage:person-data export <email>   writes everything held about the person as JSON to storage/app/private/popia/
 *  engage:person-data erase <email>    removes the person's details where the business no longer needs them:
 *      - in an engagement that is still open, or holds a signed agreement inside the retention period, nothing is
 *        changed (the business and the other parties need it; the history is evidence) and that is reported;
 *      - elsewhere their name, email address, network addresses and browser details are replaced, their
 *        messages and notes are kept as the business's record but no longer carry their name.
 *    The history (audit chain) is never edited: it goes when the engagement itself is removed by retention.
 */
class EngagePersonData extends Command
{
    protected $signature = 'engage:person-data {action : export or erase} {email} {--dry-run}';

    protected $description = 'Export or erase what Dot.Engage holds about one person (POPIA access and deletion requests).';

    public function handle(): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        $user = User::where('email', $email)->first();

        if ($this->argument('action') === 'export') {
            $path = 'private/popia/'.now()->format('Ymd-His').'-'.substr(hash('sha256', $email), 0, 12).'.json';
            Storage::disk('local')->put($path, json_encode(PersonalData::for($email, $user), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $this->info('Written to storage/app/'.$path.' (send it to the person, then delete it).');

            return self::SUCCESS;
        }
        if ($this->argument('action') !== 'erase') {
            $this->error('action must be export or erase');

            return self::INVALID;
        }

        $retentionFrom = now()->subYears((int) config('engage.retention_years'));
        $open = array_map(fn ($s) => $s->value, EngagementState::open());
        $kept = 0;
        $erased = 0;
        foreach (EngagementParticipant::where('email', $email)->get() as $p) {
            $e = DB::table('engagements')->where('id', $p->engagement_id)->first(['reference', 'state', 'completed_at']);
            $needed = $e && (in_array($e->state, $open, true) || ($e->completed_at && $e->completed_at > $retentionFrom));
            if ($needed) {
                $kept++;
                $this->line('kept: '.$e->reference.' ('.(in_array($e->state, $open, true) ? 'still open' : 'signed agreement inside the retention period').')');

                continue;
            }
            $erased++;
            $this->line(($this->option('dry-run') ? 'would erase in ' : 'erased in ').($e->reference ?? 'engagement '.$p->engagement_id));
            if ($this->option('dry-run')) {
                continue;
            }
            DB::transaction(function () use ($p) {
                $p->forceFill(['name' => 'Removed person', 'email' => 'removed-'.$p->id.'@invalid.invalid', 'user_id' => null, 'access_token_hash' => null, 'otp_hash' => null])->save();
                DB::table('engagement_participant_links')->where('participant_id', $p->id)->delete();
                DB::table('signing_signers')->where('participant_id', $p->id)->update(['typed_name' => null, 'signed_email' => null, 'ip' => null, 'user_agent' => null]);
                DB::table('meeting_attendees')->where('participant_id', $p->id)->update(['name' => 'Removed person']);
                foreach (['document_comments', 'amendments', 'engagement_messages'] as $table) {
                    DB::table($table)->where('participant_id', $p->id)->update(['author_name' => 'Removed person']);
                }
            });
        }

        $this->info(($this->option('dry-run') ? 'Would erase' : 'Erased').' the person in '.$erased.' engagement(s); kept '.$kept.' that are still needed.');

        return self::SUCCESS;
    }
}
