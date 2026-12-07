<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Actions\SetSourceTrustAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Brain\UpdateSourceTrustRequest;
use App\Models\Source;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/** Saves a human operator's decision about the source's maximum trust. */
final class SourceTrustController extends Controller
{
    public function __invoke(UpdateSourceTrustRequest $request, Source $source, SetSourceTrustAction $setTrust): RedirectResponse
    {
        $setTrust->execute($source, $request->trustLevel(), $request->confirmation());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Source trust level saved.')]);

        return back();
    }
}
