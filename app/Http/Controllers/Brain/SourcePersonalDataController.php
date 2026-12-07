<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Actions\SetSourcePersonalDataAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Brain\UpdateSourcePersonalDataRequest;
use App\Models\Source;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

final class SourcePersonalDataController extends Controller
{
    public function __invoke(UpdateSourcePersonalDataRequest $request, Source $source, SetSourcePersonalDataAction $action): RedirectResponse
    {
        $action->execute($source, $request->confirmation());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Source personal data setting saved.')]);

        return back();
    }
}
