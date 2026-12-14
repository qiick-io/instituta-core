<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('caps an existing index and history without rebuilding the database', function (): void {
    $connectionName = 'source_visibility_upgrade';
    config()->set('database.connections.'.$connectionName, ['driver' => 'sqlite', 'database' => ':memory:']);
    $defaultConnection = DB::getDefaultConnection();
    DB::setDefaultConnection($connectionName);

    try {
        Schema::create('sources', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('organisation_id');
            $table->string('provider');
            $table->string('default_visibility');
        });
        DB::table('sources')->insert([
            ['id' => 'git', 'organisation_id' => 'tenant', 'provider' => 'git', 'default_visibility' => 'internal'],
            ['id' => 'native', 'organisation_id' => 'tenant', 'provider' => 'native', 'default_visibility' => 'restricted'],
        ]);
        $indexTables = ['items', 'item_aliases', 'item_changes', 'item_revisions'];
        foreach ($indexTables as $tableName) {
            Schema::create($tableName, function (Blueprint $table): void {
                $table->string('id')->primary();
                $table->string('organisation_id');
                $table->string('source_id');
                $table->string('visibility');
            });
            DB::table($tableName)->insert([
                ['id' => 'wide', 'organisation_id' => 'tenant', 'source_id' => 'git', 'visibility' => 'public'],
                ['id' => 'narrow', 'organisation_id' => 'tenant', 'source_id' => 'git', 'visibility' => 'restricted'],
                ['id' => 'inherited', 'organisation_id' => 'tenant', 'source_id' => 'native', 'visibility' => 'restricted'],
            ]);
        }

        $migration = require database_path('migrations/2026_12_14_103659_add_declared_visibility_to_items_table.php');
        $migration->up();

        expect(DB::table('items')->orderBy('id')->pluck('declared_visibility', 'id')->all())
            ->toBe(['inherited' => null, 'narrow' => 'restricted', 'wide' => 'public']);
        foreach ($indexTables as $tableName) {
            expect(DB::table($tableName)->orderBy('id')->pluck('visibility', 'id')->all())
                ->toBe(['inherited' => 'restricted', 'narrow' => 'restricted', 'wide' => 'internal']);
        }

        $migration->down();

        expect(Schema::hasColumn('items', 'declared_visibility'))->toBeFalse()
            ->and(DB::table('items')->where('id', 'wide')->value('visibility'))->toBe('internal');
    } finally {
        DB::setDefaultConnection($defaultConnection);
        DB::purge($connectionName);
    }
});
