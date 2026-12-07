<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Actions\RegisterSourceAction;
use App\Brain\Exceptions\DenylistHitException;
use App\Data\SourceFormData;
use App\Http\Requests\Brain\OnboardSourceRequest;
use App\Services\BrainSourcesService;
use App\Services\SessionPerimeterService;
use App\Services\SourceOnboardingService;
use Illuminate\Http\RedirectResponse;
use InvalidArgumentException;

/** Registers the checked draft and returns to the view that opened onboarding. */
final class OnboardSourceController
{
    public function __invoke(OnboardSourceRequest $request, SessionPerimeterService $sessions, SourceOnboardingService $onboarding, RegisterSourceAction $register): RedirectResponse
    {
        $perimeter = $sessions->requirePerimeter($request);
        $policy = $request->policy();
        $form = SourceFormData::fromValidated($request->validated());

        try {
            $onboarding->validateReview((string) $request->validated('access_receipt'), $perimeter, $policy->actor, $form);
            $source = $register->execute($perimeter, $form, $policy);
        } catch (DenylistHitException|InvalidArgumentException $exception) {
            return back()->withErrors(['name' => $exception->getMessage()]);
        }

        $request->session()->put(BrainSourcesService::FIRST_SYNC_SOURCE_SESSION_KEY, $source->id);

        return to_route(match ($request->validated('return_to')) {
            'explorer' => 'explorer.index',
            'graph' => 'graph',
            'dashboard' => 'dashboard',
            default => 'repositories.index',
        });
    }
}
