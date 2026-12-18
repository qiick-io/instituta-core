<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Qiick\Access\StepUp\StepUpProtectionService;
use Symfony\Component\HttpFoundation\Response;

/** Keeps the named page redirect while interactive callers get the shared dialog challenge. */
final readonly class RequireRecentIdentityMiddleware
{
    public const string SECURITY_CONTINUATION = 'identity_confirmation.security_continuation';

    /** Covers the redirect to Security and the deferred prop requests Inertia sends right after it. */
    public const int SECURITY_CONTINUATION_SECONDS = 10;

    /**
     * The shared props every page loads in a second request (HandleInertiaRequests).
     *
     * @var list<string>
     */
    public const array DEFERRED_SHARED_PROPS = ['review', 'notifications'];

    public function __construct(private StepUpProtectionService $protection) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->protection->hasRecentConfirmation($request) || $this->continuesSecurityVisit($request)) {
            return $next($request);
        }

        if ($request->expectsJson() || $request->headers->has('X-Inertia')) {
            return response()->json([
                'code' => 'identity_confirmation_required',
                'context' => 'recent',
                'purpose' => $request->route()?->getName(),
            ], 423)->header('Cache-Control', 'no-store');
        }

        $request->session()->put('url.intended', '/'.ltrim($request->getRequestUri(), '/'));

        return to_route('password.confirm')->header('Cache-Control', 'no-store');
    }

    /**
     * A factor change ends the confirmation that opened Security. The page it redirects to may
     * load once, with its deferred shared props: any other visit is challenged again.
     */
    private function continuesSecurityVisit(Request $request): bool
    {
        $session = $request->session();
        $continuation = $session->get(self::SECURITY_CONTINUATION);

        if (! $request->routeIs('security.edit') || ! is_array($continuation)
            || ($continuation['expires'] ?? 0) <= now()->getTimestamp()) {
            return false;
        }

        $requested = array_filter(explode(',', (string) $request->header('X-Inertia-Partial-Data')));
        if ($request->header('X-Inertia-Partial-Component') === 'settings/security'
            && $requested !== [] && array_diff($requested, self::DEFERRED_SHARED_PROPS) === []) {
            return true;
        }

        if (($continuation['page'] ?? false) !== true) {
            return false;
        }

        $session->put(self::SECURITY_CONTINUATION, ['expires' => $continuation['expires'], 'page' => false]);

        return true;
    }
}
