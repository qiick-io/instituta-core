<?php

declare(strict_types=1);

namespace App\Data;

use App\Brain\Data\PerimeterData;
use App\Models\Principal;

/**
 * One authenticated UI session's perimeter payload, built once per HTTP request.
 */
final readonly class SessionBootstrapData
{
    /**
     * @param  list<array{scope_type: string, scope_id: string, label: string, role: string, kind: string|null, logo_url: string|null}>  $scopes
     */
    public function __construct(
        public ?Principal $principal,
        public ?PerimeterData $perimeter,
        public array $scopes,
        public ?string $label,
    ) {}

    /**
     * @return array{perimeter: array<string, mixed>|null, scopes: list<array<string, mixed>>, label: string|null}
     */
    public function sharedPayload(): array
    {
        return [
            'perimeter' => $this->perimeter?->toArray(),
            'scopes' => $this->scopes,
            'label' => $this->label,
        ];
    }
}
