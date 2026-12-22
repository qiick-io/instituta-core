<?php

declare(strict_types=1);

use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalStatusEnum;
use App\Models\ApiKey;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Proposal;
use App\Models\Source;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\BrainRequestScopeService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

const OWN_OPEN_PROPOSALS = 50_000;

/** What one taken path may add to the open count. Proving every own create again added over three seconds. */
const OWN_TAKEN_PATH_BUDGET_SECONDS = 0.75;

/** Rows read per open proposal on top of the count itself: the author's row, its item and the few proven ones. */
const OWN_TAKEN_PATH_ROWS_PER_PROPOSAL = 5;

/** @return array{seconds: float, rows: int, disk: int, count: int} The best of three runs, so a busy machine does not decide. */
function ownOpenCount(Closure $count): array
{
    $status = static fn (string $name): int => (int) collect(DB::select("SHOW SESSION STATUS LIKE '{$name}'"))->sum('Value');
    $runs = array_map(static function () use ($count, $status): array {
        [$rows, $disk, $started] = [$status('Handler_read%'), $status('Created_tmp_disk_tables'), hrtime(true)];
        $total = $count();

        return ['seconds' => (hrtime(true) - $started) / 1e9, 'rows' => $status('Handler_read%') - $rows, 'disk' => $status('Created_tmp_disk_tables') - $disk, 'count' => $total];
    }, range(1, 3));

    return collect($runs)->sortBy('seconds')->first();
}

it('counts fifty thousand open proposals within budget when a hidden item takes an own path', function (int $written, bool $isKeyed): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('This budget is for the MySQL plans.');
    }

    $organisation = Organisation::factory()->create();
    $source = Source::factory()->for($organisation)->create();
    [$author, $other] = Principal::factory()->for($organisation)->count(2)->create()->all();
    createBrainGrant(['principal_id' => $author->id, 'scope_id' => $organisation->id, 'role' => RoleEnum::Owner, 'max_visibility' => VisibilityEnum::Internal]);
    $template = Proposal::factory()->for($organisation)->for($source)->make(['scope_id' => $organisation->id, 'area' => 'inbox',
        'action' => ProposalActionEnum::Create, 'status' => ProposalStatusEnum::Open])->getAttributes();
    $keyId = $isKeyed ? ApiKey::factory()->for($author)->create(['organisation_id' => $organisation->id, 'created_by' => $author->user_id])->id : null;
    foreach (Collection::range(1, OWN_OPEN_PROPOSALS)->chunk(1000) as $numbers) {
        DB::table('proposals')->insert($numbers->map(static fn (int $number): array => [...$template, 'id' => (string) Str::uuid7(),
            'stable_key' => 'own-'.$number, 'path' => "own/{$number}.md", 'proposed_by_principal_id' => $number <= $written ? $author->id : $other->id, 'api_key_id' => $keyId,
            'created_at' => now(), 'updated_at' => now()])->values()->all());
    }
    DB::statement('ANALYZE TABLE proposals, items');

    app(BrainPerimeterActorResolverService::class)->forRecipient($author->user, function () use ($author, $organisation, $source, $written): void {
        $perimeter = app(BrainRequestScopeService::class)->forScope($author, ScopeTypeEnum::Organisation, $organisation->id);
        $count = static fn (): int => Proposal::query()->visibleIn($perimeter)->open()->count();
        $free = ownOpenCount($count);
        // The author's newest path, so the probe reads all their creates before it finds the item.
        Item::factory()->for($source)->restricted()->create(['organisation_id' => $organisation->id, 'path' => "own/{$written}.md", 'area' => 'inbox']);
        $taken = ownOpenCount($count);

        expect($free['count'])->toBe(OWN_OPEN_PROPOSALS)->and($taken['count'])->toBe(OWN_OPEN_PROPOSALS)
            ->and($taken['seconds'] - $free['seconds'])->toBeLessThan(OWN_TAKEN_PATH_BUDGET_SECONDS)
            ->and($taken['rows'] - $free['rows'])->toBeLessThan(OWN_TAKEN_PATH_ROWS_PER_PROPOSAL * OWN_OPEN_PROPOSALS)
            ->and($taken['disk'])->toBe($free['disk']);
    });
})->with([
    'few own creates' => [10, false],
    'all own creates' => [OWN_OPEN_PROPOSALS, false],
    'all through an own key' => [OWN_OPEN_PROPOSALS, true],
]);
