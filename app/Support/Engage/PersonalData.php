<?php

namespace App\Support\Engage;

use App\Models\EngagementParticipant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * What Dot.Engage holds about one person, for a POPIA access request (EA-4, P-04). Matched by account and by email
 * address, because invited people have no account. Engagement content written by other people is not included.
 */
final class PersonalData
{
    /** @return array<string, mixed> */
    public static function for(string $email, ?User $user = null): array
    {
        $email = mb_strtolower(trim($email));
        $participants = EngagementParticipant::query()->where('email', $email)
            ->when($user, fn ($q) => $q->orWhere('user_id', $user->id))->get();
        $ids = $participants->pluck('id');

        return [
            'generated_at' => now()->utc()->toIso8601String(),
            'account' => $user ? ['name' => $user->name, 'email' => $user->email, 'created_at' => $user->created_at?->toIso8601String(),
                'businesses' => $user->allTeams()->pluck('name')->values()->all()] : null,
            'engagements' => $participants->map(fn (EngagementParticipant $p) => [
                'reference' => DB::table('engagements')->where('id', $p->engagement_id)->value('reference'),
                'name' => $p->name, 'email' => $p->email, 'role' => $p->role->value, 'invited_at' => $p->created_at?->toIso8601String(),
                'accepted_at' => $p->accepted_at?->toIso8601String(), 'declined_at' => $p->declined_at?->toIso8601String(), 'removed_at' => $p->revoked_at?->toIso8601String(),
            ])->values()->all(),
            'messages' => DB::table('engagement_messages')->whereIn('participant_id', $ids)->get(['engagement_id', 'body', 'created_at'])->map(fn ($m) => (array) $m)->all(),
            'notes' => DB::table('document_comments')->whereIn('participant_id', $ids)->get(['contract_id', 'body', 'created_at'])->map(fn ($m) => (array) $m)->all(),
            'signatures' => DB::table('signing_signers')->whereIn('participant_id', $ids)->whereNotNull('signed_at')
                ->get(['envelope_id', 'signed_at', 'method', 'typed_name', 'signed_email', 'ip', 'user_agent'])->map(fn ($m) => (array) $m)->all(),
            'meetings' => DB::table('meeting_attendees')->whereIn('participant_id', $ids)->when($user, fn ($q) => $q->orWhere('user_id', $user->id))
                ->get(['meeting_id', 'name', 'joined_at', 'left_at'])->map(fn ($m) => (array) $m)->all(),
            'history_entries' => DB::table('engagement_audit_events')->where('actor_type', 'participant')->whereIn('actor_id', $ids)->count()
                + ($user ? DB::table('engagement_audit_events')->where('actor_type', 'user')->where('actor_id', $user->id)->count() : 0),
        ];
    }
}
