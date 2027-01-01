<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\EmbedAgentLessonAction;
use App\Actions\RecordAgentLessonDeliveryAction;
use App\Brain\Data\PerimeterData;
use App\Brain\Data\SearchQueryData;
use App\Brain\Enums\ItemStatusEnum;
use App\Brain\Enums\RuleSeverityEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Brain\Scanners\HiddenMarkupScanner;
use App\Brain\Support\TokenEstimator;
use App\Contracts\SearchIndexContract;
use App\Data\AgentLessonRecallData;
use App\Data\BrainCallUsageData;
use App\Data\ProductPolicyRankingData;
use App\Data\QueryEmbeddingData;
use App\Data\RuleExportRequestData;
use App\Data\VaultReadData;
use App\Enums\AgentLessonRecallReasonEnum;
use App\Enums\BrainResultKindEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ItemChangeKindEnum;
use App\Enums\SourceProviderEnum;
use App\Exceptions\ContractException;
use App\Exceptions\McpDatabaseTimeoutException;
use App\Exceptions\VaultReadRetryException;
use App\Models\AgentLesson;
use App\Models\ApiKey;
use App\Models\Company;
use App\Models\ContextFreeze;
use App\Models\ContractCall;
use App\Models\Item;
use App\Models\ItemAlias;
use App\Models\ItemChange;
use App\Models\ItemLink;
use App\Models\ItemRevision;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\Source;
use App\Models\StructuredTable;
use App\Models\VaultVersion;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use App\Services\Authorization\SharedSourceReadService;
use App\Services\Mcp\McpCredentialGuidanceService;
use App\Services\Mcp\McpDatabaseBudgetService;
use App\Services\Mcp\McpReadResponseService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as ModelCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Enumerable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PDOException;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Throwable;

/**
 * Database-backed contract operations for HTTP MCP / REST (perimeter first).
 *
 * @phpstan-import-type SearchHit from SearchIndexContract
 */
final class IndexedContractService
{
    /**
     * The most sections one getSections call reads (#225).
     */
    public const int MAX_REQUESTED_SECTIONS = 20;

    /** The most hits one search returns; a larger requested limit is clamped. */
    public const int MAX_SEARCH_HITS = 50;

    private const int MAX_ANCHOR_HINTS = 30;

    private const int EXACT_POLICY_PAGE_SIZE = 100;

    private const int MYSQL_SERVER_GONE_AWAY = 2006;

    /**
     * The context pack's token budget (#224): default, floor and ceiling.
     */
    public const int CONTEXT_DEFAULT_BUDGET = 4000;

    public const int CONTEXT_MIN_BUDGET = 500;

    public const int CONTEXT_MAX_BUDGET = 16000;

    /**
     * How many search hits the context pack considers before the budget decides.
     */
    private const int CONTEXT_CANDIDATE_HITS = 30;

    private const int CONTEXT_TRACKED_OMISSIONS = 100;

    private const int CONTEXT_OMISSION_CACHE_SECONDS = 900;

    private const int CONTEXT_OMISSION_CACHE_LIMIT = 16;

    private const int CONTEXT_OMISSION_LOCK_SECONDS = 30;

    private const int CONTEXT_CURSOR_TOKENS = 20;

    public const int CONTEXT_RETRIEVAL_MAX_TOKENS = 1500;

    private const float CONTEXT_MIN_RELEVANCE_RATIO = 0.50;

    private const int CONTEXT_MIN_CODING_TOPIC_MATCHES = 2;

    private const float CONTEXT_CODING_TOPIC_BONUS = 1.0;

    /**
     * Rules are ranked among themselves, where words are rarer or more common than in the whole
     * brain, so this only keeps out rules that share incidental words with the task.
     */
    private const float CONTEXT_RULE_FLOOR_RATIO = 0.30;

    private const int CONTEXT_UNSCOPED_SECTION_LIMIT = 5;

    /** Leave room for sections. The rules past the limit are listed as omitted. */
    private const int CONTEXT_RULE_LIMIT = 5;

    /** Internal pack key with the governing items that matched the task strictly. Removed before it leaves the server. */
    public const string ACTION_CHECK_MATCHES = '_strict_matches';

    private const string RULE_CANDIDATE_SQL = 'trust_level = ? and severity is not null and (area = ? or type = ?)';

    private const array RULE_CANDIDATE_BINDINGS = [TrustLevelEnum::Authoritative->value, 'rules', 'rule'];

    private const int CONTEXT_OMITTED_PER_KIND_LIMIT = 5;

    /** The snapshot, session and estimate fields that join the pack after it is fitted. */
    private const int CONTEXT_ENVELOPE_TOKENS = 60;

    private const string NO_RELEVANT_RESULTS = 'No relevant results found.';

    private const string LOW_RELEVANCE = 'Low relevance. Each result matches at most one query word.';

    private const string SEMANTIC_FALLBACK_MESSAGE = 'Embeddings are disabled on this install; search used keyword mode.';

    /** Keep compact supporting clauses before applying the relevance cutoff. */
    private const int CONTEXT_MIN_SECTION_TOKENS = 250;

    private const int GRAPH_BATCH_SIZE = 100;

    private const int CHANGE_BATCH_SIZE = 256;

    private const int MAX_CHANGE_BATCHES = 4;

    // Leave time for the response audit and the MCP database guard.
    private const int CHANGE_BATCH_WINDOW_NANOSECONDS = 2_000_000_000;

    private const string CHANGE_RESUME_PREFIX = 'changes.';

    public const int MAX_CHANGE_CURSOR_LENGTH = 512;

    public function __construct(
        private readonly ContractAuditService $audit = new ContractAuditService,
        private readonly ?SearchIndexContract $search = null,
    ) {}

