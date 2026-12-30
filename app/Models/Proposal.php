<?php

declare(strict_types=1);

namespace App\Models;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalMaterialisationStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\LessonReviewScopeService;
use Database\Factories\ProposalFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Scoped brain write proposal. Content lives in `body` for later git PR (#53);
 * never log `body` to contract_calls or activity.
 *
 * @property string $id
 * @property string $organisation_id
 * @property string|null $company_id
 * @property string|null $product_id
 * @property ScopeTypeEnum $scope_type
 * @property string $scope_id
 * @property string|null $source_id
 * @property ProposalStatusEnum $status
 * @property ProposalActionEnum $action
 * @property string|null $batch_id A native import uses its first proposal ID as the batch review entry.
 * @property string|null $canonical_proposal_id An alias kept for historical links and retries.
 * @property string|null $lesson_case_result The original result for idempotent lesson submissions.
 * @property string $stable_key
 * @property string $title
 * @property string $path
 * @property string|null $area
 * @property string|null $proposed_by_principal_id
 * @property string|null $api_key_id
 * @property string|null $idempotency_key
 * @property string|null $idempotency_fingerprint
 * @property string|null $replay_hash Keyed hash of an open native create's content, to find its retry.
 * @property array<string, mixed>|null $frontmatter_changes Frontmatter keys to set (null removes) (#219).
 * @property array<string, int|string>|null $ingest_metadata How an uploaded document's text was extracted; copied to its revision.
 * @property string|null $base_revision_id The native revision the author read.
 * @property string|null $restore_revision_id
 * @property string|null $base_content_hash
 * @property string|null $base_commit
 * @property string|null $section_anchor
 * @property string|null $base_section_hash
 * @property string|null $body
 * @property ProposalMaterialisationStatusEnum|null $materialisation_status
 * @property int $materialisation_attempt Number of explicit reviewer retries.
 * @property string|null $remote_branch
 * @property string|null $remote_pr_url
 * @property string|null $materialised_commit
 * @property string|null $materialised_content_hash Exact synced-file comparison for a materialised whole-file edit with managed blocks.
 * @property string|null $item_revision_id The revision that first incorporated the submitted change.
 * @property Carbon|null $materialised_at
 * @property string|null $decision_note Why the person accepted or rejected it (#200).
 * @property Carbon|null $merged_at When a sync first saw the proposed change in the source (#199).
 * @property string|null $materialisation_error
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'organisation_id',
    'company_id',
    'product_id',
    'scope_type',
    'scope_id',
    'source_id',
    'status',
    'action',
    'stable_key',
    'title',
    'path',
    'area',
    'proposed_by_principal_id',
    'api_key_id',
    'idempotency_key',
    'idempotency_fingerprint',
    'lesson_case_result',
    'replay_hash',
    'body',
    'frontmatter_changes',
    'ingest_metadata',
    'base_revision_id',
    'restore_revision_id',
    'client_kind',
    'oauth_client_id',
    'base_content_hash',
    'base_commit',
    'section_anchor',
    'base_section_hash',
    'materialisation_status',
    'remote_branch',
    'remote_pr_url',
    'materialised_commit',
    'materialised_at',
    'merged_at',
    'decision_note',
    'materialisation_error',
])]
#[Hidden(['body', 'replay_hash', 'materialisation_attempt', 'materialised_content_hash'])]
class Proposal extends Model
{
    /** @use HasFactory<ProposalFactory> */
    use HasFactory, HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'scope_type' => ScopeTypeEnum::class,
            'status' => ProposalStatusEnum::class,
            'action' => ProposalActionEnum::class,
            'materialisation_status' => ProposalMaterialisationStatusEnum::class,
            'materialisation_attempt' => 'integer',
            'materialised_at' => 'datetime',
            'merged_at' => 'datetime',
            'frontmatter_changes' => 'array',
            'ingest_metadata' => 'array',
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
     * @return BelongsTo<Source, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(Source::class);
    }

    /**
     * @return BelongsTo<Principal, $this>
     */
    public function proposedByPrincipal(): BelongsTo
    {
        return $this->belongsTo(Principal::class, 'proposed_by_principal_id');
    }

    /**
     * @return BelongsTo<ApiKey, $this>
     */
    public function apiKey(): BelongsTo
    {
        return $this->belongsTo(ApiKey::class);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', ProposalStatusEnum::Open);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeReviewEntries(Builder $query): Builder
    {
        return $query->whereNull('canonical_proposal_id')
            ->where(fn ($entries) => $entries->whereNull('batch_id')->orWhereColumn('id', 'batch_id'));
    }

    /**
     * Proposals of the perimeter's own scope that stay inside its area and path limits (#334): a
     * proposal's title, path and body describe an item, so one on an item outside the limits must
     * not show. A proposal without an area counts as being in the area of the item it changes.
     *
     * @param  Builder<static>  $query
     * @param  list<string>|null  $proposalIds  Known proposals, checked exactly and whatever their age.
     * @return Builder<static>
     */
    public function scopeVisibleIn(Builder $query, PerimeterData $perimeter, ?array $proposalIds = null): Builder
    {
        return app(BrainPerimeterQueryService::class)->restrict($query, $perimeter, recordIds: $proposalIds)
            ->where($query->qualifyColumn('scope_type'), $perimeter->scopeType)
            ->where($query->qualifyColumn('scope_id'), $perimeter->scopeId);
    }

    /**
     * Known proposals that a reviewer of this scope works through: its own, and those of the
     * products it covers.
     *
     * @param  Builder<static>  $query
     * @param  list<string>  $proposalIds
     * @return Builder<static>
     */
    public function scopeReviewableIn(Builder $query, PerimeterData $perimeter, array $proposalIds): Builder
    {
        return app(LessonReviewScopeService::class)->restrictKnown(app(BrainPerimeterQueryService::class)->restrict($query, $perimeter, recordIds: $proposalIds), $perimeter);
    }

    /**
     * The lessons of the products below an organisation or client. A product has them among its own proposals.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeLessonsBelow(Builder $query, PerimeterData $perimeter): Builder
    {
        return $this->scopeBelowForReview($query, $perimeter, isLesson: true);
    }

    /**
     * Review changes, native lesson drafts, or both for products of this parent scope.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeBelowForReview(Builder $query, PerimeterData $perimeter, ?bool $isLesson = null): Builder
    {
        return app(LessonReviewScopeService::class)->restrictProductReview(
            app(BrainPerimeterQueryService::class)->restrict($query, $perimeter), $perimeter, $isLesson,
        );
    }
}
