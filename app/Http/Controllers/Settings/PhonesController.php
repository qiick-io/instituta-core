<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\EndWebPushSubscriptionsAction;
use App\Actions\RegisterWebPushSubscriptionAction;
use App\Enums\WebPushEndReasonEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\StorePhoneRequest;
use App\Jobs\SendWebPushJob;
use App\Models\User;
use App\Models\WebPushSubscription;
use App\Services\WebPush\WebPushService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Settings → Profile → Notifications: the phones that receive a person's notifications. */
final class PhonesController extends Controller
{
    /** The route asks for a passkey, or the password and an authenticator code. */
    public function store(StorePhoneRequest $request, WebPushService $push, RegisterWebPushSubscriptionAction $register): RedirectResponse
    {
        abort_unless($push->isAvailable(), 404);

        $phone = $register->execute($this->person($request), $request->subscription());
        $request->session()->put(WebPushService::SESSION_KEY, $phone->id);
        SendWebPushJob::dispatch($phone->id);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('This phone is registered. A test notification is on its way.')]);

        return to_route('profile.edit');
    }

    public function destroy(Request $request, string $phone, EndWebPushSubscriptionsAction $end): RedirectResponse
    {
        abort_if($end->execute($this->person($request), WebPushEndReasonEnum::Removed, $phone) === 0, 404);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('The phone no longer gets notifications.')]);

        return to_route('profile.edit');
    }

    public function test(Request $request, string $phone, WebPushService $push): RedirectResponse
    {
        abort_unless($push->isAvailable() && WebPushSubscription::query()->whereKey($phone)->where('user_id', $this->person($request)->id)->exists(), 404);
        SendWebPushJob::dispatch($phone);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('A test notification is on its way.')]);

        return to_route('profile.edit');
    }

    /** Tells a browser whether its subscription still belongs to the signed-in person. It never registers one. */
    public function current(Request $request): JsonResponse
    {
        $request->validate(['endpoint' => ['required', 'string', 'max:2048']]);
        $phoneId = WebPushSubscription::query()->where('user_id', $this->person($request)->id)
            ->where('endpoint_hash', WebPushService::endpointHash($request->string('endpoint')->toString()))->value('id');

        if ($phoneId !== null) {
            $request->session()->put(WebPushService::SESSION_KEY, $phoneId);
        }

        return response()->json(['is_registered' => $phoneId !== null]);
    }

    private function person(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
