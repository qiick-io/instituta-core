<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Models\ApiKey;
use App\Services\AgentLessonDraftIntakeService;
use App\Services\AgentLessonService;
use App\Services\BrainResolvedService;
use App\Services\BrainWriteGateService;
use App\Services\PerimeterScopeColumnsService;

/**
 * Tells an agent what its credential cannot do and who can change that. The text uses only what
 * instituta://me already shows this credential, so a refusal never confirms that a record exists.
 */
final readonly class McpCredentialGuidanceService
{
    private const int MAX_LISTED_PRODUCTS = 10;

    public function __construct(
        private BrainResolvedService $products,
        private BrainWriteGateService $writeGate,
        private AgentLessonService $lessons,
        private AgentLessonDraftIntakeService $drafts,
        private PerimeterScopeColumnsService $scopes,
    ) {}

    /** The same answer for an unknown and an inaccessible product. */
    public function productSelector(PerimeterData $perimeter): string
    {
        if ($perimeter->scopeType === ScopeTypeEnum::Product) {
            return 'Use a visible product UUID from instituta://me. This connection covers only product '.$perimeter->scopeId
                .': send that UUID or leave product_id out. For another product, ask the person for a connection scoped to it.';
        }

        $products = $this->products->products($perimeter);
        if ($products === []) {
            return $this->withoutProducts($perimeter);
        }

        $listed = array_map(static fn (array $product): string => $product['slug'].' '.$product['id'], array_slice($products, 0, self::MAX_LISTED_PRODUCTS));

        return 'Use a visible product UUID from instituta://me, not a name or slug. This connection sees '.count($products).': '.implode(', ', $listed)
            .(count($products) > self::MAX_LISTED_PRODUCTS ? ' and more' : '')
            .'. If yours is missing, leave product_id out, or ask the person for a connection that covers the client of that product.';
    }

    /**
     * What this credential cannot do, for instituta://me. A tool it cannot call is not listed at all,
     * so without this an agent cannot tell a missing permission from a missing feature.
     *
     * @return list<array{topic: 'products'|'propose'|'lessons', message: string}>
     */
    public function limits(PerimeterData $perimeter, ApiKey $key): array
    {
        $limits = [];
        if ($perimeter->scopeType !== ScopeTypeEnum::Product && $this->products->products($perimeter) === []) {
            $limits[] = ['topic' => 'products', 'message' => $this->withoutProducts($perimeter)];
        }

        $refusal = $this->writeGate->refusal($key, $perimeter, 'mcp');
        if ($refusal !== null) {
            $limits[] = ['topic' => 'propose', 'message' => $refusal->getMessage()];

            return $limits;
        }

        $lessons = $this->lessonProblem($perimeter, $key);
        if ($lessons !== null) {
            $limits[] = ['topic' => 'lessons', 'message' => $lessons];
        }

        return $limits;
    }

    /** Which product_id a lesson needs from a credential that covers more than one product. */
    public function lessonProduct(PerimeterData $perimeter, ?ApiKey $key = null): string
    {
        $products = $this->products->products($perimeter);
        $listed = array_map(
            fn (array $product): string => $product['slug'].' '.$product['id'].($key === null ? '' : ' ('.$this->lessonState($perimeter, $key, $product['id']).')'),
            array_slice($products, 0, self::MAX_LISTED_PRODUCTS),
        );

        return 'This connection covers '.($perimeter->scopeType === ScopeTypeEnum::Company ? 'a client' : 'the organisation')
            .', so a lesson, its task record and an outcome report need the product_id of one product, as a UUID. Send it to instituta_context too: approved lessons come only for that product, or for the only product the task names. '
            .($listed === [] ? 'It lists no product. Ask the person for the UUID of the product.'
                : 'Products: '.implode(', ', $listed).(count($products) > self::MAX_LISTED_PRODUCTS ? ' and more in instituta://me' : '')
                .'. If yours is missing, ask the person for a connection that covers its client.');
    }

    private function lessonProblem(PerimeterData $perimeter, ApiKey $key): ?string
    {
        if ($perimeter->scopeType !== ScopeTypeEnum::Product) {
            return $this->lessons->folderProblem($perimeter) ?? $this->lessonProduct($perimeter, $key);
        }

        return $this->lessons->captureProblem($perimeter)
            ?? $this->drafts->capacityProblem($perimeter->principalId, $key, (string) $key->organisation_id, $perimeter->scopeId);
    }

    private function lessonState(PerimeterData $perimeter, ApiKey $key, string $productId): string
    {
        $product = $this->scopes->withinProduct($perimeter, $productId);

        return match (true) {
            $product === null, $this->lessons->captureProblem($product) !== null => 'lesson proposals are off',
            $this->drafts->capacityProblem($perimeter->principalId, $key, (string) $key->organisation_id, $productId) !== null => 'limit for automatic drafts reached',
            default => 'ready',
        };
    }

    private function withoutProducts(PerimeterData $perimeter): string
    {
        $scope = $perimeter->scopeType === ScopeTypeEnum::Company ? 'client '.$perimeter->scopeId : 'its organisation';

        return 'This connection sees no product in '.$scope.'. Leave product_id out to read everything it covers. '
            .($perimeter->isLimited()
                ? 'It is limited to some folders or areas: to select a product, ask the person for a connection whose limits include content of that product.'
                : 'To select a product, ask the person for a connection scoped to the organisation or to the client that owns the product. A source shared by another client gives its content, not that client\'s products.');
    }
}
