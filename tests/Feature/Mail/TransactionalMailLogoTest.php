<?php

declare(strict_types=1);

use App\Services\SettingsRepositoryService;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Storage;

/**
 * Transactional mail headers must show a public HTTPS PNG: Gmail, Apple Mail and Outlook
 * skip SVG, relative URLs and a missing branding file after a settings reset.
 */
function renderTransactionalMailHtml(): string
{
    return (new MailMessage)->line('Mail logo check')->render()->toHtml();
}

function rasterBytes(string $format, int $width = 30, int $height = 10): string
{
    $image = imagecreatetruecolor($width, $height);
    imagealphablending($image, false);
    imagesavealpha($image, true);
    ob_start();

    match ($format) {
        'png' => imagepng($image),
        'jpeg' => imagejpeg($image),
        'webp' => imagewebp($image),
    };

    $bytes = (string) ob_get_clean();
    imagedestroy($image);

    return $bytes;
}

test('transactional mail shows the shipped PNG logo when no logo is stored', function () {
    config(['app.url' => 'http://instituta.test']);

    $html = renderTransactionalMailHtml();

    expect($html)
        ->toContain('class="logo"')
        ->toContain('https://instituta.test/apple-touch-icon.png')
        ->toContain('width: auto; height: 75px; max-height: 75px;')
        ->not->toContain('width="75"')
        ->not->toContain('laravel.com/img/notification-logo');
});

test('transactional mail uses an uploaded PNG logo that is still on disk', function () {
    Storage::fake('local');
    Storage::disk('local')->put('branding/logo.png', rasterBytes('png'));
    app(SettingsRepositoryService::class)->setMany(['project_logo' => 'branding/logo.png']);

    $html = renderTransactionalMailHtml();

    expect($html)
        ->toContain('class="logo"')
        ->toContain('/branding/mail-logo')
        ->not->toContain('/apple-touch-icon.png');
});

test('transactional mail serves an uploaded WebP logo as a public PNG', function () {
    Storage::fake('local');
    Storage::disk('local')->put('branding/logo.webp', rasterBytes('webp'));
    app(SettingsRepositoryService::class)->setMany(['project_logo' => 'branding/logo.webp']);

    expect(renderTransactionalMailHtml())->toContain('/branding/mail-logo');

    $response = $this->get('/branding/mail-logo');

    $response->assertOk()->assertHeader('Content-Type', 'image/png');
    expect(substr($response->getContent(), 0, 8))->toBe("\x89PNG\r\n\x1a\n");
});

test('transactional mail falls back to the shipped PNG when the stored logo is missing', function () {
    Storage::fake('local');
    app(SettingsRepositoryService::class)->setMany(['project_logo' => 'branding/missing.png']);

    expect(renderTransactionalMailHtml())->toContain('/apple-touch-icon.png');
});
