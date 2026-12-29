<?php

/*
 * Six processes use the same agreement at the same moment: they talk, sign, cancel, vote, upload versions, enter codes and join meetings. Nobody may
 * be answered with an unexpected error, nothing may happen twice, no limit may be passed, and every agreement's chained history must still be whole.
 * It commits rows: never for a real database.
 */

use App\Enums\EngagementKind;
use App\Enums\ParticipantRole;
use App\Models\Contract;
use App\Models\ContractVersion;
use App\Models\Engagement;
use App\Models\EngagementApproval;
use App\Models\EngagementAuditEvent;
use App\Models\EngagementParticipant;
use App\Models\Meeting;
use App\Models\MeetingAttendee;
use App\Models\SigningEnvelope;
use App\Models\SigningSigner;
use App\Models\User;
use App\Services\Engage\AuditTrail;
use App\Services\Engage\DocumentService;
use App\Services\Engage\EngagementAccess;
use App\Services\Engage\EngagementService;
use App\Services\Engage\EngagementStateMachine;
use App\Services\Engage\EnvelopeFinaliser;
use App\Services\Engage\MeetingService;
use App\Services\Engage\NegotiationService;
use App\Services\Engage\ParticipantAccess;
use App\Services\Engage\SigningService;
use App\Support\Engage\Actor;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
(require __DIR__.'/../../bootstrap/app.php')->make(Kernel::class)->bootstrap();
// Laravel shows an error it was not expecting and then ends with success: here that has to count as a failure.
set_exception_handler(function (Throwable $e): void {
    fwrite(STDERR, 'FAIL '.$e::class.': '.$e->getMessage().' at '.$e->getFile().':'.$e->getLine()."\n");
    exit(1);
});

const HANDS = 6;
const GAP = 0.2;
config(['engage.rtc.max_participants' => 3, 'engage.code_attempts' => 5, 'engage.code_failures_max' => 1000, 'mail.default' => 'array', 'queue.default' => 'database']);

$scribble = function (): string {
    $img = imagecreatetruecolor(300, 100);
    imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
    imagesetthickness($img, 4);
    imageline($img, 10, 80, 280, 20, imagecolorallocate($img, 10, 10, 10));
    ob_start();
    imagepng($img);

    return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
};

if (($argv[1] ?? '') === 'work') {
    $said = ['answers' => [], 'errors' => []];
    $ink = $scribble();
    $request = Request::create('/', 'POST', server: ['REMOTE_ADDR' => '203.0.113.7', 'HTTP_USER_AGENT' => 'race']);
    $as = fn (array $job) => EngagementAccess::forParticipant(Engagement::withoutGlobalScopes()->findOrFail($job['engagement']), EngagementParticipant::findOrFail($job['who']), $request);
    foreach (json_decode((string) stream_get_contents(STDIN), true) as $job) {
        usleep((int) max(0, ($job['at'] - microtime(true)) * 1e6));
        try {
            $said['answers'][$job['part']][] = match ($job['do']) {
                'talk' => app(EngagementService::class)->postMessage($as($job)->engagement, $as($job), 'Hello') ? 'posted' : '',
                'first' => app(EngagementService::class)->postMessage($e = Engagement::withoutGlobalScopes()->findOrFail($job['engagement']), EngagementAccess::forUser($e, User::findOrFail($job['user']), $request), 'Hello') ? 'posted' : '',
                'sign' => app(SigningService::class)->sign($s = SigningSigner::findOrFail($job['signer']), ['signature' => $ink, 'method' => 'drawn', 'consent' => 1, 'key' => $job['key']], Actor::participant($s->participant, $request), $request, false)['status'],
                'cancel' => app(EngagementService::class)->cancel($e = Engagement::withoutGlobalScopes()->findOrFail($job['engagement']), 'Changed our minds', Actor::user($e->owner)) ?? 'cancelled',
                'send' => app(SigningService::class)->send($v = SigningEnvelope::findOrFail($job['envelope']), Actor::system('race'))->status,
                'finalise' => app(EnvelopeFinaliser::class)->finalise($job['envelope']) ? 'finalised' : 'someone else has it',
                'code' => app(ParticipantAccess::class)->checkCode($p = EngagementParticipant::findOrFail($job['who']), $p->engagement()->withoutGlobalScopes()->first(), '000000', $request),
                'version' => app(DocumentService::class)->addVersion(Contract::withoutGlobalScopes()->findOrFail($job['contract']), $pdf ??= Pdf::loadHTML('<p>Next</p>')->output(), 'Next', Actor::system('race'), $job['user']) ? 'added' : '',
                'create' => app(EngagementService::class)->create(($u = User::findOrFail($job['user']))->currentTeam, $u, 'New', EngagementKind::General, null, 'Other') ? 'created' : '',
                'approve' => app(NegotiationService::class)->decideApproval(EngagementApproval::findOrFail($job['approval']), $as($job), 'approved')->status,
                'enter' => app(MeetingService::class)->enter(Meeting::findOrFail($job['meeting']), $as($job), Str::random(8)) ? 'entered' : '',
                'join' => app(MeetingService::class)->join(Meeting::findOrFail($job['meeting']), MeetingAttendee::findOrFail($job['attendee']), $as($job))->state,
            };
        } catch (InvalidArgumentException $e) {
            $said['answers'][$job['part']][] = $e->getMessage();
        } catch (Throwable $e) {
            $said['errors'][] = $job['part'].': '.preg_replace(['/\d+/', '/\(Connection.*/s'], ['N', ''], mb_substr($e->getMessage(), 0, 200));
        }
    }
    echo "\nDID".json_encode($said);
    exit(0);
}

