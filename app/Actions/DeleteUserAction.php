<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ProposalStatusEnum;
use App\Enums\SourceProviderEnum;
use App\Models\Activity;
use App\Models\AgentLesson;
use App\Models\ApiKey;
use App\Models\Principal;
use App\Models\Proposal;
use App\Models\User;
use App\Services\AgentLessonService;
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
 * their ids but lose identifying payload, including nested attribute changes.
 */
class DeleteUserAction
{
    /** @var list<string> */
    private const SENSITIVE_PROPERTY_KEYS = [
        'email',
        'username',
        'first_name',
        'last_name',
        'name',
        'ip',
        'user_agent',
        'last_login_ip',
        'last_used_ip',
        'user_public_id',
        'password',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'remember_token',
        'prompt',
    ];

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
            /** @var list<string> $apiKeyIds */
            $apiKeyIds = $principalIds === []
                ? []
                : array_values(ApiKey::query()->whereIn('owner_principal_id', $principalIds)->pluck('id')->all());

            // Lock and revoke the keys of the person and their agents at any depth, then clear their
            // Idempotency-Keys (#379), before the access eraser detaches the agents.
            $forget = app(ForgetIdempotencyKeysAction::class);
            $ownedPrincipalIds = $forget->forPrincipals($principalIds);
            $forget->forgetBatchActors($ownedPrincipalIds);
            $this->eraseLessons($databaseKey, $principalIds, $ownedPrincipalIds);
            app(McpOAuthEraser::class)->erase($databaseKey, $publicId, McpOAuthEraser::ANONYMISE);
            app(AccessEraser::class)->erase($databaseKey, $publicId, AccessEraser::ANONYMISE);
            app(SettingsEraser::class)->erase($databaseKey, $publicId, 'anonymise');
            $this->anonymiseApiKeys($principalIds, $publicId);
            $this->anonymiseActivity($databaseKey, $principalIds, $apiKeyIds);
            app(AiConversationsEraser::class)->erase($databaseKey, $publicId, AiConversationsEraser::DELETE);
            $this->deletePersonalRows($user, $originalEmail);
            $this->anonymiseUser($user, $publicId);

            $user->delete();
        }, 'user');
    }

    /**
     * Retain the content-free native history, and remove linked lesson prose and deliveries.
     *
     * @param  list<string>  $humanPrincipalIds
     * @param  list<string>  $ownedPrincipalIds
     */
    private function eraseLessons(string $userId, array $humanPrincipalIds, array $ownedPrincipalIds): void
    {
        $keys = ApiKey::query()->select('id')->where('created_by', $userId)->orWhereIn('owner_principal_id', $ownedPrincipalIds);
        $proposalIds = Proposal::query()->where('path', 'like', AgentLessonService::PATH_PREFIX.'%')
            ->whereHas('source', fn ($query) => $query->where('provider', SourceProviderEnum::Native))
            ->where(fn ($query) => $query->whereIn('proposed_by_principal_id', $ownedPrincipalIds)
                ->orWhereIn('decided_by_principal_id', $humanPrincipalIds)->orWhereIn('api_key_id', $keys))->pluck('id');
        $lessons = AgentLesson::query()->where(fn ($query) => $query
            ->whereIn('proposal_id', $proposalIds)->orWhereIn('approved_by_principal_id', $humanPrincipalIds));
        $proposalIds = $proposalIds->merge((clone $lessons)->pluck('proposal_id'))->unique();

        Proposal::query()->whereIn('id', $proposalIds)->update(['decision_note' => null]);
        Proposal::query()->whereIn('id', $proposalIds)->where('status', ProposalStatusEnum::Open->value)
            ->update(['status' => ProposalStatusEnum::Rejected->value, 'body' => null]);
        $lessons->delete();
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

    /**
     * Remove identifying payload from activity rows about the user, their principals and keys.
     *
     * @param  list<string>  $principalIds
     * @param  list<string>  $apiKeyIds
     */
    private function anonymiseActivity(string $userId, array $principalIds, array $apiKeyIds): void
    {
        $query = Activity::query()
            ->where(function ($builder) use ($userId): void {
                $builder->where(fn ($inner) => $inner->where('causer_type', User::class)->where('causer_id', $userId))
                    ->orWhere(fn ($inner) => $inner->where('subject_type', User::class)->where('subject_id', $userId));
            });

        if ($principalIds !== []) {
            $query->orWhere(fn ($builder) => $builder->where('subject_type', Principal::class)->whereIn('subject_id', $principalIds));
        }

        if ($apiKeyIds !== []) {
            $query->orWhere(fn ($builder) => $builder->where('subject_type', ApiKey::class)->whereIn('subject_id', $apiKeyIds));
        }

        $query->get()->unique('id')->each(function (Activity $activity): void {
            $activity->properties = collect($this->scrubPayload($activity->properties?->toArray() ?? []));
            $activity->attribute_changes = collect($this->scrubPayload($activity->attribute_changes?->toArray() ?? []));
            $activity->saveQuietly();
        });
    }

    private function deletePersonalRows(User $user, string $originalEmail): void
    {
        DB::table('sessions')->where('user_id', $user->id)->delete();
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
            'last_login_ip' => null,
            'remember_token' => null,
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'password' => Hash::make(Str::random(64)),
        ])->saveQuietly();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function scrubPayload(array $payload): array
    {
        $scrubbed = [];

        foreach ($payload as $key => $value) {
            if (in_array($key, self::SENSITIVE_PROPERTY_KEYS, true)) {
                continue;
            }

            if (is_array($value)) {
                $scrubbed[$key] = $this->scrubPayload($value);

                continue;
            }

            $scrubbed[$key] = $value;
        }

        return $scrubbed;
    }
}
