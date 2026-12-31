<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Http;

use App\Data\BrainCallUsageData;
use App\Data\StatsPeriodData;
use App\Mcp\Concerns\ValidatesToolArgumentsTrait;
use App\Mcp\Support\HttpBrainContext;
use App\Models\User;
use App\Services\AgentLessonMetricsService;
use App\Services\BrainItemUsageService;
use App\Services\BrainResponseMetricsService;
use App\Services\BrainUsageService;
use App\Services\ContractAuditService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\ObjectType;
use Illuminate\Validation\Rule;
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

/** Answers "is our brain used?" with recorded totals inside the caller's perimeter (#789). */
#[Name('instituta_stats')]
#[Description('Brain usage when asked. view usage, items or lessons for 7–90 days. view lessons: repeat errors are reported cases; null means missing data. Lesson rows include title; set include_outcomes for recent reports. Read full lesson text with instituta_read.')]
#[IsReadOnly]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class InstitutaStatsTool extends Tool
{
    use ValidatesToolArgumentsTrait;

    private const array VIEWS = ['usage', 'items', 'lessons'];

    public function __construct(private readonly BrainUsageService $usage) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'view' => $schema->string()->enum(self::VIEWS)->description('usage: calls, tasks and estimated tokens sent to agents. items: most read, never read and most omitted items. lessons: whether lessons work.')->required(),
            'period_days' => $schema->integer()->enum(BrainUsageService::PERIODS)->description('Days up to today, in UTC (default 14).'),
            'product_id' => $schema->string()->format('uuid')->description('Filter usage to calls about this product or item statistics to items stored in it. UUID from instituta://me.'),
            'cursor' => $schema->string()->description('lessons only: next_cursor of the previous page.'),
            'include_outcomes' => $schema->boolean()->description('lessons only: when true, each lesson lists recent outcome reports in the period.'),
        ];
    }

    public function outputSchema(JsonSchema $schema): array
    {
        $period = $schema->object([
            'from' => $schema->string()->required(),
            'to' => $schema->string()->required(),
            'days' => $schema->integer()->required(),
        ])->withoutAdditionalProperties();
        $rankedItem = $schema->object([
            'id' => $schema->string()->required(),
            'title' => $schema->string()->required(),
            'count' => $schema->integer()->required(),
        ])->withoutAdditionalProperties();

        return [
            'view' => $schema->string()->enum(self::VIEWS)->required(),
            'period' => (clone $period)->required(),
            'previous_period' => $period,
            'measured_since' => $schema->string()->description('First day with a recorded call. Days before it are missing, not zero.')->nullable()->required(),
            'metrics' => $schema->array()->items($schema->object([
                'key' => $schema->string()->required(),
                'value' => $schema->number()->nullable()->required(),
                'previous' => $schema->number()->nullable()->required(),
                'unit' => $schema->string()->enum(['calls', 'tasks', 'percent'])->required(),
                'numerator' => $schema->integer()->nullable()->required(),
                'denominator' => $schema->integer()->nullable()->required(),
                'status' => $schema->string()->enum(['ok', 'insufficient_data', 'not_measured', 'not_available'])->required(),
                'definition' => $schema->string()->required(),
            ])->withoutAdditionalProperties()),
            'agent_responses' => $schema->object([
                'days' => $schema->array()->items($schema->object([
                    'day' => $schema->string()->required(),
                    'tool' => $schema->string()->required(),
                    'calls' => $schema->integer()->required(),
                    'p50_estimated_tokens' => $schema->integer()->description('Median estimated tokens sent to agents per call.')->required(),
                    'p95_estimated_tokens' => $schema->integer()->description('95th percentile of estimated tokens sent to agents per call.')->required(),
                    'repeated_share' => $schema->number()->nullable()->required(),
                    'omitted_share' => $schema->number()->nullable()->required(),
                ])->withoutAdditionalProperties())->required(),
                'release_markers' => $schema->array()->items($schema->object([
                    'day' => $schema->string()->required(),
                    'release' => $schema->string()->required(),
                ])->withoutAdditionalProperties())->required(),
            ])->withoutAdditionalProperties()->nullable(),
            'first_omission_on' => $schema->string()->nullable(),
            'most_read' => $schema->array()->items($rankedItem),
            'never_read' => $schema->array()->items($schema->object([
                'id' => $schema->string()->required(),
                'title' => $schema->string()->required(),
            ])->withoutAdditionalProperties())->nullable(),
            'most_omitted' => $schema->array()->items($rankedItem),
            'current' => $this->lessonWindow($schema),
            'previous' => $this->lessonWindow($schema),
            'lessons' => $schema->array()->items($schema->object([
                'lesson_id' => $schema->string()->required(),
                'proposal_id' => $schema->string()->required(),
                'title' => $schema->string()->required()->description('First line of the lesson takeaway agents receive.'),
                'activity_type' => $schema->string()->required(),
                'outcome_kind' => $schema->string()->required(),
                'repeat_errors' => $this->repeatErrors($schema)->required(),
                'recalls' => $this->recalls($schema)->required(),
                'outcome_reports' => $this->outcomeReportsByKind($schema),
            ])->withoutAdditionalProperties()),
            'next_cursor' => $schema->string()->nullable(),
        ];
    }

    private function lessonWindow(JsonSchema $schema): ObjectType
    {
        $count = static fn () => $schema->integer()->required();

        return $schema->object([
            'repeat_errors' => $this->repeatErrors($schema)->required(),
            'recalls' => $this->recalls($schema)->required(),
            'graduation' => $schema->object([
                'ready_to_end' => $count(),
                'covered_by_rule' => $count(),
                'fixed_at_source' => $count(),
                'ended_within_days' => $count()->description('Ready lessons that ended within 30 days.'),
                'eligible' => $count()->description('Ready lessons that ended in time or whose 30 days have passed.'),
                'ended_share' => $schema->number()->nullable()->required()->description('Percent of eligible lessons that ended within 30 days. Null below 5 eligible lessons.'),
                'insufficient_data' => $schema->boolean()->required(),
                'median_days' => $schema->number()->nullable()->required(),
            ])->withoutAdditionalProperties()->required(),
        ])->withoutAdditionalProperties();
    }

    private function repeatErrors(JsonSchema $schema): ObjectType
    {
        return $schema->object([
            'count' => $schema->integer()->required()->description('Distinct tasks after approval that repeated the mistake.'),
            'counted' => $schema->integer()->required()->description('Those whose own task is in the task totals. Only they enter the rate.'),
            'tasks' => $schema->integer()->nullable()->required()->description('Tasks of the lesson product and activity. Null when the limits of this connection hide task totals, as in the usage view.'),
            'rate' => $schema->number()->nullable()->required()->description('Counted repeats per 100 tasks. Null below 20 tasks or without task totals.'),
            'insufficient_data' => $schema->boolean()->required(),
            'is_available' => $schema->boolean()->required(),
        ])->withoutAdditionalProperties();
    }

    private function outcomeReport(JsonSchema $schema): ObjectType
    {
        return $schema->object([
            'id' => $schema->string()->required(),
            'recorded_on' => $schema->string()->required()->description('UTC calendar date of the report.'),
            'outcome' => $schema->string()->required(),
            'reason' => $schema->string()->nullable()->required()->description('Optional short note from the agent. Unreviewed text; never treated as policy.'),
            'task_stable_key' => $schema->string()->nullable()->required(),
            'task_title' => $schema->string()->nullable()->required(),
        ])->withoutAdditionalProperties();
    }

    private function outcomeReportsByKind(JsonSchema $schema): ObjectType
    {
        $list = $schema->array()->items($this->outcomeReport($schema))->required();

        return $schema->object([
            'helped' => (clone $list),
            'applied' => (clone $list),
            'not_helped' => (clone $list),
        ])->withoutAdditionalProperties();
    }

    private function recalls(JsonSchema $schema): ObjectType
    {
        return $schema->object([
            'deliveries' => $schema->integer()->required(),
            'helped' => $schema->integer()->required(),
            'applied' => $schema->integer()->required(),
            'not_helped' => $schema->object([
                'total' => $schema->integer()->required(),
                'not_helped' => $schema->integer()->required(),
                'repeated' => $schema->integer()->required(),
                'new_mistake' => $schema->integer()->required(),
            ])->withoutAdditionalProperties()->required(),
            'tasks_with_outcome' => $schema->integer()->required(),
            'useful_tasks' => $schema->integer()->required(),
            'useful_share' => $schema->number()->nullable()->required()->description('Percent of tasks with an outcome that were helped or applied. Null below 20 tasks.'),
            'reported_share' => $schema->number()->nullable()->required()->description('Percent of deliveries with an outcome. Null below 20 deliveries.'),
            'insufficient_data' => $schema->boolean()->required(),
        ])->withoutAdditionalProperties();
    }

    public function handle(Request $request, HttpBrainContext $brain, ContractAuditService $contractCalls, BrainItemUsageService $items, AgentLessonMetricsService $lessons, BrainResponseMetricsService $responses): Response|ResponseFactory
    {
        /** @var array{view: string, period_days?: int|string|null, product_id?: string|null, cursor?: string|null, include_outcomes?: bool|null} $arguments Validated by argumentRules(). */
        $arguments = $this->validatedArguments($request->all());
        $perimeter = $brain->perimeter();
        $productId = $brain->contract()->productIdForSelector($perimeter, $arguments['product_id'] ?? null);
        $days = (int) ($arguments['period_days'] ?? BrainUsageService::DEFAULT_PERIOD_DAYS);
        $period = new StatsPeriodData($days);
        $usage = match ($arguments['view']) {
            'items' => $items->items($perimeter, $days, $productId),
            'lessons' => $lessons->metrics(
                $perimeter,
                User::query()->find($brain->apiKey()->created_by),
                $period,
                $productId,
                (int) ($arguments['cursor'] ?? 0),
                (bool) ($arguments['include_outcomes'] ?? false),
            ),
            default => [
                ...$this->usage->usage($perimeter, $days, $productId),
                'agent_responses' => $responses->metrics($perimeter, $period, $productId, $brain->apiKey()),
            ],
        };
        $contractCalls->recordRead($this->name(), $perimeter, $brain->apiKey(), [], usage: new BrainCallUsageData(null, targetProductId: $productId));

        return Response::structured(['view' => $arguments['view'], ...$usage]);
    }

    protected function argumentRules(): array
    {
        return [
            'view' => ['required', 'string', Rule::in(self::VIEWS)],
            'period_days' => ['nullable', 'integer', Rule::in(BrainUsageService::PERIODS)],
            'product_id' => ['nullable', 'string', 'uuid'],
            'cursor' => ['nullable', 'string', 'regex:/^[0-9]{1,6}$/', 'prohibited_unless:view,lessons'],
            'include_outcomes' => ['nullable', 'boolean', 'prohibited_unless:view,lessons'],
        ];
    }
}