$owner = User::factory()->withPersonalTeam()->create(['email' => 'race-'.Str::uuid().'@race.example']);
$helper = User::factory()->create(['email' => 'race-'.Str::uuid().'@race.example']);
$owner->currentTeam->users()->attach($helper, ['role' => 'editor']);
$bytes = Pdf::loadView('pdf.demo-agreement', ['title' => 'Race', 'host' => 'Host', 'other' => 'Other'])->setPaper('a4')->output();
$engagement = fn (): Engagement => app(EngagementService::class)->create($owner->currentTeam, $owner, 'Race', EngagementKind::Supplier, null, 'Other');
$people = fn (Engagement $e, array $can, int $n = HANDS) => collect(range(1, $n))->map(fn (int $i) => EngagementParticipant::create([
    'engagement_id' => $e->id, 'name' => "Person {$i}", 'email' => "p{$i}.{$e->id}@race.example", 'role' => ParticipantRole::External, 'capabilities' => $can, 'required' => true,
    'accepted_at' => now(), 'verified_at' => now(), 'invitation_sent_at' => now(), 'token_expires_at' => now()->addDays(9),
]))->all();
$document = function (Engagement $e) use ($bytes, $owner): Contract {
    $file = tempnam(sys_get_temp_dir(), 'race');
    file_put_contents($file, $bytes);

    return app(DocumentService::class)->upload($e, new UploadedFile($file, 'a.pdf', 'application/pdf', null, true), 'Race', Actor::user($owner), $owner->id, null, true);
};
$envelope = function (Engagement $e, array $signers, bool $send = true) use ($document, $owner): SigningEnvelope {
    $contract = $document($e);
    app(NegotiationService::class)->recordAgreement($contract, EngagementAccess::forUser($e, $owner));
    $signing = app(SigningService::class);
    $draft = $signing->saveDraft($e, $contract, ['mode' => 'parallel', 'signers' => array_map(fn ($p) => ['participant_id' => $p->id], $signers)], Actor::user($owner), $owner->id);
    $draft = $signing->saveFields($draft, $draft->signers->map(fn ($s, $i) => ['signer_id' => $s->id, 'type' => 'signature', 'page' => 1, 'x' => 0.1, 'y' => 0.1 + $i * 0.1, 'w' => 0.2, 'h' => 0.05])->all(), Actor::user($owner));

    return $send ? $signing->send($draft, Actor::user($owner)) : $draft;
};

$moments = [];
$add = function (string $part, array $six) use (&$moments): void {
    $moments[] = array_map(fn (array $job) => ['part' => $part] + $job, $six);
};
$same = fn (array $job): array => array_fill(0, HANDS, $job);

