<?php

namespace App\Models;

use App\Models\Concerns\HasTeamScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

class Contract extends Model
{
    use HasFactory, HasTeamScope, SoftDeletes;

    protected $fillable = [
        'team_id',
        'engagement_id',
        'created_by',
        'title',
        'description',
        'file_path',
        'file_size',
        'mime',
        'sha256',
        'page_count',
        'current_version',
        'status',
        'expires_at',
        'locked_at',
        'shared_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'expires_at' => 'datetime',
        'locked_at' => 'datetime',
        'shared_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Engagement, $this>
     */
    public function engagement(): BelongsTo
    {
        return $this->belongsTo(Engagement::class)->withoutGlobalScope('team');
    }

    public function isPdf(): bool
    {
        return $this->mime === 'application/pdf' || str_ends_with(strtolower((string) $this->file_path), '.pdf');
    }

    /** A signing request has been sent for this document: the file can no longer be replaced in place. */
    public function isLocked(): bool
    {
        return $this->locked_at !== null || $this->status === 'signed';
    }

    public function isShared(): bool
    {
        return $this->shared_at !== null;
    }

    public function currentVersionRecord(): ?ContractVersion
    {
        return $this->versions()->orderByDesc('version_number')->first();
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
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<ContractSignature, $this>
     */
    public function signatures(): HasMany
    {
        return $this->hasMany(ContractSignature::class);
    }

    /**
     * @return HasMany<ContractVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(ContractVersion::class);
    }

    /**
     * @return HasMany<ContractExternalSigner, $this>
     */
    public function externalSigners(): HasMany
    {
        return $this->hasMany(ContractExternalSigner::class);
    }

    /**
     * The team members who are expected to sign: everyone whose role may create
     * records. A read-only viewer cannot sign (ContractPolicy::sign), so waiting
     * for one would leave the contract unfinishable.
     *
     * @return Collection<int, User>
     */
    public function signingMembers(): Collection
    {
        return $this->team->allUsers()->filter(function (User $member): bool {
            $permissions = $member->teamPermissions($this->team);

            return in_array('create', $permissions, true) || in_array('*', $permissions, true);
        });
    }

    /**
     * A contract is fully signed once every signing team member and every invited
     * external signer has a recorded signature.
     */
    public function requiredSignatureCount(): int
    {
        return $this->signingMembers()->count() + $this->externalSigners()->count();
    }
}