    private function searchDriver(): SearchIndexContract
    {
        return $this->search ?? app(SearchIndexContract::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function scopes(PerimeterData $perimeter, ?ApiKey $apiKey, string $operation = 'instituta_scopes'): array
    {
        $payload = [
            'principal' => [
                'id' => $perimeter->principalId,
                'type' => $perimeter->principalType->value,
            ],
            'perimeter' => $perimeter->toArray(),
            'scopes' => [array_diff_key($perimeter->toArray(), ['principal_id' => true, 'principal_type' => true])],
            'sources' => app(BrainSourcesService::class)->contractState($perimeter),
            'products' => app(BrainResolvedService::class)->products($perimeter),
            ...$this->freezeMeta($this->activeFreeze($perimeter)),
        ];

        $this->audit->recordRead($operation, $perimeter, $apiKey);

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    public function list(
        PerimeterData $perimeter,
        ?ApiKey $apiKey,
        ?string $area = null,
        ?string $type = null,
        ?string $cursor = null,
        int $limit = 25,
        ?VaultVersion $snapshot = null,
        ?ItemStatusEnum $status = null,
        ?string $tag = null,
    ): array {
        return $this->readConsistently($perimeter, $snapshot, function (VaultReadData $read) use ($perimeter, $apiKey, $area, $type, $cursor, $limit, $status, $tag): array {
            $limit = max(1, min(100, $limit));

            $itemKey = $read->usesLiveIndex() ? 'id' : 'item_id';
            $query = $this->itemsQuery($perimeter, $read)->orderBy($itemKey);

            if ($area !== null && $area !== '') {
                $query->where('area', $area);
            }
            if ($type !== null && $type !== '') {
                $query->where('type', $type);
            }
            if ($status !== null) {
                $query->where('status', $status->value);
            }
            $this->onlyTagged($query, $tag, $read, $perimeter);
            if ($cursor !== null && $cursor !== '') {
                $query->where($itemKey, '>', $cursor);
            }

            $items = $query->limit($limit + 1)->get()->map($this->readItem(...));
            $hasMore = $items->count() > $limit;
            $page = $items->take($limit);
            $summaries = $page->map($this->summary(...))->values()->all();

            /** @var list<string> $itemIds */
            $itemIds = array_values($page->pluck('id')->all());

            $this->audit->recordRead(
                'instituta_list',
                $perimeter,
                $apiKey,
                $itemIds,
            );

            return [
                'items' => $summaries,
                'next_cursor' => $hasMore ? $page->last()?->id : null,
                ...$this->freezeMeta($read->freeze),
            ];
        });
    }

    /**
     * shortcut: a pinned read filters by the tags the item has now, add a tags column to revisions when callers need the tags of that time.
     * Those tags count only while the reader may see the current item.
     *
     * @param  Builder<Item>|Builder<ItemRevision>  $items
     */
    private function onlyTagged(Builder $items, ?string $tag, VaultReadData $read, PerimeterData $perimeter): void
    {
        $tag = ltrim($tag ?? '', '#');

        if ($tag === '') {
            return;
        }

        $column = 'frontmatter->'.Item::TAGS_KEY;
        if ($read->usesLiveIndex()) {
            $items->whereJsonContains($column, $tag);
        } else {
            $items->whereIn('item_id', Item::query()->withinPerimeter($perimeter)->whereJsonContains($column, $tag)->select('id'));
        }
    }

    /**
     * Return a bounded, reproducible index for one skill. Current trust and access
     * govern discovery even when the skill points at a frozen revision.
     *
     * @return list<array{title: string, uri: string}>
     */
    public function skillReferences(PerimeterData $perimeter, ApiKey $apiKey, string $area): array
    {
        return $this->readConsistently($perimeter, null, function (VaultReadData $read) use ($perimeter, $apiKey, $area): array {
            $items = $this->itemsQuery($perimeter, $read)
                ->where('area', $area)
                ->where('status', ItemStatusEnum::Active)
                ->where('trust_level', TrustLevelEnum::Authoritative)
                ->whereIn('source_id', Source::query()->where('trust_level', TrustLevelEnum::Authoritative)->select('id'))
                ->where(fn (Builder $query) => $query->whereNull('effective_date')->orWhere('effective_date', '<=', $read->snapshot->created_at ?? now()))
                ->orderBy('path')
                ->orderBy('id')
                ->limit(25)
                ->get()
                ->map($this->readItem(...));

            $references = [];
            $itemIds = [];

            foreach ($items as $item) {
                $itemIds[] = $item->id;
                $references[] = ['title' => $item->title, 'uri' => $item->citation()['uri']];
            }

            $this->audit->recordRead('skill://instituta-'.$area.'/SKILL.md', $perimeter, $apiKey, $itemIds);

            return $references;
        });
    }

    /**
     * Keyword, semantic or hybrid search (#217). Hybrid (the default) merges both when embeddings
     * are on and falls back to keyword otherwise; `mode` in the answer says what ran.
     *
     * @return array<string, mixed>
     */
    public function search(
        PerimeterData $perimeter,
        ?ApiKey $apiKey,
        string $q,
        ?string $area = null,
        int $limit = 20,
        string $mode = HybridSearchService::MODE_HYBRID,
        ?string $productId = null,
        ?VaultVersion $snapshot = null,
        ?int $embeddingTimeoutSeconds = null,
        bool $shouldValidateProduct = false,
        ?string $tag = null,
    ): array {
        $shouldValidateProduct = $shouldValidateProduct && $productId !== null;
        $productId ??= $perimeter->scopeType === ScopeTypeEnum::Product ? $perimeter->scopeId : null;

        return $this->readWithQueryEmbedding($perimeter, $snapshot, $q, $area, $productId, $mode, function (VaultReadData $read, ?QueryEmbeddingData $embedding) use ($perimeter, $apiKey, $q, $area, $limit, $mode, $productId, $shouldValidateProduct, $tag): array {
            $visibleProduct = $productId === null ? null : $this->visibleProduct($perimeter, $productId);
            if ($shouldValidateProduct && $visibleProduct === null) {
                throw new ContractException(ContractErrorCodeEnum::ValidationFailed, app(McpCredentialGuidanceService::class)->productSelector($perimeter));
            }

            $items = $this->searchItemsQuery($perimeter, $area, $productId, $read, $visibleProduct);
            $this->onlyTagged($items, $tag, $read, $perimeter);
            $policyRanking = $productId === null ? null : $this->policyRanking(
                $productId, $visibleProduct === null ? [] : ($this->resolvedEntries(
                    $perimeter, $productId, $area, false, $read, shouldResolveOnlyPolicies: true, visibleProduct: $visibleProduct,
                ) ?? []),
            );
            ['mode' => $modeUsed, 'results' => $results] = $this->searchFor($perimeter, $items, $q, $limit, $mode, $read, $embedding, $policyRanking);

            /** @var list<string> $itemIds */
            $itemIds = array_values(array_unique(array_map(
                static fn (array $hit): string => (string) $hit['id'],
                $results,
            )));

            $this->audit->recordRead('instituta_search', $perimeter, $apiKey, $itemIds, usage: new BrainCallUsageData(
                BrainCallUsageData::sectionKeys(array_map(static fn (array $hit): array => [$hit['id'], $hit['anchor']], $results)),
                VisibilityEnum::mostRestricted(array_column($results, '_visibility')),
                $visibleProduct?->id,
                isLowRelevance: $this->isLowRelevance($modeUsed, $results),
            ));

            $messages = [];
            if ($mode === HybridSearchService::MODE_SEMANTIC && $modeUsed === HybridSearchService::MODE_KEYWORD) {
                $messages[] = HybridSearchService::isSemanticAvailable() ? 'The query embedding is unavailable. Search used keyword mode.' : self::SEMANTIC_FALLBACK_MESSAGE;
            }
            $diagnostic = $this->searchMessage($modeUsed, $results);
            if ($diagnostic !== []) {
                $messages[] = $diagnostic['message'];
            }
            $message = $messages === [] ? [] : ['message' => implode(' ', $messages)];

            return [
                'mode' => $modeUsed,
                'product_id' => $productId,
                'area' => $area,
                'results' => $this->publicSearchHits($results),
                ...$message,
                ...$this->freezeMeta($read->freeze),
            ];
        }, $embeddingTimeoutSeconds);
    }

    /**
     * A ready-to-use context pack for a task in one call (#224), instead of search, outline and
     * section reads one after the other. The budget covers the serialized answer. Relevant must
     * statements and the first section can exceed it. Other material gives way, and the pack
     * identifies omissions for follow-up reads. One audit row lists every item included.
     *
     * @param  int  $reservedTokens  What the caller adds to the answer after this call.
     * @return array<string, mixed>
     *
     * @throws RuntimeException When a keyword search driver is unavailable.
     */
    public function context(
        PerimeterData $perimeter,
        ?ApiKey $apiKey,
        string $q,
        ?string $productId = null,
        ?string $area = null,
        int $budget = self::CONTEXT_DEFAULT_BUDGET,
        ?VaultVersion $snapshot = null,
        ?int $embeddingTimeoutSeconds = null,
        ?AgentLessonRecallData $lessonRecall = null,
        int $reservedTokens = 0,
        bool $isActionCheck = false,
        ?string $productInferenceText = null,
        bool $canContinueOmissions = false,
        bool $canOfferLessonIndex = false,
    ): array {
        $budget = max(self::CONTEXT_MIN_BUDGET, min(self::CONTEXT_MAX_BUDGET, $budget));
        $productId ??= $perimeter->scopeType === ScopeTypeEnum::Product ? $perimeter->scopeId : null;

        $suppliedSession = request()->attributes->get(ContractAuditService::SESSION_ATTRIBUTE);
        $recall = app(AgentLessonRecallService::class);
        // A lesson belongs to one product. A broader credential reads it with its access narrowed to that product.
        $lessonPerimeter = $lessonRecall?->productId === null ? $perimeter
            : app(PerimeterScopeColumnsService::class)->withinProduct($perimeter, $lessonRecall->productId);
        $reservedTokens += self::CONTEXT_ENVELOPE_TOKENS + ($canContinueOmissions ? self::CONTEXT_CURSOR_TOKENS : 0);
        if ($lessonRecall !== null) {
            $reservedTokens += self::responseTokens(['lessons' => [], 'lessons_reason' => AgentLessonRecallReasonEnum::ActivityFiltered->value]);
        }
        $lessonTokens = $lessonRecall !== null && $lessonPerimeter?->scopeType === ScopeTypeEnum::Product ? AgentLessonRecallService::maximumTokens($budget) : 0;
        $indexTokens = $canOfferLessonIndex && $lessonTokens > 0 ? AgentLessonIndexService::maximumTokens($budget) : 0;
        $reservedLessonTokens = max($lessonTokens, $indexTokens);
        $isCodingTask = ! $isActionCheck && ($apiKey->metadata['lesson_activity_type'] ?? $lessonRecall?->activity) === 'coding';
        $isLessonFollowUp = $snapshot !== null && is_string($suppliedSession) && $lessonRecall?->focus !== null && ! $isActionCheck;
        $canEmbedLessons = $snapshot === null && $suppliedSession === null && ! $isActionCheck && $lessonRecall !== null && $lessonRecall->focus === null
            && $apiKey !== null && $lessonPerimeter !== null && $lessonTokens > 0 && EmbedAgentLessonAction::isEnabled();
        $lessonQuery = $canEmbedLessons ? fn (): ?string => $recall->lessonQuery($lessonPerimeter, $apiKey, $lessonRecall, $q) : null;
        $buildPack = function (VaultReadData $read, ?QueryEmbeddingData $embedding, bool $isSectionEmbedding = false) use ($perimeter, $apiKey, $q, $productId, $area, $budget, $snapshot, $suppliedSession, $reservedTokens, $reservedLessonTokens, $isActionCheck, $productInferenceText, $isLessonFollowUp, $isCodingTask, $canEmbedLessons): array {
            $vault = $read->usesLiveIndex() && $read->freeze === null ? $this->snapshots()->latest($perimeter) : $read->snapshot;
            if ($isLessonFollowUp) {
                if ($vault?->id !== $snapshot->id) {
                    throw new ContractException(ContractErrorCodeEnum::SessionUnavailable, 'The governing snapshot changed. Open context again without session.');
                }

                if ($q !== '' && $apiKey !== null) {
                    $previousGuidance = $this->deliveredContextGuidance($apiKey, $suppliedSession);

                    [$payload, $usage, $omissions] = $this->contextPack(
                        $perimeter, $q, $productId, $area, $budget, $read, null, $reservedTokens + $reservedLessonTokens,
                        previousGuidance: $previousGuidance,
                    );

                    return [$payload, $vault, $usage, $omissions, null];
                }

                return [
                    $this->contextEnvelope($productId, $area, $budget) + ['context_delta' => 'lessons', ...$this->freezeMeta($read->freeze)],
                    $vault,
                    new BrainCallUsageData(null, targetProductId: $productId, resultKind: BrainResultKindEnum::Empty),
                    [],
                    null,
                ];
            }

            [$payload, $usage, $omissions] = $this->contextPack($perimeter, $q, $productId, $area, $budget, $read, $isSectionEmbedding ? $embedding : null, $reservedTokens + $reservedLessonTokens, $isActionCheck, $productInferenceText, citationVault: $vault, isCodingTask: $isCodingTask);

            $lessonEmbedding = $canEmbedLessons && $read->usesLiveIndex() && $read->freeze === null ? $embedding : null;

            return [$payload, $vault, $usage, $omissions, $lessonEmbedding];
        };
        [$payload, $vault, $usage, $omissions, $lessonEmbedding] = $isLessonFollowUp
            ? $this->readConsistently($perimeter, $snapshot, fn (VaultReadData $read): array => $buildPack($read, null))
            : $this->readWithQueryEmbedding($perimeter, $snapshot, $q, $area, $productId, $isActionCheck ? HybridSearchService::MODE_KEYWORD : HybridSearchService::MODE_HYBRID, $buildPack, $embeddingTimeoutSeconds, $lessonQuery);

        $session = $vault !== null && $snapshot?->id === $vault->id ? $suppliedSession : null;
        $activity = $apiKey->metadata['lesson_activity_type'] ?? $lessonRecall?->activity;
        if ($vault !== null) {
            $payload['snapshot'] = $vault->label;
            $shouldRememberContext = $lessonRecall !== null;
            $session = $apiKey === null ? null : ($session ?? $this->snapshots()->mint(
                $perimeter, $apiKey, $vault,
                contextProductId: $shouldRememberContext ? ($lessonRecall->productId ?? $usage->targetProductId) : null,
                contextActivity: $shouldRememberContext ? $activity : null,
            ));
            // The output schema declares session a string: omit it when the session row could not be written.
            if ($session !== null) {
                $payload['session'] = $session;
            }
        }

        // A quota refusal must come before a lesson is claimed as delivered.
        $this->audit->recordRead(
            $isActionCheck ? 'instituta_check' : 'instituta_context', $perimeter, $apiKey, array_keys($usage->sections ?? []), $payload['token_estimate'],
            $usage->forTask(
                $activity,
                $session,
                // A freeze or a newer snapshot can replace the supplied session.
                isTaskStart: $suppliedSession === null || $session !== $suppliedSession,
            ),
        );

        if ($canContinueOmissions && $apiKey !== null && is_string($session) && $omissions !== []) {
            $cursor = $this->cacheOmissionPage($apiKey, $session, $vault, $productId, $area, $omissions);
            if ($cursor !== null) {
                $payload['omitted_next_cursor'] = $cursor;
            }
        }

        if ($lessonRecall !== null && ! $isActionCheck) {
            // The path and revision carry the citation. An item UUID also replaces the source and URI for exact reads.
            foreach (['rules', 'resolved', 'sections'] as $group) {
                foreach ($payload[$group] as $index => $entry) {
                    if (isset($entry['citation']['revision_id'])) {
                        unset($payload[$group][$index]['citation']['uri']);
                        if (isset($entry['item'])) {
                            unset($payload[$group][$index]['citation']['source']);
                        }
                    }
                }
            }
        }

        if ($lessonRecall !== null) {
            $payload['lessons'] = [];
            $remainingLessonTokens = min($lessonTokens, $budget - $reservedTokens - self::responseTokens($payload));
            $databaseBudget = request()->attributes->get(McpDatabaseBudgetService::REQUEST_ATTRIBUTE);
            $databaseBudget = $databaseBudget instanceof McpDatabaseBudgetService ? $databaseBudget : null;
            try {
                $databaseBudget?->beginOptionalWork();
                $lessons = AgentLessonRecallReasonEnum::NotPermitted;
                $lessonConflicts = [];
                $indexCandidates = $indexTokens > 0 && is_string($session) ? [] : null;
                if ($apiKey !== null && $lessonPerimeter !== null) {
                    $selectLessons = function (?VaultReadData $read) use ($payload, $q, $perimeter, $lessonPerimeter, $apiKey, $lessonRecall, $vault, $area, $session, $remainingLessonTokens, $recall, $lessonEmbedding, &$lessonConflicts, &$indexCandidates): array|AgentLessonRecallReasonEnum {
                        if ($read?->freeze !== null && $read->snapshot?->id !== $vault?->id) {
                            return AgentLessonRecallReasonEnum::Unavailable;
                        }

                        $governing = $read === null ? null : fn (): array => $this->governingStatements($payload, $perimeter, $lessonPerimeter->scopeId, $read);
                        $matches = $recall->select([...$payload, 'q' => $q], $lessonPerimeter, $apiKey, $lessonRecall, $vault, $area, $session, $remainingLessonTokens, $governing, $lessonConflicts,
                            embedding: $read?->freeze === null ? $lessonEmbedding : null, indexCandidates: $indexCandidates);

                        return $matches === AgentLessonRecallReasonEnum::NonePublished && ! $recall->canDiscloseEmptyPublication($lessonPerimeter)
                            ? AgentLessonRecallReasonEnum::NoneMatched : $matches;
                    };

                    // Without a snapshot, recall only checks eligibility and cannot select any lessons.
                    $lessons = $vault === null ? $selectLessons(null) : $this->readConsistently($perimeter, $vault, $selectLessons);
                }

                $payload['lessons_reason'] = (match (true) {
                    $lessons instanceof AgentLessonRecallReasonEnum => $lessons,
                    // Delivery is claimed per session, so a matched lesson waits for a call that can store one.
                    ! is_string($session) => AgentLessonRecallReasonEnum::Unavailable,
                    default => AgentLessonRecallReasonEnum::NoneMatched,
                })->value;
                if ($lessonConflicts !== []) {
                    // Documented in CONTRACTS.md and left out of the output schemas, which keep the tool declarations within their budget.
                    $payload['lesson_conflicts'] = $lessonConflicts;
                }
                if (is_string($session) && is_array($lessons)) {
                    $recall->append($payload, $session, $lessons, $lessonPerimeter, $remainingLessonTokens);
                }
                if ($indexCandidates !== null && $payload['lessons'] === [] && $vault !== null && is_string($session)
                    && $apiKey !== null && $lessonPerimeter !== null
                    && $payload['lessons_reason'] === AgentLessonRecallReasonEnum::NoneMatched->value) {
                    $remainingIndexTokens = min($indexTokens, $budget - $reservedTokens - self::responseTokens($payload));
                    $index = $this->lessonIndex($indexCandidates, $payload, $perimeter, $lessonPerimeter, $apiKey, $vault, $session, $lessonRecall->focus ?? AgentLessonRecallService::taskText($q), $remainingIndexTokens);
                    if ($index !== null) {
                        $payload['lesson_index'] = $index;
                        $payload['token_estimate'] += self::responseTokens(['lesson_index' => $index]);
                    }
                }
            } catch (McpDatabaseTimeoutException|PDOException $exception) {
                // The required pack is assembled. Leave time to persist its audit before returning it.
                report($exception);
                if ($payload['lessons'] === []) {
                    $payload['lessons_reason'] = AgentLessonRecallReasonEnum::Unavailable->value;
                }
            } finally {
                $databaseBudget?->endOptionalWork();
            }

            if (($payload['lessons_reason'] ?? null) === AgentLessonRecallReasonEnum::Unavailable->value) {
                $retryAfter = McpDatabaseTimeoutException::RETRY_AFTER_SECONDS;
                $hint = is_string($session)
                    ? "Lesson recall could not finish. Retry in {$retryAfter} s with the same session and lesson_focus."
                    : "Lesson recall could not finish. Retry in {$retryAfter} s with q and product_id to open a session.";
                $payload['message'] = isset($payload['message']) ? $payload['message'].' '.$hint : $hint;
            }
        }

        $payload['response_token_estimate'] = self::responseTokens($payload);

        return $payload;
    }

    /**
     * @param  list<AgentLesson>  $candidates
     * @param  array<string, mixed>  $payload
     * @return array{trust: 'untrusted', limit: int, is_truncated: bool, lines: list<string>, how: string}|null
     */
    private function lessonIndex(array $candidates, array $payload, PerimeterData $perimeter, PerimeterData $lessonPerimeter, ApiKey $key, VaultVersion $vault, string $session, string $query, int $tokens): ?array
    {
        $governing = $candidates === [] ? [] : $this->readConsistently($perimeter, $vault,
            fn (VaultReadData $read): ?array => $read->freeze !== null && $read->snapshot?->id !== $vault->id
                ? null : $this->governingStatements($payload, $perimeter, $lessonPerimeter->scopeId, $read),
        );

        if ($governing === null) {
            return null;
        }
        if ($candidates !== []) {
            [$liveIds, $liveRules] = $this->readConsistently($perimeter, null, function (VaultReadData $read) use ($perimeter, $lessonPerimeter, $vault, $candidates): array {
                $liveIds = app(AgentLessonRecallService::class)->eligibleIndexIds($candidates, $lessonPerimeter);
                $current = $read->usesLiveIndex() && $read->freeze === null ? $this->snapshots()->latest($perimeter) : $read->snapshot;

                return [$liveIds, $liveIds === [] || $current?->id === $vault->id ? [] : $this->governingStatements([], $perimeter, $lessonPerimeter->scopeId, $read)];
            });
            $candidates = array_values(array_filter($candidates, static fn (AgentLesson $lesson): bool => isset($liveIds[$lesson->id])));
            $governing = [...$governing, ...$liveRules];
        }

        return app(AgentLessonIndexService::class)->offer($candidates, $governing, $key, $vault, $session, $query, $tokens);
    }

    /**
     * The governing rules this pack delivered and the product's resolved governing policies that forbid
     * something, and its governing rules without a resolution key, which a recalled lesson must not
     * contradict. It runs only when a lesson matched.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array{item: string, statement: string, citation: array<string, mixed>}>
     */
    private function governingStatements(array $payload, PerimeterData $perimeter, string $productId, VaultReadData $read): array
    {
        $statements = [];
        foreach ($payload['rules'] ?? [] as $rule) {
            $statements[$rule['item']] = ['item' => $rule['item'], 'statement' => $rule['statement'], 'citation' => $rule['citation']];
        }
        // A lesson-only follow-up delivers no rules. Resolve the product's policies, so an overridden fleet
        // default or a conflicting claim never counts, and keep the governing winners that forbid something.
        foreach ($this->resolvedEntries($perimeter, $productId, null, false, $read, shouldResolveOnlyPolicies: true) ?? [] as $entry) {
            if ($entry['authority'] === 'governing' && ! $entry['overridden_for_product'] && ! isset($statements[$entry['id']])
                && is_string($entry['summary']) && LessonRuleConflictService::hasProhibition($entry['summary'])) {
                $statements[$entry['id']] = ['item' => $entry['id'], 'statement' => $entry['summary'], 'citation' => $entry['citation']];
            }
        }
        // A rule without a resolution key has nothing to resolve against, so it governs as it stands. Filter in PHP, no limit.
        $unkeyed = $this->searchItemsQuery($perimeter, null, $productId, $read);
        $this->onlyRules($unkeyed);
        $unkeyed->where(static fn (Builder $rules) => $rules->whereNull('resolution_key')->orWhere('resolution_key', ''));
        $effectiveAt = $read->snapshot->created_at ?? now();
        foreach ($unkeyed->get() as $record) {
            $item = $this->snapshots()->itemMetadata($record);
            if (! isset($statements[$item->id]) && $item->summary !== null && LessonRuleConflictService::hasProhibition($item->summary)
                && SectionRetrievalService::canGovern($item, $this->trust($item), $effectiveAt, $productId)) {
                $statements[$item->id] = ['item' => $item->id, 'statement' => $item->summary, 'citation' => $item->citation()];
            }
        }

        return array_values($statements);
    }

    /**
     * The context audit already follows the session across requests and workers. Only content
     * delivered in a context response counts. A listed omission or a retrieved passage does not.
     *
     * @return array<string, array<string, true>>
     */
    private function deliveredContextGuidance(ApiKey $key, string $session): array
    {
        $delivered = [];
        $calls = ContractCall::query()->useWritePdo()->where('agent_session_id', $session)
            ->where('api_key_id', $key->id)->where('tool_or_endpoint', 'instituta_context')
            ->whereNotNull('sections')->select('sections')->cursor();

        foreach ($calls as $call) {
            foreach ($call->sections ?? [] as $itemId => $sectionKeys) {
                foreach ($sectionKeys as $sectionKey) {
                    $delivered[$itemId][$sectionKey] = true;
                }
            }
        }

        return $delivered;
    }

    /** @return array<string, mixed> */
    private function contextEnvelope(?string $productId, ?string $area, int $budget): array
    {
        return [
            'q' => '', 'product_id' => $productId, 'area' => $area, 'budget' => $budget,
            'mode' => 'keyword', 'token_estimate' => 0, 'rules' => [], 'resolved' => [],
            'sections' => [], 'omitted' => [], 'omitted_count' => 0, 'lessons' => [],
        ];
    }

    /**
     * Cache the ranked omission references so continuation does not have to search again.
     *
     * @param  list<array<string, mixed>>  $omissions
     */
    private function cacheOmissionPage(ApiKey $key, string $session, VaultVersion $vault, ?string $productId, ?string $area, array $omissions): ?string
    {
        $pageId = (string) Str::uuid();
        $cacheKey = 'instituta:omissions:'.$key->id;

        // A bounded window keeps lazy-expiring cache stores from accumulating abandoned pages.
        $stored = rescue(fn (): bool => Cache::lock($cacheKey, self::CONTEXT_OMISSION_LOCK_SECONDS)->get(function () use ($cacheKey, $pageId, $session, $vault, $productId, $area, $omissions): bool {
            $timestamp = now()->getTimestamp();
            $recent = Cache::get($cacheKey, []);
            $recent = array_filter($recent, static fn (array $page): bool => $page['expires_at'] > $timestamp);
            $recent[$pageId] = [
                'session' => $session, 'vault' => $vault->id, 'product' => $productId,
                'area' => $area, 'omissions' => $omissions, 'expires_at' => $timestamp + self::CONTEXT_OMISSION_CACHE_SECONDS,
            ];

            return Cache::put(
                $cacheKey,
                array_slice($recent, -self::CONTEXT_OMISSION_CACHE_LIMIT, preserve_keys: true),
                self::CONTEXT_OMISSION_CACHE_SECONDS,
            );
        }));

        return $stored ? "$pageId:0" : null;
    }

    /**
     * The caller must pass a snapshot selected through the current credential's session.
     *
     * @return array<string, mixed>
     */
    public function contextOmissions(PerimeterData $perimeter, ApiKey $apiKey, VaultVersion $vault, string $session, string $cursor): array
    {
        if (preg_match('/^([a-f0-9-]{36}):(0|[1-9][0-9]{0,8})$/D', $cursor, $parts) !== 1 || ! Str::isUuid($parts[1])) {
            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Use an omitted_next_cursor from this context session.');
        }
        [, $pageId, $offset] = $parts;
        $page = Cache::get('instituta:omissions:'.$apiKey->id, [])[$pageId] ?? null;
        if ($page === null || $page['session'] !== $session || $page['vault'] !== $vault->id
            || $page['expires_at'] <= now()->getTimestamp() || ! isset($page['omissions'][(int) $offset])) {
            throw new ContractException(ContractErrorCodeEnum::SessionUnavailable, 'This omission cursor is no longer available. Open context again to get a new cursor.');
        }

        $candidates = array_slice($page['omissions'], (int) $offset, self::CONTEXT_OMITTED_PER_KIND_LIMIT);
        $productId = $this->productIdForSelector($perimeter, $page['product']);
        $area = $page['area'];
        $omissions = $this->readConsistently($perimeter, $vault, function (VaultReadData $read) use ($perimeter, $vault, $productId, $area, $candidates): array {
            if ($read->snapshot?->id !== $vault->id) {
                throw new ContractException(ContractErrorCodeEnum::SessionUnavailable, 'The governing snapshot changed. Open context again without session.');
            }

            $itemIds = array_values(array_unique(array_column($candidates, 'item')));
            $items = $this->searchItemsQuery($perimeter, $area, $productId, $read, itemIds: $itemIds)
                ->whereIn('item_id', $itemIds)->get()->map($this->snapshots()->itemMetadata(...))->keyBy('id');

            return array_values(array_filter($candidates, function (array $entry) use ($items): bool {
                $item = $items->get($entry['item']);

                return $item !== null && $entry['trust'] === $this->trust($item);
            }));
        });

        $this->audit->recordRead('instituta_context', $perimeter, $apiKey, usage: new BrainCallUsageData(null, targetProductId: $productId, sessionId: $session));
        $payload = $this->contextEnvelope($productId, $area, self::CONTEXT_DEFAULT_BUDGET);
        $nextOffset = (int) $offset + count($candidates);
        if (isset($page['omissions'][$nextOffset])) {
            $payload['omitted_next_cursor'] = "$pageId:$nextOffset";
        }
        $payload['omitted'] = $omissions;
        $payload['omitted_count'] = count($omissions);
        $payload['context_delta'] = 'omissions';
        $payload['snapshot'] = $vault->label;
        $payload['session'] = $session;
        $payload['lessons_reason'] = AgentLessonRecallReasonEnum::NoneMatched->value;
        $payload['response_token_estimate'] = self::responseTokens($payload);

        return $payload;
    }

    /**
     * A guide uses the session without rerunning its search.
     *
     * @return array<string, mixed>
     */
    public function contextGuide(PerimeterData $perimeter, ApiKey $apiKey, VaultVersion $vault, string $session, ?string $productId): array
    {
        $this->audit->recordRead('instituta_context', $perimeter, $apiKey, usage: new BrainCallUsageData(null, targetProductId: $productId, sessionId: $session));
        $payload = $this->contextEnvelope($productId, null, self::CONTEXT_DEFAULT_BUDGET) + [
            'context_delta' => 'guide', 'session' => $session, 'snapshot' => $vault->label,
            'lessons_reason' => AgentLessonRecallReasonEnum::NoneMatched->value,
        ];
        $payload['response_token_estimate'] = self::responseTokens($payload);

        return $payload;
    }

    /** @param array<string, mixed> $payload */
    public static function responseTokens(array $payload): int
    {
        return TokenEstimator::forText((string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param  array<string, array<string, true>>|null  $previousGuidance  Sent guidance for a step follow-up. Null requests a full context pack.
     * @return array{array<string, mixed>, BrainCallUsageData, list<array<string, mixed>>}
     */
    private function contextPack(
        PerimeterData $perimeter,
        string $q,
        ?string $productId,
        ?string $area,
        int $budget,
        VaultReadData $read,
        ?QueryEmbeddingData $embedding,
        int $reservedTokens,
        bool $isActionCheck = false,
        ?string $productInferenceText = null,
        ?array $previousGuidance = null,
        ?VaultVersion $citationVault = null,
        bool $isCodingTask = false,
    ): array {
        $isStepContext = $previousGuidance !== null;
        $tokensUsed = 0;
        $resolvedVisibilities = [];
        $resolvedItemIds = [];
        $resolvedEntries = [];
        $sections = [];
        $omitted = [];
        $allOmitted = [];
        $omittedItemIds = [];
        $omittedRuleCounts = [];
        $omissionPreviewLimit = self::CONTEXT_OMITTED_PER_KIND_LIMIT * 3;
        $priority = static fn (array $entry): array => [
            $entry['kind'] === 'rule' ? 0 : 1,
            ($entry['reason'] ?? null) === 'relevance' ? 1 : 0,
            match ($entry['severity'] ?? null) {
                RuleSeverityEnum::Must->value => 0,
                RuleSeverityEnum::Should->value => 1,
                default => 2,
            },
        ];
        $orderOmissions = static fn (array $left, array $right): int => $priority($left) <=> $priority($right);
        $defer = static function (array $entry) use (&$allOmitted, &$omitted, &$omittedItemIds, &$omittedRuleCounts, &$omissionPreviewLimit, $orderOmissions): void {
            $index = count($allOmitted);
            $allOmitted[$index] = $entry;
            if ($entry['kind'] === 'rule') {
                $omittedRuleCounts['by_severity'][$entry['severity']] = ($omittedRuleCounts['by_severity'][$entry['severity']] ?? 0) + 1;
                $omittedRuleCounts['by_reason'][$entry['reason']] = ($omittedRuleCounts['by_reason'][$entry['reason']] ?? 0) + 1;
            }
            if (count($omittedItemIds) < self::CONTEXT_TRACKED_OMISSIONS) {
                $omittedItemIds[$entry['item']] = true;
            }

            $omitted[$index] = $entry;
            uasort($omitted, $orderOmissions);
            $sameKind = array_filter($omitted, static fn (array $row): bool => $row['kind'] === $entry['kind']);
            if (count($sameKind) > self::CONTEXT_OMITTED_PER_KIND_LIMIT) {
                unset($omitted[array_key_last($sameKind)]);
            }
            if (count($omitted) > $omissionPreviewLimit) {
                unset($omitted[array_key_last($omitted)]);
            }
        };

        $deferResolved = static function (array $entry, string $itemId) use ($defer): void {
            $defer(['kind' => 'resolved_entry', 'item' => $itemId, ...Arr::only($entry, ['trust', 'resolution_key', 'policy_scope', 'overridden_for_product']),
                'path' => $entry['citation']['path'], 'reason' => 'budget', 'token_estimate' => TokenEstimator::forText((string) json_encode($entry))]);
        };
        $deferRule = static function (array $rule, string $reason) use ($defer): void {
            $defer([
                'kind' => 'rule', 'item' => $rule['item'], 'path' => $rule['citation']['path'],
                'severity' => $rule['severity'], 'trust' => $rule['trust'], 'policy_scope' => $rule['policy_scope'],
                'reason' => $reason, 'token_estimate' => TokenEstimator::forText((string) json_encode($rule)),
            ]);
        };

        $visibleProduct = $productId === null ? null : $this->visibleProduct($perimeter, $productId);
        // On the live MySQL path both queries start with the same unmaterialized perimeter.
        // Share that SQL before applying their different search and policy filters.
        $allowedLiveItems = $visibleProduct !== null && $read->usesLiveIndex() && app(MysqlKeywordIndexService::class)->canSearchLive()
            ? Item::query()->withinPerimeter($perimeter) : null;
        $items = $this->searchItemsQuery($perimeter, $area, $productId, $read, $visibleProduct, allowedLiveItems: $allowedLiveItems);
        $productEntries = $visibleProduct !== null
            ? ($this->resolvedEntries($perimeter, $visibleProduct->id, $area, false, $read, visibleProduct: $visibleProduct, allowedLiveItems: $allowedLiveItems) ?? [])
            : [];
        $policyRanking = $productId === null
            // An action check matches filtered text, but a product name in the original text still selects its policy.
            ? $this->namedProductRanking($perimeter, $productInferenceText ?? $q, $items, $read)
            : $this->policyRanking($productId, $productEntries);
        ['mode' => $modeUsed, 'results' => $hits, 'rules' => $ruleHits] = $this->searchFor(
            // An action check matches by keyword only: a semantic hit has no absolute floor and would count as guidance.
            $perimeter, $items, $q, self::CONTEXT_CANDIDATE_HITS, $isActionCheck ? HybridSearchService::MODE_KEYWORD : HybridSearchService::MODE_HYBRID, $read, $embedding, $policyRanking, shouldRankRules: true,
        );
        $inheritedMatches = [];
        foreach ([...$hits, ...$ruleHits] as $hit) {
            $winner = $policyRanking?->overriddenItems[$hit['id']] ?? null;
            if ($winner === null || ($hit['_navigation'] ?? false)) {
                continue;
            }

            $previous = $inheritedMatches[$winner] ?? null;
            if ($previous === null || (! ($previous['_has_keyword_coverage'] ?? true) && ($hit['_has_keyword_coverage'] ?? true))) {
                $inheritedMatches[$winner] = $hit;
            }
        }

        $hits = array_values(array_filter($hits, static fn (array $hit): bool => ! ($hit['_navigation'] ?? false) && ! $hit['overridden_for_product']));
        $missingWinners = array_diff_key($inheritedMatches, array_fill_keys(array_column($hits, 'id'), true));
        $hitItems = (clone $items)
            ->whereIn($read->usesLiveIndex() ? 'id' : 'item_id', [...array_column($hits, 'id'), ...array_keys($missingWinners)])->get()
            ->map($this->readItem(...))->keyBy('id');
        $hits = [...$this->contextWinnerHits($hitItems->only(array_keys($missingWinners))->keyBy('id'), $missingWinners, $policyRanking, $read), ...$hits];
        $searchMessage = $this->searchMessage($modeUsed, $hits);
        $hasRelevantRules = ($searchMessage['message'] ?? null) !== self::LOW_RELEVANCE;
        $distinctiveWords = SearchQueryData::terms($q, additionalStopWords: []);
        $singleWord = count($distinctiveWords) === 1 ? SearchQueryData::terms($q) : null;
        $governingRuleHits = array_filter([...$hits, ...$ruleHits], static fn (array $hit): bool => $hit['authority'] === 'governing'
            && in_array($hit['type'], ['rule', 'note'], true) && ! ($hit['_navigation'] ?? false));
        $matchesHeading = static fn (array $hit): bool => $singleWord !== null
            && SearchQueryData::matches($singleWord, $hit['title'], $hit['heading'], '') !== [];
        $hasHeadingMatch = array_any($governingRuleHits, $matchesHeading);
        // A deliberate one-word lookup can match the body when no rule names the topic.
        // Longer keyword queries require coverage of more than an incidental word.
        $hasRuleCoverage = static fn (array $hit): bool => $distinctiveWords !== []
            && (in_array($hit['match'] ?? null, ['semantic', 'both'], true)
                || (($hit['_has_keyword_coverage'] ?? true) && (! $hasHeadingMatch || $matchesHeading($hit))));
        $authoritativeHits = array_filter($hits, static fn (array $hit): bool => $hit['trust'] === TrustLevelEnum::Authoritative->value);
        $bestScore = max([0.0, ...array_values(array_map(static fn (array $hit): float => $hit['_relevance'] ?? $hit['score'], $authoritativeHits))]);
        $minimumScore = $bestScore * self::CONTEXT_MIN_RELEVANCE_RATIO;
        $ruleScores = [];
        foreach ($hits as $hit) {
            $score = $hit['_relevance'] ?? $hit['score'];
            if ($hasRelevantRules && $hit['authority'] === 'governing' && $hasRuleCoverage($hit) && $score > 0.0 && $score >= $minimumScore) {
                $ruleScores[$hit['id']] = max($ruleScores[$hit['id']] ?? 0.0, $score / $bestScore);
            }
        }

        foreach ($this->ruleScores(array_values(array_filter($ruleHits, $hasRuleCoverage)), $authoritativeHits) as $itemId => $score) {
            $ruleScores[$itemId] = max($ruleScores[$itemId] ?? 0.0, $score);
        }
        foreach ($hits as $hit) {
            if (isset($inheritedMatches[$hit['id']]) && ($inheritedMatches[$hit['id']]['_has_keyword_coverage'] ?? true)
                && $hit['authority'] === 'governing' && $hit['type'] !== 'decision') {
                $ruleScores[$hit['id']] ??= 1.0;
            }
        }

        // Lead with policy when available. The strongest authoritative evidence takes the next slot, then
        // policy that matches the task well. Weaker policy competes with everything else on relevance.
        $isStrong = static fn (array $hit): bool => ($hit['_relevance'] ?? $hit['score']) >= $minimumScore;
        $governing = array_filter($hits, static fn (array $hit): bool => $hit['authority'] === 'governing');
        if ($governing !== []) {
            $leading = array_slice($governing, 0, 1, preserve_keys: true);
            $strongEvidence = array_find_key($hits, static fn (array $hit): bool => $hit['authority'] !== 'governing'
                && $hit['trust'] === TrustLevelEnum::Authoritative->value && $isStrong($hit));
            if ($strongEvidence !== null) {
                $leading[$strongEvidence] = $hits[$strongEvidence];
            }

            // The union keeps the first position of each hit.
            $hits = array_values($leading + array_filter($governing, $isStrong) + $hits);
        }

        $retrievalBudget = $productId === null ? min($budget, self::CONTEXT_RETRIEVAL_MAX_TOKENS) : $budget;
        // Only the text of the best match has to fit. Its citation may exceed a small budget, because a weaker match helps less.
        $largestSection = min(self::CONTEXT_RETRIEVAL_MAX_TOKENS, max(self::CONTEXT_MIN_SECTION_TOKENS, $budget - $reservedTokens));
        $summaryBudget = $retrievalBudget;
        foreach ($isStepContext ? [] : $hits as $hit) {
            if ($hit['token_estimate'] <= $largestSection) {
                $summaryBudget -= $hit['token_estimate'];

                break;
            }
        }

        $preferredProductItems = array_column(array_filter($productEntries, static fn (array $entry): bool => $entry['policy_scope'] === 'product'), 'id', 'resolution_key');
        foreach ($hitItems->only(array_keys($inheritedMatches)) as $winner) {
            if ($winner->resolution_key !== null) {
                $preferredProductItems[$winner->resolution_key] = $winner->id;
            }
        }
        $rules = [];
        $candidateScores = $isStepContext ? $ruleScores : $ruleScores + array_fill_keys(array_column($governingRuleHits, 'id'), 0.0);
        foreach ($this->contextRules(clone $items, $policyRanking, $preferredProductItems, $candidateScores, $read, $q, $isActionCheck, $isCodingTask) as $rule) {
            if (isset($previousGuidance[$rule['item']][BrainCallUsageData::WHOLE_ITEM])) {
                continue;
            }

            $score = $rule['_score'];
            unset($rule['_score']);

            if ($score <= 0.0) {
                $deferRule($rule, 'relevance');

                continue;
            }

            $cost = TokenEstimator::forText((string) json_encode($rule));
            $hasReachedRuleLimit = count($rules) >= self::CONTEXT_RULE_LIMIT;
            if ($hasReachedRuleLimit || ($rule['severity'] !== RuleSeverityEnum::Must->value && $tokensUsed + $cost > $summaryBudget)) {
                $deferRule($rule, $hasReachedRuleLimit ? 'rule_limit' : 'budget');

                continue;
            }

            $rules[] = $rule;
            $tokensUsed += $cost;
        }

        $stepMatches = $isStepContext
            ? $ruleScores + array_fill_keys(array_column(array_filter($governing, fn (array $hit): bool => $hasRuleCoverage($hit) && $isStrong($hit)), 'id'), true)
            : [];
        $hasOmittedGoverningDecision = $isStepContext && array_any($governing, static fn (array $hit): bool => $hit['type'] === 'decision'
            && isset($stepMatches[$hit['id']]) && is_string($hit['anchor'])
            && ! isset($previousGuidance[$hit['id']][BrainCallUsageData::sectionKey($hit['id'], $hit['anchor'])]));
        foreach ($productEntries as $productEntry) {
            if ($productEntry['overridden_for_product'] || ($isStepContext
                && ($productEntry['authority'] !== 'governing' || ! isset($stepMatches[$productEntry['id']])
                    || isset($previousGuidance[$productEntry['id']][BrainCallUsageData::RESOLVED_SUMMARY])))) {
                continue;
            }

            $oneLiner = [
                'resolution_key' => $productEntry['resolution_key'],
                'title' => $productEntry['title'],
                ...(($productEntry['resolution_conflict'] ?? false) ? ['resolution_conflict' => true] : []),
                'summary' => $productEntry['summary'],
                'status' => $productEntry['status'],
                'policy_scope' => $productEntry['policy_scope'],
                'overridden_for_product' => $productEntry['overridden_for_product'],
                'trust' => $productEntry['trust'],
                'authority' => $productEntry['authority'],
                'citation' => $productEntry['citation'],
            ];
            $cost = TokenEstimator::forText((string) json_encode($oneLiner));

            if ($tokensUsed + $cost > $summaryBudget) {
                $deferResolved($oneLiner, $productEntry['id']);

                continue;
            }

            $tokensUsed += $cost;
            $resolvedEntries[] = $oneLiner;
            $resolvedItemIds[] = $productEntry['id'];
            $resolvedVisibilities[] = VisibilityEnum::from($productEntry['visibility']);
        }

        $sectionRequests = [];
        $estimatedTokens = $tokensUsed;
        $firstIncludedScore = null;
        $firstIncludedTokens = null;
        foreach ($isStepContext ? [] : $hits as $index => $hit) {
            $anchor = $hit['anchor'];
            if (! $hitItems->has($hit['id']) || ! is_string($anchor)) {
                continue;
            }

            $score = $hit['_relevance'] ?? $hit['score'];
            $hasReachedRelevanceCutoff = $firstIncludedScore !== null
                && $firstIncludedScore > 0 && $firstIncludedTokens <= SectionRetrievalService::SHORT_SECTION_MAX_TOKENS
                && $estimatedTokens - $tokensUsed >= self::CONTEXT_MIN_SECTION_TOKENS
                && $score < self::CONTEXT_MIN_RELEVANCE_RATIO * $firstIncludedScore;
            $hasReachedSectionLimit = $productId === null && count($sectionRequests) >= self::CONTEXT_UNSCOPED_SECTION_LIMIT;
            if ($hasReachedRelevanceCutoff || $hasReachedSectionLimit || $hit['token_estimate'] > $largestSection
                || $estimatedTokens + $hit['token_estimate'] > $retrievalBudget
                || $estimatedTokens - $tokensUsed + $hit['token_estimate'] > self::CONTEXT_RETRIEVAL_MAX_TOKENS) {
                $defer([
                    'kind' => 'section', 'trust' => $hit['trust'], 'item' => $hit['id'], 'anchor' => $anchor,
                    'title' => $hit['title'], 'token_estimate' => $hit['token_estimate'],
                    'policy_scope' => $hit['policy_scope'], 'overridden_for_product' => $hit['overridden_for_product'],
                    'reason' => match (true) {
                        $hasReachedRelevanceCutoff => 'relevance',
                        $hasReachedSectionLimit => 'section_limit',
                        default => 'budget',
                    },
                ]);

                continue;
            }

            $firstIncludedScore ??= $score;
            $firstIncludedTokens ??= $hit['token_estimate'];
            $estimatedTokens += $hit['token_estimate'];
            $sectionRequests[$index] = ['item' => $hit['id'], 'anchor' => $anchor];
        }

        $liveSections = $read->usesLiveIndex()
            ? $this->readLiveSections($sectionRequests, ['anchor', 'heading', 'markdown', 'body', 'token_estimate'])
            : [];

        foreach ($sectionRequests as $index => $sectionRequest) {
            $hit = $hits[$index];
            /** @var Item $item */
            $item = $hitItems->get($sectionRequest['item']);
            $section = $read->usesLiveIndex()
                ? ($liveSections[$index] ?? null)
                : $this->readSection($item, $sectionRequest['anchor']);

            if ($section === null) {
                continue;
            }

            $trust = $this->trust($item);
            $markdown = $section->markdown ?? $section->body;
            $sections[] = [
                'item' => $item->id,
                'stable_key' => $item->stable_key,
                'title' => $item->title,
                'anchor' => $section->anchor,
                'heading' => $section->heading,
                'markdown' => $markdown,
                'trust' => $trust,
                'type' => $hit['type'],
                'area' => $hit['area'],
                'product_id' => $hit['product_id'],
                'policy_scope' => $hit['policy_scope'],
                'overridden_for_product' => $hit['overridden_for_product'],
                'authority' => $trust === TrustLevelEnum::Authoritative->value && ! HiddenMarkupScanner::hasHiddenMarkup($markdown) ? $hit['authority'] : 'evidence',
                'status' => $hit['status'],
                'superseded_by' => $hit['superseded_by'],
                'token_estimate' => $section->token_estimate,
                ...(($hit['resolution_conflict'] ?? false) ? ['resolution_conflict' => true] : []),
                'citation' => $item->citation($section->anchor),
            ];
        }

        if ($read->usesLiveIndex() && $citationVault !== null) {
            $revisionIdsByItem = $this->snapshots()->citationRevisions($citationVault, array_values(array_unique([
                ...array_column($rules, 'item'), ...$resolvedItemIds, ...array_column($sections, 'item'),
            ])));
            $citeRevision = static function (array $entry, string $itemId) use ($revisionIdsByItem): array {
                if (isset($revisionIdsByItem[$itemId])) {
                    $entry['citation']['revision_id'] ??= $revisionIdsByItem[$itemId];
                }

                return $entry;
            };
            $rules = array_map($citeRevision, $rules, array_column($rules, 'item'));
            $resolvedEntries = array_map($citeRevision, $resolvedEntries, $resolvedItemIds);
            $sections = array_map($citeRevision, $sections, array_column($sections, 'item'));
        }

        $revisionIds = array_values(array_unique(array_filter(array_map(
            static fn (array $section): ?string => $section['citation']['revision_id'] ?? null,
            $sections,
        ))));
        if ($revisionIds !== [] && $hitItems->first() !== null) {
            $provenance = app(NativePublicationProvenanceService::class)->forRevisions($hitItems->first()->organisation_id, $revisionIds);
            foreach ($sections as $index => $section) {
                if (($provenance[$section['citation']['revision_id'] ?? ''] ?? null) === 'agent_unreviewed') {
                    $sections[$index]['origin'] = 'agent_unreviewed';
                }
            }
        }

        $freeze = $this->freezeMeta($read->freeze);
        $response = static function () use ($q, $area, $productId, $modeUsed, $budget, $isStepContext, $hasOmittedGoverningDecision, &$rules, &$resolvedEntries, &$sections, &$omitted, &$allOmitted, &$omittedRuleCounts, $searchMessage, $freeze): array {
            $entryTokens = static fn (array $entry): int => TokenEstimator::forText((string) json_encode($entry));

            return [
                'q' => $q,
                'area' => $area,
                'product_id' => $productId,
                'mode' => $modeUsed,
                'budget' => $budget,
                'token_estimate' => array_sum(array_map($entryTokens, [...$rules, ...$resolvedEntries])) + array_sum(array_column($sections, 'token_estimate')),
                'rules' => $rules,
                'resolved' => $resolvedEntries,
                'sections' => $sections,
                'omitted' => array_values($omitted),
                'omitted_count' => count($allOmitted),
                ...($isStepContext ? ['context_delta' => 'step'] : []),
                ...($hasOmittedGoverningDecision ? ['governing_decisions_omitted' => true] : []),
                ...($omittedRuleCounts === [] ? [] : ['omitted_rule_counts' => $omittedRuleCounts]),
                ...$searchMessage,
                ...$freeze,
            ];
        };

        // Citations and omissions count too. The least specific material gives way first, and what must stay can exceed the budget.
        while (self::responseTokens($response()) > $budget - $reservedTokens) {
            if ($resolvedEntries !== []) {
                array_pop($resolvedVisibilities);
                $deferResolved(array_pop($resolvedEntries), array_pop($resolvedItemIds));
            } elseif (count($omitted) > 1) {
                unset($omitted[array_key_last($omitted)]);
                $omissionPreviewLimit = count($omitted);
            } elseif (count($sections) > 1) {
                $section = array_pop($sections);
                $defer(['kind' => 'section', ...Arr::only($section, ['trust', 'item', 'anchor', 'title', 'token_estimate', 'policy_scope', 'overridden_for_product']), 'reason' => 'budget']);
            } elseif ($rules !== [] && array_last($rules)['severity'] !== RuleSeverityEnum::Must->value) {
                $deferRule(array_pop($rules), 'budget');
            } else {
                break;
            }
        }

        $visibilities = $resolvedVisibilities;
        $usedSections = BrainCallUsageData::sectionKeys([
            // A rule is only projected when its statement is the whole item.
            ...array_map(static fn (array $rule): array => [$rule['item'], null], $rules),
            ...array_map(static fn (array $section): array => [$section['item'], $section['anchor']], $sections),
        ]);
        foreach (array_keys($usedSections) as $itemId) {
            $visibilities[] = $hitItems->get($itemId)?->visibility;
        }
        if (! $isActionCheck) {
            foreach ($resolvedItemIds as $itemId) {
                $usedSections[$itemId][] = BrainCallUsageData::RESOLVED_SUMMARY;
            }
        }
        $resultKind = match (true) {
            $rules !== [] || in_array('governing', array_column($sections, 'authority'), true)
                || ($isStepContext && $resolvedEntries !== []) => BrainResultKindEnum::Governing,
            $sections !== [] => BrainResultKindEnum::Evidence,
            default => BrainResultKindEnum::Empty,
        };
        $usage = new BrainCallUsageData(
            $usedSections, VisibilityEnum::mostRestricted($visibilities), $visibleProduct?->id, $resultKind,
            $resultKind === BrainResultKindEnum::Empty ? null : $this->isLowRelevance($modeUsed, $hits),
            omittedItemIds: array_keys($omittedItemIds),
        );

        // An action check counts a governing decision only when it matches as strictly as a rule (ADR 0028).
        $remainingOmissions = array_diff_key($allOmitted, $omitted);
        uasort($remainingOmissions, $orderOmissions);

        return [$isActionCheck ? [
            ...$response(),
            self::ACTION_CHECK_MATCHES => array_keys($ruleScores),
        ] : $response(), $usage, array_values($remainingOmissions)];
    }

    /**
     * Retrieve a governing section from winners absent from the ranked hits using the same read window.
     *
     * @param  Collection<string, Item>  $items
     * @param  array<string, array<string, mixed>>  $inheritedMatches
     * @return list<array<string, mixed>>
     */
    private function contextWinnerHits(Collection $items, array $inheritedMatches, ?ProductPolicyRankingData $ranking, VaultReadData $read): array
    {
        if ($items->isEmpty()) {
            return [];
        }

        if ($read->usesLiveIndex()) {
            (new ModelCollection($items->all()))->load([
                'sections' => fn ($sections) => $sections->useWritePdo()
                    ->orderByRaw("CASE WHEN body = '' OR LOWER(heading) IN ('relations', 'evidence') THEN 1 ELSE 0 END")
                    ->orderBy('position')->limit(1),
            ]);
        }

        $effectiveAt = $read->snapshot->created_at ?? now();
        $hydrator = app(SearchHitHydratorService::class);
        $hits = [];
        foreach ($inheritedMatches as $itemId => $match) {
            $item = $items->get($itemId);
            if ($item === null) {
                continue;
            }

            $sections = $item->sections->sortBy('position');
            $section = $sections->first(static fn (ItemSection $section): bool => trim($section->body) !== ''
                && ! in_array(strtolower($section->heading), ['relations', 'evidence'], true)) ?? $sections->first();
            if ($section === null) {
                continue;
            }

            $hit = $hydrator->hit($item, $section, $this->trust($item), '', $match['score'], $effectiveAt, $ranking);
            if ($hit['authority'] === 'governing') {
                $hits[] = [...$hit, '_relevance' => $match['_relevance'] ?? $match['score'],
                    '_has_keyword_coverage' => $match['_has_keyword_coverage'] ?? true];
            }
        }

        return $hits;
    }

    /**
     * Describe sparse word coverage as measured over the indexed section, independently
     * of the excerpt and scores from different search engines.
     *
     * @param  list<array<string, mixed>>  $hits
     * @return array{message?: string}
     */
    private function searchMessage(string $mode, array $hits): array
    {
        if ($hits === []) {
            return ['message' => self::NO_RELEVANT_RESULTS];
        }

        if ($mode === HybridSearchService::MODE_KEYWORD
            && ! array_any($hits, static fn (array $hit): bool => $hit['_has_keyword_coverage'] ?? true)) {
            return ['message' => self::LOW_RELEVANCE];
        }

        return [];
    }

    /**
     * Only keyword search measures absolute word coverage. Hybrid and semantic scores have no floor yet.
     *
     * @param  list<array<string, mixed>>  $hits
     */
    private function isLowRelevance(string $mode, array $hits): ?bool
    {
        return $mode === HybridSearchService::MODE_KEYWORD && array_column($hits, '_has_keyword_coverage') !== []
            ? $this->searchMessage($mode, $hits) !== []
            : null;
    }

    /**
     * Authoritative statements with conditions known to this context call. The other
     * applicability axes remain available on the evidence until the client supplies them.
     *
     * @param  Builder<Item>|Builder<ItemRevision>  $items
     * @param  array<string, string>  $preferredProductItems
     * @param  array<string, float>  $ruleScores  Each item's best eligible governing search score.
     * @return list<array<string, mixed>>
     */
    private function contextRules(Builder $items, ?ProductPolicyRankingData $policyRanking, array $preferredProductItems, array $ruleScores, VaultReadData $read, string $query, bool $isActionCheck, bool $isCodingTask): array
    {
        if ($ruleScores === []) {
            return [];
        }

        $this->onlyRules($items);
        $items->whereIn($read->usesLiveIndex() ? 'id' : 'item_id', array_keys($ruleScores))
            ->orderByRaw('CASE WHEN product_id IS NOT NULL THEN 0 WHEN company_id IS NOT NULL THEN 1 ELSE 2 END')
            ->orderBy('path')->orderBy('id');

        $productId = $policyRanking?->productId;
        if ($productId === null) {
            // The item perimeter already bounds the credential, as it does for the sections. Product
            // exceptions also need a product that is selected or named.
            $items->where(fn (Builder $scoped) => $scoped->whereNull('product_id')
                ->orWhereIn('product_id', array_keys($policyRanking->namedProducts ?? [])));
        }

        $effectiveAt = $read->snapshot->created_at ?? now();
        $rules = [];
        $claimedKeys = [];
        $snapshots = $this->snapshots();
        $taskTerms = $isCodingTask ? SearchQueryData::terms($query, additionalStopWords: ['add', 'change', 'coding', 'docs', 'fix', 'rule', 'rules', 'test', 'tests']) : [];

        // Check the bounded search candidates against policy applicability at the pinned revision.
        foreach ($items->get() as $record) {
            $item = $snapshots->itemMetadata($record);
            $trust = $this->trust($item);
            $severity = $item->severity;
            $resolutionKey = $item->resolution_key;
            $policyProduct = $policyRanking?->productFor($item);
            if ($severity === null || ! SectionRetrievalService::canProjectWholeRule($item)
                || ! SectionRetrievalService::canGovern($item, $trust, $effectiveAt, $policyProduct)
                || HiddenMarkupScanner::hasHiddenMarkup($item->summary ?? $item->title)
                || isset($policyRanking?->overriddenItems[$item->id])
                || ($policyRanking?->hasConflict($item) ?? false)) {
                continue;
            }

            $score = $ruleScores[$item->id] ?? 0.0;
            $statement = SectionRetrievalService::ruleStatement($item);
            if ($isActionCheck) {
                if (ActionCheckService::hasRepositoryCoverage($query, $statement['statement'], $item->title)) {
                    $score = max(1.0, $score);
                } elseif ($score <= 0.0 || ! ActionCheckService::coversAction($query, $statement['statement'], $item->title)) {
                    continue;
                }
            } elseif ($taskTerms !== []) {
                $topicMatches = SearchQueryData::matches($taskTerms, $item->title, $item->area, '');
                if (count($topicMatches) >= self::CONTEXT_MIN_CODING_TOPIC_MATCHES) {
                    $score += self::CONTEXT_CODING_TOPIC_BONUS;
                }
            }

            $claimKey = $resolutionKey === null || $productId !== null
                ? $resolutionKey
                : implode('/', [$item->company_id, SectionRetrievalService::policyScope($item) === 'product' ? $policyProduct : '', $resolutionKey]);
            $position = $claimKey === null ? null : ($claimedKeys[$claimKey] ?? null);

            if ($position !== null && ($preferredProductItems[$resolutionKey] ?? null) !== $item->id
                && ($score === 0.0 || $rules[$position]['_score'] > 0.0)) {
                continue;
            }

            $position ??= count($rules);
            if ($claimKey !== null) {
                $claimedKeys[$claimKey] = $position;
            }

            $rules[$position] = [
                'item' => $item->id,
                '_score' => $score,
                'severity' => $severity->value,
                ...$statement,
                'trust' => $trust,
                'policy_scope' => SectionRetrievalService::policyScope($item),
                'effective_date' => $item->effective_date?->toDateString(),
                'citation' => $item->citation(),
            ];
        }

        $severityRanks = ['must' => 0, 'should' => 1, 'may' => 2];
        usort($rules, static fn (array $leftRule, array $rightRule): int => $severityRanks[$leftRule['severity']]
            <=> $severityRanks[$rightRule['severity']]
            ?: $rightRule['_score'] <=> $leftRule['_score']
            ?: (int) ($rightRule['policy_scope'] === 'product') <=> (int) ($leftRule['policy_scope'] === 'product'));

        return $rules;
    }

    /**
     * Compare the rules with each other. In the whole brain a long specification about the same
     * topic outscores the short rule that governs it, and can push the rule out of the candidates.
     *
     * @param  list<array<string, mixed>>  $ruleHits  The rules ranked on their own.
     * @param  array<int, array<string, mixed>>  $authoritativeHits  The task's hits in the whole brain.
     * @return array<string, float> Each eligible item's score as a share of the best rule's score.
     */
    private function ruleScores(array $ruleHits, array $authoritativeHits): array
    {
        // One section can repeat the task almost word for word. Compare with the runner-up item instead.
        $itemScores = [];
        foreach ($authoritativeHits as $hit) {
            $itemScores[$hit['id']] = max($itemScores[$hit['id']] ?? 0.0, $hit['_relevance'] ?? $hit['score']);
        }

        rsort($itemScores);
        $minimumScore = ($itemScores[1] ?? $itemScores[0] ?? 0.0) * self::CONTEXT_RULE_FLOOR_RATIO;
        $hits = array_filter(
            $ruleHits,
            static fn (array $hit): bool => $hit['authority'] === 'governing' && ! ($hit['_navigation'] ?? false) && $hit['score'] > 0.0,
        );
        $bestRuleScore = max([0.0, ...array_column($hits, 'score')]);
        $scores = [];
        foreach ($hits as $hit) {
            if ($hit['score'] >= $bestRuleScore * self::CONTEXT_MIN_RELEVANCE_RATIO
                && $hit['score'] >= $minimumScore) {
                $scores[$hit['id']] = max($scores[$hit['id']] ?? 0.0, $hit['score'] / $bestRuleScore);
            }
        }

        return $scores;
    }

    /**
     * @param  Builder<Item>|Builder<ItemRevision>  $items
     */
    private function onlyRules(Builder $items): void
    {
        $items->whereRaw(self::RULE_CANDIDATE_SQL, self::RULE_CANDIDATE_BINDINGS);
    }

    /**
     * A task that names a product is subject to that product's policies, even without a
     * selection. The item query stays unscoped, so this never changes what the caller can read.
     *
     * @param  Builder<Item>|Builder<ItemRevision>  $items
     */
    private function namedProductRanking(PerimeterData $perimeter, string $task, Builder $items, VaultReadData $read): ?ProductPolicyRankingData
    {
        $products = app(BrainResolvedService::class)->namedProducts($perimeter, $task);
        if ($products->isEmpty()) {
            return null;
        }

        $named = $products->pluck('slug', 'id')->all();
        $ranking = new ProductPolicyRankingData(null, [], $named);

        // With several named products a fleet default still applies to those without an exception.
        return $products->count() > 1 ? $ranking
            : new ProductPolicyRankingData(null, $this->namedProductOverrides($items, $products->sole(), $ranking, $read), $named);
    }

    /**
     * @param  Builder<Item>|Builder<ItemRevision>  $items
     * @return array<string, string> Winning policies keyed by the fleet item they replace.
     */
    private function namedProductOverrides(Builder $items, Product $product, ProductPolicyRankingData $ranking, VaultReadData $read): array
    {
        $policies = (clone $items)->whereNotNull('resolution_key')->where('resolution_key', '!=', '');
        ProductPolicyScopeService::policies($policies);
        ProductPolicyScopeService::matchProduct($policies, $product);
        $policies->where(fn (Builder $scoped) => $scoped->whereNull('product_id')->orWhere('product_id', $product->id));
        $policies->orderByRaw('CASE WHEN product_id IS NOT NULL THEN 3 WHEN company_id = ? THEN 2 WHEN company_id IS NOT NULL THEN 1 ELSE 0 END', [$product->company_id])
            ->orderBy('path')->orderBy('stable_key')->orderBy('id');
        $effectiveAt = $read->snapshot->created_at ?? now();
        $defaults = $exceptions = [];

        foreach ($this->sourceTrust()->iterateWithCurrentLevel($policies) as $record) {
            $item = $this->readItem($record);
            if ($item->company_id !== null && $item->company_id !== $product->company_id) {
                continue;
            }
            $productId = $ranking->productFor($item);
            if (SectionRetrievalService::policyScope($item) === 'fleet') {
                $defaults[$item->id] = [$item->resolution_key, $item->company_id];
            } elseif ($productId !== null && SectionRetrievalService::canOverride($item, $this->trust($item), $effectiveAt, $productId)) {
                $exceptions[$item->resolution_key][$item->id] = $item->company_id;
            }
        }

        // An organisation policy meets the policies of every company, but one company never overrides another.
        $winners = [];
        foreach ($defaults as $id => [$key, $companyId]) {
            $winner = array_find_key(array_reverse($exceptions[$key] ?? [], true),
                static fn (?string $exceptionCompanyId): bool => $exceptionCompanyId === null || $companyId === null || $exceptionCompanyId === $companyId);
            if ($winner !== null) {
                $winners[$id] = $winner;
            }
        }

        return $winners;
    }

    private function sourceTrust(): SourceTrustService
    {
        return app(SourceTrustService::class);
    }

    private function trust(Item|ItemChange $item): string
    {
        return $this->sourceTrust()->flag($item);
    }

    /**
     * What changed in the brain since a moment (#228): items created, updated (with the sections
     * whose content changed) and removed, oldest first, from the sync's change log. `$since` is an
     * ISO 8601 date-time or a vault version label (`instituta@v12`: changes after that version).
     * Under a freeze, only changes up to the frozen version show. Cursor-paginated by change id.
     *
     * @return array<string, mixed>
     *
     * @throws ContractException When `$since` is neither a date-time nor a known version label.
     */
    public function changes(
        PerimeterData $perimeter,
        ?ApiKey $apiKey,
        string $since,
        ?string $area = null,
        ?string $cursor = null,
        int $limit = 50,
        ?string $productId = null,
        ?string $type = null,
        ?string $kind = null,
    ): array {
        $cursor = $this->decodeChangeCursor($cursor);

        return $this->readConsistently($perimeter, null, function (VaultReadData $read) use ($perimeter, $apiKey, $since, $area, $cursor, $limit, $productId, $type, $kind): array {
            $limit = max(1, min(200, $limit));
            // Use the product feed's existing inheritance and sharing checks for a selected product.
            $scoped = $productId === null ? $perimeter
                : (app(PerimeterScopeColumnsService::class)->withinProduct($perimeter, $productId)
                    ?? throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Select a product in your perimeter.'));
            [$organisationId, $companyId] = app(PerimeterScopeColumnsService::class)->columnsFor($scoped);
            $query = ItemChange::query()->from('published_item_changes as item_changes')->useWritePdo()
                ->where('organisation_id', $organisationId)
                ->where(fn (Builder $ordinary) => $ordinary
                    ->where('path', 'not like', AgentLessonService::PATH_PREFIX.'%')
                    ->where('path', 'not like', AgentLessonTaskRecordService::PATH_PREFIX.'%')
                    ->orWhereIn('source_id', Source::query()->where('provider', '<>', SourceProviderEnum::Native->value)->select('id')));
            $sinceVersion = preg_match('/^instituta@v\d+$/D', $since) === 1
                ? $this->snapshots()->versionByLabel($perimeter, $since) : null;

            if ($sinceVersion?->sequence === null) {
                $query->where('changed_at', '>', $this->changesSince($perimeter, $since));
            } else {
                $query->whereIn('vault_version_id', VaultVersion::query()->where('organisation_id', $sinceVersion->organisation_id)
                    ->where('sequence', '>', $sinceVersion->sequence)->select('id'));
            }

            $freeze = $this->activeFreeze($perimeter);
            $upper = $freeze === null
                ? ($read->snapshot ?? $this->snapshots()->latest($perimeter))
                : ($freeze->vaultVersion ?? $read->snapshot ?? $this->snapshots()->latest($perimeter));

            if ($upper?->sequence !== null) {
                $includedVersions = VaultVersion::query()->where('organisation_id', $upper->organisation_id)
                    ->where('sequence', '<=', $upper->sequence)->select('id');
                // Legacy changes had no vault version. Live date-based reads used to include them.
                $query->where(fn (Builder $bounded) => $bounded->whereIn('vault_version_id', $includedVersions)
                    ->when($freeze === null && $sinceVersion?->sequence === null, fn (Builder $live) => $live->orWhereNull('vault_version_id')));
            } elseif ($freeze !== null) {
                $query->where('changed_at', '<=', $freeze->vaultVersion->created_at ?? CarbonImmutable::createFromTimestamp(0));
            }

            if ($area !== null && $area !== '') {
                $query->where('area', $area);
            }

            if ($type !== null && $type !== '') {
                $query->where('type', $type);
            }

            if ($kind !== null && $kind !== '') {
                $query->where('kind', $kind);
            }

            if ($cursor !== null && $cursor !== '') {
                $query->where('id', '>', $cursor);
            }

            [$page, $nextCursor] = $this->visibleChangePage($query, $scoped, $read, $companyId, $limit);

            $this->audit->recordRead('instituta_changes', $perimeter, $apiKey, array_values(array_unique(array_map(
                static fn (ItemChange $change): string => $change->item_id,
                $page->all(),
            ))));

            return [
                'since' => $since,
                'snapshot' => $upper?->label,
                'changes' => $page->map(fn (ItemChange $change): array => [
                    'kind' => $change->kind->value,
                    'type' => $change->type,
                    'item' => $change->item_id,
                    'stable_key' => $change->stable_key,
                    'previous_path' => $change->getAttribute('visible_previous_path'),
                    'trust' => $this->trust($change),
                    'title' => $change->title,
                    'area' => $change->area,
                    'status' => $change->status->value,
                    'superseded_by' => $change->superseded_by,
                    'changed_sections' => $change->changed_sections,
                    'changed_at' => $change->changed_at->toIso8601String(),
                    'citation' => [
                        'source' => $change->source_id,
                        'path' => $change->path,
                        'section' => null,
                        'commit' => $change->commit,
                        'uri' => Item::canonicalUri($change->source_id, $change->stable_key),
                        ...($change->to_revision_id === null ? [] : ['revision_id' => $change->to_revision_id]),
                    ],
                ])->all(),
                'next_cursor' => $nextCursor,
                ...$this->freezeMeta($read->freeze),
            ];
        });
    }

    /**
     * The cursor drives a narrow index scan before any product membership work.
     * An incomplete scan resumes past the last checked row, even when the page is empty.
     *
     * @param  Builder<ItemChange>  $candidates
     * @return array{Collection<int, ItemChange>, ?string}
     */
    private function visibleChangePage(Builder $candidates, PerimeterData $perimeter, VaultReadData $read, ?string $companyId, int $pageSize): array
    {
        $candidates->select('id', 'item_id', 'company_id', 'product_id', 'previous_path');
        $isProduct = $perimeter->scopeType === ScopeTypeEnum::Product;
        if ($isProduct) {
            $candidates->selectSub(Source::query()->selectRaw('1')
                ->whereColumn('sources.id', 'item_changes.source_id')
                ->where(fn (Builder $sources) => $sources->where('is_shared', true)->orWhereNotNull('scope_rewrite_id')), 'may_project_scope');
        }

        $changes = collect();
        $lastScannedId = null;
        $deadline = hrtime(true) + self::CHANGE_BATCH_WINDOW_NANOSECONDS;

        for ($batchNumber = 0; $batchNumber < self::MAX_CHANGE_BATCHES; $batchNumber++) {
            $candidatesWithLookahead = (clone $candidates)
                ->when($lastScannedId !== null, fn (Builder $next) => $next->where('id', '>', $lastScannedId))
                ->orderBy('id')->limit(self::CHANGE_BATCH_SIZE + 1)->get();
            $batch = $candidatesWithLookahead->take(self::CHANGE_BATCH_SIZE);
            $lastScannedId = $batch->last()?->id;

            if ($isProduct) {
                // Moves and explicit sharing can project different scope coordinates.
                $batch = $batch->filter(static fn (ItemChange $change): bool => $change->getAttribute('may_project_scope') !== null
                    || $change->product_id === $perimeter->scopeId
                    || ($change->product_id === null && ($change->company_id === null || $change->company_id === $companyId)));
            }

            if ($batch->isNotEmpty()) {
                $changes = $changes->concat($this->authorizeChangeBatch($batch, $perimeter, $read, $pageSize + 1 - $changes->count()));
            }

            if ($changes->count() > $pageSize) {
                $page = $changes->take($pageSize);

                return [$page, $page->last()?->id];
            }

            if ($candidatesWithLookahead->count() <= self::CHANGE_BATCH_SIZE) {
                return [$changes, null];
            }

            if (hrtime(true) >= $deadline) {
                break;
            }
        }

        // A resume after invisible rows must not disclose an unreadable change's ID.
        return [$changes, self::CHANGE_RESUME_PREFIX.Crypt::encryptString(self::CHANGE_RESUME_PREFIX.$lastScannedId)];
    }

    /**
     * @param  Collection<int, ItemChange>  $batch
     * @return Collection<int, ItemChange>
     */
    private function authorizeChangeBatch(Collection $batch, PerimeterData $perimeter, VaultReadData $read, int $limit): Collection
    {
        $authorization = app(BrainPerimeterQueryService::class);
        $itemIds = array_values(array_unique($batch->map(static fn (ItemChange $change): string => $change->item_id)->all()));
        if ($read->isPublishedFallback) {
            $currentItems = DB::table('vault_version_items')->useWritePdo()
                ->where('vault_version_id', $read->snapshot?->id)->whereIn('item_id', $itemIds);
            $revisionIds = array_values((clone $currentItems)->pluck('item_revision_id')
                ->map(static fn (mixed $revisionId): string => (string) $revisionId)->all());
            $currentItems->select('item_id');
            $visibleItems = $authorization->restrict(ItemRevision::query(), $perimeter, shouldMaterializeKeys: true, recordIds: $revisionIds)->select('item_id');
        } else {
            $currentItems = Item::query()->whereKey($itemIds)->select('id');
            $visibleItems = $authorization->restrict(Item::query(), $perimeter, shouldMaterializeKeys: true, recordIds: $itemIds)->select('id');
        }

        $changeIds = array_values($batch->map(static fn (ItemChange $change): string => $change->id)->all());
        $authorized = $authorization->restrict(ItemChange::query(), $perimeter, shouldMaterializeKeys: true, recordIds: $changeIds)
            ->select('item_changes.*')
            ->where(fn (Builder $eligible) => $eligible->whereIn('item_id', $visibleItems)
                ->orWhere(fn (Builder $removals) => $removals->where('kind', ItemChangeKindEnum::Removed->value)
                    ->whereNotIn('item_id', $currentItems)))
            ->orderBy('id')->limit($limit);

        if ($batch->contains(static fn (ItemChange $change): bool => $change->previous_path !== null)) {
            $previousPaths = ItemAlias::query()->withinPerimeter($perimeter)->select('path')
                ->whereColumn('item_aliases.item_id', 'item_changes.item_id')
                ->whereColumn('item_aliases.path', 'item_changes.previous_path')
                ->whereColumn('item_aliases.vault_version_id', 'item_changes.vault_version_id')
                ->limit(1);
            $authorized->selectSub($previousPaths, 'visible_previous_path');
        } else {
            $authorized->selectRaw('null as visible_previous_path');
        }

        return $this->sourceTrust()->withCurrentLevel($authorized)->get();
    }

    /** Accept legacy UUID cursors and validate the authenticated resume position before querying. */
    private function decodeChangeCursor(?string $cursor): ?string
    {
        if ($cursor === null || $cursor === '') {
            return null;
        }

        if (Str::isUuid($cursor)) {
            return $cursor;
        }

        if (strlen($cursor) <= self::MAX_CHANGE_CURSOR_LENGTH && str_starts_with($cursor, self::CHANGE_RESUME_PREFIX)) {
            try {
                $position = Crypt::decryptString(substr($cursor, strlen(self::CHANGE_RESUME_PREFIX)));
                if (str_starts_with($position, self::CHANGE_RESUME_PREFIX)) {
                    $id = substr($position, strlen(self::CHANGE_RESUME_PREFIX));
                    if (Str::isUuid($id)) {
                        return $id;
                    }
                }
            } catch (DecryptException) {
                // Invalid and stale resume cursors share one validation response.
            }
        }

        throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'cursor must be a cursor returned by the changes feed.');
    }

    /**
     * @throws ContractException When the value is neither a date-time nor a version label of the perimeter's organisation.
     */
    private function changesSince(PerimeterData $perimeter, string $since): CarbonImmutable
    {
        if (preg_match('/^instituta@v\d+$/', $since) === 1) {
            [$organisationId] = app(PerimeterScopeColumnsService::class)->columnsFor($perimeter);
            $version = VaultVersion::query()->where('organisation_id', $organisationId)->where('label', $since)->first();

            if ($version?->created_at === null) {
                throw new ContractException(ContractErrorCodeEnum::NotFound, 'No vault version with this label in your perimeter.');
            }

            return CarbonImmutable::parse($version->created_at);
        }

        try {
            return CarbonImmutable::parse($since);
        } catch (Throwable) {
            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'since must be an ISO 8601 date-time or a vault version label (instituta@vN).');
        }
    }

    /**
     * @param  Builder<Item>|Builder<ItemRevision>  $items
     * @return array{mode: string, results: list<array<string, mixed>>, rules: list<array<string, mixed>>}
     */
    private function searchFor(PerimeterData $perimeter, Builder $items, string $query, int $limit, string $mode, VaultReadData $read, ?QueryEmbeddingData $embedding, ?ProductPolicyRankingData $policyRanking, bool $shouldRankRules = false): array
    {
        if ($read->usesLiveIndex()) {
            /** @var Builder<Item> $items */
            $ruleItems = $shouldRankRules ? clone $items : null;
            if ($ruleItems !== null) {
                $this->onlyRules($ruleItems);
            }

            return $this->runSearch($perimeter, $items, $query, $limit, $mode, $embedding, $policyRanking, $ruleItems);
        }

        /** @var Builder<ItemRevision> $items */
        $effectiveAt = $read->snapshot->created_at ?? now();

        if ($shouldRankRules) {
            // Both corpora use the same authorized revisions. Keep the database's rule predicate
            // on each row so the rule ranking can count its frequencies during the same scan.
            $items = (clone $items)->selectRaw('case when '.self::RULE_CANDIDATE_SQL.' then 1 else 0 end as is_rule_candidate', self::RULE_CANDIDATE_BINDINGS);
        }

        return [
            'mode' => HybridSearchService::MODE_KEYWORD,
            ...$this->searchRevisions($items, $query, $limit, $effectiveAt, $policyRanking, $shouldRankRules),
        ];
    }

    /**
     * Exact keyword ranking over authorized revisions. The word index skips indexed revisions
     * without a matching word, which never add a hit or a frequency.
     * Live full-text indexes and vectors can change, so pinned reads rank here.
     *
     * @param  Builder<ItemRevision>  $items
     * @return array{results: list<SearchHit>, rules: list<SearchHit>}
     */
    private function searchRevisions(Builder $items, string $query, int $limit, \DateTimeInterface $effectiveAt, ?ProductPolicyRankingData $policyRanking, bool $shouldRankRules): array
    {
        $terms = SearchQueryData::terms($query);
        if ($terms === []) {
            return ['results' => [], 'rules' => []];
        }

        $wordCount = count($terms);
        $terms = [...$terms, ...SearchQueryData::phrases($query)];
        assert(count($terms) <= SearchQueryData::MAX_FEATURES);
        $frequencies = $ruleFrequencies = array_fill(0, count($terms), 0);
        $limit = max(1, min(self::MAX_SEARCH_HITS, $limit));
        $hydrator = app(SearchHitHydratorService::class);
        $snapshots = $this->snapshots();
        $hits = $matchesByHit = $ruleScores = [];
        $matchSection = SearchQueryData::sectionMatcher($terms);
        $items = app(RevisionSearchIndexService::class)->narrow(clone $items, $terms);

        foreach ($this->sourceTrust()->iterateWithCurrentLevel($items) as $revision) {
            ['item' => $item, 'sections' => $sections] = $snapshots->searchItem($revision);
            $title = $item->title;
            $projectHit = null;
            $isRuleCandidate = $shouldRankRules && (bool) $revision->getAttribute('is_rule_candidate');

            foreach ($sections as $section) {
                $body = (string) $section['body'];
                $matches = $matchSection($title, (string) $section['heading'], $body);
                if ($matches === []) {
                    continue;
                }

                $matchedWords = 0;
                $encodedMatches = '';
                foreach ($matches as $position => $isTopical) {
                    // One byte per feature retains its position and whether it matched the title or heading.
                    $encodedMatches .= pack('C', ($position << 1) | (int) $isTopical);
                    $matchedWords += (int) ($position < $wordCount);
                    $frequencies[$position]++;
                    if ($isRuleCandidate) {
                        $ruleFrequencies[$position]++;
                    }
                }

                $projectHit ??= $hydrator->projector($item, $this->trust($item), $effectiveAt, $policyRanking);
                $hit = $projectHit($section, mb_substr(trim($body), 0, 160), 1.0);
                $hit['_has_keyword_coverage'] = $matchedWords >= min(2, $wordCount);
                $position = count($hits);
                $hits[] = $hit;
                $matchesByHit[] = $encodedMatches;
                if ($isRuleCandidate) {
                    $ruleScores[$position] = 0.0;
                }
            }
        }

        $scoreResult = SearchQueryData::scopedScorer($frequencies, count($hits));
        $scoreRule = SearchQueryData::scopedScorer($ruleFrequencies, count($ruleScores));
        // The two rankings share hit data and differ only in their corpus scores.
        foreach ($hits as $position => &$hit) {
            $matches = [];
            foreach (str_split($matchesByHit[$position]) as $encodedMatch) {
                $feature = ord($encodedMatch);
                $matches[$feature >> 1] = ($feature & 1) === 1;
            }

            if (isset($ruleScores[$position])) {
                $ruleScores[$position] = round($hit['score'] * $scoreRule($matches, $hit['token_estimate']), 6);
            }
            $hit['score'] = round($hit['score'] * $scoreResult($matches, $hit['token_estimate']), 6);
        }
        unset($hit, $matchesByHit);

        return [
            'results' => $hydrator->bestRankedHits($hits, $limit),
            'rules' => $hydrator->bestRankedHits(array_intersect_key($hits, $ruleScores), $limit, $ruleScores),
        ];
    }

    /**
     * The search itself, without the audit row, so the context pack (#224) can reuse it.
     *
     * @param  Builder<Item>  $items  The eligible items before either search leg ranks sections.
     * @param  Builder<Item>|null  $ruleItems
     * @return array{mode: string, results: list<array<string, mixed>>, rules: list<array<string, mixed>>}
     *
     * @throws RuntimeException When a keyword search driver is unavailable.
     */
    private function runSearch(PerimeterData $perimeter, Builder $items, string $query, int $limit, string $mode, ?QueryEmbeddingData $embedding, ?ProductPolicyRankingData $policyRanking, ?Builder $ruleItems = null): array
    {
        $limit = max(1, min(self::MAX_SEARCH_HITS, $limit));

        $allowedItems = (clone $items)->select('id')->toBase();

        $isSemanticAvailable = $embedding !== null && HybridSearchService::isSemanticAvailable();
        $modeUsed = match (true) {
            $mode === HybridSearchService::MODE_KEYWORD, ! $isSemanticAvailable => HybridSearchService::MODE_KEYWORD,
            $mode === HybridSearchService::MODE_SEMANTIC => HybridSearchService::MODE_SEMANTIC,
            default => HybridSearchService::MODE_HYBRID,
        };

        ['hits' => $keywordHits, 'rules' => $rules] = match (true) {
            $modeUsed === HybridSearchService::MODE_SEMANTIC => ['hits' => [], 'rules' => []],
            $ruleItems === null => ['hits' => $this->searchDriver()->search($perimeter, $query, $allowedItems, limit: $limit, policyRanking: $policyRanking), 'rules' => []],
            default => $this->searchDriver()->searchWithRules($perimeter, $query, $allowedItems, (clone $ruleItems)->select('id')->toBase(), $limit, $policyRanking),
        };

        $results = $keywordHits;

        if ($modeUsed !== HybridSearchService::MODE_KEYWORD) {
            $hybrid = app(HybridSearchService::class);
            /** @var list<string> $allowedIds */
            $allowedIds = $allowedItems->pluck('id')->all();
            $results = $hybrid->fuse($keywordHits, $hybrid->semanticHits($perimeter, $embedding, $allowedIds, $limit, $policyRanking), $limit);
        }

        return ['mode' => $modeUsed, 'results' => $results, 'rules' => $rules];
    }

    /**
     * @param  list<array<string, mixed>>  $hits
     * @return list<array<string, mixed>>
     */
    private function publicSearchHits(array $hits): array
    {
        return array_map(static function (array $hit): array {
            unset($hit['_visibility'], $hit['_mirror'], $hit['_navigation'], $hit['_relevance'], $hit['_has_keyword_coverage']);

            return $hit;
        }, $hits);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(PerimeterData $perimeter, ?ApiKey $apiKey, string $id, ?VaultVersion $snapshot = null, bool $isMarkdownOnly = false, ?Product $policyProduct = null, bool $shouldOpenLessons = false): ?array
    {
        $result = $this->readConsistently($perimeter, $snapshot, function (VaultReadData $read) use ($perimeter, $apiKey, $id, $isMarkdownOnly, $policyProduct, $shouldOpenLessons): Item|array|null {
            $authorizedCandidates = null;
            $item = $this->findItem($perimeter, $id, $read, shouldIncludeLessonShells: $shouldOpenLessons, knownProduct: $policyProduct, authorizedCandidates: $authorizedCandidates);
            if ($item !== null && $shouldOpenLessons && $this->isLessonShell($item)) {
                return $item;
            }
            if ($item === null) {
                $this->audit->recordRead('instituta_get', $perimeter, $apiKey, [], usage: new BrainCallUsageData(null));

                return null;
            }

            $item->loadMissing(['sections', 'structuredTables.rows']);
            $summary = $this->summary($item);
            $trust = $summary['trust'];
            $sectionPolicy = $this->exactSectionPolicy($perimeter, $read, $policyProduct, [$item], $authorizedCandidates);
            $frontmatter = $item->frontmatter ?? [];

            if ($trust !== TrustLevelEnum::Authoritative->value) {
                unset($frontmatter['severity']);
            }

            $payload = [
                ...$summary,
                'frontmatter' => $frontmatter ?: (object) [],
                'sections' => $item->sections
                    ->sortBy('position')
                    ->values()
                    ->map(fn (ItemSection $section): array => [
                        ...$sectionPolicy($item, $section, $trust),
                        'anchor' => $section->anchor,
                        'heading' => $section->heading,
                        'trust' => $trust,
                        'level' => $section->level,
                        'position' => $section->position,
                        'markdown' => $isMarkdownOnly ? ($section->markdown ?? $section->body) : $section->markdown,
                        'section_hash' => ItemSection::hashOf($section->markdown),
                        'token_estimate' => $section->token_estimate,
                        ...($isMarkdownOnly ? [] : ['body' => $section->body, 'blocks' => $section->blocks ?? []]),
                    ])
                    ->all(),
                'tables' => $item->structuredTables
                    ->sortBy('position')
                    ->values()
                    ->map(static fn (StructuredTable $table): array => [
                        'table_key' => $table->table_key,
                        'trust' => $trust,
                        'columns' => $table->columns,
                        'rows' => $table->rows->sortBy('position')->values()->map(
                            static fn ($row): array => $row->values,
                        )->all(),
                    ])
                    ->all(),
                ...$this->freezeMeta($read->freeze),
            ];

            if ($isMarkdownOnly) {
                $payload['response_token_estimate'] = TokenEstimator::forText((string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }

            $this->audit->recordRead('instituta_get', $perimeter, $apiKey, [$item->id], usage: new BrainCallUsageData(
                BrainCallUsageData::sectionKeys([[$item->id, null]]), $item->visibility,
            ));

            return $payload;
        });

        // With $shouldOpenLessons, a lesson answers as its single section: ['section' => ...].
        return $result instanceof Item ? $this->lessonSectionAnswer($result, AgentLessonService::ANCHOR, $perimeter, $apiKey, $snapshot, $policyProduct) : $result;
    }

    /**
     * One section of an item by anchor, or null when the item or section is outside the perimeter.
     *
     * @return array<string, mixed>|null
     */
    public function getSection(
        PerimeterData $perimeter,
        ?ApiKey $apiKey,
        string $id,
        string $anchor,
        ?VaultVersion $snapshot = null,
    ): ?array {
        return $this->getSectionResponse($perimeter, $apiKey, $id, $anchor, $snapshot, shouldIncludeAnchors: false)['section'];
    }

    /** @return array{section: array<string, mixed>|null, available_anchors?: list<string>} */
    public function getSectionResponse(
        PerimeterData $perimeter,
        ?ApiKey $apiKey,
        string $id,
        string $anchor,
        ?VaultVersion $snapshot = null,
        bool $shouldIncludeAnchors = true,
        ?Product $policyProduct = null,
    ): array {
        $result = $this->readConsistently($perimeter, $snapshot, function (VaultReadData $read) use ($perimeter, $apiKey, $id, $anchor, $shouldIncludeAnchors, $policyProduct): Item|array {
            $authorizedCandidates = null;
            $item = $this->findItem($perimeter, $id, $read, shouldIncludeLessonShells: true, knownProduct: $policyProduct, authorizedCandidates: $authorizedCandidates);
            if ($item !== null && $this->isLessonShell($item)) {
                return $item;
            }
            $section = $item === null ? null : $this->readSection($item, $anchor);
            $this->audit->recordRead(
                'instituta_get_section', $perimeter, $apiKey, $item === null ? [] : [$item->id],
                usage: $item === null || $section === null
                    ? new BrainCallUsageData(null)
                    : new BrainCallUsageData(BrainCallUsageData::sectionKeys([[$item->id, $section->anchor]]), $item->visibility),
            );

            if ($item === null) {
                return ['section' => null];
            }

            return $this->sectionAnswer($item, $section, $read, $shouldIncludeAnchors ? $this->sectionAnchors([$item])[$item->id] ?? [] : null,
                $this->exactSectionPolicy($perimeter, $read, $policyProduct, $section === null ? [] : [$item], $authorizedCandidates));
        });

        return $result instanceof Item ? $this->lessonSectionAnswer($result, $anchor, $perimeter, $apiKey, $snapshot, $policyProduct) : $result;
    }

    /**
     * A lesson is one section that recall serves with its own checks. Its read writes one audit row,
     * delivered or not, so a hidden lesson costs what a missing item costs.
     *
     * @return array{section: array<string, mixed>|null}
     */
    private function lessonSectionAnswer(Item $shell, string $anchor, PerimeterData $perimeter, ?ApiKey $apiKey, ?VaultVersion $snapshot, ?Product $policyProduct): array
    {
        $governing = [];
        $lesson = $this->exactLesson($shell, $anchor, $perimeter, $apiKey, $snapshot, $policyProduct, $governing);
        $isOffered = ($lesson['session'] ?? null) !== null;
        $section = $lesson['section'] ?? null;
        $this->audit->recordRead('instituta_get_section', $perimeter, $apiKey,
            resolveDeliveredRead: static function (bool $hasMcpResponse) use (&$section, $isOffered, $shell, $anchor): array {
                return $section === null || ($isOffered && ! $hasMcpResponse)
                    ? [[], new BrainCallUsageData(null)]
                    : [[$shell->id], new BrainCallUsageData(BrainCallUsageData::sectionKeys([[$shell->id, $anchor]]), $shell->visibility)];
            },
        );
        if ($lesson !== null && $isOffered && ! $this->recordIndexRead($lesson)) {
            $section = null;
        }

        return ['section' => $section];
    }

    /**
     * Ordinary citation reads still use the existing exact gate. An outstanding offer adds
     * a revision and conflict check, and can become one delivery for the validated session.
     *
     * @param  array<string, list<array{item: string, statement: string, citation: array<string, mixed>}>>  $governing
     * @return array{lesson: AgentLesson, perimeter: PerimeterData, section: array<string, mixed>, session: ?string}|null
     */
    private function exactLesson(Item $item, string $anchor, PerimeterData $perimeter, ?ApiKey $key, ?VaultVersion $snapshot, ?Product $policyProduct, array &$governing): ?array
    {
        $answer = app(AgentLessonRecallService::class)->exact($item, $anchor, $perimeter, $key);
        if ($answer === null) {
            return null;
        }
        $session = request()->attributes->get(ContractAuditService::SESSION_ATTRIBUTE);
        if (! AgentLessonIndexService::isEnabled() || McpReadResponseService::active() === null
            || ! is_string($session) || $key === null || $snapshot === null) {
            return [...$answer, 'session' => null];
        }
        $revision = app(AgentLessonIndexService::class)->offeredRevision($key, $snapshot, $session, $item->id);
        if ($revision === null) {
            return [...$answer, 'session' => null];
        }
        if ($answer['lesson']->native_revision_id !== $revision || ($policyProduct !== null && $policyProduct->id !== $item->product_id)) {
            return null;
        }
        $productId = $answer['lesson']->product_id;
        $governing[$productId] ??= $this->readConsistently($perimeter, null,
            fn (VaultReadData $read): array => $this->governingStatements([], $perimeter, $productId, $read),
        );

        return AgentLessonIndexService::canUseAgainstRules($answer['lesson'], $governing[$productId]) ? [...$answer, 'session' => $session] : null;
    }

    /**
     * Claim after the read is audited so quota admission and delivery share the response transaction.
     *
     * @param  array{lesson: AgentLesson, perimeter: PerimeterData, section: array<string, mixed>, session: ?string}  $answer
     */
    private function recordIndexRead(array $answer): bool
    {
        $session = $answer['session'];
        if ($session === null) {
            return true;
        }
        $lesson = $answer['lesson'];
        $reader = $answer['perimeter'];
        $claimed = app(RecordAgentLessonDeliveryAction::class)->execute($lesson, $session, $reader);
        if ($claimed === true) {
            DB::afterCommit(static fn () => Log::info('brain.lesson_index_delivery', ['product_id' => $lesson->product_id, 'lesson_id' => $lesson->id]));

            return true;
        }

        // A repeated exact read still returns the lesson, with one delivery total for the session.
        return $claimed === false && DB::table('agent_lesson_deliveries')->useWritePdo()->where('agent_session_id', $session)
            ->where('lesson_id', $lesson->id)->exists() && app(AgentLessonRecallService::class)->isStillEligible($lesson, $reader);
    }

    /**
     * Several sections in one call (#225): each entry answers like getSection, and a missing
     * item or anchor (or one outside the perimeter) is reported as `error: not_found` on its own
     * entry instead of failing the call. One audit row lists every item read.
     *
     * @param  list<array{item: string, anchor: string}>  $requestedSections
     * @return array{sections: list<array<string, mixed>>}
     */
    public function getSections(PerimeterData $perimeter, ?ApiKey $apiKey, array $requestedSections, ?VaultVersion $snapshot = null, bool $shouldIncludeAnchors = false, ?Product $policyProduct = null): array
    {
        [$answeredSections, $readItemIds, $lessonItems, $readSections, $visibilities] = $this->readConsistently($perimeter, $snapshot, function (VaultReadData $read) use ($perimeter, $requestedSections, $shouldIncludeAnchors, $policyProduct): array {
            $references = array_values(array_unique(array_column($requestedSections, 'item')));
            $authorizedCandidates = null;
            $itemsByRequestedId = $policyProduct === null
                ? $this->findSectionItems($perimeter, $read, $references)
                : $this->findProductItems($perimeter, $read, $policyProduct, $references, $authorizedCandidates);
            $answeredSections = [];
            $sectionRequests = [];
            $readItemIds = [];
            $lessonItems = [];
            $readSections = [];
            $visibilities = [];

            $lessonShells = array_filter($itemsByRequestedId, $this->isLessonShell(...));
            $regularItems = array_diff_key($itemsByRequestedId, $lessonShells);
            $anchorsByItem = $shouldIncludeAnchors ? $this->sectionAnchors($regularItems) : [];
            $sectionPolicy = $this->exactSectionPolicy($perimeter, $read, $policyProduct, $regularItems, $authorizedCandidates);

            if ($read->usesLiveIndex()) {
                foreach ($requestedSections as $index => $request) {
                    $item = $itemsByRequestedId[$request['item']] ?? null;
                    if ($item !== null) {
                        $sectionRequests[$index] = ['item' => $item->id, 'anchor' => $request['anchor']];
                    }
                }
            }

            $liveSections = $this->readLiveSections($sectionRequests);
            foreach ($requestedSections as $index => $request) {
                $item = $itemsByRequestedId[$request['item']] ?? null;
                if (isset($lessonShells[$request['item']])) {
                    $lessonItems[$index] = $lessonShells[$request['item']];
                    $item = null;
                }
                if ($item !== null) {
                    $readItemIds[] = $item->id;
                }

                $section = $read->usesLiveIndex()
                    ? ($liveSections[$index] ?? null)
                    : ($item === null ? null : $this->readSection($item, $request['anchor']));

                if ($item !== null && $section !== null) {
                    $readSections[] = [$item->id, $section->anchor];
                    $visibilities[] = $item->visibility;
                }

                $answeredSections[] = [
                    'item' => $request['item'],
                    'anchor' => $request['anchor'],
                    ...($item === null ? [] : array_filter(
                        $this->sectionAnswer($item, $section, $read, $anchorsByItem[$item->id] ?? null, $sectionPolicy),
                        static fn (mixed $value): bool => $value !== null,
                    )),
                    ...($item === null || $section === null ? ['error' => ContractErrorCodeEnum::NotFound->value] : []),
                ];
            }

            return [$answeredSections, $readItemIds, $lessonItems, $readSections, $visibilities];
        });

        $offeredLessons = [];
        $governing = [];
        foreach ($lessonItems as $index => $item) {
            $answer = $this->exactLesson($item, $requestedSections[$index]['anchor'], $perimeter, $apiKey, $snapshot, $policyProduct, $governing);
            if ($answer === null) {
                continue;
            }
            if ($answer['session'] !== null) {
                $offeredLessons[$index] = $answer;

                continue;
            }

            $answeredSections[$index] = [...$requestedSections[$index], 'section' => $answer['section']];
            $readItemIds[] = $item->id;
            $readSections[] = [$item->id, $requestedSections[$index]['anchor']];
            $visibilities[] = $item->visibility;
        }
        $deliveredItemIds = $readItemIds;
        $deliveredSections = $readSections;
        $deliveredVisibilities = $visibilities;
        $this->audit->recordRead('instituta_get_sections', $perimeter, $apiKey,
            resolveDeliveredRead: static function (bool $hasMcpResponse) use ($readItemIds, $readSections, $visibilities, &$deliveredItemIds, &$deliveredSections, &$deliveredVisibilities): array {
                $itemIds = $hasMcpResponse ? $deliveredItemIds : $readItemIds;
                $sections = $hasMcpResponse ? $deliveredSections : $readSections;
                $visibility = $hasMcpResponse ? $deliveredVisibilities : $visibilities;

                return [array_values(array_unique($itemIds)), new BrainCallUsageData(
                    $sections === [] ? null : BrainCallUsageData::sectionKeys($sections),
                    VisibilityEnum::mostRestricted($visibility),
                )];
            },
        );
        foreach ($offeredLessons as $index => $answer) {
            if ($this->recordIndexRead($answer)) {
                $item = $lessonItems[$index];
                $answeredSections[$index] = [...$requestedSections[$index], 'section' => $answer['section']];
                $deliveredItemIds[] = $item->id;
                $deliveredSections[] = [$item->id, $requestedSections[$index]['anchor']];
                $deliveredVisibilities[] = $item->visibility;
            }
        }

        return ['sections' => $answeredSections];
    }

    /**
     * Read only the anchor names of already authorised items. Historical items have their own outline loaded.
     *
     * @param  array<array-key, Item>  $items
     * @return array<string, list<string>>
     */
    private function sectionAnchors(array $items): array
    {
        $anchors = [];
        $liveItemIds = [];
        foreach ($items as $item) {
            if ($item->relationLoaded('sections')) {
                $anchors[$item->id] = array_values($item->sections->sortBy('position')->map(static fn (ItemSection $section): string => $section->anchor)->all());
            } else {
                $liveItemIds[$item->id] = true;
            }
        }

        if ($liveItemIds !== []) {
            foreach (ItemSection::query()->useWritePdo()->whereIn('item_id', array_keys($liveItemIds))->orderBy('position')->get(['item_id', 'anchor']) as $section) {
                $anchors[$section->item_id][] = $section->anchor;
            }
        }

        return $anchors;
    }

    /**
     * The product changes applicability, never the items an exact read is allowed to open.
     * Resolve only the requested policy keys, using the same product layers as search.
     *
     * @param  array<array-key, Item>  $items
     * @param  Builder<Item>|Builder<ItemRevision>|null  $authorizedCandidates
     * @return Closure(Item, ItemSection, string): array<string, mixed>
     */
    private function exactSectionPolicy(PerimeterData $perimeter, VaultReadData $read, ?Product $product, array $items, ?Builder $authorizedCandidates): Closure
    {
        $effectiveAt = $read->snapshot->created_at ?? now();
        $policyItems = array_filter($items, static fn (Item $item): bool => SectionRetrievalService::policyScope($item) !== null);
        $company = $product?->company;
        $applicableItems = [];
        $ranking = null;
        if ($product !== null && $company !== null && $policyItems !== [] && $authorizedCandidates !== null) {
            $itemIds = array_values(array_unique(array_map(static fn (Item $item): string => $item->id, $policyItems)));
            $itemKey = $read->usesLiveIndex() ? 'id' : 'item_id';
            $candidates = clone $authorizedCandidates;
            $this->applyProductLayers($candidates, $product, $company);
            $applicableItems = $candidates->whereIn($itemKey, $itemIds)->pluck($itemKey)->flip()->all();
            $resolutionKeys = array_values(array_unique(array_filter(array_map(
                static fn (Item $item): ?string => isset($applicableItems[$item->id]) ? $item->resolution_key : null,
                $policyItems,
            ), static fn (?string $key): bool => $key !== null && $key !== '')));
            $entries = $resolutionKeys === [] ? [] : $this->resolvedEntries($perimeter, $product->id, null, false, $read,
                shouldResolveOnlyPolicies: true, visibleProduct: $product, resolutionKeys: $resolutionKeys, authorizedCandidates: $authorizedCandidates);
            $ranking = $this->policyRanking($product->id, $entries ?? []);
        }

        $productId = $product?->id;

        return static function (Item $item, ItemSection $section, string $trust) use ($productId, $effectiveAt, $applicableItems, $ranking): array {
            $isApplicable = isset($applicableItems[$item->id]);
            $metadata = SectionRetrievalService::metadata($item, $section, $trust, $effectiveAt, $isApplicable ? $productId : null);
            if ($productId === null) {
                return $metadata;
            }

            $isOverridden = isset($ranking?->overriddenItems[$item->id]);
            $hasConflict = $isApplicable && ($ranking?->hasConflict($item) ?? false);
            if (! $isApplicable || $isOverridden || $hasConflict) {
                $metadata['authority'] = 'evidence';
            }

            return [
                ...$metadata,
                'policy_scope' => SectionRetrievalService::policyScope($item),
                'overridden_for_product' => $isOverridden,
                ...($hasConflict ? ['resolution_conflict' => true] : []),
            ];
        };
    }

    /**
     * @param  list<string>|null  $anchors  The outline when the caller asked for anchor hints.
     * @param  Closure(Item, ItemSection, string): array<string, mixed>  $sectionPolicy
     * @return array{section: array<string, mixed>|null, available_anchors?: list<string>}
     */
    private function sectionAnswer(Item $item, ?ItemSection $section, VaultReadData $read, ?array $anchors, Closure $sectionPolicy): array
    {
        if ($section === null) {
            return ['section' => null, ...($anchors === null ? [] : ['available_anchors' => array_slice($anchors, 0, self::MAX_ANCHOR_HINTS)])];
        }

        $payload = $this->sectionPayload($item, $section, $read, $sectionPolicy);
        if ($anchors !== null) {
            $children = array_values(array_filter($anchors, static fn (string $anchor): bool => str_starts_with($anchor, $section->anchor.'/')));
            if ($children !== []) {
                $payload['child_anchors'] = array_slice($children, 0, self::MAX_ANCHOR_HINTS);
            }
        }

        return ['section' => $payload];
    }

    /**
     * Batch exact UUIDs. Unresolved IDs and other references still use the full lookup,
     * including alias resolution and the ordering for ambiguous paths.
     *
     * @param  array<int, string>  $references
     * @return array<string, Item>
     */
    private function findSectionItems(PerimeterData $perimeter, VaultReadData $read, array $references): array
    {
        $ids = array_values(array_filter($references, static fn (string $reference): bool => Str::isUuid($reference) && strtolower($reference) === $reference));
        $items = [];
        if ($ids !== []) {
            $candidates = $this->itemsQuery($perimeter, $read, shouldIncludeParentPolicies: true, shouldIncludeLessonShells: true, itemIds: $ids);
            $items = $candidates->get()->map($this->readItem(...))->keyBy('id')->all();
        }

        foreach (array_diff($references, array_keys($items)) as $reference) {
            $item = $this->findItem($perimeter, $reference, $read, shouldIncludeLessonShells: true);
            if ($item !== null) {
                $items[$reference] = $item;
            }
        }

        return $items;
    }

    /**
     * Share the authorization proof with policy metadata. UUID misses can also name an alias,
     * so add those candidates only when the direct lookup could not open the item.
     *
     * @param  list<string>  $references
     * @param  Builder<Item>|Builder<ItemRevision>|null  $authorizedCandidates
     * @return array<string, Item>
     */
    private function findProductItems(PerimeterData $perimeter, VaultReadData $read, Product $product, array $references, ?Builder &$authorizedCandidates): array
    {
        $referenceService = app(ItemReferenceService::class);
        $uuidByReference = $idsByName = [];
        foreach ($references as $reference) {
            if (Str::isUuid($reference)) {
                $uuidByReference[$reference] = strtolower($reference);

                continue;
            }
            $ids = $referenceService->candidates($perimeter, $reference);
            if ($ids !== [Uuid::NIL]) {
                $idsByName[$reference] = $ids;
            }
        }

        $itemIds = array_values(array_unique(array_merge(array_values($uuidByReference), ...array_values($idsByName))));
        if ($itemIds === []) {
            return [];
        }

        $authorizedCandidates = $this->exactReadCandidates($perimeter, $read, $itemIds);
        $candidates = $this->exactReadItems($authorizedCandidates, $perimeter, $product);
        $itemKey = $read->usesLiveIndex() ? 'id' : 'item_id';
        $items = [];
        $additionalIds = [];
        if ($uuidByReference !== []) {
            $byUuid = (clone $candidates)->whereIn($itemKey, array_values($uuidByReference))->get()->map($this->readItem(...))->keyBy('id');
            foreach ($uuidByReference as $reference => $uuid) {
                $item = $byUuid->get($uuid);
                if ($item !== null) {
                    $items[$reference] = $item;

                    continue;
                }

                $ids = array_values(array_diff($referenceService->candidates($perimeter, (string) $reference), [$uuid, Uuid::NIL]));
                if ($ids !== []) {
                    $idsByName[$reference] = $ids;
                    $additionalIds = [...$additionalIds, ...array_diff($ids, $itemIds)];
                }
            }
        }

        if ($additionalIds !== []) {
            $authorizedCandidates = $this->exactReadCandidates($perimeter, $read, array_values(array_unique([...$itemIds, ...$additionalIds])));
            $candidates = $this->exactReadItems($authorizedCandidates, $perimeter, $product);
        }

        foreach ($idsByName as $reference => $ids) {
            $record = (clone $candidates)->whereIn($itemKey, $ids)
                ->matchingReference((string) $reference, $perimeter, $itemKey, $read->snapshot?->sequence)->first();
            if ($record !== null) {
                $items[$reference] = $this->readItem($record);
            }
        }

        return $items;
    }

    /**
     * Resolve only the requested item/anchor pairs with the database's normal anchor equality.
     * Each branch uses the unique item/anchor index and tags its row with the response position.
     *
     * @param  array<int, array{item: string, anchor: string}>  $requests
     * @param  list<string>  $columns
     * @return array<int, ItemSection>
     */
    private function readLiveSections(array $requests, array $columns = ['item_sections.*']): array
    {
        $sections = null;
        foreach ($requests as $index => $request) {
            $pair = ItemSection::query()->useWritePdo()->select($columns)->selectRaw('? as request_position', [$index])
                ->where('item_id', $request['item'])->where('anchor', $request['anchor']);

            $sections = $sections === null ? $pair : $sections->unionAll($pair);
        }

        return $sections?->get()->keyBy(static fn (ItemSection $section): int => (int) $section->getAttribute('request_position'))->all() ?? [];
    }

    /**
     * @param  Closure(Item, ItemSection, string): array<string, mixed>  $sectionPolicy
     * @return array<string, mixed>
     */
    private function sectionPayload(Item $item, ItemSection $section, VaultReadData $read, Closure $sectionPolicy): array
    {
        $trust = $this->trust($item);

        return [
            'id' => $item->id,
            'stable_key' => $item->stable_key,
            'trust' => $trust,
            'type' => $item->type,
            'area' => $item->area,
            'product_id' => $item->product_id,
            ...$sectionPolicy($item, $section, $trust),
            'anchor' => $section->anchor,
            'heading' => $section->heading,
            'level' => $section->level,
            'body' => $section->body,
            'markdown' => $section->markdown,
            'section_hash' => ItemSection::hashOf($section->markdown),
            'content_hash' => $item->content_hash,
            'token_estimate' => $section->token_estimate,
            'blocks' => $section->blocks ?? [],
            'citation' => $item->citation($section->anchor),
            ...$this->freezeMeta($read->freeze),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $filter
     * @return array<string, mixed>|null
     */
    public function table(
        PerimeterData $perimeter,
        ?ApiKey $apiKey,
        string $id,
        string $tableKey,
        ?array $filter = null,
        ?VaultVersion $snapshot = null,
    ): ?array {
        return $this->readConsistently($perimeter, $snapshot, function (VaultReadData $read) use ($perimeter, $apiKey, $id, $tableKey, $filter): ?array {
            $item = $this->findItem($perimeter, $id, $read);
            if ($item === null) {
                $this->audit->recordRead('instituta_table', $perimeter, $apiKey, []);

                return null;
            }

            $table = $item->relationLoaded('structuredTables')
                ? $item->structuredTables->firstWhere('table_key', $tableKey)
                : $item->structuredTables()->where('table_key', $tableKey)->first();
            if ($table === null) {
                $this->audit->recordRead('instituta_table', $perimeter, $apiKey, [$item->id]);

                return null;
            }

            $rows = $table->loadMissing('rows')->rows->sortBy('position')->values();
            if ($filter !== null && $filter !== []) {
                $rows = $rows->filter(static function ($row) use ($filter): bool {
                    foreach ($filter as $column => $expected) {
                        if (($row->values[$column] ?? null) !== $expected) {
                            return false;
                        }
                    }

                    return true;
                })->values();
            }

            $this->audit->recordRead('instituta_table', $perimeter, $apiKey, [$item->id]);

            return [
                'id' => $item->id,
                'table_key' => $table->table_key,
                'trust' => $this->trust($item),
                'columns' => $table->columns,
                'rows' => $rows->map(static fn ($row): array => $row->values)->all(),
                'citation' => $item->citation(),
                ...$this->freezeMeta($read->freeze),
            ];
        });
    }

    /**
     * @return array<string, mixed>|null
     */
    public function outline(PerimeterData $perimeter, ?ApiKey $apiKey, string $id, ?VaultVersion $snapshot = null, ?Product $policyProduct = null): ?array
    {
        return $this->readConsistently($perimeter, $snapshot, function (VaultReadData $read) use ($perimeter, $apiKey, $id, $policyProduct): ?array {
            $item = $this->findItem($perimeter, $id, $read, knownProduct: $policyProduct);
            if ($item === null) {
                $this->audit->recordRead('instituta_outline', $perimeter, $apiKey, [], usage: new BrainCallUsageData(null));

                return null;
            }

            $sections = $item->loadMissing('sections')->sections->sortBy('position')->values();

            // An outline lists headings without serving any section text.
            $this->audit->recordRead('instituta_outline', $perimeter, $apiKey, [$item->id], usage: new BrainCallUsageData([], $item->visibility));

            return [
                'id' => $item->id,
                'stable_key' => $item->stable_key,
                'trust' => $this->trust($item),
                'path' => $item->path,
                'token_estimate' => $item->token_estimate,
                'sections' => $sections->map(static fn (ItemSection $section): array => [
                    'anchor' => $section->anchor,
                    'heading' => $section->heading,
                    'level' => $section->level,
                    'token_estimate' => $section->token_estimate,
                    'block_types' => array_values(array_unique(array_map(
                        static fn (array $block): string => (string) ($block['type'] ?? 'unknown'),
                        $section->blocks ?? [],
                    ))),
                ])->all(),
                'citation' => $item->citation(),
                ...$this->freezeMeta($read->freeze),
            ];
        });
    }

    /**
     * The entry that applies per resolution key, most specific scope first (product over company
     * over organisation). An active entry always wins over a draft, deprecated or superseded one
     * (#218); an inactive entry shows only when no active one exists for its key, or with
     * `$includeInactive`, and carries its status either way.
     *
     * @return array<string, mixed>|null
     */
    public function resolve(
        PerimeterData $perimeter,
        ?ApiKey $apiKey,
        string $productId,
        ?string $area = null,
        bool $includeInactive = false,
        ?VaultVersion $snapshot = null,
    ): ?array {
        return $this->readConsistently($perimeter, $snapshot, function (VaultReadData $read) use ($perimeter, $apiKey, $productId, $area, $includeInactive): ?array {
            $entries = $this->resolvedEntries($perimeter, $productId, $area, $includeInactive, $read);

            if ($entries === null) {
                $this->audit->recordRead('instituta_resolve', $perimeter, $apiKey, []);

                return null;
            }

            $this->audit->recordRead('instituta_resolve', $perimeter, $apiKey);

            return [
                'product_id' => $productId,
                'entries' => $entries,
                // What reading every resolved entry in full costs (#230).
                'token_estimate' => array_sum(array_column($entries, 'token_estimate')),
                ...$this->freezeMeta($read->freeze),
            ];
        });
    }

    /** @return list<array<string, mixed>> */
    public function resolveForView(PerimeterData $perimeter, string $productId): array
    {
        return $this->readConsistently($perimeter, null,
            fn (VaultReadData $read): array => $this->resolvedEntries($perimeter, $productId, null, false, $read) ?? []);
    }

    /**
     * Select whole rules from one consistent vault read. Resolve each key before filtering areas
     * or destination visibility so a filtered-out winner cannot reactivate an overridden rule.
     *
     * @return array{product_id: string, export: array<string, mixed>}
     */
    public function exportRules(PerimeterData $perimeter, RuleExportRequestData $request): array
    {
        return $this->readConsistently($perimeter, null, function (VaultReadData $read) use ($perimeter, $request): array {
            if ($request->productId === null) {
                $products = app(BrainResolvedService::class)->visibleProducts($perimeter)->with('company')->limit(2)->get();
                if ($products->count() !== 1) {
                    throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Select one product with product_id. Read instituta://me for visible products.');
                }

                $product = $products->sole();
            } else {
                $product = $this->visibleProduct($perimeter, $request->productId);
            }

            if ($product === null) {
                throw new ContractException(ContractErrorCodeEnum::ValidationFailed, app(McpCredentialGuidanceService::class)->productSelector($perimeter));
            }

            $shouldMaterializeSnapshotKeys = ! $read->usesLiveIndex() && DB::getDriverName() === 'pgsql';
            $resolved = $this->resolvedEntries(
                $perimeter, $product->id, null, false, $read, shouldResolveOnlyPolicies: true, visibleProduct: $product,
                shouldMaterializeSnapshotKeys: $shouldMaterializeSnapshotKeys, shouldDescribeExportWinners: true,
            ) ?? [];
            $winners = array_column(array_filter($resolved, static fn (array $entry): bool => ! $entry['overridden_for_product']), null, 'resolution_key');
            $blockedWinnerKeys = [];
            $candidates = $this->searchItemsQuery($perimeter, null, $product->id, $read, $product, $shouldMaterializeSnapshotKeys);
            $this->onlyRules($candidates);

            $candidateTable = $candidates->getModel()->getTable();
            $sources = Source::query()->whereColumn('sources.id', $candidateTable.'.source_id');
            $candidates->whereExists((clone $sources)->whereNull('personal_data_consent_id')->selectRaw('1'))
                ->selectSub($sources->select('default_visibility'), 'export_source_visibility');
            if (! $read->usesLiveIndex()) {
                // A freeze must never publish a rule that was reclassified after it was pinned.
                $candidates->selectSub(Item::query()->whereColumn('items.id', 'item_revisions.item_id')
                    ->whereNull('personal_data_consent_id')->select('visibility'), 'export_current_visibility');
            }

            $rules = [];
            $excluded = ['blocked_winner' => 0, 'conditional' => 0, 'not_governing' => 0, 'not_projectable' => 0, 'overridden' => 0, 'visibility' => 0];
            $effectiveAt = $read->snapshot->created_at ?? now();
            $snapshots = $this->snapshots();
            foreach ($candidates->get() as $record) {
                $item = $snapshots->itemMetadata($record);
                $resolutionKey = (string) $item->resolution_key;
                $winner = $winners[$resolutionKey] ?? null;
                $isInArea = $request->areas === [] || in_array($item->area, $request->areas, true);
                $reason = match (true) {
                    SectionRetrievalService::hasOtherConditions($item) => 'conditional',
                    ($winner['resolution_conflict'] ?? false) => 'not_governing',
                    ! SectionRetrievalService::canGovern($item, $this->trust($item), $effectiveAt, $product->id) => 'not_governing',
                    ! SectionRetrievalService::canProjectWholeRule($item) => 'not_projectable',
                    $resolutionKey !== '' && ($winner['id'] ?? null) !== $item->id => 'overridden',
                    default => null,
                };
                $isOverridden = $reason === 'overridden';
                if ($isOverridden) {
                    $excluded['overridden']++;
                }

                if (! $isInArea || ($isOverridden && ! ($winner['_blocks_rule_export'] ?? false))) {
                    continue;
                }

                $visibility = VisibilityEnum::mostRestricted([
                    $item->visibility,
                    VisibilityEnum::tryFromLoose($record->getAttribute('export_source_visibility')) ?? VisibilityEnum::Restricted,
                    $read->usesLiveIndex() ? $item->visibility : (VisibilityEnum::tryFromLoose($record->getAttribute('export_current_visibility')) ?? VisibilityEnum::Restricted),
                ]);
                $isVisibleAtDestination = $visibility !== VisibilityEnum::Restricted && (! $request->isPublic() || $visibility === VisibilityEnum::Public);
                if ($isOverridden) {
                    if ($isVisibleAtDestination) {
                        $blockedWinnerKeys[$resolutionKey] = true;
                    }

                    continue;
                }

                if (! $isVisibleAtDestination) {
                    $reason = 'visibility';
                }

                if ($reason === null) {
                    $rules[] = $item;
                } else {
                    $excluded[$reason]++;
                }
            }

            $excluded['blocked_winner'] = count($blockedWinnerKeys);
            $vault = $read->usesLiveIndex() && $read->freeze === null ? $snapshots->latest($perimeter) : $read->snapshot;
            $isLimited = $perimeter->isLimited() || $perimeter->maxVisibility !== VisibilityEnum::Restricted
                || ! app(BrainPerimeterQueryService::class)->allowsUnrestrictedScope($perimeter, BrainResourceRegistryService::READ);

            return [
                'product_id' => $product->id,
                'export' => app(RuleExportRendererService::class)->render($request, $rules, $vault?->label, $excluded, $isLimited),
            ];
        });
    }

    /**
     * The resolved entries of a product without the audit row, so the context pack (#224) can
     * reuse them; null when the product is unknown or outside the perimeter.
     *
     * @param  Builder<Item>|null  $allowedLiveItems  Unmaterialized perimeter for this context read.
     * @param  list<string>|null  $resolutionKeys
     * @param  Builder<Item>|Builder<ItemRevision>|null  $authorizedCandidates
     * @return list<array<string, mixed>>|null
     */
    private function resolvedEntries(
        PerimeterData $perimeter,
        string $productId,
        ?string $area,
        bool $includeInactive,
        VaultReadData $read,
        bool $shouldResolveOnlyPolicies = false,
        ?Product $visibleProduct = null,
        bool $shouldMaterializeSnapshotKeys = false,
        bool $shouldDescribeExportWinners = false,
        ?Builder $allowedLiveItems = null,
        ?array $resolutionKeys = null,
        ?Builder $authorizedCandidates = null,
    ): ?array {
        $product = $visibleProduct ?? $this->visibleProduct($perimeter, $productId);
        $company = $product?->company;

        if ($product === null || $company === null) {
            return null;
        }

        $shouldMaterializeKeys = $authorizedCandidates === null && $read->usesLiveIndex() && ($visibleProduct === null || ! app(MysqlKeywordIndexService::class)->canSearchLive());
        $query = ($authorizedCandidates !== null ? clone $authorizedCandidates : ($read->usesLiveIndex()
            ? $this->sourceTrust()->withCurrentLevel($this->applyFreezeFilter(
                ($allowedLiveItems === null ? Item::query()->withinPerimeter($perimeter, shouldMaterializeKeys: $shouldMaterializeKeys) : clone $allowedLiveItems)->select([
                    'id', 'stable_key', 'source_id', 'path', 'commit', 'resolution_key', 'trust_level', 'severity',
                    'organisation_id', 'company_id', 'product_id', 'type', 'area', 'frontmatter',
                    'applies_to', 'title', 'summary', 'visibility', 'token_estimate', 'status', 'superseded_by',
                    'decision_date', 'effective_date', 'review_date',
                ]), $read->freeze,
            ))
            : $this->readRevisions($perimeter, $read, shouldMaterializeKeys: $shouldMaterializeSnapshotKeys)))
            ->where('type', '<>', 'archive')
            ->whereNotNull('resolution_key')
            ->where('resolution_key', '!=', '');

        $this->applyProductLayers($query, $product, $company);

        if ($resolutionKeys !== null) {
            $query->whereIn('resolution_key', $resolutionKeys);
        }

        if ($shouldResolveOnlyPolicies) {
            ProductPolicyScopeService::policies($query);
        }

        if ($area !== null && $area !== '') {
            $query->where('area', $area);
        }

        // Resolve live layers in one statement for a consistent grant window. Within a layer, later
        // candidates of equal precedence win by path, stable key, then item ID.
        $query->orderByRaw('CASE WHEN product_id IS NOT NULL THEN 3 WHEN company_id = ? THEN 2 WHEN company_id IS NOT NULL THEN 1 ELSE 0 END', [$company->id])
            ->orderBy('path')->orderBy('stable_key')->orderBy('id');
        $records = match (true) {
            $authorizedCandidates !== null => $query->lazy(self::EXACT_POLICY_PAGE_SIZE),
            $read->usesLiveIndex() => $query->get(),
            default => $this->sourceTrust()->iterateWithCurrentLevel($query),
        };
        $effectiveAt = $read->snapshot->created_at ?? now();
        $resolved = [];
        $fleetPolicies = [];
        $policyClaims = [];

        foreach ($records as $record) {
            $item = $this->readItem($record);
            $key = (string) $item->resolution_key;
            $trust = $this->trust($item);
            $scope = SectionRetrievalService::policyScope($item);
            $canOverride = SectionRetrievalService::canOverride($item, $trust, $effectiveAt, $productId);
            $layer = match (true) {
                $item->product_id !== null => 'product',
                $item->company_id === $company->id => 'company',
                $item->company_id !== null => 'shared',
                default => 'organisation',
            };
            $policyLayer = $layer.'|'.$scope;
            $previous = $resolved[$key] ?? null;
            $isAuthoritative = $trust === TrustLevelEnum::Authoritative->value;
            $entry = [
                'id' => $item->id,
                'resolution_key' => $key,
                'trust' => $trust,
                'authority' => SectionRetrievalService::canGovern($item, $trust, $effectiveAt, $productId) ? 'governing' : 'evidence',
                ...($isAuthoritative ? ['severity' => $item->severity?->value] : []),
                'applies_to' => $item->applies_to ?: (object) [],
                'title' => $item->title,
                'summary' => $item->summary,
                'visibility' => $item->visibility->value,
                'token_estimate' => $item->token_estimate,
                'policy_scope' => $scope,
                'overridden_for_product' => false,
                ...($shouldDescribeExportWinners ? ['_blocks_rule_export' => $canOverride && ! SectionRetrievalService::canProjectWholeRule($item)] : []),
                ...$this->validity($item),
                'origin' => [
                    'scope_type' => match (true) {
                        $item->product_id !== null => 'product',
                        $item->company_id !== null => 'company',
                        default => 'organisation',
                    },
                    'scope_id' => $item->product_id ?? $item->company_id ?? $item->organisation_id,
                    'source' => $item->source_id,
                    'path' => $item->path,
                    'commit' => $item->commit,
                ],
                'citation' => $item->citation(),
            ];
            if ($scope === 'fleet') {
                $fleetPolicies[$key][] = $entry;
            }

            if ($canOverride) {
                $policyClaims[$key][$policyLayer][$item->source_id] = [$item, $entry];
            }

            if (! $isAuthoritative && ($previous['trust'] ?? null) === TrustLevelEnum::Authoritative->value) {
                continue;
            }

            if ($trust === ($previous['trust'] ?? null) && ! $includeInactive && ! $item->status->isCurrent()
                && $previous['status'] === ItemStatusEnum::Active->value) {
                continue;
            }

            if ($scope !== null && ($previous['policy_scope'] ?? null) !== null && $previous['_can_override']
                && ($previous['policy_scope'] === 'product' && $scope === 'fleet' || ! $includeInactive && ! $canOverride)) {
                continue;
            }

            $resolved[$key] = [...$entry, '_can_override' => $canOverride, '_policy_layer' => $policyLayer];
        }

        ksort($resolved);

        $competingItems = new ModelCollection;
        foreach ($resolved as $key => $entry) {
            $claims = $policyClaims[$key][$entry['_policy_layer']] ?? [];
            if (count($claims) > 1) {
                foreach ($claims as [$item]) {
                    $competingItems->push($item);
                }
            }
        }
        $competingItems->loadMissing('sections');

        $entries = [];
        foreach ($resolved as $key => $entry) {
            $claims = $policyClaims[$key][$entry['_policy_layer']] ?? [];
            $distinctClaims = [];
            $projectableCopy = null;
            if (count($claims) > 1) {
                foreach ($claims as [$item, $claim]) {
                    $distinctClaims[$this->policyClaimFingerprint($item)] = $claim;
                    if (SectionRetrievalService::canProjectWholeRule($item)) {
                        $projectableCopy = $claim;
                    }
                }
            }
            if (count($distinctClaims) > 1) {
                foreach ($distinctClaims as $claim) {
                    unset($claim['severity']);
                    $entries[] = [...$claim, 'trust' => TrustLevelEnum::Untrusted->value, 'authority' => 'evidence', 'resolution_conflict' => true];
                }

                continue;
            }

            // A generated mirror cannot supply a whole rule, so retain its equivalent canonical copy.
            if ($projectableCopy !== null && $entry['_can_override']
                && ! SectionRetrievalService::canProjectWholeRule($claims[$entry['origin']['source']][0])) {
                $entry = [...$entry, ...$projectableCopy];
            }

            $hasProductPolicy = $entry['policy_scope'] === 'product' && $entry['_can_override'];
            unset($entry['_can_override'], $entry['_policy_layer']);
            $entries[] = $entry;

            if ($hasProductPolicy) {
                foreach ($fleetPolicies[$key] ?? [] as $fleetPolicy) {
                    $entries[] = [...$fleetPolicy, 'overridden_for_product' => true];
                }
            }
        }

        return $entries;
    }

    /** Compare governing text and scope while ignoring the source path and revision identifiers. */
    private function policyClaimFingerprint(Item $item): string
    {
        if ($item->sections->isEmpty()) {
            // A summary without indexed body text cannot establish that two claims agree.
            return $item->id;
        }

        return hash('sha256', serialize([
            $item->type, $item->organisation_id, $item->company_id, $item->product_id,
            $item->visibility->value, $item->area, SectionRetrievalService::declaredProduct($item),
            $item->severity?->value, $item->applies_to, $this->validity($item),
            SectionRetrievalService::ruleStatement($item),
            $item->sections->sortBy('position')->values()->map(static fn (ItemSection $section): array => [
                $section->heading,
                $section->level,
                Str::chopStart(str_replace(["\r\n", "\r"], "\n", $section->markdown ?? $section->body), "<!-- Generated from the canonical rule. -->\n\n"),
            ])->all(),
        ]));
    }

    /** @param  list<array<string, mixed>>  $entries */
    private function policyRanking(string $productId, array $entries): ProductPolicyRankingData
    {
        $overriddenItems = [];
        $winners = array_column(array_filter($entries, static fn (array $entry): bool => $entry['policy_scope'] === 'product'), 'id', 'resolution_key');
        foreach ($entries as $entry) {
            if ($entry['overridden_for_product'] && isset($winners[$entry['resolution_key']])) {
                $overriddenItems[$entry['id']] = $winners[$entry['resolution_key']];
            }
        }

        $conflictingKeys = array_fill_keys(array_column(array_filter($entries,
            static fn (array $entry): bool => $entry['resolution_conflict'] ?? false), 'resolution_key'), true);

        return new ProductPolicyRankingData($productId, $overriddenItems, conflictingKeys: $conflictingKeys);
    }

    /**
     * @return array<string, mixed>
     */
    public function graph(
        PerimeterData $perimeter,
        ?ApiKey $apiKey,
        string $id,
        int $depth = 1,
        ?VaultVersion $snapshot = null,
    ): array {
        return $this->readConsistently($perimeter, $snapshot, function (VaultReadData $read) use ($perimeter, $apiKey, $id, $depth): array {
            $depth = max(1, min(2, $depth));
            $item = $this->findItem($perimeter, $id, $read);
            if ($item === null) {
                $this->audit->recordRead('instituta_graph', $perimeter, $apiKey, []);

                return ['nodes' => [], 'edges' => [], ...$this->freezeMeta($read->freeze)];
            }

            $nodes = [
                $item->id => [
                    'id' => $item->id,
                    'title' => $item->title,
                    'trust' => $this->trust($item),
                    'area' => $item->area,
                ],
            ];
            $edges = [];
            $frontier = [$item->id => $item];
            $visibleItems = $this->itemsQuery($perimeter, $read);

            for ($level = 0; $level < $depth; $level++) {
                $next = [];
                foreach ($this->graphLinkBatches($frontier, $read) as $links) {
                    $neighbours = (clone $visibleItems)
                        ->whereIn($read->usesLiveIndex() ? 'id' : 'item_id', $links->pluck('to_item_id')->unique()->all())
                        ->get()->map($this->readItem(...))->keyBy('id');
                    $anchors = app(LinkSectionService::class)->anchors(
                        $links->filter(static fn (ItemLink $link): bool => $link->to_item_id !== null && $neighbours->has($link->to_item_id))
                            ->mapWithKeys(static fn (ItemLink $link): array => [$link->from_item_id.$link->target => [$link->target, (string) $link->to_item_id]])->all(),
                        $read->usesLiveIndex() ? null : $neighbours,
                    );

                    foreach ($links as $link) {
                        $neighbour = $neighbours->get($link->to_item_id);
                        if ($neighbour === null) {
                            continue;
                        }

                        $nodes[$neighbour->id] = [
                            'id' => $neighbour->id,
                            'title' => $neighbour->title,
                            'trust' => $this->trust($neighbour),
                            'area' => $neighbour->area,
                        ];
                        $edges[] = [
                            'from' => $link->from_item_id,
                            'to' => $neighbour->id,
                            'to_section' => $anchors[$link->from_item_id.$link->target] ?? null,
                            'relation' => $link->relation,
                            'origin' => $link->origin,
                            'trust' => $nodes[$link->from_item_id]['trust'],
                        ];
                        $next[$neighbour->id] = $neighbour;
                    }
                }
                $frontier = $next;
            }

            $this->audit->recordRead('instituta_graph', $perimeter, $apiKey, array_keys($nodes));

            return [
                'nodes' => array_values($nodes),
                'edges' => $edges,
                ...$this->freezeMeta($read->freeze),
            ];
        });
    }

    /**
     * The graph can expose a whole layer. Bound the lookups at both ends of each edge
     * even if one document links to thousands of other items.
     *
     * @param  array<string, Item>  $frontier
     * @return iterable<Enumerable<int, ItemLink>>
     */
    private function graphLinkBatches(array $frontier, VaultReadData $read): iterable
    {
        if (! $read->usesLiveIndex()) {
            yield from collect($frontier)->flatMap(static fn (Item $node) => $node->outboundLinks)
                ->whereNotNull('to_item_id')->values()->chunk(self::GRAPH_BATCH_SIZE);

            return;
        }

        foreach (array_chunk(array_keys($frontier), self::GRAPH_BATCH_SIZE) as $itemIds) {
            yield from ItemLink::query()->whereIn('from_item_id', $itemIds)->whereNotNull('to_item_id')
                ->select(['id', 'from_item_id', 'to_item_id', 'target', 'relation', 'origin'])
                ->lazyById(self::GRAPH_BATCH_SIZE)->chunk(self::GRAPH_BATCH_SIZE);
        }
    }

    /** Reads the last committed freeze, even inside a decision whose snapshot is older. */
    public function isFrozen(PerimeterData $perimeter): bool
    {
        return $this->activeFreeze($perimeter, isLocking: true) !== null;
    }

    /**
     * Bound both proofs to the requested items and the peers needed to rank their policy keys.
     *
     * @param  list<string>  $itemIds
     * @return Builder<Item>|Builder<ItemRevision>
     */
    private function exactReadCandidates(PerimeterData $perimeter, VaultReadData $read, array $itemIds): Builder
    {
        if (! $read->usesLiveIndex()) {
            return $this->readRevisions($perimeter, $read, itemIds: $itemIds, shouldIncludePolicyPeers: true);
        }

        [$organisationId] = app(PerimeterScopeColumnsService::class)->columnsFor($perimeter);
        $organisationItems = Item::query()->useWritePdo()->where('organisation_id', $organisationId);
        $policyKeys = (clone $organisationItems)->whereKey($itemIds)->where('resolution_key', '<>', '')->select('resolution_key');
        $peerIds = $organisationItems->whereIn('resolution_key', $policyKeys)->pluck('id')->all();
        $candidateIds = array_values(array_unique([...$itemIds, ...$peerIds]));

        return $this->sourceTrust()->withCurrentLevel($this->applyFreezeFilter(
            app(BrainPerimeterQueryService::class)->restrict(Item::query(), $perimeter, recordIds: $candidateIds), $read->freeze,
        ));
    }

    /**
     * @param  Builder<Item>|Builder<ItemRevision>  $authorizedCandidates
     * @return Builder<Item>|Builder<ItemRevision>
     */
    private function exactReadItems(Builder $authorizedCandidates, PerimeterData $perimeter, ?Product $product): Builder
    {
        $candidates = clone $authorizedCandidates;
        app(SharedSourceReadService::class)->applyProductLayer($candidates, $perimeter, shouldIncludeParentPolicies: true, knownProduct: $product);

        return $candidates;
    }

    /** @param Builder<Item>|Builder<ItemRevision>|null $authorizedCandidates */
    private function findItem(PerimeterData $perimeter, string $id, VaultReadData $read, bool $shouldIncludeLessonShells = false, ?Product $knownProduct = null, ?Builder &$authorizedCandidates = null): ?Item
    {
        if ($knownProduct !== null) {
            $item = $this->findProductItems($perimeter, $read, $knownProduct, [$id], $authorizedCandidates)[$id] ?? null;
        } else {
            $item = $read->usesLiveIndex()
                ? $this->liveItems($perimeter, $read, shouldIncludeParentPolicies: true, recordIds: app(ItemReferenceService::class)->candidates($perimeter, $id))
                    ->matchingReference($id, $perimeter)->first()
                : ($read->snapshot === null ? null : $this->snapshots()->find($perimeter, $read->snapshot, $id, $read->isPublishedFallback));
        }

        return $item !== null && ! $shouldIncludeLessonShells && $this->isLessonShell($item) ? null : $item;
    }

    private function isLessonShell(Item $item): bool
    {
        return AgentLessonService::isReservedPath($item->path) && ! Source::query()->useWritePdo()->whereKey($item->source_id)
            ->where('provider', '<>', SourceProviderEnum::Native->value)->exists();
    }

    private function readSection(Item $item, string $anchor): ?ItemSection
    {
        return $item->relationLoaded('sections')
            ? $item->sections->firstWhere('anchor', $anchor)
            : $item->sections()->where('anchor', $anchor)->first();
    }

    /**
     * @param  list<string>|null  $recordIds
     * @param  Builder<Item>|null  $allowedLiveItems
     * @return Builder<Item>
     */
    private function liveItems(PerimeterData $perimeter, VaultReadData $read, bool $shouldMaterializeKeys = false, bool $shouldIncludeParentPolicies = false, ?array $recordIds = null, ?Builder $allowedLiveItems = null): Builder
    {
        $items = app(SharedSourceReadService::class)->productLayer(
            $allowedLiveItems === null ? app(BrainPerimeterQueryService::class)->restrict(Item::query(), $perimeter, shouldMaterializeKeys: $shouldMaterializeKeys, recordIds: $recordIds) : clone $allowedLiveItems,
            $perimeter, $shouldIncludeParentPolicies,
        );

        return $this->sourceTrust()->withCurrentLevel($this->applyFreezeFilter($items, $read->freeze));
    }

    /**
     * @param  list<string>|null  $itemIds
     * @param  Builder<Item>|null  $allowedLiveItems
     * @return Builder<Item>|Builder<ItemRevision>
     */
    private function itemsQuery(PerimeterData $perimeter, VaultReadData $read, bool $shouldMaterializeKeys = false, bool $shouldIncludeParentPolicies = false, bool $shouldIncludeLessonShells = false, ?array $itemIds = null, ?Builder $allowedLiveItems = null): Builder
    {
        $items = $read->usesLiveIndex()
            ? $this->liveItems($perimeter, $read, $shouldMaterializeKeys, $shouldIncludeParentPolicies, $itemIds, $allowedLiveItems)
            : app(SharedSourceReadService::class)->productLayer($this->readRevisions($perimeter, $read, $shouldMaterializeKeys, $itemIds), $perimeter, $shouldIncludeParentPolicies);

        if (! $shouldIncludeLessonShells) {
            $items->where(fn ($normal) => $normal->where('path', 'not like', AgentLessonService::PATH_PREFIX.'%')
                ->orWhereNotIn('source_id', Source::query()->where('provider', SourceProviderEnum::Native->value)->select('id')));
        }

        return $items;
    }

    /**
     * @param  list<string>|null  $itemIds
     * @return Builder<ItemRevision>
     */
    private function readRevisions(PerimeterData $perimeter, VaultReadData $read, bool $shouldMaterializeKeys = false, ?array $itemIds = null, bool $shouldIncludePolicyPeers = false): Builder
    {
        if ($read->snapshot === null) {
            return ItemRevision::query()->whereRaw('1 = 0');
        }

        return $this->snapshots()->revisions($perimeter, $read->snapshot, $read->isPublishedFallback, $shouldMaterializeKeys, $itemIds, $shouldIncludePolicyPeers);
    }

    private function readItem(Item|ItemRevision $record): Item
    {
        return $record instanceof Item ? $record : $this->snapshots()->item($record);
    }

    private function snapshots(): VaultSnapshotService
    {
        return app(VaultSnapshotService::class);
    }

    /**
     * Finish snapshot, keyword-only, and empty reads immediately. When a live read needs an
     * embedding, release the lock for the provider call and reselect the vault and perimeter
     * against the current data before using the vector.
     *
     * @template TResult of array
     *
     * @param  Closure(VaultReadData, ?QueryEmbeddingData, bool): TResult  $read
     * @param  (Closure(): ?string)|null  $lessonQuery
     * @return TResult
     */
    private function readWithQueryEmbedding(
        PerimeterData $perimeter,
        ?VaultVersion $snapshot,
        string $query,
        ?string $area,
        ?string $productId,
        string $mode,
        Closure $read,
        ?int $embeddingTimeoutSeconds,
        ?Closure $lessonQuery = null,
    ): array {
        $canEmbedSections = $mode !== HybridSearchService::MODE_KEYWORD && HybridSearchService::isSemanticAvailable();
        [$result, $input, $isSectionEmbedding] = $this->readConsistently($perimeter, $snapshot, function (VaultReadData $selection) use ($perimeter, $area, $productId, $query, $canEmbedSections, $read, $lessonQuery): array {
            if ($selection->usesLiveIndex()) {
                // When section search already embeds the query, lesson recall can reuse that vector.
                if ($canEmbedSections && $this->searchItemsQuery($perimeter, $area, $productId, $selection)->exists()) {
                    return [null, $query, true];
                }

                $input = $selection->freeze === null ? $lessonQuery?->__invoke() : null;
                if ($input !== null) {
                    return [null, $input, false];
                }
            }

            return [$read($selection, null, false), null, false];
        });

        if ($result !== null) {
            return $result;
        }

        $embedding = app(BrainEmbeddingService::class)->embedQuery($input, $embeddingTimeoutSeconds);

        return $this->readConsistently($perimeter, $snapshot, fn (VaultReadData $selection): array => $read($selection, $embedding, $isSectionEmbedding));
    }

    /**
     * @template TResult
     *
     * @param  Closure(VaultReadData): TResult  $read
     * @return TResult
     */
    private function readConsistently(PerimeterData $perimeter, ?VaultVersion $snapshot, Closure $read): mixed
    {
        $connection = DB::connection();
        $isStandaloneMysqlRead = $connection->getDriverName() === 'mysql' && $connection->transactionLevel() === 0;
        $readFailure = null;

        try {
            return $this->readVaultSnapshot($connection, $perimeter, $snapshot, $read, $isStandaloneMysqlRead, $readFailure);
        } catch (PDOException $exception) {
            // Rollback can surface 2006 even when the interrupted query failed with 2013.
            if ($connection->transactionLevel() !== 0 || ! $isStandaloneMysqlRead || $readFailure === null
                || ($exception->errorInfo[1] ?? null) !== self::MYSQL_SERVER_GONE_AWAY) {
                throw $exception;
            }

            $retryReadFailure = null;

            try {
                $connection->reconnect();

                return $this->readVaultSnapshot($connection, $perimeter, $snapshot, $read, $isStandaloneMysqlRead, $retryReadFailure);
            } catch (PDOException $retryFailure) {
                throw new VaultReadRetryException($retryFailure, $readFailure);
            }
        }
    }

    /**
     * MySQL repeatable reads see the draft marker and its rows from one committed snapshot.
     * Other isolation levels need the same fence as draft creation and publication.
     *
     * @template TResult
     *
     * @param  Closure(VaultReadData): TResult  $read
     * @param  PDOException|null  $readFailure  Captures a read failure before rollback can replace it.
     * @return TResult
     */
    private function readVaultSnapshot(Connection $connection, PerimeterData $perimeter, ?VaultVersion $snapshot, Closure $read, bool $isStandaloneMysqlRead, ?PDOException &$readFailure): mixed
    {
        $hasCommittedSnapshot = $isStandaloneMysqlRead
            && $connection->scalar('select @@transaction_isolation', [], false) === 'REPEATABLE-READ';

        return $connection->transaction(function () use ($perimeter, $snapshot, $read, $hasCommittedSnapshot, &$readFailure) {
            $readFailure = null;

            try {
                [$organisationId] = app(PerimeterScopeColumnsService::class)->columnsFor($perimeter);
                if (! $hasCommittedSnapshot) {
                    Organisation::query()->sharedLock()->find($organisationId, ['id']);
                }

                $freeze = $this->activeFreeze($perimeter);
                $published = $freeze === null ? $snapshot : $freeze->vaultVersion;
                $selection = match (true) {
                    $published?->sequence !== null => new VaultReadData($published, freeze: $freeze),
                    $organisationId !== null && $this->snapshots()->hasDraft($organisationId) => new VaultReadData(
                        $freeze === null ? $this->snapshots()->latest($perimeter) : null, isPublishedFallback: true, freeze: $freeze,
                    ),
                    default => new VaultReadData(null, freeze: $freeze),
                };

                return $read($selection);
            } catch (PDOException $exception) {
                $readFailure = $exception;

                throw $exception;
            }
        }, attempts: 3);
    }

    /**
     * A selected product narrows the existing perimeter and freeze. Include its parent layers
     * only when it inherits them and the caller's perimeter already covers them.
     *
     * @param  Builder<Item>|null  $allowedLiveItems
     * @param  list<string>|null  $itemIds  Restricts the read to known candidates.
     * @return Builder<Item>|Builder<ItemRevision>
     */
    private function searchItemsQuery(
        PerimeterData $perimeter,
        ?string $area,
        ?string $productId,
        VaultReadData $read,
        ?Product $visibleProduct = null,
        bool $shouldMaterializeSnapshotKeys = false,
        ?Builder $allowedLiveItems = null,
        ?array $itemIds = null,
    ): Builder {
        // The MySQL index probes a small candidate page. Materializing all authorized keys
        // would duplicate work for that page and for the context reads that reuse this query.
        $shouldMaterializeKeys = $shouldMaterializeSnapshotKeys || ($read->usesLiveIndex()
            && (DB::getDriverName() !== 'mysql' || ! app(MysqlKeywordIndexService::class)->canSearchLive()));
        $items = $this->itemsQuery($perimeter, $read, shouldMaterializeKeys: $shouldMaterializeKeys, shouldIncludeParentPolicies: true, itemIds: $itemIds, allowedLiveItems: $allowedLiveItems)->where('type', '<>', 'archive');

        if ($area !== null && $area !== '') {
            $items->where('area', $area);
        }

        if ($productId === null) {
            return $items;
        }

        $product = $visibleProduct ?? $this->visibleProduct($perimeter, $productId);
        $company = $product?->company;

        if ($product === null || $company === null) {
            return $items->whereRaw('1 = 0');
        }

        $this->applyProductLayers($items, $product, $company, includeShared: true);

        return $items;
    }

    /**
     * Fleet policies apply if the perimeter already allows the parent source. Other parent
     * entries depend on product inheritance. Explicit sharing retains its own eligibility.
     *
     * @param  Builder<Item>|Builder<ItemRevision>  $items
     */
    private function applyProductLayers(Builder $items, Product $product, Company $company, bool $includeShared = false): void
    {
        ProductPolicyScopeService::matchProduct($items, $product);
        $items->where('organisation_id', $company->organisation_id)
            ->where(function (Builder $productScope) use ($company, $product, $includeShared): void {
                $productScope->where('product_id', $product->id)
                    ->orWhere(function (Builder $parents) use ($product, $company): void {
                        $parents->whereNull('product_id')->where(fn (Builder $matchingCompany) => $matchingCompany
                            ->where('company_id', $company->id)->orWhereNull('company_id'));

                        if (! $product->inherits_from_parent) {
                            ProductPolicyScopeService::policies($parents);
                        }
                    });

                if ($product->inherits_from_parent) {
                    $productScope->orWhere(function (Builder $shared) use ($company, $includeShared): void {
                        $shared->whereIn('source_id', app(SharedSourceReadService::class)
                            ->sourcesFor($company->organisation_id, $company->id)->select('id'));

                        if (! $includeShared) {
                            ProductPolicyScopeService::policies($shared);
                        }
                    });
                }
            });
    }

    /**
     * @param  Builder<Item>  $query
     * @return Builder<Item>
     */
    private function applyFreezeFilter(Builder $query, ?ContextFreeze $freeze): Builder
    {
        if ($freeze === null) {
            return $query;
        }

        $vault = $freeze->vaultVersion;
        if ($vault === null) {
            return $query->whereRaw('1 = 0');
        }

        $commits = $vault->source_commits;
        if ($commits === []) {
            return $query->whereRaw('1 = 0');
        }

        $query->where(function (Builder $builder) use ($commits): void {
            foreach ($commits as $sourceId => $commit) {
                $builder->orWhere(function (Builder $inner) use ($sourceId, $commit): void {
                    $inner->where('source_id', $sourceId)
                        ->where('commit', $commit);
                });
            }
        });

        return $query;
    }

    private function activeFreeze(PerimeterData $perimeter, bool $isLocking = false): ?ContextFreeze
    {
        $query = ContextFreeze::query()->active()->with('vaultVersion')->when($isLocking, fn ($freezes) => $freezes->useWritePdo()->sharedLock());

        return match ($perimeter->scopeType) {
            ScopeTypeEnum::Organisation => $query
                ->where('organisation_id', $perimeter->scopeId)
                ->whereNull('company_id')
                ->whereNull('product_id')
                ->first(),
            ScopeTypeEnum::Company => $query
                ->where('company_id', $perimeter->scopeId)
                ->whereNull('product_id')
                ->first(),
            ScopeTypeEnum::Product => $query
                ->where('product_id', $perimeter->scopeId)
                ->first(),
        };
    }

    /**
     * @return array{frozen?: true, vault_version_id?: string, label?: string}
     */
    private function freezeMeta(?ContextFreeze $freeze): array
    {
        if ($freeze === null) {
            return [];
        }

        /** @var VaultVersion|null $vault */
        $vault = $freeze->vaultVersion;
        $label = $vault?->label;
        if ($label === null || $label === '') {
            return [
                'frozen' => true,
                'vault_version_id' => $freeze->vault_version_id,
            ];
        }

        return [
            'frozen' => true,
            'vault_version_id' => $freeze->vault_version_id,
            'label' => $label,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(Item $item): array
    {
        $trust = $this->trust($item);

        return [
            'id' => $item->id,
            'stable_key' => $item->stable_key,
            'title' => $item->title,
            'trust' => $trust,
            ...($trust === TrustLevelEnum::Authoritative->value ? ['severity' => $item->severity?->value] : []),
            'applies_to' => $item->applies_to ?: (object) [],
            'summary' => $item->summary,
            'area' => $item->area,
            'type' => $item->type,
            'visibility' => $item->visibility->value,
            'token_estimate' => $item->token_estimate,
            ...$this->validity($item),
            'origin' => [
                'scope_type' => $item->product_id !== null
                    ? 'product'
                    : ($item->company_id !== null ? 'company' : 'organisation'),
                'scope_id' => $item->product_id ?? $item->company_id ?? $item->organisation_id,
                'source' => $item->source_id,
                'path' => $item->path,
                'commit' => $item->commit,
                'content_hash' => $item->content_hash,
            ],
            'citation' => $item->citation(),
        ];
    }

    /**
     * Whether the entry is still valid (#218), so an agent prefers current rules and says when it
     * relies on an old one.
     *
     * @return array{status: string, superseded_by: string|null, decision_date: string|null, effective_date: string|null, review_date: string|null, is_review_overdue: bool}
     */
    private function validity(Item $item): array
    {
        return [
            'status' => $item->status->value,
            'superseded_by' => $item->superseded_by,
            'decision_date' => $item->decision_date?->toDateString(),
            'effective_date' => $item->effective_date?->toDateString(),
            'review_date' => $item->review_date?->toDateString(),
            'is_review_overdue' => $item->review_date !== null && $item->review_date->isPast(),
        ];
    }

    private function visibleProduct(PerimeterData $perimeter, string $productId): ?Product
    {
        if (! Str::isUuid($productId)) {
            return null;
        }

        return app(BrainResolvedService::class)->findVisibleProduct($perimeter, $productId);
    }

    /** Resolve explicit MCP selectors without disclosing inaccessible products. */
    public function productIdForSelector(PerimeterData $perimeter, ?string $selector): ?string
    {
        return $this->productForSelector($perimeter, $selector)?->id;
    }

    /** Keep the validated product and its parent available for the same read. */
    public function productForSelector(PerimeterData $perimeter, ?string $selector): ?Product
    {
        if ($selector === null) {
            return null;
        }

        return $this->visibleProduct($perimeter, $selector) ?? throw new ContractException(
            ContractErrorCodeEnum::ValidationFailed, app(McpCredentialGuidanceService::class)->productSelector($perimeter),
        );
    }
}
