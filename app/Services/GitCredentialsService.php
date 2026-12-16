<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\GitCredentialKindEnum;
use App\Models\GitCredential;
use App\Models\Organisation;
use Carbon\CarbonInterface;
use RuntimeException;

/**
 * Read models for the Integrations Git credentials UI (#492). Never returns the secret.
 */
final class GitCredentialsService
{
    public function __construct(private readonly ResolveGitAuthService $auth) {}

    /**
     * @return list<array{
     *     id: string,
     *     name: string,
     *     host: string,
     *     kind: string,
     *     username: string|null,
     *     secret_hint: string,
     *     is_read_only: bool,
     *     expires_at: string,
     *     last_used_at: string|null,
     *     is_expired: bool,
     *     is_expiring_soon: bool,
     *     is_unusable: bool,
     *     sources_count: int
     * }>
     */
    public function listFor(Organisation $organisation): array
    {
        $now = now();
        $soon = $now->copy()->addDays(14);

        $rows = [];

        foreach (
            GitCredential::query()
                ->where('organisation_id', $organisation->id)
                ->withCount('sources')
                ->orderBy('name')
                ->get() as $credential
        ) {
            $username = null;
            $isUnusable = false;
            try {
                $auth = $this->auth->fromCredential($credential);
                if ($credential->kind === GitCredentialKindEnum::UsernameToken) {
                    $username = $auth->username;
                }
            } catch (RuntimeException) {
                $isUnusable = true;
            }

            $rows[] = [
                'id' => $credential->id,
                'name' => $credential->name,
                'host' => $credential->host,
                'kind' => $credential->kind->value,
                'username' => $username,
                'secret_hint' => $credential->secret_hint,
                'is_read_only' => $credential->is_read_only,
                'expires_at' => $credential->expires_at->toIso8601String(),
                'last_used_at' => $credential->last_used_at?->toIso8601String(),
                'is_expired' => $credential->isExpired($now),
                'is_expiring_soon' => ! $credential->isExpired($now) && $credential->expires_at->lte($soon),
                'is_unusable' => $isUnusable,
                'sources_count' => (int) $credential->sources_count,
            ];
        }

        return $rows;
    }

    /**
     * Options for the repository form: active credentials for the organisation and host.
     * Never includes secret_hint; that stays on the Integrations admin list (#493 red team).
     *
     * @return list<array{id: string, name: string, host: string, expires_at: string}>
     */
    public function optionsFor(Organisation $organisation, ?string $host = null): array
    {
        $query = GitCredential::query()
            ->where('organisation_id', $organisation->id)
            ->active()
            ->orderBy('name');

        if ($host !== null && $host !== '') {
            $query->whereHost(strtolower($host));
        }

        $rows = [];

        foreach ($query->get() as $credential) {
            $rows[] = [
                'id' => $credential->id,
                'name' => $credential->name,
                'host' => $credential->host,
                'expires_at' => $credential->expires_at->toIso8601String(),
            ];
        }

        return $rows;
    }

    public function markUsed(GitCredential $credential, ?CarbonInterface $moment = null): void
    {
        GitCredential::query()->where('organisation_id', $credential->organisation_id)
            ->whereKey($credential->id)->update(['last_used_at' => $moment ?? now()]);
    }
}
