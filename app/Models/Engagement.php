<?php

namespace App\Models;

use App\Enums\EngagementKind;
use App\Enums\EngagementState;
use App\Models\Concerns\HasTeamScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Engagement extends Model
{
    use HasTeamScope, SoftDeletes;

    protected $fillable = [
        'team_id', 'reference', 'title', 'kind', 'description', 'owner_id', 'state', 'state_changed_at',
        'expires_at', 'completed_at', 'cancelled_at', 'cancel_reason', 'declined_at', 'decline_reason', 'expired_at',
        'agreed_version_id', 'agreed_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'state' => EngagementState::class,
        'kind' => EngagementKind::class,
        'state_changed_at' => 'datetime',
        'expires_at' => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'declined_at' => 'datetime',
        'expired_at' => 'datetime',
        'agreed_at' => 'datetime',
    ];

    public function getRouteKeyName(): string
    {
        return 'reference';
    }

    /**
     * The engagements search: the term is found in the title, the reference or the name of a party. LIKE wildcards in the
     * term are escaped, so "50%" finds "50%" and not everything. One definition for the list page's ?q= and the header
     * search's live results; both stay inside the signed-in person's current business (the team scope plus the caller's
     * own where team_id).
     */
    public function scopeMatching(Builder $query, string $term): Builder
    {
        $term = trim($term);
        if ($term === '') {
            return $query;
        }
        $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $term).'%';

        return $query->where(fn ($w) => $w->where('title', 'like', $like)->orWhere('reference', 'like', $like)
            ->orWhereHas('parties', fn ($p) => $p->where('name', 'like', $like)));
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * @return HasMany<EngagementParty, $this>
     */
    public function parties(): HasMany
    {
        return $this->hasMany(EngagementParty::class)->orderBy('position');
    }

    /**
     * @return HasMany<EngagementParticipant, $this>
     */
    public function participants(): HasMany
    {
        return $this->hasMany(EngagementParticipant::class);
    }

    /**
     * @return HasMany<Contract, $this>
     */
    public function contracts(): HasMany
    {
        return $this->hasMany(Contract::class)->withoutGlobalScope('team');
    }

    /**
     * @return HasMany<EngagementMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(EngagementMessage::class);
    }

    /**
     * @return HasMany<DocumentComment, $this>
     */
    public function comments(): HasMany
    {
        return $this->hasMany(DocumentComment::class);
    }

    /**
     * @return HasMany<Amendment, $this>
     */
    public function amendments(): HasMany
    {
        return $this->hasMany(Amendment::class);
    }

    /**
     * @return HasMany<EngagementApproval, $this>
     */
    public function approvals(): HasMany
    {
        return $this->hasMany(EngagementApproval::class);
    }

    /**
     * @return HasMany<SigningEnvelope, $this>
     */
    public function envelopes(): HasMany
    {
        return $this->hasMany(SigningEnvelope::class);
    }

    /**
     * @return HasMany<Meeting, $this>
     */
    public function meetings(): HasMany
    {
        return $this->hasMany(Meeting::class);
    }

    /**
     * @return HasMany<EngagementAuditEvent, $this>
     */
    public function auditEvents(): HasMany
    {
        return $this->hasMany(EngagementAuditEvent::class);
    }

    /** The document the parties are working on (an engagement may carry several; the newest is "primary"). */
    public function primaryContract(): ?Contract
    {
        return $this->contracts()->orderByDesc('id')->first();
    }

    public function isOpen(): bool
    {
        return $this->state->isOpen();
    }

    public static function nextReference(): string
    {
        $year = now()->format('Y');
        $prefix = 'ENG-'.$year.'-';
        $last = static::withoutGlobalScopes()->withTrashed()->where('reference', 'like', $prefix.'%')
            ->orderByRaw('length(reference) desc')->orderByDesc('reference')->value('reference'); // the highest number, whoever was saved last
        $n = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;

        return $prefix.str_pad((string) $n, 5, '0', STR_PAD_LEFT);
    }
}
