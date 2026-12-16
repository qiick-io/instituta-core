<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Actions\RegisterSourceAction;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Exceptions\DenylistHitException;
use App\Data\SourceFormData;
use App\Http\Requests\Brain\OnboardSourceRequest;
use App\Services\BrainSourcesService;
use App\Services\SessionPerimeterService;
use App\Services\SourceOnboardingService;
use App\Services\SourceScopeService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use InvalidArgumentException;

/** Registers the checked draft and returns to the view that opened onboarding. */
final class OnboardSourceController
{
    public function __invoke(OnboardSourceRequest $request, SessionPerimeterService $sessions, SourceOnboardingService $onboarding, SourceScopeService $scopes, RegisterSourceAction $register): RedirectResponse
    {
        $perimeter = $sessions->requirePerimeter($request);
        $policy = $request->policy();
        $form = SourceFormData::fromValidated($request->validated());
        $destination = $scopes->resolve($perimeter, ScopeTypeEnum::from($request->validated('scope_type')), $request->validated('scope_id'));
        abort_if($destination === null, 403);

        try {
            $checked = $onboarding->validateReview((string) $request->validated('access_receipt'), $perimeter, $policy->actor, $form);
            $form = $onboarding->applyCheckedRef($form, $checked);
            $source = $register->execute($destination, $form, $policy);
        } catch (DenylistHitException|InvalidArgumentException $exception) {
            return back()->withErrors(['name' => $exception->getMessage()]);
        }

        $request->session()->put(BrainSourcesService::FIRST_SYNC_SOURCE_SESSION_KEY, $source->id);

        if ($perimeter->scopeType !== ScopeTypeEnum::Organisation && $perimeter->scopeId !== $destination->scopeId) {
            Inertia::flash('toast', [
                'type' => 'success',
                'message' => __('sources.added_to_destination'),
            ]);
        }

        return to_route(match ($request->validated('return_to')) {
            'explorer' => 'explorer.index',
            'graph' => 'graph',
            'dashboard' => 'dashboard',
            default => 'repositories.index',
        });
    }
}
