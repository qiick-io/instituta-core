<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\UpdateAiAssistantSettingAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateAiAssistantSettingRequest;
use App\Models\User;
use App\Services\Ai\AiProviderStatusService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * AI → Models: the assistant switch, and provider and model status from the configured AI stack.
 */
final class AiModelsSettingsController extends Controller
{
    public function edit(AiProviderStatusService $providers): Response
    {
        $status = $providers->status();

        return Inertia::render('settings/models', [
            'assistant' => [
                'enabled' => $status['enabled'],
                'provider' => $status['provider'],
                'online' => $status['online'],
                'model' => $status['model'],
                'contextWindow' => $status['context_window'],
            ],
        ]);
    }

    public function update(UpdateAiAssistantSettingRequest $request, UpdateAiAssistantSettingAction $action): RedirectResponse
    {
        $administrator = $request->user();
        abort_unless($administrator instanceof User, 403);
        $action->execute($request->boolean('is_enabled'), $administrator);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Settings saved.')]);

        return to_route('ai-settings.models.edit');
    }
}
