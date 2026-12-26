<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Http;

use App\Mcp\Concerns\ValidatesToolArgumentsTrait;
use App\Mcp\Support\HttpBrainContext;
use App\Services\BrainItemUsageService;
use App\Services\BrainUsageService;
use App\Services\ContractAuditService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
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
#[Description('Read how much this brain is used when the person asks about usage. View usage returns calls, tasks and context shares for 7, 14, 30 or 90 days and the preceding period. View items lists the most read, never read and most omitted readable items for the requested period. Null means missing or unavailable data. The hourly totals contain no person or credential identifiers.')]
#[IsReadOnly]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class InstitutaStatsTool extends Tool
{
    use ValidatesToolArgumentsTrait;

    private const array VIEWS = ['usage', 'items'];

    public function __construct(private readonly BrainUsageService $usage) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'view' => $schema->string()->enum(self::VIEWS)->description('usage: calls and tasks per period. items: most read, never read and most omitted items.')->required(),
            'period_days' => $schema->integer()->enum(BrainUsageService::PERIODS)->description('Days up to today, in UTC (default 14).'),
            'product_id' => $schema->string()->format('uuid')->description('Filter usage to calls about this product or item statistics to items stored in it. UUID from instituta://me.'),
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
            'first_omission_on' => $schema->string()->nullable(),
            'most_read' => $schema->array()->items($rankedItem),
            'never_read' => $schema->array()->items($schema->object([
                'id' => $schema->string()->required(),
                'title' => $schema->string()->required(),
            ])->withoutAdditionalProperties())->nullable(),
            'most_omitted' => $schema->array()->items($rankedItem),
        ];
    }

    public function handle(Request $request, HttpBrainContext $brain, ContractAuditService $contractCalls, BrainItemUsageService $items): Response|ResponseFactory
    {
        /** @var array{view: string, period_days?: int|string|null, product_id?: string|null} $arguments Validated by argumentRules(). */
        $arguments = $this->validatedArguments($request->all());
        $perimeter = $brain->perimeter();
        $productId = $brain->contract()->productIdForSelector($perimeter, $arguments['product_id'] ?? null);
        $days = (int) ($arguments['period_days'] ?? BrainUsageService::DEFAULT_PERIOD_DAYS);
        $usage = $arguments['view'] === 'items' ? $items->items($perimeter, $days, $productId) : $this->usage->usage($perimeter, $days, $productId);
        $contractCalls->recordRead($this->name(), $perimeter, $brain->apiKey(), []);

        return Response::structured(['view' => $arguments['view'], ...$usage]);
    }

    protected function argumentRules(): array
    {
        return [
            'view' => ['required', 'string', Rule::in(self::VIEWS)],
            'period_days' => ['nullable', 'integer', Rule::in(BrainUsageService::PERIODS)],
            'product_id' => ['nullable', 'string', 'uuid'],
        ];
    }
}
