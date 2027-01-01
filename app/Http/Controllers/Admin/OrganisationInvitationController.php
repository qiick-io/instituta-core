<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\InviteOrganisationMemberAction;
use App\Actions\ResendOrganisationInvitationAction;
use App\Actions\RevokeOrganisationInvitationAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreOrganisationInvitationRequest;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\User;
use App\Services\OrganisationInvitationReadService;
use App\Services\SessionPerimeterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Organisation invitations: list pending, create, resend and revoke.
 */
final class OrganisationInvitationController extends Controller
{
    public function index(Request $request, SessionPerimeterService $sessionPerimeters, OrganisationInvitationReadService $reads): Response|JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        abort_unless($actor->can('viewAny', User::class), 403);

        $organisation = $this->actorOrganisation($actor, $sessionPerimeters);

        if ($request->expectsJson()) {
            abort_unless($actor->can('create', User::class), 403);
            $options = $request->validate(['options' => ['required', 'in:company,product'], 'search' => ['nullable', 'string', 'max:150']]);

            return response()->json($reads->options($organisation, $options['options'], trim($options['search'] ?? '')));
        }

        $page = $reads->pending($organisation);
        $invitations = $page->getCollection()->map(fn (OrganisationInvitation $invitation): array => [
            'id' => $invitation->public_id,
            'email' => $invitation->email,
            'roles' => $invitation->roles,
            'company_name' => $invitation->company?->name,
            'product_name' => $invitation->product?->name,
            'expires_at' => $invitation->expires_at->toIso8601String(),
            'is_expired' => $invitation->isExpired(),
        ])->values();

        return Inertia::render('admin/invitations/index', [
            'organisation' => [
                'id' => $organisation->id,
                'name' => $organisation->name,
            ],
            'invitations' => $invitations,
            'roles' => StoreUserRequest::assignableRoleOptionsFor($actor),
            'pagination' => ['previous' => $page->previousPageUrl(), 'next' => $page->nextPageUrl()],
            'can' => [
                'create' => $actor->can('create', User::class),
            ],
        ]);
    }

    public function store(
        StoreOrganisationInvitationRequest $request,
        InviteOrganisationMemberAction $inviteOrganisationMemberAction,
        SessionPerimeterService $sessionPerimeters,
    ): RedirectResponse {
        /** @var User $actor */
        $actor = $request->user();
        $organisation = $this->actorOrganisation($actor, $sessionPerimeters);

        $inviteOrganisationMemberAction->execute(
            $organisation,
            (string) $request->validated('email'),
            $request->roles(),
            $actor,
            $request->company(),
            $request->product(),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Invitation sent.')]);

        return to_route('invitations.index');
    }

    public function update(
        Request $request,
        OrganisationInvitation $invitation,
        ResendOrganisationInvitationAction $resendOrganisationInvitationAction,
        SessionPerimeterService $sessionPerimeters,
    ): RedirectResponse {
        /** @var User $actor */
        $actor = $request->user();
        abort_unless($actor->can('create', User::class), 403);

        $organisation = $this->actorOrganisation($actor, $sessionPerimeters);
        abort_unless($invitation->organisation_id === $organisation->getKey(), 404);

        $resendOrganisationInvitationAction->execute($organisation, $invitation, $actor);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Invitation resent.')]);

        return to_route('invitations.index');
    }

    public function destroy(
        Request $request,
        OrganisationInvitation $invitation,
        RevokeOrganisationInvitationAction $revokeOrganisationInvitationAction,
        SessionPerimeterService $sessionPerimeters,
    ): RedirectResponse {
        /** @var User $actor */
        $actor = $request->user();
        abort_unless($actor->can('create', User::class), 403);

        $organisation = $this->actorOrganisation($actor, $sessionPerimeters);
        abort_unless($invitation->organisation_id === $organisation->getKey(), 404);

        $revokeOrganisationInvitationAction->execute($organisation, $invitation, $actor);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Invitation revoked.')]);

        return to_route('invitations.index');
    }

    private function actorOrganisation(User $actor, SessionPerimeterService $sessionPerimeters): Organisation
    {
        $principal = $sessionPerimeters->personPrincipal($actor);
        $organisation = $principal?->organisation;

        abort_if($organisation === null, 403);

        return $organisation;
    }
}