$talk = $engagement();
$talkers = $people($talk, []);
$first = $together = $presses = $stopped = $sends = $sealed = $codes = $votes = $rooms = $full = [];
$paper = $document($versions = $engagement());
for ($i = 0; $i < 12; $i++) {
    $add('talk', array_map(fn ($p) => ['do' => 'talk', 'engagement' => $talk->id, 'who' => $p->id], $talkers));
}
for ($i = 0; $i < 8; $i++) {
    $first[] = $e = $engagement();
    $add('first message of a colleague', $same(['do' => 'first', 'engagement' => $e->id, 'user' => $helper->id]));

    $together[] = $v = $envelope($e = $engagement(), $people($e, ['sign']));
    $add('sign together', $v->signers->map(fn ($s) => ['do' => 'sign', 'signer' => $s->id, 'key' => 'k'.$s->id])->all());

    $presses[] = $v = $envelope($e = $engagement(), $people($e, ['sign'], 2));
    $add('one person presses sign six times', $same(['do' => 'sign', 'signer' => $v->signers[0]->id, 'key' => 'same']));

    $stopped[] = $v = $envelope($e = $engagement(), $people($e, ['sign']));
    $six = $v->signers->map(fn ($s) => ['do' => 'sign', 'signer' => $s->id, 'key' => 'k'.$s->id])->all();
    $six[$i % HANDS] = ['do' => 'cancel', 'engagement' => $e->id, 'late' => 0.015 * $i]; // between the signatures, not always first
    $add('cancelled while others sign', $six);

    $sends[] = $v = $envelope($e = $engagement(), $people($e, ['sign'], 2), false);
    $add('send pressed six times', $same(['do' => 'send', 'envelope' => $v->id]));

    $e = $engagement();
    $codes[] = $p = $people($e, [], 1)[0];
    $p->forceFill(['otp_hash' => str_repeat('a', 64), 'otp_expires_at' => now()->addMinutes(10), 'otp_attempts' => 0])->save();
    app(EngagementStateMachine::class)->sync($e);
    $add('wrong codes', $same(['do' => 'code', 'who' => $p->id]));

    $add('new version', $same(['do' => 'version', 'contract' => $paper->id, 'user' => $owner->id]));
    $add('new agreement', $same(['do' => 'create', 'user' => $owner->id]));

    $six = $people($e = $engagement(), ['approve']);
    $contract = $document($e);
    app(NegotiationService::class)->requestApproval($contract, EngagementAccess::forUser($e, $owner));
    $votes[] = $e;
    $add('last approvals together', array_map(fn ($p) => ['do' => 'approve', 'engagement' => $e->id, 'who' => $p->id, 'approval' => EngagementApproval::where('participant_id', $p->id)->value('id')], $six));

    $six = $people($e = $engagement(), ['host']);
    $rooms[] = $m = app(MeetingService::class)->create($e, EngagementAccess::forUser($e, $owner), 'Room', null);
    $add('one person enters six times', $same(['do' => 'enter', 'engagement' => $e->id, 'who' => $six[0]->id, 'meeting' => $m->id]));
    $full[] = $m = app(MeetingService::class)->create($e, EngagementAccess::forUser($e, $owner), 'Full', null);
    $add('room for three', array_map(fn ($p) => ['do' => 'join', 'engagement' => $e->id, 'who' => $p->id, 'meeting' => $m->id, 'attendee' => app(MeetingService::class)->enter($m, EngagementAccess::forParticipant($e, $p), 'c')->id], $six));
}
for ($i = 0; $i < 4; $i++) {
    $sealed[] = $v = $envelope($e = $engagement(), $people($e, ['sign'], 1));
    app(SigningService::class)->sign($s = $v->signers[0], ['signature' => $scribble(), 'method' => 'drawn', 'consent' => 1, 'key' => 'k'], Actor::participant($s->participant), Request::create('/'), false);
    $add('sealed copy asked for six times', $same(['do' => 'finalise', 'envelope' => $v->id]));
}

$before = Engagement::withoutGlobalScopes()->count();
$start = microtime(true) + 1.5;
$hands = array_fill(0, HANDS, []);
foreach ($moments as $n => $six) {
    foreach (array_values($six) as $hand => $job) {
        $hands[$hand][] = $job + ['at' => $start + $n * GAP + ($job['late'] ?? 0)];
    }
}
$running = array_map(function (array $jobs): Process {
    $p = new Process([PHP_BINARY, __FILE__, 'work'], null, null, json_encode($jobs), 300);
    $p->start();

    return $p;
}, $hands);
$answers = $errors = [];
foreach ($running as $p) {
    $p->wait();
    $said = json_decode((string) substr((string) strrchr($p->getOutput(), "\n"), 4), true);
    if ($said === null) {
        $errors[] = 'a process stopped: '.mb_substr($p->getErrorOutput().$p->getOutput(), 0, 300);

        continue;
    }
    foreach ($said['answers'] as $part => $list) {
        foreach ($list as $answer) {
            $answers[$part][$answer] = ($answers[$part][$answer] ?? 0) + 1;
        }
    }
    $errors = [...$errors, ...$said['errors']];
}
printf("%d at once, %d moments, %.1f s\n", HANDS, count($moments), microtime(true) - $start);
foreach ($answers as $part => $list) {
    echo "     {$part}: ".json_encode($list)."\n";
}

$bad = 0;
$check = function (string $what, mixed $is, mixed $should) use (&$bad): void {
    $bad += $is === $should ? 0 : 1;
    echo ($is === $should ? 'ok   ' : 'FAIL ').$what.': '.json_encode($is).($is === $should ? '' : ', should be '.json_encode($should))."\n";
};
$events = fn (int $e, string $event): int => EngagementAuditEvent::where('engagement_id', $e)->where('event', $event)->count();
$wrong = fn (array $list, callable $right): int => count(array_filter($list, fn ($x) => ! $right($x)));

