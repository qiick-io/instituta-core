<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ReviewDecisionEnum;
use App\Enums\ReviewEntryResultEnum;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One chosen decision with the digest of what the server described (#784).
 *
 * @property string $id
 * @property string $organisation_id
 * @property string $review_decision_set_id
 * @property int $position
 * @property string|null $proposal_id
 * @property string|null $gap_report_id
 * @property ReviewDecisionEnum $decision
 * @property string|null $note Prepared by the agent and shown as such.
 * @property string $digest
 * @property ReviewEntryResultEnum|null $result
 * @property string|null $reason A fixed code, never text.
 */
#[Hidden(['note'])]
final class ReviewDecisionEntry extends Model
{
    use HasUuids;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['decision' => ReviewDecisionEnum::class, 'result' => ReviewEntryResultEnum::class];
    }
}
