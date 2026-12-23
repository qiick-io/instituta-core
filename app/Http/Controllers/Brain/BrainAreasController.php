<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Actions\SaveBrainAreaAction;
use App\Exceptions\ContractException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Brain\SaveBrainAreaRequest;
use App\Models\User;
use App\Services\GroupBrainScopesService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/** Creates and renames areas from the dashboard. The key of an area never changes. */
final class BrainAreasController extends Controller
{
    public function __construct(
        private readonly SaveBrainAreaAction $save,
        private readonly GroupBrainScopesService $scopes,
    ) {}

    public function store(SaveBrainAreaRequest $request): RedirectResponse
    {
        return $this->save($request, isNew: true);
    }

    public function update(SaveBrainAreaRequest $request): RedirectResponse
    {
        return $this->save($request, isNew: false);
    }

    private function save(SaveBrainAreaRequest $request, bool $isNew): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        try {
            $this->save->execute($user, $request->organisationId(), $request->string('key')->toString(), $request->string('name')->toString(), $isNew, $this->scopes->areasFor($user));
        } catch (ContractException) {
            throw ValidationException::withMessages(['name' => $isNew ? __('An area with this key already exists.') : __('This area no longer exists.')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $isNew ? __('Area created.') : __('Area renamed.')]);

        return back();
    }
}
