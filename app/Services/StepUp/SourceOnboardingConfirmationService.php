<?php

declare(strict_types=1);

namespace App\Services\StepUp;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Qiick\Access\StepUp\StepUpService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets one identity confirmation cover the steps of adding a private repository.
 *
 * The proof consumed by the first access check also covers the later checks of the same token
 * for the same repository (the expiry step), and binding the Git credential that check saved to
 * the new source, once. Both hold only for the same person and browser, for a few minutes.
 */
final class SourceOnboardingConfirmationService
{
    private const string PREFIX = 'source_onboarding_confirmation:';

    private const string CLAIMED = ':claimed';

    /** A confirmed access check of this token and repository is still fresh. */
    public function coversCheck(Request $request, User $user): bool
    {
        return Cache::has($this->checkKey($request, $user));
    }

    /** The submitted credential is the one a confirmed access check of this browser just saved. */
    public function coversBinding(Request $request, User $user): bool
    {
        $credentialId = $request->input('git_credential_id');

        return is_string($credentialId) && Cache::has($key = $this->bindingKey($request, $user, $credentialId))
            && ! Cache::has($key.self::CLAIMED);
    }

    /**
     * Takes the single use of the binding allowance. Cache::add is atomic, so of two simultaneous
     * requests of the same browser only one adds the source without a proof: the other is challenged.
     */
    public function claimBinding(Request $request, User $user): bool
    {
        $credentialId = $request->input('git_credential_id');
        if (! $request->routeIs('sources.store') || ! is_string($credentialId)
            || ! Cache::has($key = $this->bindingKey($request, $user, $credentialId))) {
            return true;
        }

        $isClaimed = Cache::add($key.self::CLAIMED, true, StepUpService::FRESHNESS);
        $request->attributes->set(self::CLAIMED, $isClaimed);

        return $isClaimed;
    }

    /** Called when the proof of an access check that carries a token is consumed. */
    public function begin(Request $request, User $user): void
    {
        Cache::put($this->checkKey($request, $user), true, StepUpService::FRESHNESS);
    }

    /** Carries the confirmation from the check to the credential it saved, and ends it once that is bound. */
    public function after(Request $request, User $user, Response $response): void
    {
        $isDone = $response->isSuccessful() || $response->isRedirection();
        $bound = $request->input('git_credential_id');

        if ($request->routeIs('sources.store') && is_string($bound)) {
            $key = $this->bindingKey($request, $user, $bound);
            if ($isDone) {
                // The claim stays until it expires: a request that read the allowance before this one finished is refused.
                Cache::forget($key);
            } elseif ($request->attributes->get(self::CLAIMED) === true) {
                // A rejected draft did not bind anything: its corrected resubmission may still use the allowance.
                Cache::forget($key.self::CLAIMED);
            }
        }

        if ($isDone && $request->routeIs('sources.check-access') && $request->filled('secret') && $this->coversCheck($request, $user)) {
            $credentialId = $response instanceof JsonResponse ? data_get($response->getData(true), 'connection.id') : null;
            if (is_string($credentialId)) {
                Cache::put($this->bindingKey($request, $user, $credentialId), true, StepUpService::FRESHNESS);
                Cache::forget($this->bindingKey($request, $user, $credentialId).self::CLAIMED);
            }
        }
    }

    private function checkKey(Request $request, User $user): string
    {
        return $this->key($request, $user, 'check', hash('sha256', $request->string('secret')->value()), $request->string('remote_url')->trim()->value());
    }

    private function bindingKey(Request $request, User $user, string $credentialId): string
    {
        return $this->key($request, $user, 'binding', $credentialId);
    }

    private function key(Request $request, User $user, string ...$parts): string
    {
        return self::PREFIX.hash_hmac('sha256', implode('|', [$user->id, $request->session()->getId(), ...$parts]), Crypt::getKey());
    }
}
