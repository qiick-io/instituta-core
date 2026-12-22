<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;
use Qiick\Audit\Models\Activity as AuditActivity;

/**
 * Audit row with an organisation perimeter for tenant isolation.
 *
 * The database key stays bigint; `public_id` is the UUID exposed by resources.
 *
 * @property string $public_id
 * @property string|null $organisation_id
 * @property string|null $causer_id
 * @property string|null $subject_id
 * @property Collection<string, mixed>|null $properties
 * @property Collection<string, mixed>|null $attribute_changes
 */
class Activity extends AuditActivity
{
    /**
     * @return BelongsTo<Organisation, $this>
     */
    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }
}
