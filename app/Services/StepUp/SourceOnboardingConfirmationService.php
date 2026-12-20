<?php

declare(strict_types=1);

namespace App\Services\StepUp;

use App\Enums\SourceProviderEnum;
use App\Models\User;
use App\Services\SessionPerimeterService;
use App\Services\SourceOnboardingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;
use Qiick\Access\Data\StepUpConfirmationData;
use Qiick\Access\StepUp\StepUpService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets one identity confirmation cover the steps of adding one private repository.
 *
 * The proof consumed by the first access check that carries a token also covers the later checks
 * of that token for the same repository (the expiry step), and adding that repository as a source
 * with the Git credential the check saved, once.
 *
 * Every step is bound to the person, the browser, the perimeter, the provider and the repository.
 * The cover ends when the original confirmation would (five minutes after it was verified) or
 * when the account's credentials change. It is published only after a step succeeded and its
 * transaction committed.
 */
final readonly class SourceOnboardingConfirmationService
{
    private const string PREFIX = 'source_onboarding_confirmation:';

    private const string CLAIMED = ':claimed';

    public function __construct(private SessionPerimeterService $sessions, private StepUpFactorsService $factors, private SourceOnboardingService $sources) {}

    /** The credential the write will store: a local source reads no remote, whatever the form carries. */
    public function submittedCredentialId(Request $request): ?string
    {
        $submitted = $request->input('git_credential_id');

        return $request->input('provider') !== SourceProviderEnum::Local->value && is_string($submitted) && $submitted !== '' ? $submitted : null;
    }

    /** A request that needs no proof of its own because an earlier step's cover lets it through. */
    public function continues(Request $request): bool
    {
        return ($request->routeIs('sources.check-access') && $request->filled('secret'))
            || ($request->routeIs('sources.store') && $this->submittedCredentialId($request) !== null);
    }

    /** A confirmed access check of this token for this repository is still in force. */
    public function coversCheck(Request $request, User $user): bool
    {
        return $this->live($request, $user, $this->checkKey($request, $user)) !== null;
    }

    /** This repository may be added with the credential its confirmed access check saved, and nobody has yet. */
    public function coversBinding(Request $request, User $user): bool
    {
        $key = $this->bindingKey($request, $user, $this->submittedCredentialId($request));

        return $this->live($request, $user, $key) !== null && ! Cache::has($key.self::CLAIMED);
    }

    /**
     * Takes the single use of the binding cover, for a request that was let through because of it.
     * Cache::add is atomic: of two simultaneous requests one gets it. Anything else fails closed,
     * so a request that saw the cover before another one used it is challenged.
     */
    public function claimBinding(Request $request, User $user): bool
    {
        $credentialId = $this->submittedCredentialId($request);
        if (! $request->routeIs('sources.store') || $credentialId === null) {
            return true;
        }

        $key = $this->bindingKey($request, $user, $credentialId);
        $cover = $this->live($request, $user, $key);
        $isClaimed = $cover !== null && Cache::add($key.self::CLAIMED, true, $this->secondsLeft($cover));
        $request->attributes->set(self::CLAIMED, $isClaimed ? $key : null);

        return $isClaimed;
    }

    /**
     * Called once the step's transaction is committed. $confirmation is the proof this request
     * consumed, or null when an earlier step's cover let it through.
     */
    public function publish(Request $request, User $user, Response $response, ?StepUpConfirmationData $confirmation): void
    {
        $claimed = $request->attributes->get(self::CLAIMED);
        if (is_string($claimed) && ! $response->isSuccessful() && ! $response->isRedirection()) {
            // A rejected draft added nothing: its corrected resubmission may still use the cover.
            Cache::forget($claimed.self::CLAIMED);
        }

        $result = $response instanceof JsonResponse ? $response->getData(true) : null;
        if (! $request->routeIs('sources.check-access') || ! $request->filled('secret') || ! $response->isSuccessful()
            || ! is_array($result) || ! in_array($result['status'] ?? null, ['ok', 'needs_expiry'], true)) {
            return;
        }

        $checkKey = $this->checkKey($request, $user);
        $cover = $confirmation === null
            ? $this->live($request, $user, $checkKey)
            : ['expires' => $confirmation->verifiedAt + StepUpService::FRESHNESS, 'version' => $confirmation->version];
        if ($checkKey === null || $cover === null || $this->secondsLeft($cover) <= 0) {
            return;
        }

        if ($confirmation !== null) {
            Cache::put($checkKey, $cover, $this->secondsLeft($cover));
        }

        $credentialId = data_get($result, 'connection.id');
        $bindingKey = is_string($credentialId) ? $this->bindingKey($request, $user, $credentialId) : null;
        if ($bindingKey !== null) {
            // Never reissued: a repeated check neither extends the cover nor gives a used one back.
            Cache::add($bindingKey, $cover, $this->secondsLeft($cover));
        }
    }

    /**
     * @return array{expires: int, version: string}|null
     */
    private function live(Request $request, User $user, ?string $key): ?array
    {
        $cover = $key === null ? null : Cache::get($key);

        return is_array($cover) && is_int($cover['expires'] ?? null) && is_string($cover['version'] ?? null)
            && $this->secondsLeft($cover) > 0 && $cover['version'] === $this->factors->read($request, $user)->credentialVersion
            ? ['expires' => $cover['expires'], 'version' => $cover['version']]
            : null;
    }

    /** @param array{expires: int, version: string} $cover */
    private function secondsLeft(array $cover): int
    {
        return $cover['expires'] - now()->getTimestamp();
    }

    private function checkKey(Request $request, User $user): ?string
    {
        return $this->key($request, $user, 'check', $request->string('username')->value(), hash('sha256', $request->string('secret')->value()));
    }

    private function bindingKey(Request $request, User $user, ?string $credentialId): ?string
    {
        return $credentialId === null ? null : $this->key($request, $user, 'binding', $credentialId);
    }

    /** Person, browser, perimeter, provider and repository: the flow a step belongs to. */
    private function key(Request $request, User $user, string ...$step): ?string
    {
        $perimeter = $this->sessions->optionalPerimeter($request);
        if ($perimeter === null) {
            return null;
        }

        try {
            // The receipt's own spelling: paths that differ in case or a .git suffix can be different repositories.
            $repository = $this->sources->canonicalRemote($request->string('remote_url')->trim()->value());
        } catch (ValidationException) {
            return null;
        }

        return self::PREFIX.hash_hmac('sha256', implode('|', [
            $user->id, $request->session()->getId(), $perimeter->scopeType->value, $perimeter->scopeId,
            $request->string('provider')->value(), $repository, ...$step,
        ]), Crypt::getKey());
    }
}
