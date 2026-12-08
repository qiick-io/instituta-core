<?php

declare(strict_types=1);

namespace App\Models;

use App\Brain\Enums\TrustLevelEnum;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A pending trust increase or personal data change an API key asked for. It is only a hint for
 * the person who confirms it; applying it always goes through the human step-up flow.
 *
 * @property string $id
 * @property string $organisation_id
 * @property string $source_id
 * @property string $kind
 * @property TrustLevelEnum|null $trust_level
 * @property bool|null $allows_personal_data
 * @property string|null $api_key_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'organisation_id',
    'source_id',
    'kind',
    'trust_level',
    'allows_personal_data',
    'api_key_id',
])]
class SourcePolicyRequest extends Model
{
    use HasUuids;

    public const string KIND_TRUST = 'trust';

    public const string KIND_PERSONAL_DATA = 'personal_data';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'trust_level' => TrustLevelEnum::class,
            'allows_personal_data' => 'boolean',
        ];
    }

    /** A person decided the setting, so the agent's request is answered. */
    public static function resolve(string $sourceId, string $kind): void
    {
        self::query()->where('source_id', $sourceId)->where('kind', $kind)->delete();
    }
}
