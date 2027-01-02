<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Jobs\EmbedItemSectionJob;
use App\Models\Company;
use App\Models\Item;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Source;
use App\Models\VaultVersion;
use App\Services\BrainEmbeddingService;
use App\Services\BrainRequestScopeService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Ai\Embeddings;

function embeddingsSeed(): array
{
    $organisation = Organisation::factory()->create();
    $company = Company::factory()->create(['organisation_id' => $organisation->id]);
    $product = Product::factory()->create(['company_id' => $company->id]);
    $source = Source::factory()->create([
        'organisation_id' => $organisation->id,
        'company_id' => $company->id,
        'product_id' => $product->id,
    ]);
    $principal = Principal::factory()->create(['organisation_id' => $organisation->id]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);

    $created = app(CreateApiKeyAction::class)->execute(
        principal: $principal,
        name: 'embeddings',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $organisation->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Restricted,
    );

    return [
        'organisation' => $organisation,
        'company' => $company,
        'product' => $product,
        'source' => $source,
        'key' => $created['key'],
        'plain' => $created['plain'],
    ];
}

function embeddingsSection(array $seed, string $heading, string $body): ItemSection
{
    $item = Item::factory()->create([
        'organisation_id' => $seed['organisation']->id,
        'company_id' => $seed['company']->id,
        'product_id' => $seed['product']->id,
        'source_id' => $seed['source']->id,
        'visibility' => VisibilityEnum::Internal,
        'area' => 'rules',
    ]);

    return ItemSection::factory()->create([
        'item_id' => $item->id,
        'organisation_id' => $seed['organisation']->id,
        'company_id' => $seed['company']->id,
        'product_id' => $seed['product']->id,
        'heading' => $heading,
        'body' => $body,
        'anchor' => str($heading)->slug()->toString(),
    ]);
}

it('no-ops embed when embeddings are disabled', function (): void {
    config(['ai.embeddings.enabled' => false]);

    Embeddings::fake([
        [[1.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0]],
    ]);

    $seed = embeddingsSeed();
    $section = embeddingsSection($seed, 'Brand', 'Calm teal voice');

    app(BrainEmbeddingService::class)->embedSection($section);

    expect($section->embeddings()->exists())->toBeFalse();
});

it('stores an embedding vector and model version on success', function (): void {
    config([
        'ai.embeddings.enabled' => true,
        'ai.embeddings.dimensions' => 4,
        'ai.providers.openai-compatible.models.embeddings.default' => 'test-embed',
        'ai.embeddings.model_version' => '1',
    ]);

    Embeddings::fake([
        [[0.25, 0.5, 0.75, 1.0]],
    ]);

    $seed = embeddingsSeed();
    $section = embeddingsSection($seed, 'Brand', 'Calm teal voice');

    app(BrainEmbeddingService::class)->embedSection($section);
    $embedded = $section->embeddings()->sole();

    expect($embedded->vector)->toEqual([0.25, 0.5, 0.75, 1.0])
        ->and($embedded->modelVersion->name)->toBe('test-embed')
        ->and($embedded->content_hash)->toBe($section->embedding_input_hash)
        ->and($embedded->embedded_at)->not->toBeNull();

    if (DB::connection()->getDriverName() === 'pgsql' && DB::table('pg_extension')->where('extname', 'vector')->exists()) {
        expect(Schema::getColumnType('section_embeddings', 'vector'))->toBe('vector');
    }
});

it('re-embeds when the active model version changes', function (): void {
    config([
        'ai.embeddings.enabled' => true,
        'ai.embeddings.dimensions' => 2,
        'ai.providers.openai-compatible.models.embeddings.default' => 'test-embed',
        'ai.embeddings.model_version' => '1',
    ]);

    Embeddings::fake([
        [[1.0, 0.0]],
        [[0.0, 1.0]],
    ]);

    $seed = embeddingsSeed();
    $section = embeddingsSection($seed, 'Rules', 'Always cite sources');
    $service = app(BrainEmbeddingService::class);
    $service->embedSection($section);

    config(['ai.embeddings.model_version' => '2']);
    $service->embedSection($section->fresh());

    $byVersion = $section->embeddings()->with('modelVersion')->get()
        ->keyBy(fn ($embedding): string => $embedding->modelVersion->version);
    expect($byVersion)->toHaveCount(2)
        ->and($byVersion['1']->vector)->toEqual([1.0, 0.0])
        ->and($byVersion['2']->vector)->toEqual([0.0, 1.0]);
});

