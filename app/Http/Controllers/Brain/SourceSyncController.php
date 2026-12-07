<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Actions\QueueSourceSyncAction;
use App\Http\Controllers\Controller;
use App\Models\Source;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * "Sync now" on the Sources page (#201): queues a sync, like `instituta:sync --queue`.
 */
final class SourceSyncController extends Controller
{
    public function __invoke(Source $source, QueueSourceSyncAction $queueSync): RedirectResponse
    {
        Gate::authorize('sync', $source);

        $queueSync->execute($source);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Sync requested.')]);

        return to_route('repositories.index');
    }
}
