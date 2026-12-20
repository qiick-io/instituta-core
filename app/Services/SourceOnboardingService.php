<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\SaveSourceConnectionAction;
use App\Brain\Data\PerimeterData;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Exceptions\DenylistHitException;
use App\Data\GitCredentialFormData;
use App\Data\SourceAccessRequestData;
use App\Data\SourceFormData;
use App\Data\TestGitCredentialConnectionData;
use App\Enums\GitCredentialKindEnum;
use App\Enums\GitRemoteAuthFailureEnum;
use App\Enums\SourceAdapterEnum;
use App\Enums\SourceProviderEnum;
use App\Models\GitCredential;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Qiick\Outbound\Http\HttpRequestOptions;
use Qiick\Outbound\Http\OutboundHttpException;
use Qiick\Outbound\Http\OutboundRequest;
use Qiick\Outbound\Http\PinnedHttpClient;
use Qiick\Outbound\Ssrf\UnsafeUrlException;
use Qiick\Outbound\Ssrf\UrlGuardOptions;

/** Discovers safe source defaults and binds a short-lived access check to its actor and scope. */
final readonly class SourceOnboardingService
{
    private const int CHECK_VALID_MINUTES = 30;

    private const int DEFAULT_EXPIRY_DAYS = 90;

    private const int CONNECTION_NAME_MAX_LENGTH = 255;

    private const int CONNECTION_NAME_DIGEST_LENGTH = 16;

    public function __construct(
        private GitSourceSyncService $gitSources,
        private TestGitCredentialConnectionService $tester,
        private DenylistGuardService $denylist,
        private SourcePathService $paths,
        private PerimeterScopeColumnsService $scopeColumns,
        private SaveSourceConnectionAction $saveConnection,
        private PinnedHttpClient $http,
    ) {}

    /** @return array<string, mixed> */
    public function check(PerimeterData $perimeter, User $actor, SourceAccessRequestData $request): array
    {
        if ($request->provider === SourceProviderEnum::Local) {
            try {
                $this->denylist->assertAllowed(localPath: $request->location);
                $location = $this->paths->root($request->location);
                $this->denylist->assertAllowed(localPath: $location);
            } catch (DenylistHitException|InvalidArgumentException) {
                throw ValidationException::withMessages(['local_path' => __('sources.invalid_local_folder')]);
            }

            $markers = array_values(array_filter(['instituta.json', '.basic-memory', 'registry.json'],
                static fn (string $marker): bool => file_exists($location.'/'.$marker) && ! is_link($location.'/'.$marker)));

            return $this->review($perimeter, $actor, $request->provider, $location, Str::headline(basename($location)), null, ['files' => $markers]);
        }

        $location = $this->canonicalRemote($request->location);
        $host = (string) parse_url($location, PHP_URL_HOST);
        if ($request->provider === SourceProviderEnum::Github && $host !== 'github.com') {
            throw ValidationException::withMessages(['remote_url' => __('sources.wrong_source_type')]);
        }

        $repository = Str::chopEnd(trim((string) parse_url($location, PHP_URL_PATH), '/'), '.git');
        $owner = Str::beforeLast($repository, '/');
        $name = Str::headline(basename($repository));
        $organisationId = $this->scopeColumns->columnsFor($perimeter)[0];
        $organisation = Organisation::query()->findOrFail($organisationId);

        if ($request->secret !== null) {
            return $this->checkCandidate($perimeter, $actor, $request, $organisation, $location, $host, $owner, $name);
        }

        $result = $this->tester->check($location, shouldInspect: true);
        if ($result['status'] === 'ok') {
            return $this->review($perimeter, $actor, $request->provider, $location, $name, null, $result);
        }

        if (! in_array($result['status'], [GitRemoteAuthFailureEnum::AuthFailed->value, GitRemoteAuthFailureEnum::NotVisible->value,
            GitRemoteAuthFailureEnum::AnonymousAccessRefused->value, GitRemoteAuthFailureEnum::WrongScope->value], true)) {
            return ['status' => $result['status']];
        }

        foreach (GitCredential::query()->useWritePdo()->where('organisation_id', $organisation->id)->whereHost($host)->active()->orderBy('id')->cursor() as $credential) {
            try {
                $probe = $this->credentialProbe($credential, $location);
            } catch (\RuntimeException) {
                continue;
            }
            $result = $this->tester->check($location, $probe, shouldInspect: true);
            if ($result['status'] === 'ok') {
                return $this->review($perimeter, $actor, $request->provider, $location, $name, $credential, $result);
            }
        }

        return ['status' => 'needs_connection', 'host' => $host, 'owner' => $owner, 'remoteUrl' => $location];
    }

    /**
     * Reject skipped or stale checks and verify any review edits against the same source.
     *
     * @return array<string, mixed>
     */
    public function validateReview(string $receipt, PerimeterData $perimeter, User $actor, SourceFormData $form): array
    {
        $location = $form->provider === SourceProviderEnum::Local ? $form->localPath : $form->remoteUrl;
        $expected = $this->binding($perimeter, $actor, $form->provider, $location ?? '', $form->gitCredentialId);

        $checked = $this->checkedReceipt($receipt, $expected);
        $checkedRef = is_string($checked['ref'] ?? null) ? $checked['ref'] : null;
        $effectiveRef = $form->ref ?? $checkedRef;

        if ($form->provider === SourceProviderEnum::Local || $location === null
            || ($effectiveRef === $checkedRef && $form->path === null)) {
            return $checked;
        }

        $this->denylist->assertAllowed(remoteUrl: $location);
        $credential = $form->gitCredentialId === null ? null : GitCredential::query()->useWritePdo()->active()
            ->where('organisation_id', $this->scopeColumns->columnsFor($perimeter)[0])
            ->whereHost((string) parse_url($location, PHP_URL_HOST))->findOrFail($form->gitCredentialId);
        try {
            $probe = $credential === null ? null : $this->credentialProbe($credential, $location);
        } catch (\RuntimeException) {
            throw ValidationException::withMessages(['git_credential_id' => __('sources.check_again')]);
        }
        $result = $this->tester->check($location, $probe,
            shouldInspect: true, ref: $effectiveRef, path: $form->path);

        if ($result['status'] !== 'ok') {
            throw ValidationException::withMessages(['ref' => __('sources.invalid_branch')]);
        }

        return $checked;
    }

    /**
     * Fills a missing branch or tag from the access check so an empty field still
     * tracks the repository default instead of failing later as an unknown ref.
     *
     * @param  array<string, mixed>  $checked
     */
    public function applyCheckedRef(SourceFormData $form, array $checked): SourceFormData
    {
        if ($form->ref !== null || $form->provider === SourceProviderEnum::Local) {
            return $form;
        }

        $checkedRef = is_string($checked['ref'] ?? null) ? $checked['ref'] : null;

        if ($checkedRef === null || $checkedRef === 'HEAD') {
            return $form;
        }

        return new SourceFormData(
            name: $form->name,
            provider: $form->provider,
            remoteUrl: $form->remoteUrl,
            localPath: $form->localPath,
            ref: $checkedRef,
            path: $form->path,
            adapter: $form->adapter,
            defaultVisibility: $form->defaultVisibility,
            isShared: $form->isShared,
            syncIntervalMinutes: $form->syncIntervalMinutes,
            gitCredentialId: $form->gitCredentialId,
        );
    }

    public function validateReconnect(string $receipt, PerimeterData $perimeter, User $actor, Source $source, ?string $credentialId): void
    {
        $location = $this->canonicalRemote($source->remote_url ?? '');
        $this->checkedReceipt($receipt, $this->binding($perimeter, $actor, $source->provider, $location, $credentialId));
    }

    /**
     * @param  array{int, string, string, string, string, string, string|null}  $binding
     * @return array<string, mixed>
     */
    private function checkedReceipt(string $receipt, array $binding): array
    {
        try {
            $checked = json_decode(Crypt::decryptString($receipt), true);
        } catch (DecryptException) {
            $checked = null;
        }

        if (! is_array($checked) || ($checked['binding'] ?? null) !== $binding
            || ! is_int($checked['expires'] ?? null) || $checked['expires'] <= now()->timestamp) {
            throw ValidationException::withMessages(['access_receipt' => __('sources.check_again')]);
        }

        return $checked;
    }

    /** @return array<string, mixed> */
    private function checkCandidate(PerimeterData $perimeter, User $actor, SourceAccessRequestData $request, Organisation $organisation, string $location, string $host, string $owner, string $name): array
    {
        $secret = $request->secret ?? '';
        if ($host === 'github.com' && ! str_starts_with($secret, 'github_pat_')) {
            throw ValidationException::withMessages(['secret' => __('sources.fine_grained_token')]);
        }

        $kind = match (true) {
            $host === 'github.com' => GitCredentialKindEnum::GithubFineGrained,
            $request->username !== null => GitCredentialKindEnum::UsernameToken,
            default => GitCredentialKindEnum::HttpsToken,
        };
        $probe = new TestGitCredentialConnectionData($host, $kind, $request->username, $secret, $location);
        $result = $this->tester->check($location, $probe, shouldInspect: true);
        if ($result['status'] !== 'ok') {
            return ['status' => $result['status'], 'host' => $host];
        }

        $expiry = $host === 'github.com' ? $this->githubExpiry($probe) : null;
        if ($expiry === null && $request->expiresAt === null) {
            return ['status' => 'needs_expiry', 'defaultExpiry' => now()->addDays(self::DEFAULT_EXPIRY_DAYS)->toDateString()];
        }

        $expiry ??= CarbonImmutable::parse($request->expiresAt)->endOfDay();
        if ($expiry->isPast()) {
            return ['status' => GitRemoteAuthFailureEnum::Expired->value];
        }

        $credential = $this->saveConnection->execute($organisation, new GitCredentialFormData(
            $this->connectionName($host, $owner),
            $host,
            $kind,
            $request->username,
            $secret,
            $expiry,
        ), $actor);

        return $this->review($perimeter, $actor, $request->provider, $location, $name, $credential, $result);
    }

    /** Keep owner names distinct when a nested repository path exceeds the name column. */
    private function connectionName(string $host, string $owner): string
    {
        $name = $host.' · '.($host === 'github.com' ? Str::lower($owner) : $owner);
        if (Str::length($name) <= self::CONNECTION_NAME_MAX_LENGTH) {
            return $name;
        }

        $digest = substr(hash('sha256', $name), 0, self::CONNECTION_NAME_DIGEST_LENGTH);

        return Str::limit($name, self::CONNECTION_NAME_MAX_LENGTH - self::CONNECTION_NAME_DIGEST_LENGTH - 1, '').' '.$digest;
    }

    private function githubExpiry(TestGitCredentialConnectionData $probe): ?CarbonImmutable
    {
        $repository = explode('/', trim((string) parse_url($probe->remoteUrl, PHP_URL_PATH), '/'));
        if (count($repository) !== 2) {
            return null;
        }

        try {
            $response = $this->http->send('GET', 'https://api.github.com/repos/'.implode('/', array_map(rawurlencode(...), $repository)),
                static function (OutboundRequest $request) use ($probe): void {
                    $request->withHeader('Authorization', 'Bearer '.$probe->secret)->accept('application/vnd.github+json');
                },
                new HttpRequestOptions(urlOptions: new UrlGuardOptions(
                    httpsOnly: true, allowPrivateHosts: false, enforceHostAllowlist: true, hostAllowlist: ['api.github.com'],
                )));
            $expiration = $response->header('github-authentication-token-expiration');

            return $response->successful() && $expiration !== '' ? CarbonImmutable::parse($expiration) : null;
        } catch (UnsafeUrlException|OutboundHttpException|InvalidArgumentException) {
            return null;
        }
    }

    /**
     * The one spelling of a repository that the access receipt, the transport and the identity
     * confirmation of its onboarding agree on.
     *
     * @throws ValidationException when the link is not an approved repository
     */
    public function canonicalRemote(string $location): string
    {
        if (preg_match('#\Agit@([a-z0-9.-]+):([^\s]+)\z#iD', $location, $matches) === 1) {
            $location = 'https://'.$matches[1].'/'.$matches[2];
        }

        try {
            // The same decoded denylist and canonical repository checks run again at registration and fetch.
            $this->denylist->assertAllowed(remoteUrl: $location);
            $remote = $this->gitSources->validateRemote($location);
            $path = preg_replace('/\.git$/D', '', rtrim((string) parse_url($remote['url'], PHP_URL_PATH), '/')) ?? '';

            $remotePath = $remote['host'] === 'github.com' ? $path : rtrim((string) parse_url($remote['url'], PHP_URL_PATH), '/');

            return 'https://'.$remote['host'].($remote['port'] === 443 ? '' : ':'.$remote['port']).$remotePath;
        } catch (DenylistHitException|InvalidArgumentException) {
            throw ValidationException::withMessages(['remote_url' => __('sources.approved_repository_link')]);
        }
    }

    private function credentialProbe(GitCredential $credential, string $location): TestGitCredentialConnectionData
    {
        $auth = app(ResolveGitAuthService::class)->fromCredential($credential);

        return new TestGitCredentialConnectionData($credential->host, $credential->kind, $auth->username, $auth->password, $location);
    }

    /**
     * @param  array{ref?: string, files?: list<string>, manifest?: string|null}  $metadata
     * @return array<string, mixed>
     */
    private function review(PerimeterData $perimeter, User $actor, SourceProviderEnum $provider, string $location, string $name, ?GitCredential $credential, array $metadata): array
    {
        $files = $metadata['files'] ?? [];
        $adapter = match (true) {
            in_array('instituta.json', $files, true) => SourceAdapterEnum::Instituta,
            in_array('.basic-memory', $files, true) => SourceAdapterEnum::BasicMemory,
            in_array('registry.json', $files, true) => SourceAdapterEnum::ShadcnRegistry,
            default => SourceAdapterEnum::Markdown,
        };
        $manifest = json_decode($metadata['manifest'] ?? '', true);
        $declared = is_string($manifest['trust_level'] ?? null) ? TrustLevelEnum::tryFrom($manifest['trust_level']) : null;

        return [
            'status' => 'ok',
            'location' => $location,
            'name' => Str::limit($name, 255, ''),
            'ref' => $metadata['ref'] ?? null,
            'adapter' => $adapter->value,
            'declaredTrust' => $declared?->value,
            'connection' => $credential === null ? null : ['id' => $credential->id, 'name' => $credential->name],
            'receipt' => Crypt::encryptString(json_encode([
                'binding' => $this->binding($perimeter, $actor, $provider, $location, $credential?->id),
                'ref' => $metadata['ref'] ?? null,
                'expires' => now()->addMinutes(self::CHECK_VALID_MINUTES)->timestamp,
            ], JSON_THROW_ON_ERROR)),
        ];
    }

    /** @return array{int, string, string, string, string, string, string|null} */
    private function binding(PerimeterData $perimeter, User $actor, SourceProviderEnum $provider, string $location, ?string $credentialId): array
    {
        return [$actor->id, $perimeter->principalId, $perimeter->scopeType->value, $perimeter->scopeId, $provider->value, $location, $credentialId];
    }
}
