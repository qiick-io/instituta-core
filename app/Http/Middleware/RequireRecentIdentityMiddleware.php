<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\StepUp\StepUpActionService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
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

    public function __construct(private StepUpProtectionService $protection, private StepUpActionService $actions) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next, ?string $only = null): Response
    {
        // An approval needs its own stronger proof, which RequireIdentityConfirmationMiddleware asks for.
        if ($only === 'lesson' && ($this->actions->approvesLesson($request)
            || (! $request->routeIs('review.proposals.lesson.update') && $this->actions->nativeLesson($request) === null))) {
            return $next($request);
        }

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

    /** Remembers the proof whose factor change redirects to Security. */
    public static function continueSecurityVisit(Request $request, User $user, #[\SensitiveParameter] string $proof): void
    {
        Cache::put(self::SECURITY_CONTINUATION.':'.hash('sha256', $proof), self::browser($request, $user), self::SECURITY_CONTINUATION_SECONDS);
    }

    /**
     * Confirming an authenticator is covered by the enable confirmation, so that request carries no
     * proof. The Security redirect still has to load once after the factor change.
     */
    public static function continueCoveredSecurityVisit(Request $request, User $user): void
    {
        $browser = self::browser($request, $user);
        Cache::put(self::SECURITY_CONTINUATION.':covered:'.$browser, $browser, self::SECURITY_CONTINUATION_SECONDS);
    }

    /** The person in this browser: a ticket is of no use to another session of the same account. */
    private static function browser(Request $request, User $user): string
    {
        return hash('sha256', $user->id.'|'.$request->session()->getId());
    }

    /**
     * A factor change ends the confirmation that opened Security. The browser follows its redirect
     * with the headers of the request that carried the proof, so only that visit loads the page,
     * once, and then its deferred shared props, once. Each claim is atomic across requests.
     */
    private function continuesSecurityVisit(Request $request): bool
    {
        $user = $request->user('web');
        if (! $request->routeIs('security.edit') || ! $user instanceof User) {
            return false;
        }

        $browser = self::SECURITY_CONTINUATION.':deferred:'.self::browser($request, $user);
        $requested = array_filter(explode(',', (string) $request->header('X-Inertia-Partial-Data')));
        if ($request->header('X-Inertia-Partial-Component') === 'settings/security'
            && $requested !== [] && array_diff($requested, self::DEFERRED_SHARED_PROPS) === []) {
            $visit = Cache::get($browser);

            return is_string($visit) && $this->claims($visit.':deferred');
        }

        $proof = $request->header(RequireIdentityConfirmationMiddleware::PROOF);
        $visit = is_string($proof) ? self::SECURITY_CONTINUATION.':'.hash('sha256', $proof) : null;
        if ($visit !== null && Cache::get($visit) === self::browser($request, $user) && $this->claims($visit.':page')) {
            Cache::put($browser, $visit, self::SECURITY_CONTINUATION_SECONDS);

            return true;
        }

        $covered = self::SECURITY_CONTINUATION.':covered:'.self::browser($request, $user);
        if (Cache::get($covered) !== self::browser($request, $user) || ! $this->claims($covered.':page')) {
            return false;
        }

        Cache::put($browser, $covered, self::SECURITY_CONTINUATION_SECONDS);

        return true;
    }

    /** Cache::add is atomic: of two concurrent requests only one gets the slot. */
    private function claims(string $slot): bool
    {
        return Cache::add($slot, true, self::SECURITY_CONTINUATION_SECONDS);
    }
}
