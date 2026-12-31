<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\PublishVaultSnapshotAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\BrainGrantData;
use App\Models\Item;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Source;
use App\Services\Authorization\BrainGrantGovernanceService;
use App\Services\MysqlKeywordIndexService;
use App\Services\MysqlKeywordLexemesService;
use App\Services\Search\MysqlKeywordSearchDriver;
use App\Services\SearchIndexWriterService;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Qiick\Access\AccessAuthorityLockService;
use Qiick\Access\Resources\WriteResourceGrantAction;

beforeEach(function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('This eval requires committed MySQL full-text rows.');
    }

    config(['instituta.mcp.enabled' => true, 'ai.embeddings.enabled' => false]);
});

/** @return array{Source, string, Principal, BrainGrantData} */
function mysqlKeywordEvalScope(RoleEnum $role = RoleEnum::Owner): array
{
    $organisation = Organisation::factory()->create();
    $principal = Principal::factory()->create(['organisation_id' => $organisation->id]);
    $source = Source::factory()->create(['organisation_id' => $organisation->id]);
    $grant = createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'role' => $role,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);
    $credential = app(CreateApiKeyAction::class)->execute(
        principal: $principal,
        name: 'scope-invariance eval',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $organisation->id,
        role: $role,
        maxVisibility: VisibilityEnum::Internal,
    );

    return [$source, $credential['plain'], $principal, $grant];
}

function mysqlKeywordEvalSearch(string $key, string $query): TestResponse
{
    return test()->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'instituta_search', 'arguments' => ['q' => $query, 'mode' => 'keyword']],
    ], [
        'Authorization' => 'Bearer '.$key,
        'Accept' => 'application/json, text/event-stream',
    ])->assertOk()->assertJsonPath('result.isError', false);
}

it('keeps MySQL MCP results stable when hidden matches overflow small and large perimeters', function (): void {
    [$source, $key] = mysqlKeywordEvalScope();
    $primary = Item::factory()->for($source)->create(['title' => 'Prismatic reactor']);
    $secondary = Item::factory()->for($source)->create(['title' => 'Workshop record']);
    ItemSection::factory()->for($primary)->create(['body' => 'Prismatic, — reactor calibration.', 'token_estimate' => 80]);
    ItemSection::factory()->for($secondary)->create(['body' => 'Prismatic equipment log.', 'token_estimate' => 70]);

    $request = fn (): TestResponse => mysqlKeywordEvalSearch($key, 'prismatic reactor');

    DB::connection()->enableQueryLog();
    try {
        $before = $request()->json('result.structuredContent.results');
        $queries = collect(DB::connection()->getQueryLog());
        $ranking = $queries->first(fn (array $entry): bool => str_contains($entry['query'], 'MATCH(mysql_keyword_sections.words)'));
        expect($queries->filter(fn (array $entry): bool => str_ends_with($entry['query'], 'limit 1025')))->toBeEmpty();
    } finally {
        DB::connection()->disableQueryLog();
        DB::connection()->flushQueryLog();
    }
    expect(array_column($before, 'id'))->toBe([$primary->id, $secondary->id]);
    expect($ranking)->not->toBeNull();
    $plan = DB::selectOne('EXPLAIN FORMAT=TREE '.$ranking['query'], $ranking['bindings']);
    expect($plan->EXPLAIN)->toContain('Full-text index search');

    $hidden = Item::factory()->for($source)->restricted()->create(['title' => 'Private prismatic reactor']);
    app(SearchIndexWriterService::class)->batchSections($hidden->id, fn () => ItemSection::factory()->for($hidden)->count(270)->sequence(fn ($sequence): array => [
        'anchor' => 'hidden-'.$sequence->index,
        'heading' => 'Prismatic reactor',
        'body' => 'Hidden prismatic reactor canary.',
        'token_estimate' => 5,
    ])->create());

    DB::connection()->enableQueryLog();
    try {
        expect($request()->json('result.structuredContent.results'))->toBe($before);
        $queries = array_column(DB::connection()->getQueryLog(), 'query');
        expect(collect($queries)->contains(fn (string $sql): bool => str_contains($sql, 'MATCH(mysql_keyword_sections.words)')
            && str_contains($sql, '`mysql_keyword_sections`.`item_id` in')))->toBeTrue();
    } finally {
        DB::connection()->disableQueryLog();
        DB::connection()->flushQueryLog();
    }

    // These items need no sections. Their only role is to exceed the eligible-ID cutoff.
    Item::factory()->for($source)->count(1023)->sequence(fn (Sequence $sequence): array => [
        'id' => Str::uuid7()->toString(),
        'organisation_id' => $source->organisation_id,
        'path' => 'notes/filler-'.$sequence->index.'.md',
        'stable_key' => 'filler-'.$sequence->index,
    ])->make()->map(fn (Item $item): array => $item->getAttributes())->chunk(100)
        ->each(fn ($items) => DB::table('items')->insert($items->all()));

    DB::connection()->enableQueryLog();
    try {
        expect($request()->json('result.structuredContent.results'))->toBe($before);
        $queries = collect(array_column(DB::connection()->getQueryLog(), 'query'));
        expect($queries->filter(fn (string $sql): bool => str_ends_with($sql, 'limit 1025')))->toHaveCount(1);
        $probes = $queries->filter(fn (string $sql): bool => str_contains($sql, 'MATCH(mysql_keyword_sections.words)'));
        expect($probes->contains(fn (string $sql): bool => str_contains($sql, 'as `allowed_items`')))->toBeTrue()
            ->and($probes->contains(fn (string $sql): bool => str_contains($sql, '`mysql_keyword_sections`.`item_id` in')))->toBeFalse();
    } finally {
        DB::connection()->disableQueryLog();
        DB::connection()->flushQueryLog();
    }
});

