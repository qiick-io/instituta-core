<?php

declare(strict_types=1);

namespace App\Data;

/** A validated create or rename of a client, a product or an area over MCP (#796). */
final readonly class McpStructureChangeData
{
    public const string CREATE = 'create';

    public const string RENAME = 'rename';

    public const string CLIENT = 'client';

    public const string PRODUCT = 'product';

    public const string AREA = 'area';

    /**
     * @param  'create'|'rename'  $action
     * @param  'client'|'product'|'area'  $kind
     * @param  string|null  $id  The client or product to rename.
     * @param  string|null  $clientId  The company of a new product.
     * @param  string|null  $slug  The slug of a new record, or the key of the area to rename.
     */
    public function __construct(
        public string $action,
        public string $kind,
        public string $name,
        public ?string $id = null,
        public ?string $clientId = null,
        public ?string $slug = null,
        public ?string $expectedName = null,
    ) {}
}
