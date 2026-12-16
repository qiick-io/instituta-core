<?php

declare(strict_types=1);

use App\Models\Item;
use App\Models\ItemSection;
use App\Services\MysqlKeywordIndexService;
use App\Services\MysqlKeywordLexemesService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('maintains document counts when an indexed section changes or is removed', function (): void {
    if (DB::getDriverName() !== 'sqlite') {
        $this->markTestSkipped('This unit test exercises the portable projection writes without a full-text engine.');
    }

    Schema::create('mysql_keyword_sections', function (Blueprint $table): void {
        $table->foreignUuid('section_id')->primary()->constrained('item_sections')->cascadeOnDelete();
        $table->foreignUuid('item_id')->constrained('items')->cascadeOnDelete();
        $table->unsignedInteger('tokens');
        $table->text('words');
    });
    Schema::create('mysql_keyword_item_frequencies', function (Blueprint $table): void {
        $table->foreignUuid('item_id')->primary()->constrained('items')->cascadeOnDelete();
        $table->unsignedInteger('documents');
        $table->json('frequencies');
    });
    Schema::create('mysql_keyword_index_status', function (Blueprint $table): void {
        $table->unsignedTinyInteger('id')->primary();
        $table->boolean('ready');
        $table->unsignedInteger('schema_version');
        $table->uuid('last_item_id')->nullable();
    });

    $item = Item::factory()->create(['title' => 'Workshop record']);
    $first = ItemSection::factory()->for($item)->create(['heading' => 'Instructions', 'body' => 'Quartz quartzite quartz.']);
    $second = ItemSection::factory()->for($item)->create(['heading' => 'Supplies', 'body' => 'Quartzite finishing.']);
    $token = MysqlKeywordLexemesService::token('quartz');
    $index = app(MysqlKeywordIndexService::class);
    $counts = fn () => DB::table('mysql_keyword_item_frequencies')->where('item_id', $item->id)->first();
    $frequency = fn ($row): int => json_decode($row->frequencies, true, flags: JSON_THROW_ON_ERROR)[$token] ?? 0;

    $index->upsertSection($first);
    expect($counts()->documents)->toBe(1);
    expect($frequency($counts()))->toBe(1);

    $index->rebuild();
    $index->upsertSection($first);

    expect($counts()->documents)->toBe(2);
    expect($frequency($counts()))->toBe(2);

    $first->update(['body' => 'Obsidian and quartz.']);
    $index->upsertSection($first);
    expect($counts()->documents)->toBe(2);
    expect($frequency($counts()))->toBe(2);

    DB::connection()->enableQueryLog();
    try {
        $index->batchSections($item->id, function () use ($first, $second, $index): void {
            $first->update(['body' => 'Copper and tin.']);
            $index->upsertSection($first);
            $second->update(['body' => 'Quartzite finishing and polishing.']);
            $index->upsertSection($second);
        });
        $frequencyWrites = collect(DB::connection()->getQueryLog())
            ->filter(fn (array $entry): bool => str_starts_with($entry['query'], 'insert into "mysql_keyword_item_frequencies"'));
    } finally {
        DB::connection()->disableQueryLog();
        DB::connection()->flushQueryLog();
    }

    expect($frequencyWrites)->toHaveCount(1);
    expect($counts()->documents)->toBe(2);
    expect($frequency($counts()))->toBe(1);

    $index->batchSections($item->id, function () use ($item, $second, $index): void {
        $index->batchSections($item->id, function () use ($item, $second, $index): void {
            $second->delete();
            $index->refreshStatistics($item->id);
        });
    });

    expect($counts()->documents)->toBe(1);
    expect($frequency($counts()))->toBe(0);

    $index->deleteByItemIds([$item->id]);
    expect($counts())->toBeNull();
    expect(DB::table('mysql_keyword_sections')->where('item_id', $item->id)->exists())->toBeFalse();

    expect($index->rebuild(fn () => throw new RuntimeException('The current index was rebuilt.')))->toBeFalse();
    $index->invalidate();
    expect(fn () => $index->rebuild(fn () => throw new RuntimeException('Interrupted after checkpoint.')))
        ->toThrow(RuntimeException::class, 'Interrupted after checkpoint.');
    expect(DB::table('mysql_keyword_index_status')->value('last_item_id'))->toBe($item->id);
    expect(DB::table('mysql_keyword_index_status')->value('ready'))->toBe(0);

    $index->rebuild(fn () => throw new RuntimeException('The completed item was encountered again.'));
    expect(DB::table('mysql_keyword_index_status')->value('ready'))->toBe(1);
    expect($counts()->documents)->toBe(1);

    $index->invalidate();
    expect(DB::table('mysql_keyword_index_status')->value('ready'))->toBe(0);
    expect(DB::table('mysql_keyword_index_status')->value('last_item_id'))->toBeNull();
});

it('rejects keyword backfills without the MySQL projection', function (): void {
    if (DB::getDriverName() === 'mysql') {
        $this->markTestSkipped('MySQL installs include the keyword projection.');
    }

    $this->artisan('instituta:index-mysql-keywords')
        ->expectsOutput('This command requires the MySQL keyword index migration.')
        ->assertFailed();
});
