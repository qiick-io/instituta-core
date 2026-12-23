<?php

declare(strict_types=1);

use App\Models\Item;
use App\Models\ItemSection;
use App\Services\MysqlKeywordIndexService;
use App\Services\MysqlKeywordLexemesService;
use App\Services\SearchIndexWriterService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Console\Command\Command;

afterEach(fn () => migrateAgainAfterwards());

function runMysqlKeywordUpgrade(): string
{
    useSharedLockStore();
    Process::fake();

    $exitCode = Artisan::call('instituta:upgrade', ['--no-migrate' => true, '--no-permissions' => true]);
    $output = Artisan::output();
    test()->assertSame(Command::SUCCESS, $exitCode, $output);

    return $output;
}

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
        expect(runMysqlKeywordUpgrade())->toContain('Indexed 1 item groups.', 'MySQL keyword index rebuilt.');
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

it('keeps the active projection on a routine MySQL upgrade and rebuilds an obsolete format', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('This regression requires the MySQL keyword projection.');
    }

    $section = ItemSection::factory()->create(['body' => 'Current workshop words.']);
    $projection = DB::table('mysql_keyword_sections')->where('section_id', $section->id);
    $status = DB::table('mysql_keyword_index_status');
    $index = app(MysqlKeywordIndexService::class);
    $currentVersion = $status->value('schema_version');
    DB::connection()->enableQueryLog();
    try {
        expect(runMysqlKeywordUpgrade())->toContain('MySQL keyword index is already current.');
        $indexWrites = collect(DB::connection()->getQueryLog())
            ->filter(fn (array $entry): bool => preg_match('/^(?:insert into|update) `mysql_keyword_/', $entry['query']) === 1);
    } finally {
        DB::connection()->disableQueryLog();
        DB::connection()->flushQueryLog();
    }

    expect($indexWrites)->toBeEmpty();
    expect($index->canSearchLive())->toBeTrue();

    $section->update(['body' => 'Observer maintained chronometer notes.']);
    expect($projection->value('words'))->toContain(MysqlKeywordLexemesService::token('chronometer'));

    $projection->update(['words' => 'old-index-format']);
    $status->update(['schema_version' => $currentVersion - 1, 'last_item_id' => $section->item_id]);
    expect($index->canSearchLive())->toBeFalse();

    expect(runMysqlKeywordUpgrade())->toContain('Indexed 1 item groups.', 'MySQL keyword index rebuilt.');

    expect($index->canSearchLive())->toBeTrue();
    expect($status->value('schema_version'))->toBe($currentVersion);
    expect($status->value('last_item_id'))->toBeNull();
    expect($projection->value('words'))->toContain(MysqlKeywordLexemesService::token('chronometer'));
});

it('rolls back primary and projected section writes when a standalone MySQL batch fails', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('This regression requires the MySQL keyword projection.');
    }

    $item = Item::factory()->create();
    $writer = app(SearchIndexWriterService::class);
    expect(DB::transactionLevel())->toBe(0);

    expect(fn () => $writer->batchSections($item->id, function () use ($item): never {
        ItemSection::factory()->for($item)->create(['body' => 'Aborted workshop words.']);

        throw new RuntimeException('Section batch failed.');
    }))->toThrow(RuntimeException::class, 'Section batch failed.');

    expect($item->sections()->count())->toBe(0);
    expect(DB::table('mysql_keyword_sections')->where('item_id', $item->id)->count())->toBe(0);

    $committed = $writer->batchSections($item->id, fn () => ItemSection::factory()->for($item)->create([
        'body' => 'Committed chronometer notes.',
    ]));
    expect(DB::table('mysql_keyword_sections')->where('section_id', $committed->id)->value('words'))
        ->toContain(MysqlKeywordLexemesService::token('chronometer'));
    expect(DB::table('mysql_keyword_item_frequencies')->where('item_id', $item->id)->value('documents'))->toBe(1);
});
