<?php

declare(strict_types=1);

namespace App\Brain\Data;

use App\Brain\Enums\ItemRelationEnum;
use App\Brain\Enums\ItemRelationOriginEnum;

/** A single typed edge with provenance from source markup or an adapter. */
final readonly class LinkEdgeData
{
    public function __construct(
        public string $fromPath,
        public string $target,
        public string $relation = 'links_to',
        public ?string $fromSection = null,
        public ItemRelationOriginEnum $origin = ItemRelationOriginEnum::Derived,
    ) {
        ItemRelationEnum::from($this->relation);
    }

    /**
     * @return array{
     *     from_path: string,
     *     target: string,
     *     relation: string,
     *     origin: string,
     *     from_section: string|null
     * }
     */
    public function toArray(): array
    {
        return [
            'from_path' => $this->fromPath,
            'target' => $this->target,
            'relation' => $this->relation,
            'origin' => $this->origin->value,
            'from_section' => $this->fromSection,
        ];
    }
}
