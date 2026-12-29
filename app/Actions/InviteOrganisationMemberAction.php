<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Company;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\User;
use App\Notifications\OrganisationInvitationNotification;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Qiick\Access\ExclusiveSuperAdmin;

/**
 * Create (or replace) a pending invitation and email the single-use accept link.
 *
 * Side effects: sends {@see OrganisationInvitationNotification} synchronously; activity log.
 * With `$shouldSendAfterCommit` the email waits for the caller's transaction, so a rolled back or
 * retried one never mails a dead link and no lock waits for the mail server. A failed email is
 * reported and the invitation stays open, to be sent again from the invitations page.
 * The plain token never leaves this action except inside the notification URL, and is never
 * persisted in a queue payload.
 */
final class InviteOrganisationMemberAction
{
    public function __construct(private readonly ExclusiveSuperAdmin $exclusiveSuperAdmin) {}

    /**
     * @param  list<string>  $roles
     */
    public function execute(
        Organisation $organisation,
        string $email,
        array $roles,
        User $invitedBy,
        ?Company $company = null,
        ?Product $product = null,
        bool $shouldSendAfterCommit = false,
    ): OrganisationInvitation {
        if ($this->exclusiveSuperAdmin->breaks($roles)) {
            throw ValidationException::withMessages(['roles' => __('Select super-admin on its own.')]);
        }

        $normalizedEmail = Str::lower(trim($email));

        return DB::transaction(function () use ($organisation, $normalizedEmail, $roles, $invitedBy, $company, $product, $shouldSendAfterCommit): OrganisationInvitation {
            $this->assertScopeBelongsToOrganisation($organisation, $company, $product);

            // Former members (deactivated principals) may be invited back (R8).
            $existingMember = Principal::query()
                ->where('organisation_id', $organisation->getKey())
                ->active()
                ->whereHas('user', fn ($query) => $query->where('email', $normalizedEmail))
                ->exists();

            if ($existingMember) {
                throw ValidationException::withMessages([
                    'email' => __('That person is already a member of this organisation.'),
                ]);
            }

            OrganisationInvitation::query()
                ->where('organisation_id', $organisation->getKey())
                ->where('email', $normalizedEmail)
                ->whereNull('accepted_at')
                ->delete();

            $plainToken = Str::random(40);
            $ttlDays = (int) config('instituta.invitations.ttl_days', 7);

            $invitation = OrganisationInvitation::query()->create([
                'organisation_id' => $organisation->getKey(),
                'email' => $normalizedEmail,
                'roles' => $roles,
                'company_id' => $company?->getKey(),
                'product_id' => $product?->getKey(),
                'token_hash' => hash('sha256', $plainToken),
                'invited_by_user_id' => $invitedBy->getKey(),
                'expires_at' => Date::now('UTC')->addDays($ttlDays),
            ]);

            $acceptUrl = route('invitations.accept', ['token' => $plainToken]);

            $send = static fn () => Notification::route('mail', $normalizedEmail)
                ->notify(new OrganisationInvitationNotification(
                    $organisation,
                    $acceptUrl,
                    $invitedBy->locale,
                ));

            if ($shouldSendAfterCommit) {
                DB::afterCommit(static fn () => rescue($send));
            } else {
                $send();
            }

            activity()
                ->performedOn($organisation)
                ->causedBy($invitedBy)
                ->useLog('auth')
                ->event('organisation_invitation_created')
                ->withProperties([
                    'organisation_id' => $organisation->getKey(),
                    'public_id' => $invitation->public_id,
                    'roles' => $roles,
                    'company_id' => $company?->getKey(),
                    'product_id' => $product?->getKey(),
                ])
                ->log('Organisation invitation created');

            return $invitation;
        });
    }

    private function assertScopeBelongsToOrganisation(
        Organisation $organisation,
        ?Company $company,
        ?Product $product,
    ): void {
        if ($company !== null && $product !== null) {
            throw ValidationException::withMessages([
                'company_id' => __('Choose a company or a product, not both.'),
            ]);
        }

        if ($company !== null && $company->organisation_id !== $organisation->getKey()) {
            throw ValidationException::withMessages([
                'company_id' => __('The selected company is invalid.'),
            ]);
        }

        if ($product !== null && $product->company?->organisation_id !== $organisation->getKey()) {
            throw ValidationException::withMessages([
                'product_id' => __('The selected product is invalid.'),
            ]);
        }
    }
}
