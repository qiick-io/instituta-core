<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

/**
 * Full-text search of the brain for the assistant (#203).
 */
final class SearchBrainTool implements Tool
{
    use BrainToolTrait;

    public function description(): string
    {
        return 'Search the company brain by words. Each hit is a matching section: item id, title, the section anchor and heading, a snippet and the citation; never full bodies. Start here, then read the best hits with ReadBrainSectionTool (item id + anchor).';
    }

    public function handle(Request $request): string
    {
        $area = $request['area'] ?? null;
        $productId = $request['product_id'] ?? null;

        return $this->json($this->contract->search(
            $this->perimeter,
            null,
            (string) ($request['q'] ?? ''),
            is_string($area) && $area !== '' ? $area : null,
            10,
            productId: $productId === null || is_string($productId) ? $productId : '',
        ));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'q' => $schema->string()->description('Words to search for')->required(),
            'product_id' => $schema->string()->description('Optional product UUID to narrow the search'),
            'area' => $schema->string()->description('Optional area: rules, decisions, style, glossary, design-system, plans, connected-systems, notes'),
        ];
    }
}