$check('messages kept, each with its line in the history', [$talk->messages()->count(), $events($talk->id, 'message.posted')], [72, 72]);
$check('a colleague is added once: agreements where not', $wrong($first, fn ($e) => $e->participants()->where('email', $helper->email)->count() === 1 && $e->messages()->count() === 6), 0);
$check('all six signed, finished once, one sealed copy asked for: agreements where not', $wrong($together, fn ($v) => $v->signers()->where('status', 'signed')->count() === 6 && $v->fresh()->all_signed_at !== null && $events($v->engagement_id, 'signing.all_signed') === 1
    && DB::table('jobs')->where('payload', 'like', '%FinaliseEnvelope%')->where('payload', 'like', '%envelopeId__;i:'.$v->id.';%')->count() === 1), 0);
$check('pressed six times, signed once: agreements where not', $wrong($presses, fn ($v) => $events($v->engagement_id, 'signing.signed') === 1 && $v->signers()->where('status', 'signed')->count() === 1), 0);
$check('nobody signs after the agreement is cancelled: agreements where not', $wrong($stopped, function ($v): bool {
    $stop = EngagementAuditEvent::where('engagement_id', $v->engagement_id)->where('event', 'engagement.cancelled')->pluck('id');

    return $stop->count() === 1 && ! EngagementAuditEvent::where('engagement_id', $v->engagement_id)->where('event', 'signing.signed')->where('id', '>', $stop[0])->exists()
        && $v->fresh()->status === 'cancelled' && $v->signers()->where('status', 'signed')->count() === EngagementAuditEvent::where('engagement_id', $v->engagement_id)->where('event', 'signing.signed')->count();
}), 0);
$check('sent once: agreements where not', $wrong($sends, fn ($v) => $events($v->engagement_id, 'signing.sent') === 1 && $v->fresh()->status === 'sent'), 0);
$check('five wrong codes counted, no more: people where not', $wrong($codes, fn ($p) => [(int) $p->fresh()->otp_attempts, (int) $p->fresh()->otp_failures] === [5, 5]), 0);
$check('versions numbered one after the other', ContractVersion::where('contract_id', $paper->id)->orderBy('version_number')->pluck('version_number')->all() === range(1, 49) && $paper->fresh()->current_version === 49, true);
$check('new agreements, each with its own reference', [Engagement::withoutGlobalScopes()->count() - $before, Engagement::withoutGlobalScopes()->distinct()->count('reference') === Engagement::withoutGlobalScopes()->count()], [48, true]);
$check('agreed once when the last approval is in: agreements where not', $wrong($votes, fn ($e) => $e->fresh()->agreed_version_id !== null && $events($e->id, 'terms.agreed') === 1), 0);
$check('one seat for one person: meetings where not', $wrong($rooms, fn ($m) => MeetingAttendee::where('meeting_id', $m->id)->count() === 1), 0);
$check('three in a room for three, started once: meetings where not', $wrong($full, fn ($m) => MeetingAttendee::where('meeting_id', $m->id)->where('state', 'joined')->count() === 3 && $events($m->engagement_id, 'meeting.started') === 1), 0);
$check('sealed once: agreements where not', $wrong($sealed, fn ($v) => $events($v->engagement_id, 'signing.finalised') === 1 && ContractVersion::where('contract_id', $v->contract_id)->where('kind', 'signed')->count() === 1), 0);

$all = Engagement::withoutGlobalScopes()->get();
// Starting a meeting does not work out the state again; the next event does.
Engagement::withoutGlobalScopes()->findMany(array_map(fn ($m) => $m->engagement_id, $full))->each(fn ($e) => app(EngagementStateMachine::class)->sync($e));
$all->each->refresh();
$check('agreements whose history is broken', $all->filter(fn ($e) => ! app(AuditTrail::class)->verify($e)['ok'])->count(), 0);
$check('agreements that show the wrong state', $all->filter(fn ($e) => $e->state !== app(EngagementStateMachine::class)->evaluate($e))->count(), 0);
$check('agreements whose changes of state do not follow each other', $all->filter(function ($e): bool {
    $at = null;
    foreach (EngagementAuditEvent::where('engagement_id', $e->id)->where('event', 'engagement.state_changed')->orderBy('id')->get() as $change) {
        if ($at !== null && $change->data['from'] !== $at) {
            return true;
        }
        $at = $change->data['to'];
    }

    return false;
})->count(), 0);
$check('answered with an error', count($errors), 0);
foreach (array_slice(array_count_values($errors), 0, 12, true) as $error => $times) {
    echo "     {$times} x {$error}\n";
}
exit($bad === 0 ? 0 : 1);
