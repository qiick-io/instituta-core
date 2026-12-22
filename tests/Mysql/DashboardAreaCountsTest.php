<?php

declare(strict_types=1);

use App\Brain\Enums\ScopeTypeEnum;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Source;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\BrainMapService;
use App\Services\BrainRequestScopeService;
use App\Services\Dashboard\DashboardOverviewMetricsService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('groups area names by the column collation across a brain larger than one ID batch', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('Area names compare case-insensitively under the MySQL column collation.');
    }

    $organisation = Organisation::factory()->create();
    $principal = Principal::factory()->for($organisation)->create();
    $grant = createBrainGrant(['principal_id' => $principal->id, 'scope_type' => ScopeTypeEnum::Organisation, 'scope_id' => $organisation->id]);
    $item = Item::factory()->for(Source::factory()->for($organisation))->create(['area' => 'rules', 'path' => 'rules/first.md']);
    $copies = array_map(static fn (int $position): array => [
        ...Arr::except($item->getRawOriginal(), 'perimeter_record_key'), 'id' => (string) Str::uuid7(),
        'path' => "rules/copy-{$position}.md", 'stable_key' => "rules/copy-{$position}",
        'area' => $position === BrainMapService::ITEM_ID_BATCH_SIZE ? 'Rules' : 'rules',
    ], range(1, BrainMapService::ITEM_ID_BATCH_SIZE));
    foreach (array_chunk($copies, 250) as $rows) {
        Item::query()->insert($rows);
    }

    $perimeter = app(BrainRequestScopeService::class)->fromGrant($principal, $grant);
    app(BrainPerimeterActorResolverService::class)->forRecipient($principal->user, function () use ($perimeter): void {
        $metrics = app(DashboardOverviewMetricsService::class);

        expect($metrics->areaCounts($perimeter))->toBe([['area' => 'rules', 'count' => 1001]])
            ->and($metrics->contentStats($perimeter))->toMatchArray(['items_count' => 1001, 'areas_covered' => 1]);
    });
});
