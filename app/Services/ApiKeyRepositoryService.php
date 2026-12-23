<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\TouchApiKeyUsageAction;
use App\Data\ApiKeyRecordData;
use App\Models\ApiKey;
use DateTimeImmutable;
use LogicException;
use Qiick\ApiKeys\Contracts\ApiKeyRecordContract;
use Qiick\ApiKeys\Contracts\ApiKeyRepositoryContract;

/**
 * Instituta's storage behind the qiick/laravel-api-keys authenticator.
 *
 * Only authentication goes through it: `instituta:notify-expiring-keys` sends the expiry notices,
 * so the package's own notice command has no storage here and fails instead of reporting success.
 */
final readonly class ApiKeyRepositoryService implements ApiKeyRepositoryContract
{
    public function __construct(
        private ApiKeyIssuerService $keys,
        private TouchApiKeyUsageAction $touchUsage,
    ) {}

    /**
     * A rotation keeps the prefix, so one row answers for the current and the previous secret.
     *
     * @return list<ApiKeyRecordData>
     */
    public function findCandidatesByPrefix(#[\SensitiveParameter] string $keyPrefix): array
    {
        $key = $this->keys->findByKeyPrefix($keyPrefix);

        return $key === null ? [] : [new ApiKeyRecordData($key)];
    }

    public function findByPublicId(string $publicId): ?ApiKeyRecordData
    {
        $key = ApiKey::query()->find($publicId);

        return $key === null ? null : new ApiKeyRecordData($key);
    }

    /** The user agent is not stored: Instituta keeps only the time and address of the last use. */
    public function recordUsage(ApiKeyRecordContract $record, ?string $ip, ?string $userAgent, DateTimeImmutable $usedAt): void
    {
        if ($record instanceof ApiKeyRecordData) {
            $this->touchUsage->execute($record->key, $ip);
        }
    }

    public function expiringUnnotified(DateTimeImmutable $from, DateTimeImmutable $until): never
    {
        $this->refuseNotice();
    }

    public function markExpiryNotified(ApiKeyRecordContract $record, DateTimeImmutable $notifiedAt, string $claimToken): never
    {
        $this->refuseNotice();
    }

    public function claimExpiryNotice(ApiKeyRecordContract $record, DateTimeImmutable $now, int $leaseSeconds, string $claimToken): never
    {
        $this->refuseNotice();
    }

    public function releaseExpiryNotice(ApiKeyRecordContract $record, string $claimToken): never
    {
        $this->refuseNotice();
    }

    public function findActiveLegacy(): never
    {
        $this->refuseNotice();
    }

    private function refuseNotice(): never
    {
        throw new LogicException('Instituta sends API key expiry notices with instituta:notify-expiring-keys.');
    }
}
