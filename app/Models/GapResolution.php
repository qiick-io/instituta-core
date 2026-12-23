<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\GapTriageOutcomeEnum;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * The retry binding of one keyed `instituta_gap_resolve` call (#753).
 *
 * @property string $id
 * @property string $organisation_id
 * @property string $api_key_id
 * @property string $idempotency_key
 * @property string $idempotency_fingerprint
 * @property GapTriageOutcomeEnum $outcome
 * @property list<string> $gap_report_ids
 * @property string|null $proposal_id
 */
final class GapResolution extends Model
{
    use HasUuids;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['outcome' => GapTriageOutcomeEnum::class, 'gap_report_ids' => 'array'];
    }
}
