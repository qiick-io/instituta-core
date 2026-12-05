<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Instance → Integrations: outgoing connections (webhooks, Slack) have no UI yet.
 */
final class IntegrationsSettingsController extends Controller
{
    public function edit(): Response
    {
        return Inertia::render('settings/instance/integrations');
    }
}
