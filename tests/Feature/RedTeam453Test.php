<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Models\Company;
use App\Models\Item;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Source;
use App\Services\BrainEmbeddingService;
use App\Services\BrainRequestScopeService;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Prompts\EmbeddingsPrompt;

/**
 * The fake vectors depend on the provider model and text so the tests can distinguish model spaces.
 */
beforeEach(function (): void {
    config(['ai.embeddings.enabled' => true, 'ai.embeddings.dimensions' => 2]);

    Embeddings::fake(static function (EmbeddingsPrompt $prompt): array {
        $isAlpha = str_contains(mb_strtolower($prompt->inputs[0]), 'alpha');
        // A second provider model maps the same text to a different space.
        $isSwappedSpace = $prompt->model === 'swapped-provider-model';

        return [($isAlpha !== $isSwappedSpace) ? [1.0, 0.0] : [0.0, 1.0]];
    });

    $this->organisation = Organisation::factory()->create();
    $this->company = Company::factory()->create(['organisation_id' => $this->organisation->id]);
    $this->product = Product::factory()->create(['company_id' => $this->company->id]);
    $this->siblingProduct = Product::factory()->create(['company_id' => $this->company->id]);
    $this->source = Source::factory()->create(['organisation_id' => $this->organisation->id, 'company_id' => $this->company->id, 'product_id' => $this->product->id]);
    $this->siblingSource = Source::factory()->create(['organisation_id' => $this->organisation->id, 'company_id' => $this->company->id, 'product_id' => $this->siblingProduct->id]);

    $this->principal = Principal::factory()->create(['organisation_id' => $this->organisation->id]);
    createBrainGrant(['principal_id' => $this->principal->id, 'scope_type' => ScopeTypeEnum::Organisation, 'scope_id' => $this->organisation->id, 'role' => RoleEnum::Owner, 'max_visibility' => VisibilityEnum::Restricted]);

    $this->section = function (Source $source, string $productId, string $area, VisibilityEnum $visibility, string $body, string $path = 'notes/a.md'): ItemSection {
        $item = Item::factory()->create([
            'organisation_id' => $this->organisation->id, 'company_id' => $this->company->id, 'product_id' => $productId,
            'source_id' => $source->id, 'visibility' => $visibility, 'area' => $area, 'path' => $path,
        ]);
        $section = ItemSection::factory()->create([
            'item_id' => $item->id, 'organisation_id' => $this->organisation->id, 'company_id' => $this->company->id,
            'product_id' => $productId, 'heading' => 'Heading', 'body' => $body,
        ]);
        app(BrainEmbeddingService::class)->embedSection($section);

        return $section;
    };

    $this->perimeterFor = function (ScopeTypeEnum $scopeType, string $scopeId, VisibilityEnum $visibility, array $areas = [], array $pathPrefixes = []) {
        $created = app(CreateApiKeyAction::class)->execute(
            principal: $this->principal, name: 'redteam', scopeType: $scopeType, scopeId: $scopeId,
            role: RoleEnum::Member, maxVisibility: $visibility, areas: $areas, pathPrefixes: $pathPrefixes,
        );
        request()->attributes->set('instituta.api_key', $created['key']);

        return app(BrainRequestScopeService::class)->fromApiKey($created['key']->fresh('principal'));
    };
});

it('never ranks a nearer section from a sibling product for a product-scoped key', function (): void {
    $own = ($this->section)($this->source, $this->product->id, 'rules', VisibilityEnum::Internal, 'beta own rule');
    $sibling = ($this->section)($this->siblingSource, $this->siblingProduct->id, 'rules', VisibilityEnum::Internal, 'alpha sibling rule');

    $results = app(BrainEmbeddingService::class)->similar(($this->perimeterFor)(ScopeTypeEnum::Product, $this->product->id, VisibilityEnum::Restricted), 'alpha', 1);

    expect(array_column($results, 'section_id'))->toBe([$own->id])->not->toContain($sibling->id);
});

it('never ranks a nearer section above the key visibility ceiling, outside its areas or outside its folders', function (): void {
    $visible = ($this->section)($this->source, $this->product->id, 'brand', VisibilityEnum::Internal, 'beta visible', 'brand/voice.md');
    $restricted = ($this->section)($this->source, $this->product->id, 'brand', VisibilityEnum::Restricted, 'alpha restricted', 'brand/secret.md');
    $otherArea = ($this->section)($this->source, $this->product->id, 'rules', VisibilityEnum::Internal, 'alpha other area', 'brand/rule.md');
    $otherFolder = ($this->section)($this->source, $this->product->id, 'brand', VisibilityEnum::Internal, 'alpha other folder', 'legal/brand.md');

    $perimeter = ($this->perimeterFor)(ScopeTypeEnum::Organisation, $this->organisation->id, VisibilityEnum::Internal, ['brand'], ['brand']);
    $results = app(BrainEmbeddingService::class)->similar($perimeter, 'alpha', 50);

    expect(array_column($results, 'section_id'))->toBe([$visible->id])
        ->not->toContain($restricted->id)->not->toContain($otherArea->id)->not->toContain($otherFolder->id);
});

it('keeps an authorised score independent of unauthorised vectors (no ranking side channel)', function (): void {
    $own = ($this->section)($this->source, $this->product->id, 'rules', VisibilityEnum::Internal, 'beta own');
    $perimeter = ($this->perimeterFor)(ScopeTypeEnum::Product, $this->product->id, VisibilityEnum::Restricted);
    $before = app(BrainEmbeddingService::class)->similar($perimeter, 'alpha', 50);

    foreach (range(1, 5) as $index) {
        ($this->section)($this->siblingSource, $this->siblingProduct->id, 'rules', VisibilityEnum::Internal, "alpha sibling {$index}", "notes/sibling-{$index}.md");
    }

    expect(app(BrainEmbeddingService::class)->similar($perimeter, 'alpha', 50))->toEqual($before)
        ->and($before[0]['section_id'])->toBe($own->id);
});

it('does not rank vectors from a previous provider model when only the provider model changes', function (): void {
    $providerModelKey = 'ai.providers.'.config('ai.default_for_embeddings').'.models.embeddings.default';
    config([$providerModelKey => 'original-provider-model']);
    $section = ($this->section)($this->source, $this->product->id, 'rules', VisibilityEnum::Internal, 'alpha rule');
    $perimeter = ($this->perimeterFor)(ScopeTypeEnum::Product, $this->product->id, VisibilityEnum::Restricted);
    $service = app(BrainEmbeddingService::class);

    expect(array_column($service->similar($perimeter, 'alpha'), 'section_id'))->toBe([$section->id])
        ->and($service->sectionsNeedingEmbed())->toBeEmpty();

    // The operator swaps AI_EMBEDDINGS_PROVIDER_MODEL (same dimensions) and keeps AI_EMBEDDINGS_MODEL_NAME / _VERSION.
    config([$providerModelKey => 'swapped-provider-model']);

    expect($service->sectionsNeedingEmbed()->pluck('id')->all())->toContain($section->id)
        ->and($service->similar($perimeter, 'alpha'))->toBe([]);

    $this->artisan('instituta:embed')->assertSuccessful();

    $matches = $service->similar($perimeter, 'alpha');
    expect(array_column($matches, 'section_id'))->toBe([$section->id])
        ->and($matches[0]['score'])->toEqual(1.0)
        ->and($service->sectionsNeedingEmbed())->toBeEmpty();
});
