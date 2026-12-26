<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ItemStatusEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Enums\AgentLessonEndingEnum;
use App\Enums\AgentLessonOutcomeEnum;
use App\Models\AgentLesson;
use App\Models\Item;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Services\Authorization\SharedSourceReadService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Reads what a reviewer needs to close a lesson, and how a closed one ended. */
final readonly class AgentLessonEndingService
{
    public const int MIN_CASES = 3;

    public const int MIN_OPERATORS = 2;

    private const int MAX_LISTED_CASES = 50;

    public function __construct(
        private AgentLessonService $lessons,
        private AgentLessonCaseService $cases,
        private ItemReferenceService $references,
        private NativePublishingPolicyService $publishing,
        private SharedSourceReadService $layers,
    ) {}

    /** @return array{ending: string, ended_at: string, note: string|null, is_sole_reviewer: bool, is_closed_by_sync: bool, reference: array{title: string, href: string}|null}|null */
    public function ended(AgentLesson $lesson, PerimeterData $perimeter): ?array
    {
        $ending = DB::table('agent_lesson_endings')->useWritePdo()->where('lesson_id', $lesson->id)->first();
        if ($ending === null) {
            return null;
        }
        $item = $ending->reference_item_id === null ? null
            : $this->layers->productLayer($this->references->named($perimeter, $ending->reference_item_id), $perimeter, shouldIncludeParentPolicies: true)
                // The reference also matches stable keys. Another item must not unlock the note.
                ->whereKey($ending->reference_item_id)->first();

        return [
            'ending' => $ending->ending,
            'ended_at' => Carbon::parse($ending->ended_at, 'UTC')->format('Y-m-d\TH:i:s\Z'),
            // The note may describe the entry, so it needs the same access.
            'note' => $ending->reference_item_id === null || $item !== null ? $ending->note : null,
            'is_sole_reviewer' => $ending->ending === AgentLessonEndingEnum::PromotedToRule->value && (bool) $ending->is_sole_reviewer,
            'is_closed_by_sync' => AgentLessonService::isClosedBySync($ending),
            'reference' => $item === null ? null : ['title' => $item->title, 'href' => route('explorer.show', ['item' => $item->id], absolute: false)],
        ];
    }

    /** @return array{cases: list<array{id: string, title: string, href: string}>, better_result: array{id: string, title: string, href: string}|null, min_cases: int, needs_two_operators: bool} */
    public function options(AgentLesson $lesson, Proposal $proposal, PerimeterData $perimeter, User $reviewer): array
    {
        $caseIds = $this->cases->rows($lesson->id)->pluck('task_item_id');
        $items = Item::query()->withinPerimeter($perimeter)->whereIn('items.id', $caseIds)->get()->keyBy('id');
        $source = Source::query()->useWritePdo()->findOrFail($lesson->source_id);
        $better = Item::query()->withinPerimeter($perimeter)->whereIn('items.id', DB::table('agent_lesson_outcomes')->useWritePdo()
            ->where('lesson_id', $lesson->id)->where('outcome', AgentLessonOutcomeEnum::Helped->value)->orderByDesc('recorded_on')
            ->limit(self::MAX_LISTED_CASES)->pluck('task_item_id'))->orderByDesc('items.id')->first();
        $record = static fn (Item $item): array => [
            'id' => $item->id, 'title' => $item->title, 'href' => route('explorer.show', ['item' => $item->id], absolute: false),
        ];

        return [
            'cases' => array_values($items->sortBy(fn (Item $item): int => (int) $caseIds->search($item->id))->take(self::MAX_LISTED_CASES)->map($record)->all()),
            'better_result' => $better === null ? null : $record($better),
            'min_cases' => self::MIN_CASES,
            'needs_two_operators' => $this->publishing->hasAlternativeReviewer($reviewer, $proposal, $source, Item::query()->useWritePdo()->find($lesson->item_id), null),
        ];
    }

    /** An entry the reviewer may read. A lesson can stand for neither a rule, a correction nor a case. */
    public function entry(PerimeterData $perimeter, string $reference): ?Item
    {
        $item = $this->references->named($perimeter, $reference)->first();

        return $item === null || $item->status !== ItemStatusEnum::Active || AgentLessonService::isReservedPath($item->path) ? null : $item;
    }

    /** A rule or decision that governs the lesson's product now, a parent's included. */
    public function governingRule(PerimeterData $perimeter, AgentLesson $lesson, string $reference): ?Item
    {
        $product = Product::query()->useWritePdo()->findOrFail($lesson->product_id);
        $items = $this->layers->productLayer($this->references->named($perimeter, $reference), $perimeter, shouldIncludeParentPolicies: true)
            ->where('status', ItemStatusEnum::Active->value)->where('trust_level', TrustLevelEnum::Authoritative->value)
            ->whereIn('source_id', Source::query()->where('trust_level', TrustLevelEnum::Authoritative->value)->select('id'));
        ProductPolicyScopeService::policies($items);
        ProductPolicyScopeService::matchProduct($items, $product);
        $item = $items->first();
        if ($item === null || AgentLessonService::isReservedPath($item->path)
            || ! SectionRetrievalService::canGovern($item, TrustLevelEnum::Authoritative->value, now(), $product->id)) {
            return null;
        }
        // Agents under a freeze do not get a newer rule yet, so nothing may replace the lesson.
        if (app(IndexedContractService::class)->isFrozen($perimeter)) {
            return null;
        }
        $isOverridden = array_any(app(IndexedContractService::class)->resolveForView($perimeter, $product->id),
            static fn (array $entry): bool => $entry['id'] === $item->id && $entry['overridden_for_product'] === true);

        return $isOverridden ? null : $item;
    }

    /** Endings need the same opt-in as capture. Suspension stays available without it. */
    public function isEnabled(AgentLesson $lesson): bool
    {
        return $this->lessons->isEnabled($lesson->organisation_id, $lesson->product_id, AgentLessonService::CAPTURE_ENABLED);
    }
}
