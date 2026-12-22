<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Brain\Enums\VisibilityEnum;
use Qiick\Access\Data\ResourceAttributeData;
use Qiick\Access\Data\ResourceRelationData;
use Qiick\Access\Data\ResourceTypeData;
use Qiick\Access\Resources\ResourceRegistryService;

/** Registers the typed SQL attributes and scope relations of indexed brain content. */
final class BrainResourceRegistryService
{
    public const string RESOURCE = 'instituta.brain';

    public const string READ = 'read';

    public const string WRITE = 'write';

    public const string PUBLISH = 'publish';

    public const string REVIEW = 'review';

    public const string DELETE = 'delete';

    public const string MANAGE_VISIBILITY = 'manage-visibility';

    public const string MANAGE_SHARING = 'manage-sharing';

    public const string MANAGE_REVIEW_OVERRIDES = 'manage-review-overrides';

    public const string MANAGE = 'manage';

    public const string EXPORT = 'export';

    public const string VISIBILITY = 'instituta.visibility';

    public const string AREAS = 'instituta.areas';

    public const string PATH_PREFIXES = 'instituta.path-prefixes';

    public const string PRODUCT = 'instituta.product';

    /**
     * Record types projected by brain_perimeter_records.
     *
     * @var list<string>
     */
    public const array RECORD_TYPES = [
        'items',
        'item_aliases',
        'item_changes',
        'item_revisions',
        'proposals',
        'sources',
        'gap_reports',
        'organisations',
        'companies',
        'products',
        'api_keys',
        'scope-organisations',
        'scope-companies',
        'scope-products',
    ];

    public static function isWriteAction(string $action): bool
    {
        return in_array($action, [self::WRITE, self::PUBLISH, self::REVIEW, self::DELETE], true);
    }

    /** @param string $productScope Relation proving which product a candidate belongs to or is inherited by. */
    public function registry(string $productScope = 'brain_perimeter_product_scope'): ResourceRegistryService
    {
        $products = new ResourceRelationData($productScope, 'record_key', 'product_id', 'organisation_id');

        return new ResourceRegistryService([
            new ResourceTypeData(
                name: self::RESOURCE,
                table: 'brain_perimeter_records',
                recordColumn: 'record_key',
                organisationColumn: 'organisation_id',
                actions: [self::READ, self::WRITE, self::MANAGE, self::EXPORT, self::PUBLISH, self::REVIEW, self::DELETE,
                    self::MANAGE_VISIBILITY, self::MANAGE_SHARING, self::MANAGE_REVIEW_OVERRIDES],
                bundles: [
                    'guest@1' => [self::READ],
                    'member@1' => [self::READ, self::WRITE],
                    'owner@1' => [self::READ, self::WRITE, self::MANAGE, self::EXPORT, self::PUBLISH, self::REVIEW, self::DELETE,
                        self::MANAGE_VISIBILITY, self::MANAGE_SHARING, self::MANAGE_REVIEW_OVERRIDES],
                ],
                scopes: [
                    'company-subtree' => 'company_id',
                    'product-exact' => $products,
                    'product-layer' => 'product_id',
                    'organisation-subtree' => 'organisation_id',
                ],
                attributes: [
                    self::VISIBILITY => new ResourceAttributeData('visibility', 'text', ['at_most'], order: array_column(VisibilityEnum::cases(), 'value')),
                    self::AREAS => new ResourceAttributeData('area', 'text', ['equals']),
                    self::PATH_PREFIXES => new ResourceAttributeData('path', 'text', ['prefix']),
                    self::PRODUCT => new ResourceAttributeData('product_id', 'uuid', ['equals'], relation: $products),
                ],
                // Each candidate is an exact same-type subset of brain_perimeter_records with
                // the same policy facts. Never register a view that projects another table's rows.
                candidateTables: $this->candidateTables(),
            ),
        ]);
    }

    /** SQL view that projects one brain record type for narrow perimeter reads. */
    public function candidateTable(string $recordType): string
    {
        return 'brain_'.str_replace('-', '_', $recordType).'_candidates';
    }

    /**
     * @return array<string, string>
     */
    public function candidateTables(): array
    {
        $tables = [];

        foreach (self::RECORD_TYPES as $recordType) {
            $tables[$recordType] = $this->candidateTable($recordType);
        }

        return $tables;
    }
}
