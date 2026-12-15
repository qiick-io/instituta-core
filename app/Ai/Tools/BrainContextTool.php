<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

/**
 * The assistant's first tool (#224): the context pack for the question in one call.
 */
final class BrainContextTool implements Tool
{
    use BrainToolTrait;

    public function description(): string
    {
        return 'Call this first for every question. It returns query-relevant rules and brain sections with citations. product_id selects product policy. Relevant must statements can exceed the token budget. For omitted rules, pass their item ID to OutlineBrainItemTool. For omitted sections, use ReadBrainSectionTool.';
    }

    public function handle(Request $request): string
    {
        $productId = $request['product_id'] ?? null;
        $area = $request['area'] ?? null;

        return $this->json($this->contract->context(
            $this->perimeter,
            null,
            (string) ($request['q'] ?? ''),
            $productId === null || is_string($productId) ? $productId : '',
            is_string($area) && $area !== '' ? $area : null,
            3000,
        ));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'q' => $schema->string()->description('The question or task, in words')->required(),
            'product_id' => $schema->string()->description('Optional product UUID to narrow the search and include resolved rules'),
            'area' => $schema->string()->description('Optional area: rules, decisions, style, glossary, design-system, plans, connected-systems, notes'),
        ];
    }
}
