<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use GuzzleHttp\Handler\CurlVersion;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Support\Facades\Config;
use Psr\Http\Message\RequestInterface;
use Qiick\Outbound\Contracts\HostResolverContract;
use Qiick\Outbound\Contracts\MetadataPolicyContract;
use Qiick\Outbound\Http\OutboundHttpStackData;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;
use Qiick\Outbound\Ssrf\UrlGuardOptions;
use RuntimeException;

/**
 * Apply the fleet destination guard to Laravel HTTP calls, including the AI SDK's own clients.
 */
final class PinOutboundHttpMiddleware
{
    public const string SSR_REQUEST_OPTION = 'instituta_ssr_request';

    /**
     * @param  callable(RequestInterface, array<string, mixed>): PromiseInterface  $handler
     * @return Closure(RequestInterface, array<string, mixed>): PromiseInterface
     */
    public function __invoke(callable $handler): Closure
    {
        return static function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
            $uri = $request->getUri();
            $origin = $uri->getScheme().'://'.$uri->getAuthority();
            $privateOrigins = array_map(trim(...), explode(',', Config::string('ai.private_origins')));
            $isAllowedPrivateOrigin = filter_var(trim($uri->getHost(), '[]'), FILTER_VALIDATE_IP) !== false
                && in_array($origin, $privateOrigins, true);
            $isSsrRequest = ($options[self::SSR_REQUEST_OPTION] ?? false) === true;
            unset($options[self::SSR_REQUEST_OPTION]);

            // Keep the private-origin ceiling local to this request. Git and the package's
            // other clients continue to use their public-only destination policies.
            $canUsePrivateHosts = $isAllowedPrivateOrigin || $isSsrRequest;
            $guard = $canUsePrivateHosts
                ? OutboundHttpStackData::make(
                    app(HostResolverContract::class),
                    allowPrivateHosts: true,
                    httpsOnly: false,
                    metadataPolicy: app()->bound(MetadataPolicyContract::class) ? app(MetadataPolicyContract::class) : null,
                )->guard
                : app(RemoteUrlGuard::class);
            $destination = $guard->authorize((string) $uri, new UrlGuardOptions(allowPrivateHosts: $canUsePrivateHosts));
            $request = $request->withUri(new Uri($destination->normalizedUrl));
            $options = array_replace($options, ['allow_redirects' => false, 'proxy' => '', 'verify' => true]);

            // shortcut: the SDK's live SSE uses PHP streams, which cannot consume a cURL pin.
            // Numeric origins need no DNS at transport time. Pin named SSE origins when the
            // SDK supports a live cURL response body without buffering the generation.
            if (($options['stream'] ?? false) !== true) {
                if (! CurlVersion::supportsCurlHandler()) {
                    throw new RuntimeException('cURL is required for outbound HTTP pinning.');
                }

                $options['curl'] = $destination->guzzleCurlOptions()['curl'] + [CURLOPT_FRESH_CONNECT => true];
            }

            return $handler($request, $options);
        };
    }
}
