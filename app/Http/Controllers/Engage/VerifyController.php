<?php

namespace App\Http\Controllers\Engage;

use App\Http\Controllers\Controller;
use App\Models\Engagement;
use App\Models\EngagementAuditEvent;
use App\Models\SigningEnvelope;
use App\Services\Engage\AuditTrail;
use App\Services\Engage\EvidenceSeal;
use Illuminate\Http\Request;

/**
 * Public check of a signed agreement. It says whether a file is a signed copy Dot.Engage completed, and whether the
 * stored evidence record is still sealed. It shows a reference, a date and a count, never names or contents.
 */
class VerifyController extends Controller
{
    public function __construct(private readonly EvidenceSeal $seal, private readonly AuditTrail $audit) {}

    public function show(?string $reference = null)
    {
        $engagement = $reference ? Engagement::withoutGlobalScopes()->where('reference', $reference)->first() : null;
        $envelope = $engagement ? SigningEnvelope::where('engagement_id', $engagement->id)->where('status', 'completed')->latest('id')->first() : null;

        return view('verify.show', ['reference' => $reference, 'record' => $envelope ? $this->summary($envelope, $engagement) : null, 'result' => null, 'key' => $this->seal->publicKeyHex()]);
    }

    public function check(Request $request)
    {
        $request->validate(['file' => ['required', 'file', 'max:40960']]);
        $hash = hash_file('sha256', $request->file('file')->getRealPath());

        $envelope = SigningEnvelope::where('status', 'completed')
            ->where(fn ($q) => $q->where('final_sha256', $hash)->orWhere('document_sha256', $hash)->orWhere('signed_body_sha256', $hash)->orWhere('certificate_sha256', $hash))
            ->first();

        $result = ['hash' => $hash, 'match' => null, 'unverified' => false];
        $record = null;
        if ($envelope) {
            $engagement = Engagement::withoutGlobalScopes()->find($envelope->engagement_id);
            $record = $this->summary($envelope, $engagement);
            // The database columns only find the candidate. The answer comes from the sealed evidence record, and only
            // when that record verifies against a platform key (EA-1, S-02 and S-07).
            $sealed = $record['sealed_hashes'];
            $result['match'] = $record['seal_ok'] ? match (true) {
                hash_equals((string) ($sealed['final'] ?? ''), $hash) => 'final',
                hash_equals((string) ($sealed['body'] ?? ''), $hash) => 'body',
                hash_equals((string) ($sealed['certificate'] ?? ''), $hash) => 'certificate',
                hash_equals((string) ($sealed['original'] ?? ''), $hash) => 'original',
                default => null,
            } : null;
            $result['unverified'] = $result['match'] === null;
        }

        return view('verify.show', ['reference' => $record['reference'] ?? null, 'record' => $record, 'result' => $result, 'key' => $this->seal->publicKeyHex()]);
    }

    /** @return array<string, mixed> */
    private function summary(SigningEnvelope $envelope, Engagement $engagement): array
    {
        $recomputed = $envelope->evidence ? hash('sha256', $envelope->evidence) : null;
        $sealOk = $recomputed !== null && hash_equals((string) $envelope->evidence_sha256, $recomputed)
            && $this->seal->isTrusted((string) $envelope->seal_public_key)
            && $this->seal->verify($recomputed, (string) $envelope->evidence_seal, (string) $envelope->seal_public_key);

        $evidence = $sealOk ? json_decode((string) $envelope->evidence, true) : null;
        $sealed = is_array($evidence) ? [
            'final' => $evidence['result']['final_sha256'] ?? null,
            'body' => $evidence['result']['signed_body_sha256'] ?? null,
            'certificate' => $evidence['result']['certificate_sha256'] ?? null,
            'original' => $evidence['document']['sha256'] ?? null,
        ] : [];

        // The columns the rest of the app shows must agree with what was sealed.
        $consistent = $sealOk
            && hash_equals((string) ($sealed['final'] ?? ''), (string) $envelope->final_sha256)
            && hash_equals((string) ($sealed['original'] ?? ''), (string) $envelope->document_sha256);

        // The audit history must still verify, and the event the evidence pinned must still be in it.
        $chain = $this->audit->verify($engagement);
        $head = is_array($evidence) ? (string) ($evidence['audit']['head_hash'] ?? '') : '';
        $historyOk = $chain['ok'] && $head !== ''
            && EngagementAuditEvent::query()->where('engagement_id', $engagement->id)->where('hash', $head)->exists();

        return [
            'reference' => $engagement->reference,
            'completed_at' => $envelope->finalised_at,
            'signers' => $envelope->signers()->where('status', 'signed')->count(),
            'final_sha256' => $sealOk ? $sealed['final'] : $envelope->final_sha256,
            'evidence_sha256' => $envelope->evidence_sha256,
            'seal_ok' => $sealOk && $consistent,
            'history_ok' => $historyOk,
            'sealed_hashes' => $sealOk && $consistent ? $sealed : [],
            'seal_key' => $envelope->seal_public_key,
            'timestamped' => $envelope->timestamp_token !== null,
            'tsa' => $envelope->timestamp_authority,
            'stamped' => $envelope->stamped,
        ];
    }
}
