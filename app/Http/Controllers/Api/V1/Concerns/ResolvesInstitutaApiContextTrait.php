<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Brain\Data\PerimeterData;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use App\Models\ApiKey;
use App\Models\VaultVersion;
use App\Services\VaultSnapshotService;
use Illuminate\Http\Request;
use RuntimeException;

trait ResolvesInstitutaApiContextTrait
{
    protected function perimeter(Request $request): PerimeterData
    {
        $perimeter = $request->attributes->get('instituta.perimeter');
        if (! $perimeter instanceof PerimeterData) {
            throw new RuntimeException('API perimeter is not set.');
        }

        return $perimeter;
    }

    protected function apiKey(Request $request): ApiKey
    {
        $key = $request->attributes->get('instituta.api_key');
        if (! $key instanceof ApiKey) {
            throw new RuntimeException('API key is not set.');
        }

        return $key;
    }

    protected function snapshot(Request $request): ?VaultVersion
    {
        try {
            return app(VaultSnapshotService::class)->select($this->perimeter($request), $this->apiKey($request), $request->input('session'), $request->input('as_of'));
        } catch (ContractException $exception) {
            abort($exception->errorCode === ContractErrorCodeEnum::NotFound ? 404 : 422, $exception->getMessage());
        }
    }

    protected function itemReference(Request $request, string $id): string
    {
        $reference = $request->query('reference', $id);
        abort_unless(is_string($reference) && $reference !== '' && strlen($reference) <= 4096, 422, 'Invalid item reference.');

        return $reference;
    }
}
