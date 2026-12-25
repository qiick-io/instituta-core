<?php

declare(strict_types=1);

namespace App\Services\WebPush;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Qiick\Outbound\Http\HttpRequestOptions;
use Qiick\Outbound\Http\OutboundRequest;
use Qiick\Outbound\Http\PinnedHttpClient;
use Qiick\Outbound\Ssrf\UnsafeUrlException;
use Qiick\Outbound\Ssrf\UrlGuardOptions;

/** The only way the push library reaches the network: the outbound guard, known push services and no redirects. */
final readonly class PushServiceClientService implements ClientInterface
{
    private const int TIMEOUT_SECONDS = 10;

    /** Apple, Google, Mozilla and Microsoft. A name also covers its subdomains. */
    private const array PUSH_SERVICES = [
        'push.apple.com', 'fcm.googleapis.com', 'push.services.mozilla.com', 'notify.windows.com',
    ];

    public function __construct(private PinnedHttpClient $http) {}

    /** The host of a push address, or null when it is not an HTTPS address on port 443 of a known push service. */
    public static function allowedHost(#[\SensitiveParameter] string $endpoint): ?string
    {
        $parts = parse_url($endpoint);
        $host = is_array($parts) ? strtolower($parts['host'] ?? '') : '';
        if (! is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || ($parts['port'] ?? 443) !== 443
            || isset($parts['user']) || isset($parts['pass']) || preg_match('/\A[a-z0-9.-]+\z/', $host) !== 1) {
            return null;
        }

        foreach (self::PUSH_SERVICES as $service) {
            if ($host === $service || str_ends_with($host, '.'.$service)) {
                return $host;
            }
        }

        return null;
    }

    public function sendRequest(#[\SensitiveParameter] RequestInterface $request): ResponseInterface
    {
        $endpoint = (string) $request->getUri();
        $host = self::allowedHost($endpoint) ?? throw new UnsafeUrlException('Host is not a known push service.');

        return $this->http->send(
            'POST',
            $endpoint,
            static function (OutboundRequest $outbound) use ($request): void {
                foreach (array_keys($request->getHeaders()) as $name) {
                    if (! in_array(strtolower((string) $name), ['host', 'content-length', 'content-type'], true)) {
                        $outbound->withHeader((string) $name, $request->getHeaderLine((string) $name));
                    }
                }
                $outbound->withBody((string) $request->getBody(), $request->getHeaderLine('Content-Type'));
            },
            new HttpRequestOptions(
                timeoutSeconds: self::TIMEOUT_SECONDS,
                urlOptions: new UrlGuardOptions(httpsOnly: true, allowPrivateHosts: false, enforceHostAllowlist: true, hostAllowlist: [$host]),
            ),
        )->toPsrResponse();
    }
}
