<?php

declare(strict_types=1);

namespace App\Services;

use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Completes a table that an interrupted migration left behind. MySQL commits each CREATE, index and foreign key on
 * its own, so a retry finds the table with only part of its schema. Every step only adds what is missing and never
 * drops data. A state that cannot be completed that way stops the migration with a message for the operator.
 */
final class ResumableSchemaService
{
    /** @param  Closure(Blueprint): mixed  $add */
    public function column(string $table, string $column, Closure $add): void
    {
        if (Schema::hasColumn($table, $column)) {
            return;
        }
        if (DB::table($table)->exists()) {
            throw $this->unrepairable($table, "column {$column} is missing and the table already has rows");
        }
        Schema::table($table, static fn (Blueprint $blueprint) => $add($blueprint));
    }

    /** @param  list<string>  $columns */
    public function index(string $table, array $columns): void
    {
        if (! Schema::hasIndex($table, $columns)) {
            Schema::table($table, static fn (Blueprint $blueprint) => $blueprint->index($columns));
        }
    }

    /** @param  list<string>  $columns */
    public function primary(string $table, array $columns): void
    {
        foreach (Schema::getIndexes($table) as $index) {
            if ($index['primary']) {
                if ($index['columns'] === $columns) {
                    return;
                }
                throw $this->unrepairable($table, 'its primary key covers other columns');
            }
        }
        Schema::table($table, static fn (Blueprint $blueprint) => $blueprint->primary($columns));
    }

    public function cascadingForeign(string $table, string $column, string $foreignTable): void
    {
        $this->foreign($table, $column, $foreignTable, 'cascade');
    }

    /** A reference that the parent's deletion clears instead of removing the row. */
    public function nullingForeign(string $table, string $column, string $foreignTable): void
    {
        $this->foreign($table, $column, $foreignTable, 'set null');
    }

    private function foreign(string $table, string $column, string $foreignTable, string $onDelete): void
    {
        foreach (Schema::getForeignKeys($table) as $foreign) {
            if ($foreign['columns'] === [$column] && $foreign['foreign_table'] === $foreignTable) {
                if ($foreign['on_delete'] !== $onDelete) {
                    throw $this->unrepairable($table, "the foreign key on {$column} does not {$onDelete} on delete");
                }

                return;
            }
        }
        Schema::table($table, static function (Blueprint $blueprint) use ($column, $foreignTable, $onDelete): void {
            $blueprint->foreign($column)->references('id')->on($foreignTable)->onDelete($onDelete);
        });
    }

    private function unrepairable(string $table, string $reason): RuntimeException
    {
        return new RuntimeException("Cannot complete table {$table} left by an interrupted migration: {$reason}. Repair or restore it by hand, then run the migration again.");
    }
}
