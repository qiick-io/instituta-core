<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\DeleteUserAction;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Http\Requests\Settings\ProfileDeleteRequest;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Models\User;
use App\Notifications\AccountConfirmationChangedNotification;
use App\Services\ActivityEventLoggerService;
use App\Services\BrowserSessionService;
use App\Services\WebPush\WebPushService;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Profile settings: name, email, username, locale and timezone.
 */
class ProfileController extends Controller
{
    /** Session status that makes the profile page start the personal data download. */
    public const string EXPORT_READY = 'personal-data-export-ready';

    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request, WebPushService $push, BrowserSessionService $browsers): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return Inertia::render('settings/profile', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
            'timezones' => timezone_identifiers_list(),
            'phoneNotifications' => [
                ...$push->settingsFor($user, $request->session()->get(WebPushService::SESSION_KEY)),
                'suggestedLabel' => $browsers->deviceName((string) $request->userAgent()),
            ],
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $attributes = $request->validated();
        // The email changes only inside the request whose identity confirmation the route consumed.
        if ($request->attributes->get(RequireIdentityConfirmationMiddleware::APPROVED_ACTION) !== 'profile.update') {
            unset($attributes['email']);
        }
        $user->fill($attributes);

        $previousEmail = $user->isDirty('email') && $user->hasVerifiedEmail() ? $user->getRawOriginal('email') : null;

        $changedKeys = array_keys($user->getDirty());
        $localeChanged = $user->isDirty('locale');
        $locale = $user->locale;
        $user->save();
        if (is_string($previousEmail)) {
            Notification::route('mail', $previousEmail)->notify(new AccountConfirmationChangedNotification(emailChanged: true));
        }

        if ($changedKeys !== []) {
            app(ActivityEventLoggerService::class)->settingsUpdated($user, $changedKeys);
        }

        $redirect = to_route('profile.edit');

        if ($localeChanged) {
            return $redirect->cookie('locale', $locale, 60 * 24 * 365);
        }

        return $redirect;
    }

    /**
     * Delete the user's profile.
     */
    public function destroy(ProfileDeleteRequest $request, DeleteUserAction $deleteUser): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $deleteUser->execute($user, $user);

        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Inertia::clearHistory();

        return redirect('/');
    }
}
