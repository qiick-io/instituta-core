<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Services\JobsMonitorService;
use Inertia\Inertia;
use Inertia\Response;

/**
 * System → Jobs: pending and failed queue rows for the instance operators.
 */
final class JobsSettingsController extends Controller
{
    public function index(JobsMonitorService $jobs): Response
    {
        $snapshot = $jobs->snapshot();

        return Inertia::render('settings/system/jobs', [
            'pending_count' => $snapshot['pending_count'],
            'failed' => $snapshot['failed'],
            'queueConnection' => (string) config('queue.default'),
        ]);
    }
}
