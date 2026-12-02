<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Brain\Enums\VisibilityEnum;
use Qiick\Access\Data\ResourceAttributeData;
use Qiick\Access\Data\ResourceRelationData;
use Qiick\Access\Data\ResourceTypeData;
use Qiick\Access\Resources\ResourceRegistryService;

/** Registers the typed SQL attributes and exact scope relations of indexed brain content. */
final class BrainResourceRegistryService
{
    public const string RESOURCE = 'instituta.brain';

    public const string READ = 'read';

    public const string WRITE = 'write';

    public const string MANAGE = 'manage';

    public const string EXPORT = 'export';

    public const string VISIBILITY = 'instituta.visibility';

    public const string AREAS = 'instituta.areas';

    public const string PATH_PREFIXES = 'instituta.path-prefixes';

    public const string PRODUCT = 'instituta.product';

    public function registry(): ResourceRegistryService
    {
        $products = new ResourceRelationData('brain_perimeter_product_scope', 'record_key', 'product_id', 'organisation_id');

        return new ResourceRegistryService([
            new ResourceTypeData(
                name: self::RESOURCE,
                table: 'brain_perimeter_records',
                recordColumn: 'record_key',
                organisationColumn: 'organisation_id',
                actions: [self::READ, self::WRITE, self::MANAGE, self::EXPORT],
                bundles: [
                    'guest@1' => [self::READ],
                    'member@1' => [self::READ, self::WRITE],
                    'owner@1' => [self::READ, self::WRITE, self::MANAGE, self::EXPORT],
                ],
                scopes: [
                    'organisation-exact' => new ResourceRelationData('brain_perimeter_organisation_scope', 'record_key', 'organisation_id', 'organisation_id'),
                    'company-exact' => new ResourceRelationData('brain_perimeter_company_scope', 'record_key', 'company_id', 'organisation_id'),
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
            ),
        ]);
    }
}
