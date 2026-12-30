<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Qiick\Access\AccessAuthorityLockService;

/**
 * For tests that need committed rows. It migrates once and empties the tables before each test:
 * MySQL needs 10 to 15 seconds to migrate. A test that changes the schema calls
 * `migrateAgainAfterwards()`.
 */
trait TruncatesCommittedRowsTrait
{
    use DatabaseTruncation;

    /** @var list<string> Rows that the migrations insert. */
    protected array $exceptTables = ['resource_grant_registry', 'mysql_keyword_index_status'];

    protected function afterTruncatingDatabase(): void
    {
        // A fresh test can bootstrap again. Restore the mutex row before either session starts.
        $connection = DB::connection();
        $connection->transaction(fn () => AccessAuthorityLockService::acquire($connection, shouldAdvance: false));

        if (DB::getDriverName() === 'mysql') {
            // As the migration leaves it: the index of an empty brain is ready.
            DB::table('mysql_keyword_index_status')->update(['ready' => true, 'last_item_id' => null]);
        }
    }
}