it('keeps a longer full-coverage section ahead of a full shortlist of short partial matches', function (): void {
    [$source, $key] = mysqlKeywordEvalScope();
    $notes = Item::factory()->for($source)->create(['title' => 'Reactor notes']);
    app(SearchIndexWriterService::class)->batchSections($notes->id, fn () => ItemSection::factory()->for($notes)
        ->count(250)->sequence(fn ($sequence): array => [
            'anchor' => 'note-'.$sequence->index,
            'heading' => 'Note '.$sequence->index,
            'body' => 'Reactor notes.',
            'token_estimate' => 5,
        ])->create());
    $procedure = Item::factory()->for($source)->create(['title' => 'Reactor calibration procedure']);
    ItemSection::factory()->for($procedure)->create([
        'anchor' => 'calibration',
        'heading' => 'Procedure',
        'body' => 'Reactor calibration sequence. '.str_repeat('Record the baseline and confirm the readings. ', 80),
        'token_estimate' => 900,
    ]);

    mysqlKeywordEvalSearch($key, 'reactor calibration')
        ->assertJsonPath('result.structuredContent.results.0.id', $procedure->id)
        ->assertJsonPath('result.structuredContent.results.0.hits.0.anchor', 'calibration');

    app(MysqlKeywordIndexService::class)->invalidate();
    mysqlKeywordEvalSearch($key, 'reactor calibration')
        ->assertJsonPath('result.structuredContent.results.0.id', $procedure->id);
});

