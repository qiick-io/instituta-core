<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\GapTriageOutcomeEnum;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The last recorded result of one gap (#753). It closes nothing: a gap converts when a person
 * accepts the linked proposal.
 *
 * @property string $id
 * @property string $organisation_id
 * @property string $gap_report_id
 * @property GapTriageOutcomeEnum $outcome
 * @property string|null $missing
 * @property string|null $could_answer_principal_id
 * @property string|null $could_answer_role
 * @property string|null $proposal_id
 * @property string|null $area
 * @property string|null $principal_id
 * @property string|null $api_key_id
 * @property int|null $created_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class GapTriage extends Model
{
    use HasUuids;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['outcome' => GapTriageOutcomeEnum::class];
    }
}
