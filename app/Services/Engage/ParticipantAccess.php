<?php

namespace App\Services\Engage;

use App\Models\Engagement;
use App\Models\EngagementParticipant;
use App\Notifications\EngagementNotice;
use App\Notifications\VerificationCodeNotification;
use App\Support\Engage\Actor;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Invitation links and email codes for people without an account.
 *
 * The emailed link holds a random token (only its SHA-256 is stored). Opening it shows who invited the person and asks
 * for a one-time code sent to the invited address; only after that does the browser session hold access, and
 * that access reaches exactly one engagement. A link can be revoked, replaced or left to expire.
 */
class ParticipantAccess
{
    public function __construct(private readonly AuditTrail $audit) {}

    /**
     * Mint a fresh link, store its hash, and return the plain token (shown once, in the email).
     *
     * A removed or declined person never gets a link: minting one used to clear the removal, so a reminder or a meeting
     * invitation quietly let them back in (EA-2, S-03). Inviting them again is an explicit act (addParticipant).
     */
    public function issueToken(EngagementParticipant $participant, ?\DateTimeInterface $expires = null): string
    {
        if (! $participant->isActive()) {
            throw new InvalidArgumentException($participant->email.' no longer has access to this engagement. Invite them again to give it back.');
        }

        $token = Str::random(64);
        $expires = $expires ? Carbon::instance($expires) : now()->addDays((int) config('engage.invitation_days'));

        // Each email gets its own link; earlier links keep working until they expire (EA-3, E-03). Expired links are dropped,
        // and the newest fifty are kept, so an emailed link is not killed by a handful of later notices (EA-8, N-E1).
        DB::table('engagement_participant_links')->insert([
            'participant_id' => $participant->id, 'token_hash' => hash('sha256', $token), 'expires_at' => $expires, 'created_at' => now(),
        ]);
        $keep = DB::table('engagement_participant_links')->where('participant_id', $participant->id)->orderByDesc('id')->limit(50)->pluck('id');
        DB::table('engagement_participant_links')->where('participant_id', $participant->id)->where(fn ($q) => $q->whereNotIn('id', $keep)->orWhere('expires_at', '<', now()))->delete();

        $participant->forceFill([
            'token_expires_at' => $participant->token_expires_at && $participant->token_expires_at->gt($expires) ? $participant->token_expires_at : $expires,
        ])->save();

        return $token;
    }

    public function findByToken(string $token): ?EngagementParticipant
    {
        if (strlen($token) !== 64) {
            return null;
        }
        $hash = hash('sha256', $token);

        $link = DB::table('engagement_participant_links')->where('token_hash', $hash)->where('expires_at', '>', now())->first();
        if ($link) {
            return EngagementParticipant::query()->find($link->participant_id);
        }

        // Links sent before EA-3 live on the participant row.
        return EngagementParticipant::query()->where('access_token_hash', $hash)->first();
    }

    /** Every link this person holds stops working. */
    public function forgetLinks(EngagementParticipant $participant): void
    {
        DB::table('engagement_participant_links')->where('participant_id', $participant->id)->delete();
        $participant->forceFill(['access_token_hash' => null])->save();
    }

    public function tokenUsable(?EngagementParticipant $participant): bool
    {
        return $participant !== null
            && $participant->isActive()
            && $participant->token_expires_at !== null
            && $participant->token_expires_at->isFuture();
    }

    public function sendInvitation(EngagementParticipant $participant, Engagement $engagement, string $invitedByName, Actor $actor): void
    {
        $token = $this->issueToken($participant);
        $url = route('join.show', ['token' => $token]);

        Notification::route('mail', $participant->email)->notify(new EngagementNotice(
            $engagement,
            'engagement_invitation',
            $invitedByName.' invited you to an engagement',
            $url,
            'Open the invitation',
            emailOnly: true,
        ));

        $participant->forceFill(['invitation_sent_at' => now()])->save();
        $this->audit->record($engagement, 'participant.invited', $actor, $participant, ['email' => $participant->email, 'role' => $participant->role->value]);
    }

    public function revoke(EngagementParticipant $participant, Engagement $engagement, Actor $actor): void
    {
        $participant->forceFill([
            'revoked_at' => now(),
            'otp_hash' => null,
        ])->save();
        $this->forgetLinks($participant);

        $this->audit->record($engagement, 'participant.revoked', $actor, $participant, ['email' => $participant->email]);
    }

