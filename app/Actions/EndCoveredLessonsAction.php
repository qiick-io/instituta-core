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
use App\Services\AgentLessonReadinessService;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\BrainRequestScopeService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Closes the lessons that a synced rule names in its front matter. The person who merged the rule in
 * its repository approved this. The ending says only that the rule covers the lesson: no person verified a
 * better result, so none is stored. Readers who cannot read the rule keep the lesson (AgentLessonService::endsFor).
 */
final readonly class EndCoveredLessonsAction
{
    /** The front matter key that holds one lesson ID, or a list of them. */
    public const string MARKER = 'lesson_ending';

    public function __construct(
        private AgentLessonReadinessService $readiness,
        private AgentLessonEndingService $endings,
        private BrainRequestScopeService $scopes,
        private BrainPerimeterActorResolverService $actors,
        private ActivityEventLoggerService $audit,
    ) {}

    /** Call it after a sync has published, outside its transactions. Returns how many lessons it closed. */
    public function execute(string $sourceId): int
    {
        $source = Source::query()->useWritePdo()->find($sourceId);
        if ($source === null || ! in_array($source->provider, [SourceProviderEnum::Github, SourceProviderEnum::Git], true) || $source->trust_level !== TrustLevelEnum::Authoritative) {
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
            $ruleId = $user === null || $perimeter === null ? null
                : $this->actors->forRecipient($user, fn (): ?string => $this->coveringRule($perimeter, $user, $lesson, $ruleIds));
            if ($ruleId === null) {
                continue;
            }

            DB::table('agent_lesson_endings')->insert([
                'lesson_id' => $lesson->id, 'ending' => AgentLessonEndingEnum::PromotedToRule->value,
                'reference_item_id' => $ruleId, 'is_sole_reviewer' => false, 'ended_at' => now('UTC'),
            ]);
            $event = 'lesson.'.AgentLessonEndingEnum::PromotedToRule->value;
            // No causer: nobody closed it in Instituta.
            $this->audit->logDurably('brain', $event, $event, null, [
                'organisation_id' => $lesson->organisation_id,
                'product_id' => $lesson->product_id,
                'lesson_id' => $lesson->id,
                'revision_id' => $lesson->native_revision_id,
                'reference_item_id' => $ruleId,
                'channel' => 'source_sync',
            ], Proposal::query()->useWritePdo()->findOrFail($lesson->proposal_id));

            return true;
        }

        return false;
    }

    /**
     * The first of these rules that governs the product of a ready lesson, as someone who could close it sees both.
     *
     * @param  list<string>  $ruleIds
     */
    private function coveringRule(PerimeterData $perimeter, User $user, AgentLesson $lesson, array $ruleIds): ?string
    {
        return $this->readiness->ready($perimeter, $user, [$lesson->id]) === [] ? null
            : array_find($ruleIds, fn (string $ruleId): bool => $this->endings->governingRule($perimeter, $lesson, $ruleId)?->id === $ruleId);
    }
}
