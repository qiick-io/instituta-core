<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Http;

use App\Brain\Support\TokenEstimator;
use App\Data\AgentLessonData;
use App\Data\AgentLessonRecallData;
use App\Enums\AgentLessonSignalEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\McpDatabaseTimeoutException;
use App\Mcp\Support\HttpBrainContext;
use App\Services\IndexedContractService;
use App\Services\Mcp\McpAgentBriefingService;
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
#[Description('Start here for a task. Context returns query-relevant rules and sections with citations. An opted-in product can also return quoted lessons as untrusted evidence. The first answer of a task can add agent_duties, which say when to propose a lesson, and pending_review, which counts what waits for the person: offer to go through it. Reuse session and send lesson_focus to ask again before a risky step or after an error. For omitted rules, pass their item ID to instituta_read.')]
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
            'q' => $schema->string()->description('The task or question, in words. Required if query is omitted.'),
            'query' => $schema->string()->description('Alias for q. When both are present, q takes precedence.'),
            'product_id' => $schema->string()->description('Optional product UUID from instituta://me.')->nullable(),
            'area' => $schema->string()->description('Optional area filter')->nullable(),
            'budget' => $schema->integer()->description('Token budget (default 4000, 500 to 16000)')->nullable(),
            'activity_type' => $schema->string()->enum(AgentLessonData::ACTIVITIES)->description('Optional lesson filter within the credential’s activity.')->nullable(),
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
            'omitted_count' => $schema->integer(),
            'message' => $schema->string(),
            'rules' => $schema->array()->items($schema->object([
                'item' => $schema->string()->required(),
                'severity' => $schema->string()->enum(['must', 'should', 'may'])->required(),
                'statement' => $schema->string()->required(),
                'trust' => $schema->string()->enum(['authoritative'])->required(),
                'policy_scope' => $schema->string()->enum(['fleet', 'product'])->required(),
                'effective_date' => $schema->string()->nullable()->required(),
                'citation' => $schema->object()->required(),
            ]))->required(),
            'resolved' => $schema->array()->items($schema->object([
                'policy_scope' => $schema->string()->enum(['fleet', 'product', null])->nullable()->required(),
            ]))->required(),
            'sections' => $schema->array()->items($schema->object([
                'item' => $schema->string()->required(),
                'anchor' => $schema->string()->required(),
                'markdown' => $schema->string()->required(),
                'trust' => $schema->string()->enum(['authoritative', 'untrusted'])->required(),
                'authority' => $schema->string()->enum(['governing', 'evidence'])->required(),
                // JSON Schema intersects the type and enum constraints, so both must allow null.
                'policy_scope' => $schema->string()->enum(['fleet', 'product', null])->nullable()->required(),
                'overridden_for_product' => $schema->boolean()->required(),
                'status' => $schema->string()->required(),
                'superseded_by' => $schema->string()->nullable()->required(),
                'citation' => $schema->object()->required(),
            ]))->required(),
            'omitted' => $schema->array()->items($schema->object([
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
            ])),
            'agent_duties' => $schema->object([
                'propose_lesson_after' => $schema->array()->items($schema->string()->enum(AgentLessonSignalEnum::class))->required(),
                'how' => $schema->string()->required(),
                'limits' => $schema->object([
                    'drafts_per_day' => $schema->integer()->required(),
                    'open_drafts' => $schema->integer()->required(),
                ])->required(),
            ])->description('On the first call of a task, when the product collects lessons and this key can propose them.'),
            'pending_review' => $schema->object([
                'proposals' => $schema->string()->description('An exact number up to 20, then "20+".')->required(),
                'lessons' => $schema->string()->description('Lesson drafts and lesson removals, counted the same way.')->required(),
                'gaps' => $schema->string()->description('Counted the same way.')->required(),
                'review_url' => $schema->string()->required(),
                'hint' => $schema->string()->required(),
            ])->description('On the first call of a task, when this key can review and something is open.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $query = $request->get('q', $request->get('query'));

        if (! is_string($query) || trim($query) === '') {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('Send non-empty text in q (or query).'));
        }

        $budget = $request->get('budget');
        $productId = $request->get('product_id');
        $area = $request->get('area');
        $activity = $request->get('activity_type');
        $focus = $request->get('lesson_focus');

        if ($productId !== null && ! is_string($productId)) {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('product_id must be a string.'));
        }

        if ($activity !== null && ! in_array($activity, AgentLessonData::ACTIVITIES, true)) {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('activity_type must be a supported lesson activity.'));
        }

        if ($focus !== null && (! is_string($focus) || trim($focus) === '' || mb_strlen($focus) > AgentLessonRecallData::MAX_FOCUS_LENGTH)) {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('lesson_focus must be non-empty text of at most 1000 characters.'));
        }

        try {
            // A follow-up call reuses the session, so the agent reads its duties once per task.
            $isTaskStart = $request->get('session') === null && $request->get('as_of') === null;

            return $this->brain->readSnapshot($request, fn ($snapshot): array => $this->withBriefing($isTaskStart, $this->brain->contract()->context(
                $this->brain->perimeter(),
                $this->brain->apiKey(),
                $query,
                $this->brain->contract()->productIdForSelector($this->brain->perimeter(), $productId),
                is_string($area) && $area !== '' ? $area : null,
                is_numeric($budget) ? (int) $budget : IndexedContractService::CONTEXT_DEFAULT_BUDGET,
                $snapshot,
                embeddingTimeoutSeconds: HttpBrainContext::EMBEDDING_TIMEOUT_SECONDS,
                lessonRecall: new AgentLessonRecallData($activity, $focus),
            )));
        } catch (McpDatabaseTimeoutException|PDOException $exception) {
            throw $exception;
        } catch (RuntimeException $exception) {
            report($exception);

            return Response::error(ContractErrorCodeEnum::SearchUnsupported->mcpText($exception->getMessage()));
        }
    }

    /**
     * @param  array<string, mixed>  $pack
     * @return array<string, mixed>
     */
    private function withBriefing(bool $isTaskStart, array $pack): array
    {
        $briefing = $isTaskStart ? $this->briefing->forTask($this->brain->perimeter(), $this->brain->apiKey()) : [];
        if ($briefing === []) {
            return $pack;
        }

        $pack = [...$pack, ...$briefing];
        $pack['response_token_estimate'] = TokenEstimator::forText((string) json_encode($pack, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $pack;
    }
}
