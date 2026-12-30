<?php

declare(strict_types=1);

use App\Services\NpmRegistryEgressService;
use Qiick\Outbound\Http\OutboundHttpStackData;
use Qiick\Outbound\Ssrf\UnsafeUrlException;
use Qiick\Outbound\Testing\FakeHostResolver;

it('allows the shipped lock and forces an HTTPS registry with dependency scripts disabled', function (): void {
    $service = new NpmRegistryEgressService(OutboundHttpStackData::make(new FakeHostResolver(['registry.npmjs.org' => ['104.16.0.35']]))->guard);

    expect($service->installCommand(file_get_contents(base_path('package-lock.json'))))
        ->toContain('--registry=https://registry.npmjs.org/', '--ignore-scripts', '--no-audit', '--strict-ssl=true')
        ->toContain('--userconfig=/dev/null', '--globalconfig=/dev/null/.npmrc');
});

it('refuses non-registry locked dependencies', function (string $resolved): void {
    $service = new NpmRegistryEgressService(OutboundHttpStackData::make(new FakeHostResolver(['registry.npmjs.org' => ['104.16.0.35']]))->guard);
    $lock = json_encode([
        'lockfileVersion' => 3,
        'packages' => ['' => [], 'node_modules/example' => ['resolved' => $resolved]],
    ], JSON_THROW_ON_ERROR);

    expect(fn () => $service->installCommand($lock))->toThrow(RuntimeException::class, 'outside the allowed registry');
})->with([
    'https://other.example/example.tgz',
    'http://registry.npmjs.org/example.tgz',
    'git+https://github.com/example/example.git',
]);

it('refuses the registry if it resolves to a private or metadata address', function (string $address): void {
    $service = new NpmRegistryEgressService(OutboundHttpStackData::make(new FakeHostResolver(['registry.npmjs.org' => [$address]]))->guard);

    expect(fn () => $service->installCommand(file_get_contents(base_path('package-lock.json'))))
        ->toThrow(UnsafeUrlException::class);
})->with(['10.0.0.2', '169.254.169.254']);
