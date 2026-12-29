<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\AnonymousAgent;
use Laravel\Ai\Embeddings;
use Qiick\Outbound\Contracts\HostResolverContract;
use Qiick\Outbound\Contracts\MetadataPolicyContract;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;
use Qiick\Outbound\Ssrf\UnsafeUrlException;
use Qiick\Outbound\Testing\FakeHostResolver;

it('rejects unsafe destinations before Laravel dispatches a request', function (string $host, string $reason): void {
    app()->instance(HostResolverContract::class, new FakeHostResolver([
        '2852039166' => ['93.184.215.14'],
        '0251.0376.0251.0376' => ['93.184.215.14'],
        'mixed.example' => ['93.184.215.14', '10.0.0.2'],
        'metadata.example' => ['169.254.169.254'],
    ]));
    app()->forgetInstance(RemoteUrlGuard::class);
    Http::fake();

    expect(fn () => Http::get("https://{$host}/models"))->toThrow(UnsafeUrlException::class, $reason);
    Http::assertNothingSent();
})->with([
    'link-local' => ['169.254.169.254', 'Host is not allowed.'],
    'decimal' => ['2852039166', 'Host is not allowed.'],
    'octal' => ['0251.0376.0251.0376', 'Host is not allowed.'],
    'trailing dot' => ['169.254.169.254.', 'Host is not allowed.'],
    'public address with trailing dot' => ['93.184.215.14.', 'URL is invalid.'],
    'mapped IPv6' => ['[::ffff:169.254.169.254]', 'Host is not allowed.'],
    'IPv6 metadata' => ['[fd00:ec2::254]', 'Host is not allowed.'],
    'unlisted loopback' => ['127.0.0.2', 'Host is not allowed.'],
    'mixed DNS answers' => ['mixed.example', 'Host resolves to a disallowed address.'],
    'DNS metadata' => ['metadata.example', 'Host resolves to a disallowed address.'],
    'unresolved' => ['unresolved.example', 'Host could not be resolved.'],
]);

it('limits the local allowance to the listed origin and still rejects metadata', function (): void {
    config(['ai.private_origins' => 'http://127.0.0.1:11434,http://127.0.0.2:11434,http://169.254.169.254,https://[fd00:ec2::254],https://[::ffff:169.254.169.254]']);
    app()->instance(MetadataPolicyContract::class, new class implements MetadataPolicyContract
    {
        public function additionalMetadataHosts(): array
        {
            return ['127.0.0.2'];
        }
    });
    Http::fake(function (Request $request, array $options) {
        expect($request->url())->toBe('http://127.0.0.1:11434/v1/models')
            ->and($options['curl'][CURLOPT_CONNECT_TO])->toBe(['::127.0.0.1:11434']);

        return Http::response();
    });

    expect(Http::get('http://127.0.0.1:11434/v1/models')->ok())->toBeTrue();
    expect(fn () => Http::get('http://127.0.0.1:11435/v1/models'))->toThrow(UnsafeUrlException::class);
    expect(fn () => Http::get('http://127.0.0.2:11434/v1/models'))->toThrow(UnsafeUrlException::class);
    expect(fn () => Http::get('http://169.254.169.254/latest'))->toThrow(UnsafeUrlException::class);
    expect(fn () => Http::get('https://[fd00:ec2::254]/latest'))->toThrow(UnsafeUrlException::class);
    expect(fn () => Http::get('https://[::ffff:169.254.169.254]/latest'))->toThrow(UnsafeUrlException::class);
    Http::assertSentCount(1);
});

it('does not follow redirects even when a caller enables them', function (): void {
    app()->instance(HostResolverContract::class, new FakeHostResolver(['ai.example' => ['93.184.215.14']]));
    app()->forgetInstance(RemoteUrlGuard::class);
    Http::preventStrayRequests()->fake([
        'ai.example/start' => Http::response('', 302, ['Location' => '/next']),
        'ai.example/next' => Http::response('followed'),
    ]);

    $response = Http::withOptions(['allow_redirects' => true])->get('https://ai.example/start');

    expect($response->status())->toBe(302);
    Http::assertSentCount(1);
});

it('pins the SDK text and embedding requests and disables redirects and proxies', function (): void {
    app()->instance(HostResolverContract::class, new FakeHostResolver(['ai.example' => ['93.184.215.14']]));
    app()->forgetInstance(RemoteUrlGuard::class);
    config(['ai.providers.openai-compatible.url' => 'https://ai.example/v1']);
    Http::fake(function (Request $request, array $options) {
        expect($options['curl'][CURLOPT_CONNECT_TO])->toBe(['::93.184.215.14:443'])
            ->and($options['proxy'])->toBe('')
            ->and($options['allow_redirects'])->toBeFalse();

        return str_ends_with($request->url(), '/embeddings')
            ? Http::response(['data' => [['embedding' => [0.1, 0.2]]]])
            : Http::response(['choices' => [['message' => ['content' => 'A draft.'], 'finish_reason' => 'stop']]]);
    });

    expect((new AnonymousAgent('Answer briefly.', [], []))->prompt('Draft a page.', provider: 'openai-compatible')->text)->toBe('A draft.');
    expect(Embeddings::for(['A section.'])->generate(provider: 'openai-compatible')->embeddings)->toBe([[0.1, 0.2]]);
    Http::assertSentCount(2);
});
