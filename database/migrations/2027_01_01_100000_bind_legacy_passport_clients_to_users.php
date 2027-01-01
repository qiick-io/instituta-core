<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Makes legacy client credentials attributable to Instituta's sole sign-in provider. */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return $this->connection ?? config('passport.connection');
    }

    public function up(): void
    {
        $clients = DB::connection($this->getConnection())->table('oauth_clients')->whereNull('provider');

        if (! $this->hasOnlyInstitutaUserProvider()) {
            if ($clients->exists()) {
                Log::warning('Passport client provider backfill skipped because the user provider is ambiguous.', ['updated_count' => 0]);
            }

            return;
        }

        $updatedCount = $clients->update(['provider' => 'users']);
        Log::info('Passport client provider backfill completed.', ['updated_count' => $updatedCount]);
    }

    public function down(): void
    {
        // Clearing the provider would also clear legitimate bindings on clients created after this migration.
    }

    /** The password broker uses the same user model and has no authentication guard of its own. */
    private function hasOnlyInstitutaUserProvider(): bool
    {
        $providers = config()->array('auth.providers');
        $guards = config()->array('auth.guards');
        $recoveryProvider = $providers['password-recovery'] ?? null;

        return config('mcp-oauth.subject_provider') === 'users'
            && config('auth.guards.web.provider') === 'users'
            && config('auth.providers.users.driver') === 'eloquent'
            && array_diff_key($providers, array_flip(['users', 'password-recovery'])) === []
            && ($recoveryProvider === null || (
                config('auth.providers.password-recovery.driver') === 'password-recovery'
                && config('auth.providers.password-recovery.model') === config('auth.providers.users.model')
            ))
            && ! array_any($guards, static fn (array $guard): bool => isset($guard['provider']) && $guard['provider'] !== 'users');
    }
};
