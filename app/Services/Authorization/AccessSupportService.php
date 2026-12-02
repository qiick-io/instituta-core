<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Enums\RoleEnum;
use App\Models\User;
use App\Services\SettingsRepositoryService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Laravel\Fortify\Features;
use Qiick\Access\Contracts\ActiveUsersContract;
use Qiick\Access\Contracts\AuthorizationResponderContract;
use Qiick\Access\Contracts\RoleCatalogContract;
use Qiick\Access\Contracts\TwoFactorPolicyContract;
use Qiick\Access\Contracts\TwoFactorResponderContract;
use Symfony\Component\HttpFoundation\Response;

/** Supplies Instituta's account and HTTP conventions to the shared access package. */
final readonly class AccessSupportService implements ActiveUsersContract, AuthorizationResponderContract, RoleCatalogContract, TwoFactorPolicyContract, TwoFactorResponderContract
{
    public function __construct(private SettingsRepositoryService $settings) {}

    /** @return Builder<Model> */
    public function query(): Builder
    {
        /** @var Builder<Model> $users */
        $users = User::query()->where('is_active', true);

        return $users;
    }

    public function superAdminRoleName(): string
    {
        return RoleEnum::SuperAdmin->value;
    }

    public function isRequired(Authenticatable $user): bool
    {
        return $user instanceof User && $this->settings->isTwoFactorRequired();
    }

    public function hasUsableFactor(Authenticatable $user): bool
    {
        return $user instanceof User && ($user->hasEnabledTwoFactorAuthentication()
            || (Features::canManagePasskeys() && $user->hasPasskeysEnabled()));
    }

    public function isAnyMethodEnabled(): bool
    {
        return Features::canManageTwoFactorAuthentication() || Features::canManagePasskeys();
    }

    public function enrol(Request $request): Response
    {
        if ($request->isMethod('GET') && ! $request->expectsJson()) {
            redirect()->setIntendedUrl($request->fullUrl());
        }

        return redirect()->route('security.edit');
    }

    public function unavailable(): Response
    {
        abort(403);
    }

    public function forbidden(Request $request, string $permission): Response
    {
        abort(403);
    }
}
