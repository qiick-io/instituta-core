<?php

declare(strict_types=1);

use App\Services\SettingsRepositoryService;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * Transactional mail headers must show a public HTTPS PNG or JPEG: Gmail, Apple Mail
 * and Outlook skip SVG, WebP, relative URLs and a missing branding file after a reset.
 */
function renderTransactionalMailHtml(): string
{
    return (new MailMessage)->line('Mail logo check')->render()->toHtml();
}

test('transactional mail shows the shipped PNG logo when no logo is stored', function () {
    config(['app.url' => 'http://instituta.test']);

    $html = renderTransactionalMailHtml();

    expect($html)
        ->toContain('class="logo"')
        ->toContain('https://instituta.test/apple-touch-icon.png')
        ->toContain('height: auto')
        ->toContain('max-height: 75px')
        ->toContain('max-width: 180px')
        ->not->toContain('width="75"')
        ->not->toContain('laravel.com/img/notification-logo');
});

test('transactional mail uses an uploaded PNG or JPEG logo that is still on disk', function () {
    config(['app.url' => 'https://instituta.test']);
    URL::forceRootUrl('http://internal.instituta');
    Storage::fake('local');
    Storage::disk('local')->put('branding/logo.png', 'png-bytes');
    app(SettingsRepositoryService::class)->setMany(['project_logo' => 'branding/logo.png']);

    $html = renderTransactionalMailHtml();

    expect($html)
        ->toContain('class="logo"')
        ->toContain('https://instituta.test/branding/logo')
        ->not->toContain('internal.instituta')
        ->not->toContain('/apple-touch-icon.png');

    Storage::disk('local')->put('branding/logo.jpg', 'jpeg-bytes');
    app(SettingsRepositoryService::class)->setMany(['project_logo' => 'branding/logo.jpg']);

    expect(renderTransactionalMailHtml())
        ->toContain('https://instituta.test/branding/logo')
        ->not->toContain('internal.instituta')
        ->not->toContain('/apple-touch-icon.png');
});

test('transactional mail falls back to the shipped PNG when the stored logo is WebP or missing', function () {
    Storage::fake('local');
    Storage::disk('local')->put('branding/logo.webp', 'webp-bytes');
    app(SettingsRepositoryService::class)->setMany(['project_logo' => 'branding/logo.webp']);

    expect(renderTransactionalMailHtml())->toContain('/apple-touch-icon.png');

    app(SettingsRepositoryService::class)->setMany(['project_logo' => 'branding/missing.png']);

    expect(renderTransactionalMailHtml())->toContain('/apple-touch-icon.png');
});
