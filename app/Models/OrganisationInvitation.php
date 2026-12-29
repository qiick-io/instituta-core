<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Lang;
use Qiick\Access\ExclusiveSuperAdmin;

/**
 * Pending invitation to join an organisation (Spatie roles, optional company or product scope).
 *
 * The accept URL carries a plain token; only {@see $token_hash} is stored. Lookups hash the
 * plain token and compare with {@see hash_equals()} so timing does not leak the digest.
 *
 * @property int $id
 * @property string $public_id
 * @property string $organisation_id
 * @property string $email
 * @property list<string> $roles
 * @property string|null $company_id
 * @property string|null $product_id
 * @property string $token_hash
 * @property int $invited_by_user_id
 * @property Carbon $expires_at
 * @property Carbon|null $accepted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class OrganisationInvitation extends Model
{
    use HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'organisation_id',
        'email',
        'roles',
        'company_id',
        'product_id',
        'token_hash',
        'invited_by_user_id',
        'expires_at',
        'accepted_at',
    ];

    /**
     * Only `public_id` is a generated UUID; the primary key stays an auto-increment id.
     *
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'roles' => 'array',
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Organisation, $this>
     */
    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by_user_id');
    }

    /**
     * Resolve a pending-or-spent invitation by plain token with a constant-time hash compare.
     */
    public static function findByPlainToken(string $plainToken): ?self
    {
        if ($plainToken === '') {
            return null;
        }

        $tokenHash = hash('sha256', $plainToken);
        $invitation = self::query()->where('token_hash', $tokenHash)->first();

        if ($invitation === null || ! hash_equals($invitation->token_hash, $tokenHash)) {
            return null;
        }

        return $invitation;
    }

    public function isPending(): bool
    {
        return $this->accepted_at === null && $this->expires_at->isFuture();
    }

    public function isExpired(): bool
    {
        return $this->accepted_at === null && $this->expires_at->lte(Date::now());
    }

    /** A stored invitation with conflicting roles must be replaced by its sender. */
    public function roleConflictMessage(): ?string
    {
        return app(ExclusiveSuperAdmin::class)->breaks($this->roles)
            ? Lang::string('This invitation combines super-admin with other roles. Ask the sender for a new invitation.')
            : null;
    }
}
