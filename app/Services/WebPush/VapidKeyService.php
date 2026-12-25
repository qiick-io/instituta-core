<?php

declare(strict_types=1);

namespace App\Services\WebPush;

use Minishlink\WebPush\VAPID;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\StaleSettingException;
use Qiick\Settings\UndecryptableSettingException;

/** The VAPID key pair that identifies this instance to the push services. Created on first use and stored encrypted. */
final readonly class VapidKeyService
{
    public const string GROUP = 'web_push';

    public const string SETTING_KEY = 'vapid_key_pair';

    public function __construct(private SettingsContract $settings) {}

    /**
     * Null when the stored pair cannot be read. It is never replaced then, because every phone belongs to it.
     *
     * @return array{publicKey: string, privateKey: string}|null
     */
    public function pair(): ?array
    {
        $stored = $this->stored();
        if ($stored !== null) {
            return $stored;
        }

        try {
            // Only the first write of the group succeeds, so two requests at once end up with one pair.
            $this->store(expectedRevision: 0);
        } catch (StaleSettingException) {
            // Another request stored it meanwhile, or the stored pair cannot be read.
        }

        return $this->stored();
    }

    /** Every registered phone belongs to the old pair, so the caller ends them all. */
    public function replace(): void
    {
        $this->store();
    }

    private function store(?int $expectedRevision = null): void
    {
        $this->settings->set([self::SETTING_KEY => json_encode(VAPID::createVapidKeys(), JSON_THROW_ON_ERROR)], expectedRevision: $expectedRevision);
    }

    /** @return array{publicKey: string, privateKey: string}|null */
    private function stored(): ?array
    {
        try {
            $secret = $this->settings->secret(self::SETTING_KEY);
        } catch (UndecryptableSettingException) {
            return null;
        }

        /** @var array{publicKey: string, privateKey: string}|null Written by store() only. */
        return $secret === null ? null : json_decode($secret->reveal(), true, flags: JSON_THROW_ON_ERROR);
    }
}