it('finds the SSO step-up answer in live and pinned context with over 2048 candidate postings', function (): void {
    [$source, $key] = mysqlKeywordEvalScope();
    $source->update(['maximum_trust_level' => TrustLevelEnum::Authoritative, 'trust_level' => TrustLevelEnum::Authoritative]);
    $notes = Item::factory()->for($source)->create(['title' => 'MFA rollout notes']);
    $policy = Item::factory()->for($source)->create([
        'title' => 'Identity assurance',
        'trust_level' => TrustLevelEnum::Authoritative,
        'type' => 'rule',
        'severity' => 'must',
    ]);
    $sections = app(SearchIndexWriterService::class);
    // Four common words each hit the per-term cap before the distinctive probes are read.
    $sections->batchSections($notes->id, fn () => ItemSection::factory()->for($notes)->count(600)
        ->sequence(fn (Sequence $sequence): array => [
            'anchor' => 'note-'.$sequence->index,
            'heading' => 'Relations',
            'body' => 'Evidence must show user '.$sequence->index,
            'token_estimate' => 6,
        ])->create());
    ItemSection::factory()->for($policy)->create([
        'anchor' => 'sso-step-up',
        'heading' => 'SSO step-up',
        'body' => 'For SSO step-up, accept mfa or hwk in amr, or the agreed acr.',
        'token_estimate' => 48,
    ]);

    $arguments = ['q' => 'What evidence must an SSO user show for step-up: amr or acr with MFA?'];
    // Both searches must see the same corpus through their separate retrieval paths.
    DB::transaction(function () use ($source, $notes, $policy): void {
        $publication = app(PublishVaultSnapshotAction::class);
        $draft = $publication->begin($source, null);
        $publication->writeRevisions($draft, [$notes->id, $policy->id]);
        expect($publication->complete($draft, $source, (string) $policy->commit, null))->toBeTrue();
    });

    $context = fn (array $arguments): TestResponse => $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'instituta_context', 'arguments' => $arguments],
    ], [
        'Authorization' => 'Bearer '.$key,
        'Accept' => 'application/json, text/event-stream',
    ])->assertOk()->assertJsonPath('result.isError', false);

    $live = $context($arguments)->assertJsonPath('result.structuredContent.sections.0.anchor', 'sso-step-up');

    $snapshotSearches = 0;
    $ruleReads = [];
    $hydratedSections = 0;
    ItemSection::retrieved(static function () use (&$hydratedSections): void {
        $hydratedSections++;
    });
    DB::listen(static function (QueryExecuted $query) use (&$snapshotSearches, &$ruleReads): void {
        if (! str_contains($query->sql, 'brain_scoped_item_revisions')) {
            return;
        }

        if (str_contains($query->sql, 'order by CASE WHEN product_id IS NOT NULL THEN 0')) {
            $ruleReads[] = $query->sql;
        } elseif (! str_contains($query->sql, 'current_source_trust_level')) {
            $snapshotSearches++;
        }
    });

    $context([...$arguments, 'session' => $live->json('result.structuredContent.session')])
        ->assertJsonPath('result.structuredContent.sections.0.anchor', 'sso-step-up')
        ->assertJsonPath('result.structuredContent.rules.0.item', $policy->id);
    expect($snapshotSearches)->toBe(1)
        ->and($ruleReads)->toHaveCount(1)
        ->and($ruleReads[0])->toContain('current_source_trust_level')
        // Only the shortlisted items need their sections hydrated for the response.
        ->and($hydratedSections)->toBeLessThanOrEqual(601);
});

