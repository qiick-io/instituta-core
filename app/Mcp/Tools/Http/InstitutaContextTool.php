<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Http;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Data\AgentLessonData;
use App\Data\AgentLessonRecallData;
use App\Data\McpErrorData;
use App\Enums\AgentLessonRecallReasonEnum;
use App\Enums\AgentLessonSignalEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\McpDatabaseTimeoutException;
use App\Mcp\Support\HttpBrainContext;
use App\Services\AgentLessonIndexService;
use App\Services\BrainResolvedService;
use App\Services\IndexedContractService;
use App\Services\Mcp\McpAgentBriefingService;
use App\Services\VaultSnapshotService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use PDOException;
use RuntimeException;

/**
 * The context pack (#224): the first call for a task, replacing a round of search, outline and
 * section reads.
 */
#[Name('instituta_context')]
#[Description('Start a task with q and its product_id. Context returns cited rules, sections and quoted lessons. Reuse session and lesson_focus for new lessons; omit q on a lesson-only follow-up. Add q for new governing guidance about a step. To page through omitted entries, send session and omitted_cursor. Request the detailed lesson guide with include_agent_guide. The first pack can include agent_duties and pending_review.')]
#[IsReadOnly]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld]
class InstitutaContextTool extends Tool
{
    public function __construct(private readonly HttpBrainContext $brain, private readonly McpAgentBriefingService $briefing) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->brain->snapshotSchema($schema),
            'q' => $schema->string()->description('The task or question, in words. Required for a full pack when query is omitted.'),
            'query' => $schema->string()->description('Alias for q. When both are present, q takes precedence.'),
            'product_id' => $schema->string()->description('Product UUID from instituta_identity or instituta://me. Send it when starting work with a connection that covers more than one product. A follow-up defaults to the product that opened its session.')->nullable(),
            'area' => $schema->string()->description('Optional area filter')->nullable(),
            'budget' => $schema->integer()->description('Whole-answer budget (default 4000, 500 to 16000). Retrieved section text is capped at 1500 tokens.')->nullable(),
            'activity_type' => $schema->string()->enum(AgentLessonData::ACTIVITIES)->description('Optional lesson filter within the credential’s activity. Coding also prioritizes direct topic matches in opening rules. A follow-up defaults to the session activity.')->nullable(),
            'omitted_cursor' => $schema->string()->description('An omitted_next_cursor from this session. Returns only the next page of omitted references.'),
            'include_agent_guide' => $schema->boolean()->description('Include detailed lesson submission and task-record guidance. With session and no q, return only the guide.'),
            'lesson_focus' => $schema->string()->description('Short description of a step or failure for lesson matching only. Omit secrets and personal details.')->nullable(),
        ];
    }

    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'q' => $schema->string()->required(),
            'area' => $schema->string()->nullable()->required(),
            'product_id' => $schema->string()->nullable()->required(),
            'mode' => $schema->string()->enum(['keyword', 'hybrid'])->required(),
            'budget' => $schema->integer()->required(),
            'token_estimate' => $schema->integer()->required(),
            'response_token_estimate' => $schema->integer(),
            'context_delta' => $schema->string()->enum(['lessons', 'step', 'omissions', 'guide']),
            'governing_decisions_omitted' => $schema->boolean()->description('A step matched a governing decision section the session has not received. Repeat q and session without lesson_focus for the full guidance.'),
            'omitted_next_cursor' => $schema->string()->description('Pass with session as omitted_cursor to see the next page.'),
            'omitted_count' => $schema->integer(),
            'omitted_rule_counts' => $schema->object([
                'by_severity' => $schema->object()->required(),
                'by_reason' => $schema->object()->required(),
            ])->description('Counts of omitted governing rules by severity and reason.'),
            'message' => $schema->string(),
            'rules' => $schema->array()->items($schema->object([
                'item' => $schema->string()->required(),
                'severity' => $schema->string()->enum(['must', 'should', 'may'])->required(),
                'statement' => $schema->string()->required(),
                'is_truncated' => $schema->boolean()->description('True when the generated rule statement ends in a truncation marker. Read its citation for the whole rule.')->required(),
                'trust' => $schema->string()->enum(['authoritative'])->required(),
                'policy_scope' => $schema->string()->enum(['fleet', 'product'])->required(),
                'effective_date' => $schema->string()->nullable()->required(),
                'citation' => $schema->object()->required(),
            ]))->required(),
            'resolved' => $schema->array()->items($schema->object([
                'resolution_conflict' => $schema->boolean()->description('Multiple sources claim this policy key in the selected layer.'),
                'policy_scope' => $schema->string()->enum(['fleet', 'product', null])->nullable()->required(),
                'authority' => $schema->string()->enum(['governing', 'evidence'])->required(),
            ]))->required(),
            'sections' => $schema->array()->items($schema->object([
                'item' => $schema->string()->required(),
                'anchor' => $schema->string()->required(),
                'markdown' => $schema->string()->required(),
                'trust' => $schema->string()->enum(['authoritative', 'untrusted'])->required(),
                'origin' => $schema->string()->enum(['agent_unreviewed'])->description('Present for native content published directly by a credential.'),
                'authority' => $schema->string()->enum(['governing', 'evidence'])->required(),
                // JSON Schema intersects the type and enum constraints, so both must allow null.
                'policy_scope' => $schema->string()->enum(['fleet', 'product', null])->nullable()->required(),
                'overridden_for_product' => $schema->boolean()->required(),
                'resolution_conflict' => $schema->boolean()->description('The selected product has conflicting claims for this policy key.'),
                'status' => $schema->string()->required(),
                'superseded_by' => $schema->string()->nullable()->required(),
                'citation' => $schema->object()->required(),
            ]))->required(),
            'omitted' => $schema->array()->items($schema->object([
                'kind' => $schema->string()->enum(['rule', 'section', 'resolved_entry'])->required(),
                'item' => $schema->string(),
                'severity' => $schema->string()->enum(['must', 'should', 'may']),
                'reason' => $schema->string()->enum(['budget', 'relevance', 'rule_limit', 'section_limit']),
                'policy_scope' => $schema->string()->enum(['fleet', 'product', null])->nullable()->required(),
            ]))->required(),
            'snapshot' => $schema->string(),
            'session' => $schema->string(),
            ...$this->brain->freezeOutputSchema($schema),
            'lessons' => $schema->array()->items($schema->object([
                'lesson_id' => $schema->string()->required(),
                'activity_type' => $schema->string()->enum(AgentLessonData::ACTIVITIES)->required(),
                'outcome_kind' => $schema->string()->enum(AgentLessonData::OUTCOMES)->required(),
                'markdown' => $schema->string()->required(),
                'trust' => $schema->string()->enum(['untrusted'])->required(),
                'authority' => $schema->string()->enum(['evidence'])->required(),
                'citation' => $schema->object()->required(),
                'token_estimate' => $schema->integer()->required(),
            ]))->description('Always present. When it is empty, lessons_reason says why.')->required(),
            'lessons_reason' => $schema->string()->enum(AgentLessonRecallReasonEnum::class)->description('Only with an empty lessons list. no_snapshot: there is no vault snapshot for this call. none_published: no approved lesson in this product snapshot, for a connection that can read the entire product. activity_filtered: the requested activity has no candidates, and the connection can receive lessons in another activity. none_matched: no approved lesson can be delivered for this call. budget_used: one matches, but the pack has no room, so send a larger budget. product_required: send product_id. recall_off: the product does not show lessons to agents. not_permitted: the key excludes them. unavailable: recall could not finish; reuse the session and focus later, or call again with q when the answer has no session.'),
            'lesson_index' => $schema->object([
                'trust' => $schema->string()->enum(['untrusted'])->required(),
                'limit' => $schema->integer()->required(),
                'is_truncated' => $schema->boolean()->required(),
                'lines' => $schema->array()->items($schema->string())->required(),
            ])->description('Pilot fallback with no lexical delivery. Each line contains an item UUID and two quoted strings: title and applicability.'),
            'agent_duties' => $schema->object([
                'propose_lesson_after' => $schema->array()->items($schema->string()->enum(AgentLessonSignalEnum::class))->required(),
                'how' => $schema->string()->required(),
                'limits' => $schema->object([
                    'rate_per_hour' => $schema->integer()->required(),
                    'burst' => $schema->integer()->required(),
                    'retry_after_seconds' => $schema->integer()->description('Seconds until the next token, or zero when one is available.')->required(),
                    'open_drafts' => $schema->integer()->required(),
                    'drafts_remaining' => $schema->integer()->description('Whole tokens available to this connection across its products.')->required(),
                    'open_drafts_remaining' => $schema->integer()->description('Additional drafts the issuer can keep open in this product.')->required(),
                ])->description('The hourly rate and burst apply to the connection. The open cap applies across the keys of its issuer in this product.'),
            ])->description('Duties for capturing lessons at task opening or selecting lessons when the pilot offers index lines.'),
            'pending_review' => $schema->object([
                'hint' => $schema->string()->required(),
                'review_url' => $schema->string()->required(),
            ])->description('On the first task call when this key can review. It does not say whether anything is open.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $query = $request->get('q', $request->get('query'));
        $session = $request->get('session');
        $budget = $request->get('budget');
        $productId = $request->get('product_id');
        $area = $request->get('area');
        $activity = $request->get('activity_type');
        $focus = $request->get('lesson_focus');
        $cursor = $request->get('omitted_cursor');
        $shouldIncludeGuide = $request->get('include_agent_guide') === true;
        $isGuideOnly = $session !== null && $query === null && $focus === null && $shouldIncludeGuide;

        if (($query !== null && (! is_string($query) || trim($query) === ''))
            || ($query === null && ($session === null || ($focus === null && $cursor === null && ! $isGuideOnly)))) {
            return $this->validationError('q', 'Send non-empty text in q (or query).');
        }
        if ($cursor !== null && (! is_string($cursor) || ! is_string($session) || $focus !== null || $productId !== null || $area !== null)) {
            return $this->validationError('omitted_cursor', 'Send omitted_cursor with session and without lesson_focus, product_id or area.');
        }

        if ($productId !== null && ! is_string($productId)) {
            return $this->validationError('product_id', 'product_id must be a string.');
        }

        if ($activity !== null && ! in_array($activity, AgentLessonData::ACTIVITIES, true)) {
            return $this->validationError('activity_type', 'activity_type must be a supported lesson activity.');
        }

        if ($focus !== null && (! is_string($focus) || trim($focus) === '' || mb_strlen($focus) > AgentLessonRecallData::MAX_FOCUS_LENGTH)) {
            return $this->validationError('lesson_focus', 'lesson_focus must be non-empty text of at most 1000 characters.');
        }

        try {
            // A follow-up call reuses the session, so the agent reads its duties once per task.
            $isTaskStart = $request->get('session') === null && $request->get('as_of') === null;

            return $this->brain->readSnapshot($request, function ($snapshot) use ($isTaskStart, $query, $productId, $area, $budget, $activity, $focus, $cursor, $session, $shouldIncludeGuide, $isGuideOnly): array {
                $perimeter = $this->brain->perimeter();
                $key = $this->brain->apiKey();
                if ($cursor !== null && $snapshot !== null) {
                    return $this->brain->contract()->contextOmissions($perimeter, $key, $snapshot, $session, $cursor);
                }

                $defaults = VaultSnapshotService::contextDefaults();
                $selectedId = $this->brain->contract()->productIdForSelector($perimeter, $productId ?? $defaults?->productId);
                $lessonProductId = $selectedId ?? ($query === null ? null : $this->namedProductId($perimeter, $query));

                $briefing = $isTaskStart || $shouldIncludeGuide
                    ? $this->briefing->forTask($perimeter, $key, $lessonProductId, $shouldIncludeGuide, $isTaskStart)
                    : [];
                if ($isGuideOnly && $snapshot !== null && is_string($session)) {
                    return $this->withBriefing($briefing, $this->brain->contract()->contextGuide($perimeter, $key, $snapshot, $session, $selectedId));
                }

                $canOfferIndex = AgentLessonIndexService::isEnabled() && ($isTaskStart || $focus !== null);
                $reservedTokens = $briefing === [] ? 0 : IndexedContractService::responseTokens($briefing);
                if ($canOfferIndex) {
                    $reservedTokens += IndexedContractService::responseTokens(['agent_duties' => ['propose_lesson_after' => [], 'how' => AgentLessonIndexService::DUTY]]);
                }

                return $this->withBriefing($briefing, $this->brain->contract()->context(
                    $perimeter,
                    $key,
                    $query ?? '',
                    $selectedId,
                    is_string($area) && $area !== '' ? $area : null,
                    is_numeric($budget) ? (int) $budget : IndexedContractService::CONTEXT_DEFAULT_BUDGET,
                    $snapshot,
                    embeddingTimeoutSeconds: HttpBrainContext::EMBEDDING_TIMEOUT_SECONDS,
                    lessonRecall: new AgentLessonRecallData($activity ?? $defaults?->activity, $focus, $lessonProductId),
                    reservedTokens: $reservedTokens,
                    canContinueOmissions: true,
                    canOfferLessonIndex: $canOfferIndex,
                ));
            }, shouldLoadContextDefaults: true);
        } catch (McpDatabaseTimeoutException|PDOException $exception) {
            throw $exception;
        } catch (RuntimeException $exception) {
            report($exception);

            return Response::error(ContractErrorCodeEnum::SearchUnsupported->mcpText($exception->getMessage()));
        }
    }

    private function validationError(string $field, string $message): ResponseFactory
    {
        $code = ContractErrorCodeEnum::ValidationFailed;

        return (new McpErrorData($code, [$field => [$message]]))->response($message);
    }

    /** The product a broader credential means when the task names exactly one. Two names leave it open. */
    private function namedProductId(PerimeterData $perimeter, string $task): ?string
    {
        $named = $perimeter->scopeType === ScopeTypeEnum::Product ? null : app(BrainResolvedService::class)->namedProducts($perimeter, $task);

        return $named?->count() === 1 ? $named->sole()->id : null;
    }

    /**
     * @param  array<string, mixed>  $briefing
     * @param  array<string, mixed>  $pack
     * @return array<string, mixed>
     */
    private function withBriefing(array $briefing, array $pack): array
    {
        if (($pack['lesson_index']['lines'] ?? []) !== []) {
            $briefing['agent_duties'] ??= ['propose_lesson_after' => [], 'how' => ''];
            $briefing['agent_duties']['how'] = trim($briefing['agent_duties']['how'].' '.AgentLessonIndexService::DUTY);
        }
        if ($briefing === []) {
            return $pack;
        }

        $pack = [...$pack, ...$briefing];
        $pack['response_token_estimate'] = IndexedContractService::responseTokens($pack);

        return $pack;
    }
}
