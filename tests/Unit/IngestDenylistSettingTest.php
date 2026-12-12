<?php

declare(strict_types=1);

use App\Brain\Exceptions\DenylistHitException;
use App\Services\DenylistGuardService;
use App\Services\SettingsRepositoryService;

/**
 * Never-ingest denylist parsing and the instance setting it lives in (#369, item 243).
 */
it('parses a denylist typed one per line or comma-separated', function (): void {
    expect(DenylistGuardService::parseTokens(" Acme , GLOBEX,,\r\n Initech \n\nacme"))
        ->toBe(['acme', 'globex', 'initech']);
});

it('parses a blank denylist string as an empty list', function (): void {
    expect(DenylistGuardService::parseTokens(''))->toBe([])
        ->and(DenylistGuardService::parseTokens("  , \n , "))->toBe([]);
});

it('defaults to an empty denylist that refuses nothing', function (): void {
    app(DenylistGuardService::class)->assertAllowed(
        name: 'Acme Globex Initech Docs',
        remoteUrl: 'https://github.com/acme/globex.git',
        localPath: '/tmp/initech',
    );

    expect(app(DenylistGuardService::class)->tokens())->toBe([]);
});

it('reads the tokens from the instance setting, normalised', function (): void {
    app(SettingsRepositoryService::class)->save([SettingsRepositoryService::INGEST_DENYLIST => [' Acme ', 'GLOBEX', '', 7]]);

    expect(app(DenylistGuardService::class)->tokens())->toBe(['acme', 'globex']);
});

it('no longer reads the denylist from config or env', function (): void {
    expect(config()->has('instituta.ingest.denylist'))->toBeFalse();

    config(['instituta.ingest.denylist' => ['acme']]);

    expect(app(DenylistGuardService::class)->tokens())->toBe([]);
});

it('enforces a token saved after the settings were already loaded', function (): void {
    $settings = app(SettingsRepositoryService::class);
    $settings->all();

    // Another process (the settings page) writes the row; this singleton's cache stays stale.
    $settings->save([SettingsRepositoryService::INGEST_DENYLIST => ['acme']]);
    (fn () => $this->values = ['ingest_denylist' => []] + $this->defaults())->call($settings);

    expect(fn () => app(DenylistGuardService::class)->assertAllowed(remoteUrl: 'https://github.com/Acme/docs.git'))
        ->toThrow(DenylistHitException::class);
});
