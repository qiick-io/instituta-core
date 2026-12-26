<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\ApiKey;
use App\Models\User;
use App\Services\Authorization\SuperAdminGuardService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Qiick\Access\Erasure\AccessEraser;
use Qiick\AiConversations\Erasure\AiConversationsEraser;
use Qiick\McpOAuth\Erasure\McpOAuthEraser;
use Qiick\Settings\Erasure\SettingsEraser;

/**
 * Erases a dashboard user without destroying the evidence of what they did.
 *
 * The account is soft-deleted and anonymised: email and username become unique
 * placeholders, personal data is cleared, principals are detached/deactivated and
 * anonymised, keys owned by those principals are revoked and renamed, and related
 * sessions, notifications, password-reset tokens and assistant conversations are removed. Activity rows keep
 * their ids but lose identifying payload in a queued job, with a signed proof of each change. The
 * account stays marked as pending until that job has finished.
 */
class DeleteUserAction
{
    public function __construct(private SuperAdminGuardService $superAdminGuard) {}

    /**
     * Erase the user inside the last-super-admin guard.
     */
    public function execute(User $user): void
    {
        $this->superAdminGuard->preventLosingLastSuperAdmin(function () use ($user): void {
            $lockedUser = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            // Logout still holds the original model and must see its anonymised attributes.
            $user->setRawAttributes($lockedUser->getAttributes(), sync: true);
            $originalEmail = $user->email;
            $publicId = $user->public_id;
            $databaseKey = (string) $user->getKey();
            /** @var list<string> $principalIds */
            $principalIds = array_values($user->principals()->pluck('id')->all());
            $identifiers = array_values(array_unique(array_filter(
                [$user->email, $user->username, trim($user->first_name.' '.$user->last_name)],
                static fn (?string $identifier): bool => $identifier !== null && trim($identifier) !== '',
            )));

            // Lock and revoke the keys of the person and their agents at any depth, then clear their
            // Idempotency-Keys (#379), before the access eraser detaches the agents.
            $forget = app(ForgetIdempotencyKeysAction::class);
            $ownedPrincipalIds = $forget->forPrincipals($principalIds);
            $forget->forgetBatchActors($ownedPrincipalIds);
            /** @var list<string> $apiKeyIds */
            $apiKeyIds = ApiKey::query()->whereIn('owner_principal_id', $ownedPrincipalIds)->pluck('id')->all();
            app(EraseAgentLessonsAction::class)->execute([$databaseKey], $principalIds, $ownedPrincipalIds);
            app(McpOAuthEraser::class)->erase($databaseKey, $publicId, McpOAuthEraser::ANONYMISE);
            app(AccessEraser::class)->erase($databaseKey, $publicId, AccessEraser::ANONYMISE);
            app(SettingsEraser::class)->erase($databaseKey, $publicId, 'anonymise');
            // The keys of their agents too: a person names those as well.
            $this->anonymiseApiKeys($ownedPrincipalIds, $publicId);
            app(AiConversationsEraser::class)->erase($databaseKey, $publicId, AiConversationsEraser::DELETE);
            $this->deletePersonalRows($user, $originalEmail);
            $this->anonymiseUser($user, $publicId);

            $user->delete();
            // Queued: this transaction holds the lock of every access change. The job starts after it
            // commits, so it also covers the entries the steps above wrote.
            app(EraseActivityAction::class)->execute($databaseKey, $publicId, [...$ownedPrincipalIds, ...$apiKeyIds], $identifiers);
        }, 'user');
    }

    /**
     * @param  list<string>  $principalIds
     */
    private function anonymiseApiKeys(array $principalIds, string $publicId): void
    {
        if ($principalIds === []) {
            return;
        }

        ApiKey::query()
            ->whereIn('owner_principal_id', $principalIds)
            ->update([
                'name' => 'Deleted key '.$publicId,
                'revoked_at' => now(),
                'last_used_ip' => null,
            ]);
    }

    private function deletePersonalRows(User $user, string $originalEmail): void
    {
        DB::table('sessions')->where('user_id', $user->id)->delete();
        DB::table('web_push_subscriptions')->where('user_id', $user->id)->delete();
        DB::table('user_recovery_code_generations')->where('user_id', $user->id)->delete();
        DB::table('password_reset_tokens')->where('email', $originalEmail)->delete();
        $user->passkeys()->delete();
        app(EraseUserInvitationsAction::class)->execute($user, $originalEmail);
        DB::table('notifications')
            ->where('notifiable_type', User::class)
            ->where('notifiable_id', $user->id)
            ->delete();
    }

    /**
     * Replace personal data with unique placeholders so the original values can be reused.
     */
    private function anonymiseUser(User $user, string $publicId): void
    {
        $user->forceFill([
            'first_name' => 'Deleted',
            'last_name' => null,
            'email' => 'deleted+'.$publicId.'@example.invalid',
            'username' => 'deleted_'.substr(str_replace('-', '', $publicId), 0, 24),
            'email_verified_at' => null,
            'email_set_at' => null,
            'username_set_at' => null,
            'last_login_at' => null,
            'last_login_ip' => null,
            'remember_token' => null,
            'erasure_pending_at' => now('UTC'),
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'password' => Hash::make(Str::random(64)),
        ])->saveQuietly();
    }
}
