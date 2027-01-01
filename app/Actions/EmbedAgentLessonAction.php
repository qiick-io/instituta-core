<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Enums\ItemStatusEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Data\AgentLessonData;
use App\Enums\SourceProviderEnum;
use App\Models\AgentLesson;
use App\Models\EmbeddingVersion;
use App\Models\Item;
use App\Models\ItemRevision;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Proposal;
use App\Models\Source;
use App\Services\AgentLessonEvidenceService;
use App\Services\AgentLessonService;
use App\Services\BrainEmbeddingService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Projects the reviewed situation and takeaway into the shared vector store. */
final readonly class EmbedAgentLessonAction
{
    private const string ANCHOR = 'lesson-vector';

    private const int PROVIDER_TIMEOUT_SECONDS = 15;

    private const int LOCK_SECONDS = 120;

    public function __construct(
        private AgentLessonService $lessons,
        private AgentLessonEvidenceService $evidence,
        private BrainEmbeddingService $embeddings,
    ) {}

    public static function isEnabled(): bool
    {
        return self::cosineFloor() !== null;
    }

    public static function cosineFloor(): ?float
    {
        $floor = config('ai.embeddings.lesson_cosine_floor');

        return config('ai.embeddings.lesson_recall_enabled') && is_numeric($floor) && (float) $floor > 0.0 && (float) $floor <= 1.0 ? (float) $floor : null;
    }

    /** Hash the exact reviewed input and revision. Re-approving those same bytes can reuse the vector. */
    public static function payloadHash(AgentLesson $lesson): string
    {
        return hash('sha256', $lesson->native_revision_id."\n".self::payload($lesson));
    }

    /**
     * Serialize work for a lesson revision and model across the backfill and queue. The provider
     * call stays outside the database transaction, and only the still-current review can commit it.
     *
     * @return array{requests: int, input_tokens: int, stored: int, failures: int}
     */
    public function execute(string $lessonId, string $revisionId, ?EmbeddingVersion $model = null): array
    {
        $result = ['requests' => 0, 'input_tokens' => 0, 'stored' => 0, 'failures' => 0];
        if (! self::isEnabled()) {
            return $result;
        }

        $model ??= $this->embeddings->activeModel();
        $lock = Cache::lock("lesson-embedding:{$revisionId}:{$model->id}", self::LOCK_SECONDS);
        if (! $lock->get()) {
            return $result;
        }

        try {
            $lesson = $this->approvedLesson($lessonId, $revisionId);
            if ($lesson === null) {
                return $result;
            }

            $hash = self::payloadHash($lesson);
            if (ItemSection::lessonVectorRows()->useWritePdo()->where('lesson_revision_id', $revisionId)
                ->whereHas('embeddings', fn ($query) => $query->where('embedding_model_id', $model->id)->where('content_hash', $hash))->exists()) {
                return $result;
            }

            $result['requests'] = 1;
            $embedding = $this->embeddings->generateVector(self::payload($lesson), $model, self::PROVIDER_TIMEOUT_SECONDS);
            if ($embedding === null) {
                $result['failures'] = 1;

                return $result;
            }

            $result['input_tokens'] = $embedding['input_tokens'];
            $result['stored'] = (int) DB::transaction(function () use ($lesson, $revisionId, $model, $hash, $embedding): bool {
                Organisation::query()->lockForUpdate()->findOrFail($lesson->organisation_id);
                $current = $this->approvedLesson($lesson->id, $revisionId);
                if ($current === null || $current->approval_fingerprint !== $lesson->approval_fingerprint || self::payloadHash($current) !== $hash) {
                    return false;
                }

                $item = Item::query()->lockForUpdate()->findOrFail($lesson->item_id);
                $section = ItemSection::lessonVectorRows()->where('lesson_revision_id', $revisionId)->first() ?? new ItemSection;
                $section->forceFill([
                    'lesson_revision_id' => $revisionId, 'agent_lesson_id' => $lesson->id, 'item_id' => $item->id, 'organisation_id' => $item->organisation_id,
                    'company_id' => $item->company_id, 'product_id' => $item->product_id,
                    'anchor' => self::ANCHOR, 'heading' => '', 'body' => '', 'position' => 0, 'level' => 1,
                ])->save();
                $section->embeddings()->updateOrCreate(['embedding_model_id' => $model->id], [
                    'vector' => $embedding['vector'], 'content_hash' => $hash, 'embedded_at' => now(),
                ]);

                return true;
            }, attempts: 3);

            return $result;
        } catch (Throwable $exception) {
            // Provider and database errors can contain requests or vector bindings.
            Log::warning('brain.lesson_embedding_failed', ['exception_type' => $exception::class, 'model' => $model->name, 'version' => $model->version]);

            return [...$result, 'failures' => 1];
        } finally {
            $lock->release();
        }
    }

    private function approvedLesson(string $lessonId, string $revisionId): ?AgentLesson
    {
        $lesson = AgentLesson::query()->useWritePdo()->where('native_revision_id', $revisionId)->whereNull('suspended_at')
            ->whereNotNull('approval_fingerprint')->where('expires_at', '>', now('UTC'))->find($lessonId);
        if ($lesson === null || $lesson->item_id === null || $lesson->evidence === null
            || $this->lessons->isEnded($lesson) || $this->lessons->isOriginGone($lesson)
            || ! $this->lessons->isEnabled($lesson->organisation_id, $lesson->product_id, AgentLessonService::RECALL_ENABLED)) {
            return null;
        }

        $proposal = Proposal::query()->useWritePdo()->find($lesson->proposal_id);
        $revision = ItemRevision::query()->useWritePdo()->whereNull('withdrawn_at')->whereNull('personal_data_consent_id')
            ->where('organisation_id', $lesson->organisation_id)->where('source_id', $lesson->source_id)
            ->where('item_id', $lesson->item_id)->where('product_id', $lesson->product_id)->where('binding_generation', 0)->find($revisionId);
        if ($proposal === null || ! $lesson->isPublishedBy($proposal) || $revision === null
            || ! Source::query()->useWritePdo()->whereKey($lesson->source_id)->whereNull('scope_rewrite_id')
                ->where('organisation_id', $lesson->organisation_id)->where('product_id', $lesson->product_id)
                ->where('scope_type', ScopeTypeEnum::Product)->where('provider', SourceProviderEnum::Native)->exists()
            || ! Item::query()->useWritePdo()->whereKey($lesson->item_id)->whereNull('personal_data_consent_id')
                ->where('organisation_id', $lesson->organisation_id)->where('product_id', $lesson->product_id)->where('source_id', $lesson->source_id)
                ->where('stable_key', $lesson->id)->where('path', AgentLessonService::path($lesson->id))
                ->where('trust_level', TrustLevelEnum::Untrusted)->where('status', ItemStatusEnum::Active)
                ->where('revision_generation', $revision->getRawOriginal('revision_generation'))
                ->where('content_hash', $revision->metadata['item']['content_hash'] ?? null)->exists()) {
            return null;
        }

        return mb_strlen($lesson->situation) <= AgentLessonData::MAX_CHARACTERS && mb_strlen($lesson->takeaway) <= AgentLessonData::MAX_CHARACTERS
            && $this->lessons->hasLiveApproval($lesson, $this->lessons->policyFingerprints($lesson))
            && $this->lessons->isSafeForRecall($lesson)
            && $this->evidence->validSetKeys([$lesson->evidence], $lesson->organisation_id) !== []
            && $this->lessons->withValidApprovalCases(collect([$lesson]))->isNotEmpty()
            ? $lesson : null;
    }

    private static function payload(AgentLesson $lesson): string
    {
        return $lesson->situation."\n\n".$lesson->takeaway;
    }
}