    /**
     * Email a fresh code. Returns the seconds to wait when asked again too soon, 0 when sent, -1 when it could not be sent.
     */
    public function sendCode(EngagementParticipant $participant, Engagement $engagement): int
    {
        $wait = (int) config('engage.code_resend_seconds');
        if ($participant->otp_sent_at && $participant->otp_sent_at->gt(now()->subSeconds($wait))) {
            return max(1, $wait - (int) $participant->otp_sent_at->diffInSeconds(now()));
        }

        $code = (string) random_int(100000, 999999);
        $minutes = (int) config('engage.code_minutes');

        $participant->forceFill([
            'otp_hash' => $this->hashCode($participant, $code),
            'otp_sent_at' => now(),
            'otp_expires_at' => now()->addMinutes($minutes),
            'otp_attempts' => 0,
        ])->save();

        try {
            Notification::route('mail', $participant->email)->notify(new VerificationCodeNotification($engagement, $code, $minutes));
        } catch (\Throwable $e) {
            // The code never left: do not start the resend wait or leave a code nobody received (EA-3, E-06).
            report($e);
            $participant->forceFill(['otp_hash' => null, 'otp_sent_at' => null, 'otp_expires_at' => null])->save();
            $this->audit->record($engagement, 'participant.code_failed_to_send', Actor::system('mailer'), $participant);

            return -1;
        }
        $this->audit->record($engagement, 'participant.code_sent', Actor::participant($participant), $participant);

        return 0;
    }

    /**
     * Check a code without opening a session: used to confirm a decline. The code is used up when it is right.
     *
     * @return 'ok'|'wrong'|'expired'|'locked'|'none'
     */
    public function checkCode(EngagementParticipant $participant, Engagement $engagement, string $code, Request $request): string
    {
        $code = preg_replace('/\D/', '', $code) ?? '';
        $participant->refresh();

        if (! $participant->otp_hash || ! $participant->otp_expires_at) {
            return 'none';
        }
        if ($participant->otp_expires_at->isPast()) {
            return 'expired';
        }

        // Count the try before comparing, atomically: parallel guesses cannot exceed the limit (EA-2, S-06).
        $counted = EngagementParticipant::whereKey($participant->id)
            ->where('otp_attempts', '<', (int) config('engage.code_attempts'))
            ->update(['otp_attempts' => DB::raw('otp_attempts + 1')]);
        if ($counted === 0) {
            return 'locked';
        }

        if (! hash_equals($participant->otp_hash, $this->hashCode($participant, $code))) {
            EngagementParticipant::whereKey($participant->id)->update(['otp_failures' => DB::raw('otp_failures + 1')]);
            $this->audit->record($engagement, 'participant.code_failed', Actor::participant($participant, $request), $participant);
            if ((int) $participant->fresh()->otp_failures >= (int) config('engage.code_failures_max')) {
                $this->lockLink($participant->fresh(), $engagement, $request);

                return 'locked';
            }

            return 'wrong';
        }

        $participant->forceFill(['otp_hash' => null, 'otp_expires_at' => null, 'otp_attempts' => 0, 'otp_failures' => 0])->save();

        return 'ok';
    }

    /** @return 'ok'|'wrong'|'expired'|'locked'|'none' */
    public function verifyCode(EngagementParticipant $participant, Engagement $engagement, string $code, Request $request): string
    {
        $result = $this->checkCode($participant, $engagement, $code, $request);
        if ($result !== 'ok') {
            return $result;
        }

        $first = $participant->accepted_at === null;
        $participant->forceFill([
            'verified_at' => now(),
            'accepted_at' => $participant->accepted_at ?? now(),
            'last_seen_at' => now(),
        ])->save();

        $request->session()->regenerate();
        $held = (array) $request->session()->get(EngagementAccess::SESSION_KEY, []);
        $held[$engagement->id] = $participant->id;
        $request->session()->put(EngagementAccess::SESSION_KEY, $held);
        // The 12-hour window belongs to this browser session, not to the person (EA-2, S-15).
        $request->session()->put(EngagementAccess::SESSION_KEY.'_at.'.$engagement->id, now()->getTimestamp());

        $this->audit->record($engagement, $first ? 'participant.joined' : 'participant.verified', Actor::participant($participant, $request), $participant, ['method' => 'email_code']);

        return 'ok';
    }

    /** Too many wrong codes over the life of a link: the link stops working and the engagement owner is told. */
    private function lockLink(EngagementParticipant $participant, Engagement $engagement, Request $request): void
    {
        $participant->forceFill(['otp_hash' => null, 'otp_expires_at' => null])->save();
        $this->forgetLinks($participant);
        $this->audit->record($engagement, 'participant.link_locked', Actor::participant($participant, $request), $participant, ['failures' => $participant->otp_failures]);
        $engagement->owner?->notify(new EngagementNotice(
            $engagement, 'access_locked', 'Too many wrong codes were entered on '.$participant->name.'\'s invitation link, so it was switched off',
            route('engagements.people', $engagement), 'Send them a new invitation',
        ));
    }

    private function hashCode(EngagementParticipant $participant, string $code): string
    {
        return hash_hmac('sha256', $participant->id.':'.$code, (string) config('app.key'));
    }
}
