<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Mcp\Support\HttpBrainContext;
use App\Services\BrainMapService;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

/**
 * The brain map of the key's perimeter (#202): items per area, gaps included, so a client can
 * attach "what this brain holds" without a tool call.
 */
#[Name('brain-map')]
#[Uri('instituta://map')]
#[MimeType('application/json')]
#[Description('Areas of the brain in your perimeter with how many items each holds. An empty reserved area such as rules or decisions is not a missing-rule gap: rules and decisions live under their subject areas.')]
class InstitutaBrainMapResource extends Resource
{
    public function __construct(
        private readonly BrainMapService $map,
        private readonly HttpBrainContext $brain = new HttpBrainContext,
    ) {}

    public function handle(Request $request): Response
    {
        $areas = $this->map->areas($this->brain->perimeter());
        foreach ($areas as $index => $area) {
            if (in_array($area['area'], ['rules', 'decisions'], true) && $area['empty']) {
                $areas[$index]['note'] = 'Rules and decisions are stored under their subject areas. An empty reserved area is not a missing-rule gap.';
            }
        }

        return $this->brain->resourceJson(['areas' => $areas]);
    }
}
