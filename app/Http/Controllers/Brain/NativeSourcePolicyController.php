<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Actions\ManageNativeSourcePolicyAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Brain\DecideNativeSourcePolicyRequest;
use App\Models\User;
use App\Services\SessionPerimeterService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

final class NativeSourcePolicyController extends Controller
{
    public function __invoke(DecideNativeSourcePolicyRequest $request, SessionPerimeterService $sessions, ManageNativeSourcePolicyAction $policy): RedirectResponse
    {
        $person = $request->user('web');
        abort_unless($person instanceof User, 403);
        $policy->decide(
            $person, $sessions->requirePerimeter($request), $request->string('scope_id')->value(),
            $request->string('policy_request_id')->value(), $request->boolean('accepted'), $request->validated('source_name_confirmation'),
        );
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Source policy decision saved.')]);

        return back();
    }
}