it('keeps the same member results when restricted postings overflow the term limit', function (): void {
    [$source, $key] = mysqlKeywordEvalScope(RoleEnum::Member);
    $store = app(SearchIndexWriterService::class);
    $notes = Item::factory()->for($source)->create(['title' => 'Rigging notes']);
    $store->batchSections($notes->id, fn () => ItemSection::factory()->for($notes)->count(205)
        ->sequence(fn (Sequence $sequence): array => [
            'anchor' => 'note-'.$sequence->index,
            'heading' => 'Rigging note',
            'body' => 'Tension note '.$sequence->index,
            'token_estimate' => 6,
        ])->create());
    $answer = Item::factory()->for($source)->create(['title' => 'Spar service']);
    ItemSection::factory()->for($answer)->create([
        'heading' => 'Bamboo spar brace',
        'body' => 'Check the bamboo spar brace against the jig.',
        'token_estimate' => 48,
    ]);

    $search = fn (): TestResponse => mysqlKeywordEvalSearch($key, 'bamboo spar brace tension');
    $before = $search()->assertJsonPath('result.structuredContent.results.0.id', $answer->id)->json('result.structuredContent.results');
    $restricted = Item::factory()->for($source)->restricted()->create(['title' => 'Restricted rigging notes']);
    $store->batchSections($restricted->id, fn () => ItemSection::factory()->for($restricted)->count(600)
        ->sequence(fn (Sequence $sequence): array => [
            'anchor' => 'hidden-'.$sequence->index,
            'heading' => 'Bamboo spar brace',
            'body' => 'Restricted entry '.$sequence->index,
            'token_estimate' => 5,
        ])->create());

    $recounts = [];
    DB::connection()->beforeExecuting(static function (string $sql) use (&$recounts): void {
        if (str_contains($sql, 'eligible_posting_items')) {
            $recounts[] = $sql;
        }
    });
    expect($search()->json('result.structuredContent.results'))->toBe($before)
        // One statement counts the words and one reads the rare ones. MySQL copies the perimeter
        // for every reference, so a reference per word would multiply its memory.
        ->and($recounts)->toHaveCount(2);
    foreach ($recounts as $recount) {
        expect(substr_count($recount, 'brain_scoped_candidates AS'))->toBe(1);
    }
});

it('counts overflowing words in MySQL and reads only those within the term limit', function (): void {
    [$source] = mysqlKeywordEvalScope();
    $visible = Item::factory()->for($source)->create(['title' => 'Rigging notes']);
    $restricted = Item::factory()->for($source)->restricted()->create(['title' => 'Rigging notes']);
    $write = static fn (Item $item, int $count, Closure $body): mixed => app(SearchIndexWriterService::class)
        ->batchSections($item->id, fn () => ItemSection::factory()->for($item)->count($count)
            ->sequence(fn (Sequence $sequence): array => ['anchor' => 'note-'.$sequence->index, 'heading' => 'Note', 'body' => $body($sequence->index)])
            ->create());
    // Inside the perimeter "tension" is one over the limit of 512 and "bamboo" is exactly on it.
    $write($visible, 513, static fn (int $index): string => $index < 512 ? 'Tension bamboo' : 'Tension');
    $write($restricted, 20, static fn (): string => 'Tension bamboo spar');

    $driver = app(MysqlKeywordSearchDriver::class);
    $words = MysqlKeywordLexemesService::partialQueries($source->organisation_id, ['tension', 'bamboo', 'spar']);
    $allowedItems = DB::table('items')->where('visibility', '<>', VisibilityEnum::Restricted->value)->select('items.id');
    $postings = collect((new ReflectionMethod($driver, 'scopedPostings'))->invoke($driver, $words, 5000, $allowedItems));

    expect($postings->countBy('term')->all())->toBe([1 => 512])
        ->and($postings->pluck('item_id')->unique()->all())->toBe([$visible->id]);
});

