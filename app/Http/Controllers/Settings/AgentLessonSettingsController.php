<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\UpdateAgentLessonSettingsAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateAgentLessonSettingsRequest;
use App\Models\Company;
use App\Models\Product;
use App\Models\User;
use App\Services\AgentLessonDraftIntakeService;
use App\Services\AgentLessonSettingsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** The lesson switches of one product: capture, recall, automatic drafts and their daily limit. */
final class AgentLessonSettingsController extends Controller
{
    public function edit(Product $product, AgentLessonSettingsService $settings): Response
    {
        Gate::authorize('manageAgentLessons', $product);
        $company = Company::query()->findOrFail($product->company_id);
        $current = $settings->forProduct($company->organisation_id, $product->id);

        return Inertia::render('settings/agent-lessons', [
            'product' => ['id' => $product->id, 'name' => $product->name],
            'settings' => [
                'is_capture_enabled' => $current->isCaptureEnabled,
                'is_recall_enabled' => $current->isRecallEnabled,
                'signals' => $current->signals,
                'daily_draft_limit' => $current->dailyDraftLimit,
            ],
            'maximumDailyDrafts' => AgentLessonDraftIntakeService::MAX_DAILY_PER_ORGANISATION,
        ]);
    }

    public function update(UpdateAgentLessonSettingsRequest $request, Product $product, UpdateAgentLessonSettingsAction $update): RedirectResponse
    {
        $actor = $request->user('web');
        abort_unless($actor instanceof User, 403);
        $update->execute($product, $request->settings(), $actor);

        return to_route('agent-lessons.edit', $product);
    }
}
