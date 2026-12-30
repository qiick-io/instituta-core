<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ItemStatusEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Data\McpReviewActorData;
use App\Enums\SourceProviderEnum;
use App\Models\Item;
use App\Models\Product;
use App\Models\Source;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\SharedSourceReadService;
use App\Services\ProductPolicyScopeService;
use App\Services\ProposalTextScanService;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The authoritative Git sources where an agent can open a pull request with rules, for a lesson that ends
 * as a rule and for an import. Only those that the credential and the person may both see as sources:
 * a hidden source and a missing one give the same empty answer.
 */
final readonly class VisibleGitSourceService
{
    public const int MAX_TARGETS = 5;

    private const int MAX_FOLDERS = 10;

    private const int MAX_RULES_READ = 1000;

    public function __construct(
        private McpReviewAccessService $access,
        private SharedSourceReadService $layers,
        private BrainPerimeterQueryService $perimeters,
        private ProposalTextScanService $scan,
    ) {}

    /**
     * The sources that cover the product, or without a product those of the whole scope, with or without
     * rules today. The one with the most rules comes first.
     *
     * @param  Closure(): PerimeterData  $itemPerimeter  The credential's perimeter narrowed to the product, to count its rules.
     *                                                   Resolved only when a source is visible, so a caller without one keeps its own fallback.
     * @return list<array{kind: string, source_id: string, source_name: string, host: string|null, branch: string|null, folder: string|null, rule_folders: list<string>}>
     */
    public function targets(McpReviewActorData $actor, ?Product $product, Closure $itemPerimeter): array
    {
        // A readable rule does not open the settings of its source: the check is the one of instituta_sources.
        $readable = fn (PerimeterData $perimeter): Builder => $this->perimeters->restrict(Source::query()->useWritePdo(), $perimeter)
            ->whereIn('provider', [SourceProviderEnum::Github->value, SourceProviderEnum::Git->value])
            ->where('trust_level', TrustLevelEnum::Authoritative->value)
            ->when($product === null, static fn (Builder $scope): Builder => $scope->whereNull('product_id'))
            ->when($product !== null, fn (Builder $layers): Builder => $layers->where(fn (Builder $layers): Builder => $layers->where('product_id', $product?->id)
                ->when($product?->inherits_from_parent, fn (Builder $parents): Builder => $parents
                    ->orWhere(static fn (Builder $own): Builder => $own->whereNull('product_id')
                        ->where(static fn (Builder $scope): Builder => $scope->whereNull('company_id')->orWhere('company_id', $product?->company_id)))
                    ->orWhereIn('id', $this->layers->sourcesFor($actor->key->organisation_id, $product?->company_id)->select('id')))));
        $sources = $readable($actor->keyPerimeter)->orderBy('name')->orderBy('id')->get();
        $forPerson = $sources->isEmpty() ? [] : $this->access->asPerson($actor, static fn (PerimeterData $perimeter): array => $readable($perimeter)->pluck('id')->all());
        $sources = $sources->whereIn('id', $forPerson)->values();
        if ($sources->isEmpty()) {
            return [];
        }

        $perimeter = $itemPerimeter();
        $rules = $this->layers->productLayer(Item::query()->withinPerimeter($perimeter), $perimeter, shouldIncludeParentPolicies: true)
            ->where('type', 'rule')->where('status', ItemStatusEnum::Active->value)->where('trust_level', TrustLevelEnum::Authoritative->value)
            ->whereIn('source_id', $sources->modelKeys());
        if ($product !== null) {
            ProductPolicyScopeService::matchProduct($rules, $product);
        }

        // shortcut: ranks at most this many rules, count in the database once a product has more.
        $rules = $rules->orderBy('id')->limit(self::MAX_RULES_READ)->get(['id', 'source_id', 'path']);
        $visible = array_flip($this->access->visibleItemIds($actor, array_values($rules->map(static fn (Item $rule): string => $rule->id)->all())));
        $bySource = $rules->toBase()->filter(static fn (Item $rule): bool => isset($visible[$rule->id]))->groupBy('source_id');

        return array_values($sources->toBase()->sortByDesc(static fn (Source $source): int => count($bySource->get($source->id) ?? []))->take(self::MAX_TARGETS)
            ->map(function (Source $source) use ($bySource): array {
                $folders = ($bySource->get($source->id) ?? new Collection)->countBy(static fn (Item $rule): string => dirname($rule->path))
                    ->sortDesc()->keys()->take(self::MAX_FOLDERS)->map(fn (string $folder): string => $this->scan->visible($folder));

                return [
                    'kind' => 'git',
                    'source_id' => $source->id,
                    'source_name' => $this->scan->visible($source->name),
                    // Never the whole address: it can hold a credential.
                    'host' => parse_url($source->remote_url ?? '', PHP_URL_HOST) ?: null,
                    'branch' => $source->ref,
                    'folder' => $source->path,
                    'rule_folders' => array_values($folders->all()),
                ];
            })->all());
    }
}