it('drops only the word that grows past the limit between the count and the read', function (int $lateMatches): void {
    [$source] = mysqlKeywordEvalScope();
    $item = Item::factory()->for($source)->create(['title' => 'Rigging notes']);
    $write = static fn (string $body, int $count): mixed => app(SearchIndexWriterService::class)
        ->batchSections($item->id, fn () => ItemSection::factory()->for($item)->count($count)
            ->sequence(fn (Sequence $sequence): array => ['anchor' => Str::slug($body).'-'.$sequence->index, 'heading' => 'Note', 'body' => $body])
            ->create());
    $write('Tension', 1);
    $write('Bamboo', 2);
    $write('Tension spar', 3);
    $template = ItemSection::query()->where('item_id', $item->id)->where('body', 'Tension')->sole();

    $reader = DB::connection();
    config(['database.connections.concurrent_writer' => $reader->getConfig()]);
    $writer = DB::connection('concurrent_writer');
    $statements = [];
    $reader->listen(static function (QueryExecuted $query) use ($reader, $writer, $template, $lateMatches, &$statements): void {
        if ($query->connection !== $reader || ! str_contains($query->sql, 'eligible_posting_items')) {
            return;
        }

        $statements[] = $query->sql;

        if (count($statements) === 1) {
            $posting = (array) $writer->table('mysql_keyword_sections')->where('section_id', $template->id)->sole();
            $section = (array) $writer->table('item_sections')->where('id', $template->id)->sole();
            $copies = array_map(static fn (int $position): array => ['id' => Str::uuid7()->toString(), 'anchor' => "late-$position"], range(1, $lateMatches));
            foreach (array_chunk($copies, 100) as $rows) {
                $writer->table('item_sections')->insert(array_map(static fn (array $row): array => [...$section, ...$row], $rows));
                $writer->table('mysql_keyword_sections')->insert(array_map(static fn (array $row): array => [...$posting, 'section_id' => $row['id']], $rows));
            }
        }
    });

    $driver = app(MysqlKeywordSearchDriver::class);
    $queries = MysqlKeywordLexemesService::partialQueries($source->organisation_id, ['tension', 'bamboo', 'spar']);
    $allowedItems = DB::table('items')->select('items.id');
    $reader->statement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');

    try {
        $postings = $reader->transaction(fn (): array => (new ReflectionMethod($driver, 'scopedPostings'))->invoke($driver, $queries, 20000, $allowedItems));
    } finally {
        $reader->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $writer->disconnect();
    }

    expect($statements)->toHaveCount(2)
        ->and($postings)->toHaveCount(5)
        // Three sections hold both the grown word and a rare one. Only the rare posting remains.
        ->and(collect($postings)->countBy('term')->sortKeys()->all())->toBe([1 => 2, 2 => 3]);
})->with([600, 1100, 2000]);

it('keeps the fallback within the statement budget in a large organisation', function (): void {
    [$source, $key] = mysqlKeywordEvalScope();
    $item = Item::factory()->for($source)->create(['title' => 'Workshop optics motions ledger']);
    $answer = Item::factory()->for($source)->create(['title' => 'Workshop optics motions ledger']);
    ItemSection::factory()->for($answer)->create([
        'heading' => 'Workshop optics motions ledger',
        'body' => 'Review the workshop optics motions ledger at handoff.',
        'token_estimate' => 28,
    ]);

    // Five ten-row tables generate 100,000 sections without issuing one write per section.
    DB::transaction(function () use ($item): void {
        DB::insert(<<<'SQL'
            INSERT INTO item_sections (id, item_id, organisation_id, anchor, heading, level, position, body, token_estimate, embedding_input_hash)
            WITH digits AS (SELECT value FROM JSON_TABLE('[0,1,2,3,4,5,6,7,8,9]', '$[*]' COLUMNS(value INT PATH '$')) AS input_digits)
            SELECT UUID(), ?, ?, CONCAT('entry-', first.value, second.value, third.value, fourth.value, fifth.value),
                'Ledger entry', 2, 1, 'Workshop optics motions ledger.', 80, SHA2('Ledger entry', 256)
            FROM digits AS first CROSS JOIN digits AS second CROSS JOIN digits AS third
            CROSS JOIN digits AS fourth CROSS JOIN digits AS fifth
            SQL, [$item->id, $item->organisation_id]);
        $words = MysqlKeywordLexemesService::document($item->organisation_id, 80, $item->title, 'Ledger entry', 'Workshop optics motions ledger.');
        DB::insert('INSERT INTO mysql_keyword_sections (section_id, item_id, tokens, words) SELECT id, item_id, token_estimate, ? FROM item_sections WHERE item_id = ?', [$words, $item->id]);
    });

    $request = fn (): TestResponse => mysqlKeywordEvalSearch($key, 'workshop optics motions ledger receipt');
    $boundedStatements = [];
    $anyWordProbes = 0;
    DB::connection()->beforeExecuting(static function (string $sql, array $bindings) use (&$boundedStatements, &$anyWordProbes): void {
        if (str_contains($sql, 'MAX_EXECUTION_TIME(500)')) {
            $boundedStatements[] = $sql;
        }
        if (str_contains($sql, 'MATCH(mysql_keyword_sections.words)')
            && str_contains($sql, 'order by `mysql_keyword_sections`.`tokens`')
            && is_string($bindings[0] ?? null) && ! str_starts_with($bindings[0], '+')) {
            $anyWordProbes++;
        }
    });
    $request()->assertJsonPath('result.structuredContent.results.0.id', $answer->id);
    expect($anyWordProbes)->toBe(1)
        ->and($boundedStatements)->toHaveCount(1)
        ->and($boundedStatements[0])->toContain('AS partial_postings', 'LIMIT 513');

    $didInterruptProbe = false;
    DB::connection()->beforeExecuting(static function (string $sql) use (&$didInterruptProbe): void {
        if (! $didInterruptProbe && str_contains($sql, 'AS partial_postings')) {
            $didInterruptProbe = true;
            $exception = new PDOException('Statement timeout');
            $exception->errorInfo = ['HY000', 3024, 'Statement timeout'];

            throw $exception;
        }
    });
    $request()->assertJsonPath('result.structuredContent.results.0.id', $answer->id);
    expect($didInterruptProbe)->toBeTrue();
});

