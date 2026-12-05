<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Instance → Mail: SMTP and sender are env-configured; no UI form yet.
 */
final class MailSettingsController extends Controller
{
    public function edit(): Response
    {
        return Inertia::render('settings/mail');
    }
}
