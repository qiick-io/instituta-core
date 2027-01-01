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
use Qiick\ApiKeys\Enums\ApiKeyRevocationReasonEnum;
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
    public function execute(User $user, ?User $actor = null): void
    {
        $this->superAdminGuard->preventLosingLastSuperAdmin(function () use ($user, $actor): void {
            $lockedUser = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            // Logout still holds the original model and must see its anonymised attributes.
            $user->setRawAttributes($lockedUser->getAttributes(), sync: true);
            $verifiedEmail = $user->hasVerifiedEmail() ? $user->email : null;
            $publicId = $user->public_id;
            $databaseKey = (string) $user->getKey();
            /** @var list<string> $principalIds */
            $principalIds = array_values($user->principals()->pluck('id')->all());
            $contactIdentifiers = [];
            if ($verifiedEmail !== null) {
                $contactIdentifiers[] = $verifiedEmail;
            }
            if ($user->last_login_ip !== null && filter_var($user->last_login_ip, FILTER_VALIDATE_IP) !== false) {
                $contactIdentifiers[] = $user->last_login_ip;
            }

            // Lock and revoke the keys of the person and their agents at any depth, then clear their
            // Idempotency-Keys (#379), before the access eraser detaches the agents.
            $forget = app(ForgetIdempotencyKeysAction::class);
            $reason = $actor?->is($user) ? ApiKeyRevocationReasonEnum::User : null;
            $ownedPrincipalIds = $forget->forPrincipals($principalIds, actor: $actor, reason: $reason);
            $forget->forgetBatchActors($ownedPrincipalIds);
            /** @var list<string> $apiKeyIds */
            $apiKeyIds = ApiKey::query()->whereIn('owner_principal_id', $ownedPrincipalIds)->pluck('id')->all();
            $publicIds = [...$ownedPrincipalIds, ...$apiKeyIds];
            app(EraseAgentLessonsAction::class)->execute([$databaseKey], $principalIds, $ownedPrincipalIds);
            app(McpOAuthEraser::class)->erase($databaseKey, $publicId, McpOAuthEraser::ANONYMISE);
            app(AccessEraser::class)->erase($databaseKey, $publicId, AccessEraser::ANONYMISE);
            app(SettingsEraser::class)->erase($databaseKey, $publicId, 'anonymise');
            app(EraseUserApiKeysAction::class)->execute($databaseKey, $publicId, $apiKeyIds, $publicIds, $contactIdentifiers);
            app(AiConversationsEraser::class)->erase($databaseKey, $publicId, AiConversationsEraser::DELETE);
            $this->deletePersonalRows($user, $verifiedEmail);
            $this->anonymiseUser($user, $publicId);

            $user->delete();
            // Queued: this transaction holds the lock of every access change. The job starts after it
            // commits, so it also covers the entries the steps above wrote.
            app(EraseActivityAction::class)->execute($databaseKey, $publicId, $publicIds, $contactIdentifiers);
        }, 'user');
    }

    private function deletePersonalRows(User $user, ?string $verifiedEmail): void
    {
        DB::table('sessions')->where('user_id', $user->id)->delete();
        DB::table('web_push_subscriptions')->where('user_id', $user->id)->delete();
        DB::table('user_recovery_code_generations')->where('user_id', $user->id)->delete();
        // Reset tokens belong to the account that holds this unique email.
        DB::table('password_reset_tokens')->where('email', $user->email)->delete();
        $user->passkeys()->delete();
        app(EraseUserInvitationsAction::class)->execute($user, $verifiedEmail);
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