it('finishes an in-flight repeatable read from the earlier view when the publication writer commits', function (): void {
    [$source, $key] = mysqlKeywordEvalScope();
    $item = Item::factory()->for($source)->create(['title' => 'Reactor notes']);
    ItemSection::factory()->for($item)->create(['body' => 'Reactor calibration.']);

    $reader = DB::connection();
    config(['database.connections.publication_writer' => $reader->getConfig()]);
    $writer = DB::connection('publication_writer');
    $writer->beginTransaction();
    try {
        AccessAuthorityLockService::acquire($writer);
        $writer->table('organisations')->where('id', $source->organisation_id)->lockForUpdate()->first();
        $writer->table('vault_versions')->insert([
            'id' => Str::uuid7()->toString(),
            'organisation_id' => $source->organisation_id,
            'label' => 'sync:'.$source->id,
            'source_commits' => '{}',
            'sync_source_id' => $source->id,
        ]);

        // Release the writer only once the search has read while both locks are held.
        $reader->listen(static function (QueryExecuted $query) use ($reader, $writer): void {
            if ($query->connection === $reader && $writer->transactionLevel() > 0
                && str_contains($query->sql, 'MATCH(mysql_keyword_sections.words)')) {
                $writer->commit();
            }
        });

        mysqlKeywordEvalSearch($key, 'reactor calibration')
            ->assertJsonPath('result.structuredContent.results.0.id', $item->id);
        expect($writer->transactionLevel())->toBe(0);

        // The next request sees the committed draft and uses the empty first-publication view.
        mysqlKeywordEvalSearch($key, 'reactor calibration')
            ->assertJsonCount(0, 'result.structuredContent.results');
    } finally {
        $writer->rollBack();
        DB::purge('publication_writer');
    }
});

it('takes the shared organisation lock and serves the published fallback at read committed', function (): void {
    [$source, $key] = mysqlKeywordEvalScope();
    $item = Item::factory()->for($source)->create(['title' => 'Reactor notes']);
    ItemSection::factory()->for($item)->create(['body' => 'Reactor calibration.']);
    DB::transaction(function () use ($source, $item): void {
        $publication = app(PublishVaultSnapshotAction::class);
        $draft = $publication->begin($source, null);
        $publication->writeRevisions($draft, [$item->id]);
        expect($publication->complete($draft, $source, (string) $item->commit, null))->toBeTrue();
        $publication->begin($source, null);
    });
    $liveOnly = Item::factory()->for($source)->create(['title' => 'Unpublished reactor change']);
    ItemSection::factory()->for($liveOnly)->create(['body' => 'Reactor calibration.']);

    $reader = DB::connection();
    $isolation = $reader->scalar('select @@transaction_isolation');
    $reader->statement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $reader->enableQueryLog();
    try {
        mysqlKeywordEvalSearch($key, 'reactor calibration')
            ->assertJsonCount(1, 'result.structuredContent.results')
            ->assertJsonPath('result.structuredContent.results.0.id', $item->id);
        $queries = collect(array_column($reader->getQueryLog(), 'query'));
        expect($queries->contains(fn (string $sql): bool => str_contains($sql, 'from `organisations`')
            && str_ends_with($sql, 'lock in share mode')))->toBeTrue();
    } finally {
        $reader->disableQueryLog();
        $reader->flushQueryLog();
        $reader->statement('SET SESSION transaction_isolation = ?', [$isolation]);
    }
});

