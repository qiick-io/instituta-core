<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Data\BrainGrantData;
use App\Enums\SourceProviderEnum;
use App\Models\Company;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\Source;
use App\Services\Authorization\BrainGrantService;
use Illuminate\Database\Eloquent\Builder;

/**
 * Lessons exist only in products. This lets the reviewer of an organisation or client work through the
 * lessons of the products below it. Each one is still read and decided with the access to its product.
 */
final readonly class LessonReviewScopeService
{
    public function __construct(
        private BrainGrantService $grants,
        private BrainRequestScopeService $scopes,
        private PerimeterScopeColumnsService $columns,
    ) {}

    /**
     * Known proposals of the scope itself, and known lessons of the products it covers. Call it on a query
     * that is already restricted to the perimeter and to their IDs: over a whole scope the OR costs MySQL its index.
     *
     * @template TProposal of Proposal
     *
     * @param  Builder<TProposal>  $entries
     * @return Builder<TProposal>
     */
    public function restrictKnown(Builder $entries, PerimeterData $perimeter): Builder
    {
        return $entries->where(fn (Builder $rows): Builder => $rows
            ->where(static fn (Builder $own): Builder => $own->where('proposals.scope_type', $perimeter->scopeType)->where('proposals.scope_id', $perimeter->scopeId))
            ->when($perimeter->scopeType !== ScopeTypeEnum::Product, fn (Builder $either): Builder => $either->orWhere(fn (Builder $lessons): Builder => $this->restrictToLessons($lessons, $perimeter))));
    }

    /**
     * The lessons of the products below an organisation or client.
     *
     * @template TProposal of Proposal
     *
     * @param  Builder<TProposal>  $entries
     * @return Builder<TProposal>
     */
    public function restrictToLessons(Builder $entries, PerimeterData $perimeter): Builder
    {
        return $entries->where('proposals.scope_type', ScopeTypeEnum::Product)->whereLike('proposals.path', AgentLessonService::PATH_PREFIX.'%')
            ->whereIn('proposals.scope_id', $this->products($perimeter))
            ->whereIn('proposals.source_id', Source::query()->select('id')->where('provider', SourceProviderEnum::Native));
    }

    /** The access to this entry, narrowed to its product for a lesson. Null when the perimeter does not reach it. */
    public function perimeterOf(PerimeterData $perimeter, Proposal $entry): ?PerimeterData
    {
        if ($entry->scope_type === $perimeter->scopeType && $entry->scope_id === $perimeter->scopeId) {
            return $perimeter;
        }
        if ($entry->scope_type !== ScopeTypeEnum::Product || ! AgentLessonService::isReservedPath($entry->path)) {
            return null;
        }
        if ($perimeter->credentialId !== null) {
            return $this->columns->withinProduct($perimeter, $entry->scope_id);
        }

        // A person needs their own access to the product, as when they select it in the header.
        $principal = $this->principal($perimeter);

        return $principal === null ? null : $this->scopes->forScope($principal, ScopeTypeEnum::Product, $entry->scope_id);
    }

    /** The access that opens the page of a proposal. A lesson opens in its product, whatever the header selects. */
    public function forPage(PerimeterData $session, string $proposalId): PerimeterData
    {
        $entry = Proposal::query()->useWritePdo()->find($proposalId);
        $isLesson = $entry !== null && AgentLessonService::isReservedPath($entry->path)
            && $entry->source()->useWritePdo()->where('provider', SourceProviderEnum::Native)->exists();

        return $isLesson ? $this->perimeterOf($session, $entry) ?? $session : $session;
    }

    /**
     * The products of the scope whose lessons this perimeter may review. Read first and bound as a list, so
     * MySQL finds their proposals by index instead of reading every proposal of the organisation.
     *
     * @return list<string>
     */
    public function products(PerimeterData $perimeter): array
    {
        if ($perimeter->scopeType === ScopeTypeEnum::Product) {
            return [$perimeter->scopeId];
        }

        $products = Product::query()->useWritePdo()->whereIn('company_id', $perimeter->scopeType === ScopeTypeEnum::Company
            ? [$perimeter->scopeId]
            : Company::query()->select('id')->where('organisation_id', $perimeter->scopeId));
        if ($perimeter->credentialId === null) {
            $principal = $this->principal($perimeter);
            $grants = $principal === null ? collect() : $this->grants->availableFor($principal);
            $isOrganisationOwner = $grants->contains(static fn (BrainGrantData $grant): bool => $grant->scopeType === ScopeTypeEnum::Organisation && $grant->role === RoleEnum::Owner);
            $products->when(! $isOrganisationOwner, static fn (Builder $own): Builder => $own->whereKey($grants->where('scopeType', ScopeTypeEnum::Product)->pluck('scopeId')->all()));
        }

        return array_values($products->get(['id'])->map(static fn (Product $product): string => $product->id)->all());
    }

    private function principal(PerimeterData $perimeter): ?Principal
    {
        return Principal::query()->useWritePdo()->active()->find($perimeter->principalId);
    }
}
