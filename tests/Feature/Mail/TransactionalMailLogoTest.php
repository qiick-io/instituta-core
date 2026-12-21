<?php

declare(strict_types=1);

use App\Services\SettingsRepositoryService;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Storage;

/**
 * Transactional mail headers must show a public PNG: Gmail, Apple Mail and Outlook
 * skip SVG, relative URLs and a missing branding file after a settings reset.
 */
function renderTransactionalMailHtml(): string
{
    return (new MailMessage)->line('Mail logo check')->render()->toHtml();
}

test('transactional mail shows the shipped PNG logo when no logo is stored', function () {
    $html = renderTransactionalMailHtml();

    expect($html)
        ->toContain('class="logo"')
        ->toContain('/apple-touch-icon.png')
        ->not->toContain('laravel.com/img/notification-logo');
});

test('transactional mail uses an uploaded PNG logo that is still on disk', function () {
    Storage::fake('local');
    Storage::disk('local')->put('branding/logo.png', 'png-bytes');
    app(SettingsRepositoryService::class)->setMany(['project_logo' => 'branding/logo.png']);

    $html = renderTransactionalMailHtml();

    expect($html)
        ->toContain('class="logo"')
        ->toContain('/branding/logo')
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
