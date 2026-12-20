<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Screened lesson payload. The proposal owns the review state and attribution.
 *
 * @property string $id The native stable key.
 * @property string $organisation_id
 * @property string $product_id
 * @property string $source_id
 * @property string $proposal_id
 * @property string|null $item_id
 * @property string|null $native_revision_id
 * @property string $activity_type
 * @property string $what_went_wrong
 * @property string $what_to_do_instead
 * @property array{product_id: string} $scope
 * @property Carbon $expires_at
 */
#[Hidden(['what_went_wrong', 'what_to_do_instead'])]
final class AgentLesson extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['scope' => 'array', 'expires_at' => 'datetime'];
    }
}
