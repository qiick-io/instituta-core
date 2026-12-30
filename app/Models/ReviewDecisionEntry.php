<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AdminChangeKindEnum;
use App\Enums\ReviewDecisionEnum;
use App\Enums\ReviewEntryResultEnum;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One chosen decision, or one admin change (#812), with the digest of what the server described (#784).
 *
 * @property string $id
 * @property string $organisation_id
 * @property string $review_decision_set_id
 * @property int $position
 * @property string|null $proposal_id
 * @property string|null $gap_report_id
 * @property AdminChangeKindEnum|null $kind Null for a proposal or a gap.
 * @property array<string, mixed>|null $payload The proposed admin change or gap resolution. Cleared when the set settles.
 * @property ReviewDecisionEnum $decision
 * @property string|null $note Prepared by the agent and shown as such.
 * @property bool|null $is_marked_removing_check The agent says this lesson removes a check. Never set to false by one.
 * @property string $digest
 * @property string|null $lesson_review_version
 * @property ReviewEntryResultEnum|null $result
 * @property string|null $reason A fixed code, never text.
 * @property int $processing_attempts
 * @property Carbon|null $processing_started_at
 */
#[Hidden(['note', 'payload'])]
final class ReviewDecisionEntry extends Model
{
    use HasUuids;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_marked_removing_check' => 'boolean',
            'kind' => AdminChangeKindEnum::class,
            'payload' => 'encrypted:array',
            'decision' => ReviewDecisionEnum::class,
            'result' => ReviewEntryResultEnum::class,
            'processing_attempts' => 'integer',
            'processing_started_at' => 'datetime',
        ];
    }
}