it('ranks similar sections inside the perimeter and skips other orgs', function (): void {
    config([
        'ai.embeddings.enabled' => true,
        'ai.embeddings.dimensions' => 2,
    ]);

    Embeddings::fake([
        [[0.9, 0.1]],
        [[0.0, 1.0]],
        [[1.0, 0.0]],
        [[1.0, 0.0]],
    ]);

    $seed = embeddingsSeed();
    $service = app(BrainEmbeddingService::class);
    $near = embeddingsSection($seed, 'Brand voice', 'Teal calm brand');
    $far = embeddingsSection($seed, 'Queues', 'Horizon workers');
    $service->embedSection($near);
    $service->embedSection($far);

    $otherOrganisation = Organisation::factory()->create();
    $otherSource = Source::factory()->create(['organisation_id' => $otherOrganisation->id]);
    $foreignItem = Item::factory()->create([
        'organisation_id' => $otherOrganisation->id,
        'source_id' => $otherSource->id,
        'visibility' => VisibilityEnum::Internal,
    ]);
    $foreign = ItemSection::factory()->create([
        'item_id' => $foreignItem->id,
        'organisation_id' => $otherOrganisation->id,
        'heading' => 'Foreign brand',
        'body' => 'leaked',
    ]);
    $service->embedSection($foreign);

    request()->attributes->set('instituta.api_key', $seed['key']);
    $perimeter = app(BrainRequestScopeService::class)->fromApiKey($seed['key']->fresh('principal'));
    $results = $service->similar($perimeter, 'brand voice', 1);

    expect($results)->not->toBeEmpty()
        ->and(collect($results)->pluck('section_id')->all())->toContain($near->id)
        ->and(collect($results)->pluck('section_id')->all())->not->toContain($foreign->id);
});

it('returns 501 on similar search when embeddings are disabled', function (): void {
    config(['ai.embeddings.enabled' => false]);
    $seed = embeddingsSeed();

    $this->getJson('/api/v1/similar?scope='.$seed['organisation']->id.'&q=brand', [
        'Authorization' => 'Bearer '.$seed['plain'],
    ])->assertStatus(501);
});

it('serves similar search inside the perimeter when enabled', function (): void {
    config([
        'ai.embeddings.enabled' => true,
        'ai.embeddings.dimensions' => 2,
    ]);

    Embeddings::fake([
        [[1.0, 0.0]],
        [[1.0, 0.0]],
    ]);

    $seed = embeddingsSeed();
    $section = embeddingsSection($seed, 'Brand', 'Teal voice');
    app(BrainEmbeddingService::class)->embedSection($section);

    $this->getJson('/api/v1/similar?scope='.$seed['organisation']->id.'&q=brand', [
        'Authorization' => 'Bearer '.$seed['plain'],
    ])->assertOk()
        ->assertJsonPath('query', 'brand')
        ->assertJsonStructure(['results']);
});

it('embeds a query before acquiring the organisation read transaction', function (string $endpoint): void {
    config(['ai.embeddings.enabled' => true, 'ai.embeddings.dimensions' => 2]);
    $seed = embeddingsSeed();
    $section = embeddingsSection($seed, 'Entry', 'Provider timing proof.');
    Embeddings::fake([[[1.0, 0.0]]]);
    app(BrainEmbeddingService::class)->embedSection($section);

    $startingTransactionLevel = DB::transactionLevel();
    Embeddings::fake(function () use ($startingTransactionLevel): array {
        expect(DB::transactionLevel())->toBe($startingTransactionLevel);

        return [[1.0, 0.0]];
    });

    $this->getJson('/api/v1/'.$endpoint.'?scope='.$seed['organisation']->id.'&q=orchid', [
        'Authorization' => 'Bearer '.$seed['plain'],
    ])->assertOk()->assertSee('Provider timing proof.');
})->with(['search', 'context']);

it('reselects the published vault if a sync draft starts during query embedding', function (): void {
    config(['ai.embeddings.enabled' => true, 'ai.embeddings.dimensions' => 2]);
    $seed = embeddingsSeed();
    embeddingsSection($seed, 'Entry', 'Draft content.');
    Embeddings::fake(function () use ($seed): array {
        VaultVersion::factory()->create([
            'organisation_id' => $seed['organisation']->id,
            'sync_source_id' => $seed['source']->id,
            'sequence' => null,
        ]);

        return [[1.0, 0.0]];
    });

    $this->getJson('/api/v1/search?scope='.$seed['organisation']->id.'&q=draft', [
        'Authorization' => 'Bearer '.$seed['plain'],
    ])->assertOk()->assertJsonPath('mode', 'keyword')->assertJsonPath('results', []);
});

