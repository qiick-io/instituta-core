<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\AdminChangeKindEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use App\Models\Organisation;
use App\Models\ReviewDecisionEntry;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\AdminChangeService;
use App\Services\SettingsRepositoryService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Applies one confirmed admin change (#812) with the policy and the action of its page in the web UI.
 * Only ConfirmReviewDecisionsAction calls it, for the signed-in person, after it locked and compared
 * everything the entry depends on. No MCP tool may reach it.
 */
final readonly class ApplyAdminChangeAction
{
    public function __construct(
        private AdminChangeService $changes,
        private InviteOrganisationMemberAction $invite,
        private SyncUserRolesAction $syncRoles,
        private SaveRoleAction $saveRole,
        private SettingsRepositoryService $settings,
        private ActivityEventLoggerService $activity,
    ) {}

    /** @throws ContractException When a policy or an action refuses the change. */
    public function execute(ReviewDecisionEntry $entry, User $person, ?string $preparedBy): void
    {
        $payload = $entry->payload ?? throw new LogicException('An entry that waits has its change.');

        try {
            $this->changes->inOrganisation($entry->organisation_id, $person, fn () => match ($entry->kind) {
                AdminChangeKindEnum::InviteUser => $this->inviteUser($entry->organisation_id, $person, $payload),
                AdminChangeKindEnum::ChangeUserRoles => $this->changeUserRoles($entry->organisation_id, $person, $payload),
                AdminChangeKindEnum::ChangeRolePermissions => $this->changeRolePermissions($entry->organisation_id, $person, $payload),
                AdminChangeKindEnum::ShortenRetention => $this->shortenRetention($person, $payload, $preparedBy),
                null => throw new LogicException('Only an admin change is applied here.'),
            });
        } catch (AuthorizationException) {
            throw new ContractException(ContractErrorCodeEnum::Forbidden, 'You cannot make this change.');
        } catch (ValidationException) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'This change can no longer be made.');
        }
    }

    /** @param array<string, mixed> $payload */
    private function inviteUser(string $organisationId, User $person, array $payload): void
    {
        Gate::forUser($person)->authorize('create', User::class);
        $this->invite->execute(
            Organisation::query()->findOrFail($organisationId),
            $payload['email'],
            $this->roleNames($organisationId, $payload['role_ids']),
            $person,
            $this->changes->company($organisationId, $payload['company_id']),
            $this->changes->product($organisationId, $payload['product_id']),
            shouldSendAfterCommit: true,
        );
    }

    /** @param array<string, mixed> $payload */
    private function changeUserRoles(string $organisationId, User $person, array $payload): void
    {
        $user = $this->changes->member($organisationId, $payload['user_id']) ?? throw new AuthorizationException;
        Gate::forUser($person)->authorize('update', $user);
        $roleIds = [...array_diff($this->changes->heldRoleIds($user), $payload['remove_role_ids']), ...$payload['add_role_ids']];
        $this->syncRoles->execute($user, $this->roleNames($organisationId, array_values($roleIds)), $organisationId);
    }

    /** @param array<string, mixed> $payload */
    private function changeRolePermissions(string $organisationId, User $person, array $payload): void
    {
        $role = $this->changes->roles($organisationId, [$payload['role_id']])->first() ?? throw new AuthorizationException;
        Gate::forUser($person)->authorize('update', $role);
        $this->saveRole->execute($role, $role->name, $this->changes->permissionsAfter($role, $payload));
    }

    /** @param array<string, mixed> $payload */
    private function shortenRetention(User $person, array $payload, ?string $preparedBy): void
    {
        Gate::forUser($person)->authorize('update', Setting::class);
        $before = $this->settings->activityRetention();
        $after = $this->changes->retentionAfter($payload);
        // All three together, as on the settings page, so a default never fills a value that nobody chose.
        $this->settings->save($after);
        $keys = array_column($payload['retention'], 'key');
        $this->activity->logDurably('settings', 'settings_updated', 'Instance settings updated', $person, [
            'section' => 'general',
            'keys' => $keys,
            'changes' => array_combine($keys, array_map(static fn (string $key): array => ['from' => $before[$key], 'to' => $after[$key]], $keys)),
            'prepared_by' => $preparedBy,
        ]);
    }

    /**
     * @param  list<int>  $roleIds
     * @return list<string>
     */
    private function roleNames(string $organisationId, array $roleIds): array
    {
        return array_values($this->changes->roles($organisationId, $roleIds)->map(static fn (Role $role): string => $role->name)->all());
    }
}
