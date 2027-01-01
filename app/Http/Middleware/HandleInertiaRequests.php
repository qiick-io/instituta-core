<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Setting;
use App\Models\Source;
use App\Models\User;
use App\Services\AgentLessonIndexService;
use App\Services\AgentLessonSettingsService;
use App\Services\AppBuildService;
use App\Services\AppVersionService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\ReviewCountsService;
use App\Services\SessionBootstrapService;
use App\Services\SettingsRepositoryService;
use App\Services\ThemePresetService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;
use Qiick\Access\Passwords\PasswordPolicyService;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $permissionResolver = app(EffectivePermissionResolverService::class);
        $settings = app(SettingsRepositoryService::class);
        $theme = app(ThemePresetService::class)->current();
        $session = app(SessionBootstrapService::class)->forRequest($request);

        return [
            ...parent::share($request),
            'name' => $settings->appName(),
            'appVersion' => app(AppVersionService::class)->current(),
            'appBuild' => app(AppBuildService::class)->current(),
            'auth' => [
                // Never expose the bigint primary key; shared `id` is the public UUID.
                'user' => $user instanceof User
                    ? array_merge($user->makeHidden(['id'])->toArray(), ['id' => $user->public_id])
                    : $user,
                // Only hides UI: the server still checks every request.
                'permissions' => $user instanceof User ? $permissionResolver->permissionsFor($user) : [],
                'roleNames' => $user instanceof User ? $permissionResolver->roleNamesFor($user) : [],
                'isSuperAdmin' => $user instanceof User && $permissionResolver->isSuperAdmin($user),
                'hasLocalPassword' => $user instanceof User && $user->password !== null,
                'canAddSource' => (bool) $user?->can('create', [Source::class, $session->perimeter]),
                'canManageAgentLessons' => app(AgentLessonSettingsService::class)->manageableScopes($session) !== [],
                'canManageSettings' => (bool) $user?->can('update', Setting::class),
            ],
            'locale' => app()->getLocale(),
            'availableLocales' => config('i18n.available_locales', ['en' => 'English']),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            'instituta' => $session->sharedPayload(),
            // Review badge (#255): deferred so full page loads skip the authorization COUNTs
            // until the client asks. Resolve the perimeter at evaluation time so a sticky
            // scoped bootstrap from another user never leaks into the badge.
            'review' => Inertia::defer(fn (): array => app(ReviewCountsService::class)->counts(
                app(SessionBootstrapService::class)->forRequest(request())->perimeter,
            ), rescue: true),
            // The hint under every new-password field and its policy minimum (@qiick/password-input).
            'passwordGuidance' => fn (): string => app(PasswordPolicyService::class)->guidance(SettingsRepositoryService::PASSWORD_POLICY),
            'passwordMinLength' => fn (): int => SettingsRepositoryService::PASSWORD_POLICY->minLength(),
            'instanceSettings' => [
                'reportBugUrl' => $settings->reportBugUrl(),
                'sidebarModules' => $settings->sidebarModules(),
                'isLessonIndexEnabled' => AgentLessonIndexService::isEnabled(),
            ],
            'notifications' => Inertia::defer(function () use ($user): array {
                $actor = request()->user() instanceof User ? request()->user() : $user;

                return [
                    'unread_count' => $actor instanceof User
                        ? $actor->unreadNotifications()->count()
                        : 0,
                    'sound_enabled' => $actor instanceof User
                        ? (bool) $actor->notification_sound_enabled
                        : false,
                    // Distinguishes a newly resolved deferred payload from a
                    // carried partial-reload prop when the counts happen to match.
                    'resolved_at' => now('UTC')->toJSON(),
                ];
            }),
            'projectAppearance' => [
                'themePreset' => $theme['themePreset'],
                'themeCss' => [
                    'light' => $theme['light'],
                    'dark' => $theme['dark'],
                    'brandPrimary' => $theme['brandPrimary'],
                    'brandPrimaryDark' => $theme['brandPrimaryDark'],
                    'brandPrimaryForeground' => $theme['brandPrimaryForeground'],
                    'brandPrimaryDarkForeground' => $theme['brandPrimaryDarkForeground'],
                ],
                ...$settings->brandingUrls(),
            ],
            'flash' => [
                'success' => fn (): mixed => $request->session()->get('success'),
                'error' => fn (): mixed => $request->session()->get('error'),
                'warning' => fn (): mixed => $request->session()->get('warning'),
            ],
        ];
    }
}
