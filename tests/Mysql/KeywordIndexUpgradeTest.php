<?php

declare(strict_types=1);

use App\Models\Item;
use App\Models\ItemSection;
use App\Services\MysqlKeywordIndexService;
use App\Services\MysqlKeywordLexemesService;
use Illuminate\Support\Facades\DB;

it('activates the keyword index during a normal MySQL upgrade and resumes an interrupted pass', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('This regression requires the MySQL keyword projection.');
    }

    $items = Item::factory()->count(2)->create()->sortBy('id')->values();
    [$first, $second] = $items->all();
    ItemSection::factory()->for($first)->create(['body' => 'Existing workshop words.']);
    $changed = ItemSection::factory()->for($second)->create(['body' => 'Original workshop words.']);
    $index = app(MysqlKeywordIndexService::class);
    expect($index->isReady())->toBeTrue();

    $this->artisan('instituta:index-mysql-keywords', ['--invalidate' => true])->assertSuccessful();
    expect($index->isReady())->toBeFalse();
    DB::table('item_sections')->where('id', $changed->id)->update(['body' => 'Updated chronometer notes.']);
    DB::table('mysql_keyword_index_status')->update(['last_item_id' => $first->id]);
    DB::connection()->enableQueryLog();
    try {
        $this->artisan('instituta:upgrade', ['--no-migrate' => true, '--no-permissions' => true])
            ->expectsOutput('Indexed 1 item groups.')
            ->expectsOutput('MySQL keyword index rebuilt.')
            ->assertSuccessful();
        $projectionWrites = collect(DB::connection()->getQueryLog())
            ->filter(fn (array $entry): bool => str_starts_with($entry['query'], 'insert into `mysql_keyword_sections`'));
    } finally {
        DB::connection()->disableQueryLog();
        DB::connection()->flushQueryLog();
    }

    expect($projectionWrites)->toHaveCount(1);
    expect($index->isReady())->toBeTrue();
    expect(DB::table('mysql_keyword_index_status')->value('last_item_id'))->toBeNull();
    expect(DB::table('mysql_keyword_sections')->where('section_id', $changed->id)->value('words'))
        ->toContain(MysqlKeywordLexemesService::token('chronometer'));

    $migration = require database_path('migrations/2026_12_15_090000_create_mysql_keyword_index_tables.php');
    $migration->down();

    expect(app(MysqlKeywordIndexService::class)->isReady())->toBeFalse();
    expect(ItemSection::query()->findOrFail($changed->id)->body)->toBe('Updated chronometer notes.');
});
