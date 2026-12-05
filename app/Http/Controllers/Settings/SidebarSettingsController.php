<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Instance → Sidebar: module order and pinning are not configurable yet.
 */
final class SidebarSettingsController extends Controller
{
    public function edit(): Response
    {
        return Inertia::render('settings/instance/sidebar');
    }
}