it('EmbedItemSectionJob is unique per section id', function (): void {
    $job = new EmbedItemSectionJob('01section');

    expect($job)->toBeInstanceOf(ShouldBeUnique::class)
        ->and($job->uniqueId())->toBe('01section');
});

it('lets the queue retry provider failures without writing a vector', function (): void {
    config(['ai.embeddings.enabled' => true]);
    Exceptions::fake();

    Embeddings::fake(function (): never {
        throw new RuntimeException('provider down');
    });

    $seed = embeddingsSeed();
    $section = embeddingsSection($seed, 'X', 'Y');

    expect(fn () => (new EmbedItemSectionJob($section->id))->handle(app(BrainEmbeddingService::class)))
        ->toThrow(RuntimeException::class, 'provider down');
    expect($section->embeddings()->exists())->toBeFalse();
});

it('logs a warning from failed() after retries are exhausted', function (): void {
    Log::spy();
    Exceptions::fake();

    (new EmbedItemSectionJob('missing'))->failed(new RuntimeException('provider down'));

    Log::shouldHaveReceived('warning')->atLeast()->once();
    Exceptions::assertReported(RuntimeException::class);
});

it('instituta:embed warns when disabled and embeds when enabled', function (): void {
    config(['ai.embeddings.enabled' => false]);

    $this->artisan('instituta:embed')
        ->expectsOutputToContain('Embeddings are disabled')
        ->assertSuccessful();

    config([
        'ai.embeddings.enabled' => true,
        'ai.embeddings.dimensions' => 2,
    ]);

    Embeddings::fake([
        [[0.5, 0.5]],
    ]);

    $seed = embeddingsSeed();
    $section = embeddingsSection($seed, 'Embed me', 'Body');

    $this->artisan('instituta:embed', ['--section' => $section->id])
        ->assertSuccessful();

    expect($section->embeddings()->sole()->vector)->toEqual([0.5, 0.5]);
});

it('does not rank a stale embedding while a section is awaiting a new vector', function (): void {
    config(['ai.embeddings.enabled' => true, 'ai.embeddings.dimensions' => 2]);
    Embeddings::fake([[[1.0, 0.0]], [[1.0, 0.0]], [[0.0, 1.0]], [[0.0, 1.0]]]);

    $seed = embeddingsSeed();
    $section = embeddingsSection($seed, 'Current rule', 'Original content');
    $service = app(BrainEmbeddingService::class);
    $service->embedSection($section);
    $section->update(['body' => 'Changed content']);

    request()->attributes->set('instituta.api_key', $seed['key']);
    $perimeter = app(BrainRequestScopeService::class)->fromApiKey($seed['key']->fresh('principal'));

    expect($service->similar($perimeter, 'Original content'))->toBeEmpty()
        ->and($service->sectionsNeedingEmbed()->pluck('id')->all())->toContain($section->id);

    $service->embedSection($section);
    expect($service->similar($perimeter, 'Changed content')[0]['section_id'])->toBe($section->id);
});

it('discards an embedding completed after the source text changed', function (): void {
    config(['ai.embeddings.enabled' => true, 'ai.embeddings.dimensions' => 2]);
    $section = embeddingsSection(embeddingsSeed(), 'Concurrent rule', 'Original content');

    Embeddings::fake(function () use ($section): array {
        $section->fresh()->update(['body' => 'Changed during embed']);

        return [[1.0, 0.0]];
    });

    app(BrainEmbeddingService::class)->embedSection($section);

    expect($section->embeddings()->exists())->toBeFalse();
});

it('queues every eligible section across embedding batches', function (): void {
    config(['ai.embeddings.enabled' => true]);
    Queue::fake();
    $section = embeddingsSection(embeddingsSeed(), 'Batch fixture', 'Body');
    $copies = [];
    $count = BrainEmbeddingService::SECTION_BATCH_SIZE + 1;
    foreach (range(1, $count - 1) as $position) {
        $copies[] = [
            ...$section->getRawOriginal(),
            'id' => (string) Str::uuid7(),
            'anchor' => 'batch-fixture-'.$position,
            'position' => $position + 1,
        ];
    }
    ItemSection::query()->insert($copies);

    $this->artisan('instituta:embed', ['--queue' => true])->expectsOutputToContain("Queued {$count} section(s)")->assertSuccessful();
    Queue::assertPushed(EmbedItemSectionJob::class, $count);
});