it('excludes items from a revoked owner grant on the next repeatable read', function (): void {
    [$source, $key, $principal, $grant] = mysqlKeywordEvalScope();
    $visible = Item::factory()->for($source)->create(['area' => 'notes']);
    $revoked = Item::factory()->for($source)->create(['area' => 'style']);
    foreach ([$visible, $revoked] as $item) {
        ItemSection::factory()->for($item)->create(['body' => 'Reactor calibration.']);
    }

    $search = fn (): array => array_column(mysqlKeywordEvalSearch($key, 'reactor calibration')->json('result.structuredContent.results'), 'id');
    expect($search())->toEqualCanonicalizing([$visible->id, $revoked->id]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_id' => $source->organisation_id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
        'areas' => ['notes'],
    ]);
    expect(app(BrainGrantGovernanceService::class)->provision(fn () => app(WriteResourceGrantAction::class)
        ->revoke($grant->publicId, $source->organisation_id, 'narrow-owner-access')))->toBeTrue();

    expect($search())->toBe([$visible->id]);
});

it('returns a rule crowded out of the shortlist with one read each of bodies, frequencies and index status', function (): void {
    $this->freezeSecond();
    [$source, $key] = mysqlKeywordEvalScope();
    $source->update(['maximum_trust_level' => TrustLevelEnum::Authoritative, 'trust_level' => TrustLevelEnum::Authoritative]);
    $rule = Item::factory()->for($source)->create(['title' => 'Prismatic care', 'type' => 'rule', 'severity' => 'must', 'area' => 'rules',
        'trust_level' => TrustLevelEnum::Authoritative]);
    ItemSection::factory()->for($rule)->create(['heading' => 'Prismatic care', 'body' => 'Cool the prismatic reactor.', 'token_estimate' => 40]);
    $notes = Item::factory()->for($source)->create(['title' => 'Prismatic reactor notes', 'trust_level' => TrustLevelEnum::Authoritative]);
    app(SearchIndexWriterService::class)->batchSections($notes->id, fn () => ItemSection::factory()->for($notes)->count(210)->sequence(fn (Sequence $sequence): array => [
        'anchor' => 'note-'.$sequence->index, 'heading' => 'Prismatic reactor schedule', 'body' => 'Prismatic reactor cooling schedule.', 'token_estimate' => 5,
    ])->create());

    $reads = ['END AS short_body' => 0, 'from `mysql_keyword_item_frequencies`' => 0, 'from `mysql_keyword_index_status`' => 0];
    DB::listen(static function (QueryExecuted $query) use (&$reads): void {
        foreach ($reads as $fragment => $count) {
            $reads[$fragment] = $count + (int) str_contains($query->sql, $fragment);
        }
    });
    $context = test()->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'instituta_context', 'arguments' => ['q' => 'prismatic reactor cooling schedule']],
    ], ['Authorization' => 'Bearer '.$key, 'Accept' => 'application/json, text/event-stream'])
        ->assertOk()->assertJsonPath('result.isError', false)->json('result.structuredContent');

    expect(array_column($context['rules'], 'item'))->toBe([$rule->id])
        ->and(array_values($reads))->toBe([1, 1, 1]);
});
