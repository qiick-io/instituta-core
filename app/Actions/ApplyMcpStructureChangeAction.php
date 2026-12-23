<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Data\ClientCompanyData;
use App\Data\ClientProductData;
use App\Data\IdempotencyKeyData;
use App\Data\McpReviewActorData;
use App\Data\McpStructureChangeData;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use App\Models\BrainArea;
use App\Models\Company;
use App\Models\McpAdminChange;
use App\Models\Product;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\BrainMapService;
use App\Services\Mcp\McpAdminReadService;
use App\Services\Mcp\McpAdminWriteService;
use App\Services\Mcp\McpReviewAccessService;
use App\Services\SlugSuggestionService;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * Creates or renames a client, a product or an area for an owner's agent (#796), with the actions and
 * policies of the web UI. A rename changes the display name only: slugs and area keys stay.
 *
 * @phpstan-type StructureResult array{kind: string, id: string|null, name: string, slug: string, previous_name: string|null, already_exists: bool, page_url: string}
 * @phpstan-type AreaRow array{area: string, name: string|null, count: int, empty: bool}
 */
final readonly class ApplyMcpStructureChangeAction
{
    public const string TOOL = 'instituta_structure_update';

    /** An identical create by the same credential in this time is a retry, for clients that cannot send a header. */
    private const int RETRY_HOURS = 24;

    public function __construct(
        private McpAdminWriteService $writes,
        private McpAdminReadService $reads,
        private McpReviewAccessService $people,
        private BrainPerimeterQueryService $perimeters,
        private CreateClientCompanyAction $createClient,
        private UpdateClientCompanyAction $updateClient,
        private CreateClientProductAction $createProduct,
        private UpdateClientProductAction $updateProduct,
        private SaveBrainAreaAction $saveArea,
    ) {}

    /**
     * @param  Closure(StructureResult): void  $audit
     * @return StructureResult
     *
     * @throws ContractException
     */
    public function execute(McpReviewActorData $actor, McpStructureChangeData $change, ?IdempotencyKeyData $idempotency, Closure $audit): array
    {
        return $this->writes->run(self::TOOL, $actor, $idempotency,
            fn (McpReviewActorData $current): array => $this->asPerson($current, $change, fn (array $areas): array => $change->action === McpStructureChangeData::CREATE
                ? $this->create($current, $change, $areas) : [$this->rename($current, $change, $areas), null]),
            fn (McpReviewActorData $current, ?string $createdId): array => $this->asPerson($current, $change,
                fn (array $areas): array => $this->replay($current, $change, $areas, $createdId)),
            $audit);
    }

    /**
     * Every policy runs with the grants of the person, as on the page in the web UI. The areas are read
     * first, because they follow the credential when that sees less.
     *
     * @template TResult
     *
     * @param  Closure(list<AreaRow>): TResult  $callback
     * @return TResult
     */
    private function asPerson(McpReviewActorData $actor, McpStructureChangeData $change, Closure $callback): mixed
    {
        $areas = $change->kind !== McpStructureChangeData::AREA ? [] : $this->reads->readNarrowest($actor,
            static fn (PerimeterData $perimeter): array => app(BrainMapService::class)->areas($perimeter, isForOwner: true));

        return $this->people->asPerson($actor, static fn (): mixed => $callback($areas));
    }

    /**
     * @param  list<AreaRow>  $areas
     * @return array{0: StructureResult, 1: string|null}
     */
    private function create(McpReviewActorData $actor, McpStructureChangeData $change, array $areas): array
    {
        $slug = $change->slug ?? SlugSuggestionService::forName($change->name);

        if ($slug === '') {
            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'The name has no letters for a slug. Send slug.');
        }

        $organisationId = $actor->keyPerimeter->scopeId;
        $company = $change->kind === McpStructureChangeData::PRODUCT ? $this->company($actor, $change->clientId) : null;
        $taken = match ($change->kind) {
            McpStructureChangeData::CLIENT => Company::query()->where('organisation_id', $organisationId)->where('slug', $slug)->first(),
            McpStructureChangeData::PRODUCT => Product::query()->where('company_id', $company?->id)->where('slug', $slug)->first(),
            default => BrainArea::query()->where('organisation_id', $organisationId)->where('key', $slug)->first(),
        };

        if ($taken !== null) {
            $isRetry = $taken->name === $change->name && McpAdminChange::query()->where('api_key_id', $actor->key->id)
                ->where('record_id', $taken->id)
                ->where('created_at', '>=', now()->subHours(self::RETRY_HOURS))->exists();

            return $isRetry ? [$this->result($taken, null, true), $taken->id] : throw $this->slugTaken();
        }

        $this->assertManagesOrganisation($actor);

        try {
            $created = match (true) {
                $change->kind === McpStructureChangeData::CLIENT => $this->createClient->execute($actor->person, new ClientCompanyData($change->name, $slug)),
                $company !== null => $this->createProduct->execute($actor->person, $company, new ClientProductData($change->name, $slug, inheritsFromParent: true)),
                default => $this->saveArea->execute($actor->person, $organisationId, $slug, $change->name, isNew: true, visibleAreas: array_column($areas, 'area')),
            };
        } catch (UniqueConstraintViolationException) {
            // A person created the same slug in the web UI meanwhile.
            throw $this->slugTaken();
        }

        return [$this->result($created, null, false), $created->id];
    }

    /**
     * @param  list<AreaRow>  $areas
     * @return StructureResult
     */
    private function rename(McpReviewActorData $actor, McpStructureChangeData $change, array $areas): array
    {
        $this->assertManagesOrganisation($actor);

        if ($change->kind === McpStructureChangeData::AREA) {
            return $this->renameArea($actor, $change, $areas);
        }

        // The perimeter read can predate the locks. The locked row holds the name this change replaces.
        $record = $this->find($actor, $change->kind, $change->id)->newQuery()->whereKey($change->id)->lockForUpdate()->first() ?? throw $this->notFound();
        $previousName = $record->name;
        $this->assertExpected($previousName, $change);

        if ($record instanceof Company) {
            $this->updateClient->execute($actor->person, $record, new ClientCompanyData($change->name, $record->slug));
        } elseif ($record->company !== null) {
            $this->updateProduct->execute($actor->person, $record->company, $record, new ClientProductData($change->name, $record->slug, $record->inherits_from_parent));
        }

        return $this->result($record, $previousName, false);
    }

    /**
     * @param  list<AreaRow>  $areas
     * @return StructureResult
     */
    private function renameArea(McpReviewActorData $actor, McpStructureChangeData $change, array $areas): array
    {
        $area = $this->area($change->slug, $areas);
        $previousName = $area->name;
        $this->assertExpected($previousName, $change);

        // An area without a stored name already reads like this: nothing to change.
        if ($previousName === $change->name) {
            return $this->result($area, $previousName, false);
        }

        return $this->result($this->saveArea->execute($actor->person, $actor->keyPerimeter->scopeId, $area->key, $change->name,
            isNew: false, visibleAreas: array_column($areas, 'area')), $previousName, false);
    }

    /** The name the agent read is still the current one, or the change is already in place. */
    private function assertExpected(string $currentName, McpStructureChangeData $change): void
    {
        if ($currentName !== $change->expectedName && $currentName !== $change->name) {
            throw new ContractException(ContractErrorCodeEnum::StaleBase, 'The name changed since it was read. Read it again with instituta_admin.');
        }
    }

    /** A person can own several organisations. The pages in the web UI manage the first, so the same limit applies here. */
    private function assertManagesOrganisation(McpReviewActorData $actor): void
    {
        if ($actor->person->cannot('manage', [BrainArea::class, $actor->keyPerimeter->scopeId])) {
            throw new ContractException(ContractErrorCodeEnum::Forbidden, 'The person who created this key cannot manage the clients of this organisation in Instituta.');
        }
    }

    /**
     * An unknown record and one outside the perimeter give the same answer.
     *
     * @throws ContractException
     */
    private function find(McpReviewActorData $actor, string $kind, ?string $id): Company|Product
    {
        $record = $id === null ? null : match ($kind) {
            McpStructureChangeData::CLIENT => $this->company($actor, $id),
            default => $this->visible(Product::query(), $actor)->whereKey($id)->first(),
        };

        return $record ?? throw $this->notFound();
    }

    private function company(McpReviewActorData $actor, ?string $id): Company
    {
        return $this->visible(Company::query(), $actor)->where('organisation_id', $actor->keyPerimeter->scopeId)->whereKey($id)->first() ?? throw $this->notFound();
    }

    /**
     * @template TModel of Company|Product
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function visible(Builder $query, McpReviewActorData $actor): Builder
    {
        return $this->perimeters->restrict($query, $actor->personPerimeter);
    }

    /** @param list<AreaRow> $areas */
    private function area(?string $key, array $areas): BrainArea
    {
        $area = collect($areas)->firstWhere('area', $key) ?? throw $this->notFound();

        return (new BrainArea)->forceFill(['key' => $area['area'], 'name' => $area['name'] ?? Str::headline($area['area'])]);
    }

    /**
     * The current state of the first result, never more than the caller can still see.
     *
     * @param  list<AreaRow>  $areas
     * @return StructureResult
     */
    private function replay(McpReviewActorData $actor, McpStructureChangeData $change, array $areas, ?string $createdId): array
    {
        $record = $change->kind === McpStructureChangeData::AREA
            ? $this->area($change->slug ?? SlugSuggestionService::forName($change->name), $areas)
            : $this->find($actor, $change->kind, $createdId ?? $change->id);

        return $this->result($record, $change->expectedName, $change->action === McpStructureChangeData::CREATE);
    }

    /** @return StructureResult */
    private function result(Company|Product|BrainArea $record, ?string $previousName, bool $doesAlreadyExist): array
    {
        return [
            'kind' => match (true) {
                $record instanceof Company => McpStructureChangeData::CLIENT,
                $record instanceof Product => McpStructureChangeData::PRODUCT,
                default => McpStructureChangeData::AREA,
            },
            // Areas are known by their key everywhere.
            'id' => $record instanceof BrainArea ? null : $record->id,
            'name' => $record->name,
            'slug' => $record instanceof BrainArea ? $record->key : $record->slug,
            'previous_name' => $previousName,
            'already_exists' => $doesAlreadyExist,
            'page_url' => match (true) {
                $record instanceof Company => route('clients.index'),
                $record instanceof Product => route('clients.products.index', $record->company_id),
                default => route('dashboard'),
            },
        ];
    }

    private function notFound(): ContractException
    {
        return new ContractException(ContractErrorCodeEnum::NotFound, 'No such record in this organisation. List them with instituta_admin, view structure.');
    }

    private function slugTaken(): ContractException
    {
        return new ContractException(ContractErrorCodeEnum::ItemExists, 'This slug or area key is already in use. Send another slug, or rename the existing record.');
    }
}
