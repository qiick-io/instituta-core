<?php

declare(strict_types=1);

namespace App\Models;

use App\Brain\Enums\TrustLevelEnum;
use App\Enums\SourceProviderEnum;
use App\Services\Mcp\McpSourceManagementService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * A pending trust increase or personal data change an API key asked for. It is only a hint for
 * the person who confirms it; applying it always goes through the human step-up flow. Each request
 * has its own id, so a replacement is a new request and a confirmation consumes one exact request.
 *
 * @property string $id
 * @property string $organisation_id
 * @property string $source_id
 * @property string $kind
 * @property TrustLevelEnum|null $trust_level
 * @property bool|null $allows_personal_data
 * @property string $configuration_fingerprint
 * @property string|null $api_key_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read ApiKey|null $apiKey
 */
#[Fillable([
    'organisation_id',
    'source_id',
    'kind',
    'trust_level',
    'allows_personal_data',
    'configuration_fingerprint',
    'api_key_id',
])]
class SourcePolicyRequest extends Model
{
    use HasUuids;

    public const string KIND_TRUST = 'trust';

    public const string KIND_PERSONAL_DATA = 'personal_data';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'trust_level' => TrustLevelEnum::class,
            'allows_personal_data' => 'boolean',
        ];
    }

    /** @return BelongsTo<ApiKey, $this> */
    public function apiKey(): BelongsTo
    {
        return $this->belongsTo(ApiKey::class);
    }

    public static function fingerprintFor(Source $source, string $kind): string
    {
        if ($source->provider === SourceProviderEnum::Native) {
            return hash('sha256', serialize([
                $source->trustConfigurationFingerprint(), $source->default_visibility->value, $source->is_shared,
                $source->getRawOriginal('ingest_state'), $source->getRawOriginal('content_state'), $kind,
            ]));
        }

        return $kind === self::KIND_TRUST ? $source->trustConfigurationFingerprint() : $source->personalDataConfigurationFingerprint();
    }

    /**
     * Shown and confirmable only for the unchanged source, while its key and the key's creator
     * could still ask for it now. Checked live on every display and confirmation.
     */
    public function isEligibleFor(Source $source): bool
    {
        return $this->source_id === $source->id
            && $this->organisation_id === $source->organisation_id
            && hash_equals(self::fingerprintFor($source, $this->kind), $this->configuration_fingerprint)
            && app(McpSourceManagementService::class)->requesterStillAuthorised($this->apiKey, $source);
    }

    /**
     * Consumes the confirmed request once, under the caller's source lock. Without an id the person
     * decided on their own and nothing is consumed. A supplied id that is missing, replaced, already
     * used, stale or asks for something else refuses the whole decision, so a stale dialog can
     * neither apply its setting nor clear a newer request.
     *
     * @throws ValidationException
     */
    public static function consume(Source $lockedSource, string $kind, ?string $requestId, TrustLevelEnum|bool $decision): ?string
    {
        if ($requestId === null) {
            return null;
        }

        $request = self::query()->with('apiKey.principal')->whereKey($requestId)
            ->where('organisation_id', $lockedSource->organisation_id)->where('source_id', $lockedSource->id)->where('kind', $kind)
            ->lockForUpdate()->first();
        $requested = $kind === self::KIND_TRUST ? $request?->trust_level : $request?->allows_personal_data;

        if ($request === null || $requested !== $decision || ! $request->isEligibleFor($lockedSource)) {
            throw ValidationException::withMessages([
                'policy_request_id' => __('This request was replaced, already answered or is no longer valid. Review the source again.'),
            ]);
        }

        $request->delete();

        return $request->id;
    }

    /** A changed configuration answers every older request of this kind: they no longer match it. */
    public static function invalidate(Source $source, ?string $kind = null): void
    {
        self::query()->where('organisation_id', $source->organisation_id)->where('source_id', $source->id)
            ->when($kind !== null, static fn ($query) => $query->where('kind', $kind))
            ->delete();
    }
}
