<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AgentLessonSignalEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalMaterialisationStatusEnum;
use App\Enums\ProposalStatusEnum;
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
 * @property string $outcome_kind
 * @property string $situation
 * @property string $what_happened
 * @property string $takeaway
 * @property array{product_id: string} $scope
 * @property Carbon $expires_at
 * @property Carbon|null $suspended_at
 * @property list<array{item_id: string, revision_id: string, anchor?: string}>|null $evidence
 * @property string|null $approved_by_principal_id
 * @property Carbon|null $approved_at
 * @property string|null $approval_reason
 * @property string|null $approval_case_digest
 * @property string|null $approval_fingerprint
 * @property AgentLessonSignalEnum|null $draft_signal Null for a lesson submitted by hand.
 * @property string|null $content_signature
 * @property bool $was_grouped A similar draft was decided while this one was open.
 */
#[Hidden(['situation', 'what_happened', 'takeaway', 'evidence', 'approval_case_digest', 'approval_fingerprint', 'approval_reason', 'content_signature'])]
final class AgentLesson extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    /** A suspension applies to the materialized revision of the original review. */
    public function isPublishedBy(Proposal $proposal): bool
    {
        return $proposal->action === ProposalActionEnum::Create
            && $proposal->status === ProposalStatusEnum::Accepted
            && $proposal->materialisation_status === ProposalMaterialisationStatusEnum::Applied
            && $proposal->getRawOriginal('publication_method') === 'reviewed'
            && $this->proposal_id === $proposal->id
            && $this->organisation_id === $proposal->organisation_id
            && $this->product_id === $proposal->product_id
            && $this->source_id === $proposal->source_id
            && $this->item_id !== null
            && $this->native_revision_id !== null
            && $this->native_revision_id === $proposal->item_revision_id;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'scope' => 'array',
            'expires_at' => 'datetime',
            'suspended_at' => 'datetime',
            'evidence' => 'array',
            'approved_at' => 'datetime',
            'draft_signal' => AgentLessonSignalEnum::class,
            'was_grouped' => 'boolean',
        ];
    }
}
