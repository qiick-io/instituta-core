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

    /** A confirmed access check of this token and repository is still fresh. */
    public function coversCheck(Request $request, User $user): bool
    {
        return Cache::has($this->checkKey($request, $user));
    }

    /** The submitted credential is the one a confirmed access check of this browser just saved. */
    public function coversBinding(Request $request, User $user): bool
    {
        $credentialId = $request->input('git_credential_id');

        return is_string($credentialId) && Cache::has($this->bindingKey($request, $user, $credentialId));
    }

    /** Called when the proof of an access check that carries a token is consumed. */
    public function begin(Request $request, User $user): void
    {
        Cache::put($this->checkKey($request, $user), true, StepUpService::FRESHNESS);
    }

    /** Carries the confirmation from the check to the credential it saved, and ends it once that is bound. */
    public function after(Request $request, User $user, Response $response): void
    {
        if (! $response->isSuccessful() && ! $response->isRedirection()) {
            return;
        }

        if ($request->routeIs('sources.check-access') && $request->filled('secret') && $this->coversCheck($request, $user)) {
            $credentialId = $response instanceof JsonResponse ? data_get($response->getData(true), 'connection.id') : null;
            if (is_string($credentialId)) {
                Cache::put($this->bindingKey($request, $user, $credentialId), true, StepUpService::FRESHNESS);
            }
        }

        $bound = $request->input('git_credential_id');
        if ($request->routeIs('sources.store') && is_string($bound)) {
            Cache::forget($this->bindingKey($request, $user, $bound));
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
