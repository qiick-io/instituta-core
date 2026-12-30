<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Data\IdempotencyKeyData;
use App\Data\ReportGapData;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\GapReportStatusEnum;
use App\Exceptions\ContractException;
use App\Models\AgentLesson;
use App\Models\ApiKey;
use App\Models\GapReport;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\User;
use App\Notifications\GapReportedNotification;
use App\Services\ActivityEventLoggerService;
use App\Services\AgentLessonCaseService;
use App\Services\AgentLessonEndingService;
use App\Services\AgentLessonService;
use App\Services\ContractAuditService;
use App\Services\CredentialLockService;
use App\Services\IdempotencyKeyService;
use App\Services\ItemReferenceService;
use App\Services\Mcp\McpActingCredentialService;
use App\Services\NotifyOrganisationUsersService;
use App\Services\PerimeterScopeColumnsService;
use App\Services\ProposalContentScreeningService;
use App\Services\ProposalTextScanService;
use Illuminate\Support\Facades\DB;

/**
 * Files a gap report (#229). Open to any key that can read, guests included: a report changes
 * nothing in the brain. Related items must be inside the reporter's perimeter, so a report never
 * reveals or names what the reporter cannot read.
 */
final readonly class ReportGapAction
{
    private const int REPORTS_PER_HOUR = 10;

    private const int REPORT_WINDOW_SECONDS = 3600;

    public function __construct(
        private ContractAuditService $audit = new ContractAuditService,
        private ActivityEventLoggerService $activity = new ActivityEventLoggerService,
        private PerimeterScopeColumnsService $scopeColumns = new PerimeterScopeColumnsService,
        private NotifyOrganisationUsersService $notifier = new NotifyOrganisationUsersService,
        private ProposalContentScreeningService $screening = new ProposalContentScreeningService,
    ) {}

    /**
     * Notifies the organisation's users (queued) and writes an activity entry. The report, its
     * Idempotency-Key, the audit row and the activity entry commit together, so a failure leaves
     * nothing a retry could duplicate (#379).
     *
     * @param  User|null  $actor  The signed-in reporter, when there is no API key.
     *
     * @throws ContractException When the text quotes a credential, a related item is not in the perimeter, or the perimeter has no organisation.
     */
    public function execute(PerimeterData $perimeter, ?ApiKey $apiKey, ReportGapData $payload, string $surface, ?IdempotencyKeyData $idempotency = null, ?User $actor = null): GapReport
    {
        [$organisationId, $companyId, $productId] = $this->scopeColumns->columnsFor($perimeter);

        if ($organisationId === null || $organisationId === '') {
            throw new ContractException(ContractErrorCodeEnum::OutOfPerimeter, 'A gap report needs a resolvable organisation scope.');
        }

        // An agent can paste the error it was working on, and every owner of the scope reads the report.
        $this->screening->assertNoInlineCredentials([$payload->summary, (string) $payload->question, ...array_column($payload->related, 'item'), ...array_map(strval(...), array_column($payload->related, 'anchor'))]);
        $scan = app(ProposalTextScanService::class);
        $question = str_replace(["\r\n", "\r"], "\n", $payload->question ?? '');
        if (str_contains($payload->summary, "\n") || $scan->hasHidden($payload->summary) || $scan->hasHidden($question)) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Provide a one-line summary and remove hidden characters from the report.');
        }

        if ($surface !== 'mcp') {
            app(McpActingCredentialService::class)->hitLimit('instituta:gap-report:'.$perimeter->principalId, self::REPORTS_PER_HOUR,
                'This reporter has reached the gap report limit.', self::REPORT_WINDOW_SECONDS);
        }

        $related = array_map(fn (array $entry, int $index): array => $this->relatedEntry($perimeter, $entry['item'], $entry['anchor'], $index), $payload->related, array_keys($payload->related));
        $apiKey?->loadMissing('principal.user');
        $causer = $actor ?? $apiKey?->principal?->user;

        $gapReport = DB::transaction(function () use ($perimeter, $apiKey, $payload, $surface, $idempotency, $organisationId, $companyId, $productId, $related, $causer): GapReport {
            $binding = app(IdempotencyKeyService::class)->bindable($apiKey, $idempotency);
            if ($binding === null) {
                app(CredentialLockService::class)->share($perimeter->principalId, $apiKey?->id);
            }

            $this->assertLessonCitations($perimeter, $organisationId, $related);

            $gapReport = GapReport::query()->create([
                'organisation_id' => $organisationId,
                'company_id' => $companyId,
                'product_id' => $productId,
                'scope_type' => $perimeter->scopeType,
                'scope_id' => $perimeter->scopeId,
                'kind' => $payload->kind,
                'status' => GapReportStatusEnum::Open,
                'summary' => $payload->summary,
                'question' => $payload->question,
                'related' => $related === [] ? null : $related,
                'reported_by_principal_id' => $perimeter->principalId,
                'api_key_id' => $apiKey?->id,
                'idempotency_key' => $binding?->key,
                'idempotency_fingerprint' => $binding?->fingerprint,
            ]);

            $this->audit->record($surface === 'mcp' ? 'instituta_feedback' : 'POST /gaps', $perimeter, $apiKey, array_column($related, 'item'));

            $this->activity->gapReport('reported', $gapReport, $causer instanceof User ? $causer : null, [
                'organisation_id' => $organisationId,
                'gap_report_id' => $gapReport->id,
                'api_key_id' => $apiKey?->id,
                'kind' => $payload->kind->value,
            ]);

            return $gapReport;
        }, attempts: 3);

        // After commit and failure-isolated: a lost notice must not turn a stored report into an error.
        rescue(fn () => $this->notifier->notifyAboutGap($gapReport, new GapReportedNotification($gapReport)));

        return $gapReport;
    }

    /**
     * A new report can cite a published, open lesson, next to the rule or entry it is about. Any
     * other lesson gets the answer of an item that does not exist.
     *
     * @param  list<array{item: string, stable_key: string, path: string, title: string, anchor: string|null}>  $related
     */
    private function assertLessonCitations(PerimeterData $perimeter, string $organisationId, array $related): void
    {
        if (! array_any($related, static fn (array $entry): bool => AgentLessonService::isReservedPath($entry['path']))) {
            return;
        }

        // Endings and withdrawals hold this row exclusively. The locking reads after it see what they
        // committed, even when an earlier read of this transaction fixed an older snapshot.
        Organisation::query()->sharedLock()->findOrFail($organisationId, ['id']);
        $itemIds = array_column($related, 'item');
        $live = Item::query()->useWritePdo()->whereIn('id', $itemIds)->orderBy('id')->sharedLock()->pluck('id');
        $open = AgentLesson::query()->useWritePdo()->whereIn('item_id', $itemIds)->orderBy('id')->sharedLock()->pluck('item_id', 'id');
        $ended = DB::table('agent_lesson_endings')->whereIn('lesson_id', $open->keys())->sharedLock()->get()
            ->filter(static fn (\stdClass $ending): bool => app(AgentLessonService::class)->endsFor($ending, $perimeter))->pluck('lesson_id');
        $open = $open->except($ended->all());
        foreach ($related as $index => ['item' => $itemId, 'path' => $path]) {
            $isClosed = AgentLessonService::isReservedPath($path) && ! $open->contains($itemId)
                && AgentLesson::query()->useWritePdo()->where('item_id', $itemId)->exists();
            if (! $live->contains($itemId) || $isClosed || ! $this->isCitable($perimeter, $itemId)) {
                throw $this->unavailable($index);
            }
        }
        $lessons = AgentLesson::query()->useWritePdo()->whereIn('item_id', $itemIds)->pluck('item_id');
        if ($lessons->isNotEmpty() && array_diff($itemIds, $lessons->all()) === []) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Name the rule or entry that the lesson concerns in related too.');
        }
    }

    /**
     * A stored report's related items as the perimeter sees them now: a replayed answer (#379)
     * never shows an item the key can no longer read.
     *
     * @return list<array{item: string, stable_key: string, path: string, title: string, anchor: string|null}>
     *
     * @throws ContractException When a related item (or its anchor) has left the perimeter.
     */
    public function currentRelated(PerimeterData $perimeter, GapReport $gapReport): array
    {
        return array_map(
            fn (array $entry, int $index): array => $this->entryFor(
                $perimeter,
                Item::query()->withinPerimeter($perimeter)->whereKey($entry['item'])->first(),
                $entry['anchor'],
                $index,
            ),
            $gapReport->related ?? [],
            array_keys($gapReport->related ?? []),
        );
    }

    /**
     * @return array{item: string, stable_key: string, path: string, title: string, anchor: string|null}
     *
     * @throws ContractException When the item (or its anchor) is not in the perimeter.
     */
    private function relatedEntry(PerimeterData $perimeter, string $itemReference, ?string $anchor, int $index): array
    {
        $item = app(ItemReferenceService::class)->named($perimeter, $itemReference)->first();

        // Refuse a closed lesson here, in turn with missing items, so the order of errors tells nothing.
        return $this->entryFor($perimeter, $item !== null && $this->isCitable($perimeter, $item->id) ? $item : null, $anchor, $index);
    }

    /** Any ordinary item, or a published, open and readable lesson of a product with capture on. */
    private function isCitable(PerimeterData $perimeter, string $itemId): bool
    {
        $cases = app(AgentLessonCaseService::class);
        $lesson = AgentLesson::query()->useWritePdo()->where('item_id', $itemId)->first();

        return $lesson === null ? $cases->hiddenItemIds($perimeter, [$itemId]) === []
            : app(AgentLessonEndingService::class)->isEnabled($lesson) && $cases->published($perimeter, $lesson->product_id, $lesson->id) !== null;
    }

    /**
     * @return array{item: string, stable_key: string, path: string, title: string, anchor: string|null}
     *
     * @throws ContractException When the item (or its anchor) is not in the perimeter.
     */
    private function entryFor(PerimeterData $perimeter, ?Item $item, ?string $anchor, int $index): array
    {
        // A lesson is cited by its own anchor, which its citation shell does not store as a section.
        $isLesson = $item !== null && $anchor === AgentLessonService::ANCHOR && AgentLessonService::isReservedPath($item->path);
        if ($item === null || app(AgentLessonCaseService::class)->hiddenItemIds($perimeter, [$item->id]) !== [] || ($anchor !== null && ! $isLesson && ! $item->sections()->where('anchor', $anchor)->exists())) {
            throw $this->unavailable($index);
        }

        return ['item' => $item->id, 'stable_key' => $item->stable_key, 'path' => $item->path, 'title' => $item->title, 'anchor' => $anchor];
    }

    /** Names the position, never what the caller sent: that text can hold a secret. */
    private function unavailable(int $index): ContractException
    {
        return new ContractException(ContractErrorCodeEnum::NotFound, 'A related item or section is not in your perimeter: related.'.$index.'.');
    }
}
