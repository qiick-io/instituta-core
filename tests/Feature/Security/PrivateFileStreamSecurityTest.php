<?php

declare(strict_types=1);

use App\Services\PrivateFileStorageService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

it('does not serve private disk objects through a signature-only storage URL', function (): void {
    $objects = Storage::fake('local');
    $path = 'organisations/'.Str::uuid().'/logos/companies/fixture.png';
    $objects->put($path, 'private bytes');
    $unsignedUrl = '/storage/'.$path.'?expires='.now()->addMinute()->timestamp;
    $signedUrl = $unsignedUrl.'&signature='.hash_hmac('sha256', $unsignedUrl, (string) config('app.key'));

    expect(URL::hasValidRelativeSignature(Request::create($signedUrl)))->toBeTrue();
    $this->getJson($signedUrl)->assertNotFound()->assertDontSee('private bytes');
    expect(Route::has('storage.local'))->toBeFalse();
});

it('rejects private stream paths outside the authorised organisation and file prefix before opening the disk', function (string $path): void {
    $organisationId = (string) Str::uuid();
    $otherOrganisationId = (string) Str::uuid();
    Storage::shouldReceive('disk')->never();

    expect(fn () => app(PrivateFileStorageService::class)->stream(
        $organisationId,
        str_replace('{other}', $otherOrganisationId, $path),
        'logos/companies/',
        ['Content-Type' => 'image/png'],
    ))->toThrow(NotFoundHttpException::class);
})->with([
    'parent segment' => 'logos/companies/../../brain-assets/fixture.png',
    'current segment' => 'logos/companies/./fixture.png',
    'absolute path' => '/logos/companies/fixture.png',
    'absolute Windows path' => 'C:/logos/companies/fixture.png',
    'backslash separators' => 'logos/companies/..\\..\\brain-assets/fixture.png',
    'null byte' => "logos/companies/fixture\0.png",
    'another organisation' => 'organisations/{other}/logos/companies/fixture.png',
    'another file prefix' => 'brain-assets/fixture.png',
    'lookalike prefix' => 'logos/companies-backup/fixture.png',
]);

it('reads the relative file only from the authorised organisation prefix', function (): void {
    $objects = Storage::fake('local');
    $organisationId = (string) Str::uuid();
    $path = 'logos/companies/fixture.png';
    $objects->put('organisations/'.$organisationId.'/'.$path, 'authorised bytes');
    $objects->put('organisations/'.Str::uuid().'/'.$path, 'another organisation');
    $objects->put($path, 'legacy root');

    $response = app(PrivateFileStorageService::class)->stream($organisationId, $path, 'logos/companies/', ['Content-Type' => 'image/png']);

    TestResponse::fromBaseResponse($response)->assertStreamedContent('authorised bytes');
});

it('rejects a local object that resolves into another organisation prefix', function (): void {
    $objects = Storage::fake('local');
    $organisationId = (string) Str::uuid();
    $otherObject = 'organisations/'.Str::uuid().'/logos/companies/fixture.png';
    $ownFolder = 'organisations/'.$organisationId.'/logos/companies';
    $objects->put($otherObject, 'another organisation');
    $objects->makeDirectory($ownFolder);
    expect(symlink($objects->path($otherObject), $objects->path($ownFolder.'/fixture.png')))->toBeTrue();

    expect(fn () => app(PrivateFileStorageService::class)->stream(
        $organisationId, 'logos/companies/fixture.png', 'logos/companies/', [],
    ))->toThrow(NotFoundHttpException::class);
});
