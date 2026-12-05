<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Inertia\Inertia;
use Inertia\Response;

/**
 * AI → Tools: write-tool and approval settings are not configurable in the UI yet.
 */
final class AiToolsSettingsController extends Controller
{
    public function edit(): Response
    {
        return Inertia::render('settings/ai/tools');
    }
}
