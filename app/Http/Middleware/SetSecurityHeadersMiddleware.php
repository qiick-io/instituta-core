<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Inertia\Support\Header;
use Symfony\Component\HttpFoundation\Response;

/**
 * Generates one nonce before web rendering and preserves response-specific policies such as the
 * asset SVG sandbox. API and MCP responses keep their own headers.
 *
 * Copied from externa-core / signaculum-core (app-ui `security-headers.md`).
 * HSTS stays on the reverse proxy.
 */
final class SetSecurityHeadersMiddleware
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('api', 'api/*', 'mcp', 'mcp/*')) {
            return $next($request);
        }

        $nonce = Vite::useCspNonce();
        $response = $next($request);

        if ($response->headers->has(Header::INERTIA)
            || str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')
            || $request->routeIs('two-factor.qr-code', 'two-factor.secret-key')) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set(
            'X-Frame-Options',
            (string) config('security.x_frame_options', 'DENY'),
        );
        $response->headers->set(
            'Referrer-Policy',
            (string) config('security.referrer_policy', 'strict-origin-when-cross-origin'),
        );
        $response->headers->set(
            'Permissions-Policy',
            (string) config('security.permissions_policy'),
        );

        if (! $response->headers->has('Content-Security-Policy')) {
            $response->headers->set('Content-Security-Policy', $this->contentSecurityPolicy($nonce));
        }

        return $response;
    }

    /**
     * SECURITY_CSP can include {nonce} for custom policies that cover the app scripts.
     */
    private function contentSecurityPolicy(string $nonce): string
    {
        $override = config('security.csp');

        if (is_string($override) && trim($override) !== '') {
            return str_replace('{nonce}', $nonce, trim($override));
        }

        $developmentServerOrigins = $this->originsOf([Vite::devServerUrl()]);

        $scriptSources = ["'nonce-{$nonce}'", "'strict-dynamic'", "'self'", ...$developmentServerOrigins];
        $styleSources = array_merge(["'self'", "'unsafe-inline'"], $developmentServerOrigins);
        $fontSources = array_merge(["'self'", 'data:'], $developmentServerOrigins);
        $imageSources = array_merge(["'self'", 'data:', 'blob:'], $developmentServerOrigins);

        return implode('; ', [
            "default-src 'self'",
            'script-src '.implode(' ', $scriptSources),
            'style-src '.implode(' ', $styleSources),
            'img-src '.implode(' ', array_unique($imageSources)),
            'font-src '.implode(' ', $fontSources),
            "connect-src 'self' ws: wss: http: https:",
            "media-src 'self' blob:",
            "worker-src 'self' blob:",
            "frame-ancestors 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "object-src 'none'",
        ]);
    }

    /**
     * Reduce absolute http(s) URLs to CSP source origins (`scheme://host[:port]`).
     *
     * @param  list<mixed>  $urls
     * @return list<string>
     */
    private function originsOf(array $urls): array
    {
        $origins = [];

        foreach ($urls as $url) {
            if (! is_string($url)) {
                continue;
            }

            $scheme = parse_url($url, PHP_URL_SCHEME);
            $host = parse_url($url, PHP_URL_HOST);
            $port = parse_url($url, PHP_URL_PORT);

            if (! in_array($scheme, ['http', 'https'], true) || ! is_string($host) || $host === '') {
                continue;
            }

            $origins[] = $scheme.'://'.$host.(is_int($port) ? ':'.$port : '');
        }

        return $origins;
    }
}
