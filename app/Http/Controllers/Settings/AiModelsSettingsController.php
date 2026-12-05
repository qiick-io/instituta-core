<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Services\Ai\AiProviderStatusService;
use Inertia\Inertia;
use Inertia\Response;

/**
 * AI → Models: assistant provider and model status from the configured AI stack.
 */
final class AiModelsSettingsController extends Controller
{
    public function edit(AiProviderStatusService $providers): Response
    {
        $status = $providers->status();

        return Inertia::render('settings/ai/models', [
            'assistant' => [
                'enabled' => $status['enabled'],
                'provider' => $status['provider'],
                'online' => $status['online'],
                'model' => $status['model'],
                'contextWindow' => $status['context_window'],
            ],
        ]);
    }
}
