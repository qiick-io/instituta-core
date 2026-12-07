<?php

declare(strict_types=1);

namespace App\Http\Requests\Brain;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\BrainGrantData;
use App\Enums\ApiKeyScopeEnum;
use App\Services\McpApiKeyLifetimeService;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/** Reuses issuance authorization and perimeter validation without requiring a key name or expiry. */
final class PreviewApiKeyAccessRequest extends StoreApiKeyRequest
{
    /** @return array<string, mixed> */
    public function rules(McpApiKeyLifetimeService $mcpLifetime): array
    {
        return [
            ...Arr::only(parent::rules($mcpLifetime), ['principal', 'role', 'max_visibility', 'areas', 'areas.*', 'path_prefix']),
            'scopes' => ['sometimes', 'array', 'list', 'max:'.count(ApiKeyScopeEnum::cases())],
            'scopes.*' => ['required', 'string', 'distinct', Rule::enum(ApiKeyScopeEnum::class)],
        ];
    }

    public function requestedGrant(PerimeterData $issuer): BrainGrantData
    {
        /** @var list<string> $areas */
        $areas = array_values($this->validated('areas', []));
        $path = $this->string('path_prefix')->trim()->value();

        return new BrainGrantData(
            $issuer->scopeId,
            $issuer->scopeType,
            RoleEnum::from($this->string('role')->value()),
            VisibilityEnum::from($this->string('max_visibility')->value()),
            $areas,
            $path === '' ? [] : [PerimeterData::normalisePath($path)],
        );
    }
}
