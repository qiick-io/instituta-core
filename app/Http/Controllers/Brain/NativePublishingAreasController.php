<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListQueryRequest;
use App\Services\BrainAreaService;
use App\Services\BrainMapService;
use App\Services\NativePublishingPolicyService;
use App\Services\SessionPerimeterService;
use Illuminate\Http\JsonResponse;

/** The areas that can always require review, as the paginator JSON the registry picker reads. */
final class NativePublishingAreasController extends Controller
{
    public function __invoke(ListQueryRequest $request, SessionPerimeterService $sessions, NativePublishingPolicyService $policy, BrainMapService $map, BrainAreaService $areas): JsonResponse
    {
        $perimeter = $sessions->requirePerimeter($request);
        $settings = $policy->settings($perimeter);
        abort_unless($settings !== null && $settings['canSetOverrides'], 403);

        $known = array_map(static fn (array $area): array => ['id' => $area['area'], 'label' => $areas->label($area['area'], $area['name'])], $map->areas($perimeter));
        // A saved area without content is not on the map. It stays in the list so it can be removed.
        $options = array_column($known, null, 'id') + array_column($settings['areas'], null, 'id');
        $search = mb_strtolower($request->search());
        $matches = array_filter($options, static fn (array $area): bool => $search === ''
            || str_contains(mb_strtolower($area['label']), $search) || str_contains(mb_strtolower($area['id']), $search));

        return response()->json(['data' => array_values($matches), 'current_page' => 1, 'last_page' => 1]);
    }
}
