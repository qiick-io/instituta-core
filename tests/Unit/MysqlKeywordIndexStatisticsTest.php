<?php

declare(strict_types=1);

use App\Models\Item;
use App\Models\ItemSection;
use App\Services\Search\MysqlKeywordIndexService;
use App\Services\Search\MysqlKeywordLexemesService;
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
    Schema::create('mysql_keyword_index_status', fn (Blueprint $table) => $table->unsignedTinyInteger('id')->primary());

    $item = Item::factory()->create(['title' => 'Workshop record']);
    $first = ItemSection::factory()->for($item)->create(['heading' => 'Instructions', 'body' => 'Quartz quartzite quartz.']);
    $second = ItemSection::factory()->for($item)->create(['heading' => 'Supplies', 'body' => 'Quartzite finishing.']);
    $token = MysqlKeywordLexemesService::token('quartz');
    $index = app(MysqlKeywordIndexService::class);
    $counts = fn () => DB::table('mysql_keyword_item_frequencies')->where('item_id', $item->id)->first();
    $frequency = fn ($row): int => json_decode($row->frequencies, true, flags: JSON_THROW_ON_ERROR)[$token] ?? 0;

    $index->rebuild();
    $index->upsertSection($first);

    expect($counts()->documents)->toBe(2);
    expect($frequency($counts()))->toBe(2);

    $first->update(['body' => 'Copper and tin.']);
    $index->upsertSection($first);

    expect($counts()->documents)->toBe(2);
    expect($frequency($counts()))->toBe(1);

    $second->delete();
    $index->refreshStatistics($item->id);

    expect($counts()->documents)->toBe(1);
    expect($frequency($counts()))->toBe(0);

    $index->deleteByItemIds([$item->id]);
    expect($counts())->toBeNull();
    expect(DB::table('mysql_keyword_sections')->where('item_id', $item->id)->exists())->toBeFalse();
});
