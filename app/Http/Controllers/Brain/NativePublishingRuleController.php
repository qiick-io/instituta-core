<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Actions\UpdateNativePublishingRuleAction;
use App\Enums\NativePublishingModeEnum;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Http\Requests\Brain\UpdateNativePublishingRuleRequest;
use App\Models\User;
use App\Services\SessionPerimeterService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

final class NativePublishingRuleController extends Controller
{
    public function __invoke(UpdateNativePublishingRuleRequest $request, SessionPerimeterService $sessions, UpdateNativePublishingRuleAction $update): RedirectResponse
    {
        $actor = $request->user('web');
        abort_unless($actor instanceof User, 403);

        $update->execute(
            $sessions->requirePerimeter($request), $actor, $request->string('scope_id')->value(),
            NativePublishingModeEnum::tryFrom($request->string('mode')->value()),
            $request->boolean('four_eyes'), $request->validated('areas'), $request->boolean('source_override'),
            $request->attributes->get(RequireIdentityConfirmationMiddleware::APPROVED_ACTION) === $request->route()?->getName(),
        );
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Publishing rule saved.')]);

        return back();
    }
}
