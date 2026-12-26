<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ItemStatusEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Enums\AgentLessonEndingEnum;
use App\Enums\SourceProviderEnum;
use App\Models\AgentLesson;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\AgentLessonEndingService;
use App\Services\AgentLessonEvidenceService;
use App\Services\AgentLessonReadinessService;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\BrainRequestScopeService;
use App\Services\NativePublishingPolicyService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Closes the lessons that a synced rule names in its front matter. The person who merged the rule in
 * its repository approved this. Every condition of a manual promotion still applies, checked with the
 * access of someone who could close the lesson by hand.
 */
final readonly class EndCoveredLessonsAction
{
    /** The front matter key that holds one lesson ID, or a list of them. */
    public const string MARKER = 'lesson_ending';

    public function __construct(
        private AgentLessonReadinessService $readiness,
        private AgentLessonEndingService $endings,
        private AgentLessonEvidenceService $evidence,
        private NativePublishingPolicyService $publishing,
        private BrainRequestScopeService $scopes,
        private BrainPerimeterActorResolverService $actors,
        private ActivityEventLoggerService $audit,
    ) {}

    /** Call it after a sync has published, outside its transactions. Returns how many lessons it closed. */
    public function execute(string $sourceId): int
    {
        $source = Source::query()->useWritePdo()->find($sourceId);
        if ($source === null || $source->provider === SourceProviderEnum::Native || $source->trust_level !== TrustLevelEnum::Authoritative) {
            return 0;
        }

        $ruleIds = [];
        // Agents never receive a rule with personal data, so it cannot take over from a lesson.
        $rules = Item::query()->useWritePdo()->where('source_id', $source->id)->where('type', 'rule')->where('status', ItemStatusEnum::Active->value)
            ->where('trust_level', TrustLevelEnum::Authoritative->value)->whereNull('personal_data_consent_id')
            ->whereNotNull('frontmatter->'.self::MARKER)->orderBy('id')->get(['id', 'frontmatter']);
        foreach ($rules as $rule) {
            foreach (Arr::wrap($rule->frontmatter[self::MARKER] ?? null) as $lessonId) {
                if (is_string($lessonId) && Str::isUuid($lessonId)) {
                    $ruleIds[strtolower($lessonId)][] = $rule->id;
                }
            }
        }
        if ($ruleIds === []) {
            return 0;
        }

        $lessonIds = AgentLesson::query()->useWritePdo()->whereKey(array_keys($ruleIds))->where('organisation_id', $source->organisation_id)
            ->whereNotIn('id', DB::table('agent_lesson_endings')->select('lesson_id'))->orderBy('id')->pluck('id');

        return $lessonIds->filter(fn (string $lessonId): bool => DB::transaction(fn (): bool => $this->close($source->organisation_id, $lessonId, $ruleIds[$lessonId]), attempts: 3))->count();
    }

    /** @param list<string> $ruleIds */
    private function close(string $organisationId, string $lessonId, array $ruleIds): bool
    {
        // The lock that deliveries, outcome reports and manual endings take.
        Organisation::query()->lockForUpdate()->findOrFail($organisationId);
        $lesson = AgentLesson::query()->useWritePdo()->find($lessonId);
        if ($lesson === null) {
            return false;
        }

        $people = Principal::query()->useWritePdo()->active()->where('organisation_id', $organisationId)->where('type', Principal::HUMAN_TYPE)
            ->whereHas('user', static fn ($user) => $user->where('is_active', true))->with('user')->lazyById();
        foreach ($people as $principal) {
            $user = $principal->user;
            $perimeter = $this->scopes->forScope($principal, ScopeTypeEnum::Product, $lesson->product_id);
            $promotion = $user === null || $perimeter === null ? null
                : $this->actors->forRecipient($user, fn (): ?array => $this->promotion($perimeter, $user, $lesson, $ruleIds));
            if ($promotion === null) {
                continue;
            }

            DB::table('agent_lesson_endings')->insert([
                'lesson_id' => $lesson->id, 'ending' => AgentLessonEndingEnum::PromotedToRule->value, ...$promotion, 'ended_at' => now('UTC'),
            ]);
            $event = 'lesson.'.AgentLessonEndingEnum::PromotedToRule->value;
            // No causer: nobody closed it in Instituta.
            $this->audit->logDurably('brain', $event, $event, null, [
                'organisation_id' => $lesson->organisation_id,
                'product_id' => $lesson->product_id,
                'lesson_id' => $lesson->id,
                'revision_id' => $lesson->native_revision_id,
                'reference_item_id' => $promotion['reference_item_id'],
                'is_sole_reviewer' => $promotion['is_sole_reviewer'],
                'channel' => 'source_sync',
            ], Proposal::query()->useWritePdo()->findOrFail($lesson->proposal_id));

            return true;
        }

        return false;
    }

    /**
     * What a manual ending would store, or null when this person could not close the lesson with one of these rules.
     *
     * @param  list<string>  $ruleIds
     * @return array{reference_item_id: string, case_item_ids: string, improvement: string, is_sole_reviewer: bool}|null
     */
    private function promotion(PerimeterData $perimeter, User $user, AgentLesson $lesson, array $ruleIds): ?array
    {
        $ready = $this->readiness->ready($perimeter, $user, [$lesson->id])[$lesson->proposal_id] ?? null;
        $item = Item::query()->useWritePdo()->find($lesson->item_id);
        if ($ready === null || $item === null) {
            return null;
        }

        // A rule that fewer people can read than the lesson would leave the others without either.
        $levels = [$item->visibility, ...$item->visibility->widerLevels()];
        $rule = null;
        foreach ($ruleIds as $ruleId) {
            $candidate = $this->endings->governingRule($perimeter, $lesson, $ruleId);
            if ($candidate !== null && $candidate->id === $ruleId && in_array($candidate->visibility, $levels, true)) {
                $rule = $candidate;
                break;
            }
        }
        if ($rule === null) {
            return null;
        }

        foreach (Item::query()->withinPerimeter($perimeter)->whereIn('items.id', array_column($ready['better_results'], 'item_id'))->orderByDesc('items.id')->get() as $better) {
            $pin = $this->evidence->pin($better, $perimeter);
            if ($pin !== null) {
                return [
                    'reference_item_id' => $rule->id,
                    'case_item_ids' => json_encode(array_column($ready['cases'], 'item_id'), JSON_THROW_ON_ERROR),
                    'improvement' => json_encode($pin, JSON_THROW_ON_ERROR),
                    'is_sole_reviewer' => ! $this->publishing->hasAlternativeReviewer($user, Proposal::query()->useWritePdo()->findOrFail($lesson->proposal_id),
                        Source::query()->useWritePdo()->findOrFail($lesson->source_id), $item, null),
                ];
            }
        }

        return null;
    }
}
