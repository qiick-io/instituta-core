<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Actions\ExportClientCompanyAction;
use App\Brain\Enums\VisibilityEnum;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\OffboardingRequest;
use App\Models\User;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use App\Services\BrainClientsService;
use App\Services\ClientExportService;
use App\Services\ClientExportStorageService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Agency portal: export a client subtree and download the resulting archive.
 */
final class ClientExportController extends Controller
{
    public function __construct(
        private readonly ClientExportService $exports,
    ) {}

    public function store(
        Request $request,
        Company $company,
        ExportClientCompanyAction $action,
    ): RedirectResponse {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        try {
            $result = $action->execute($user, $company);
        } catch (InvalidArgumentException $exception) {
            abort(422, $exception->getMessage());
        }
        $itemCount = (int) ($result['manifest']['counts']['items'] ?? 0);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => trans_choice('Client export ready (:count item).|Client export ready (:count items).', $itemCount, ['count' => $itemCount]),
        ]);

        return to_route('clients.index', [
            'exported' => $result['request']->id,
        ]);
    }

    public function download(
        Request $request,
        Company $company,
        OffboardingRequest $offboarding,
        ClientExportStorageService $storage,
    ): BinaryFileResponse {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        Gate::authorize('view', $company);

        $perimeter = app(BrainClientsService::class)->ownerPerimeter($user, $company->organisation_id);
        abort_unless($perimeter !== null && app(BrainPerimeterQueryService::class)->allowsLocation(
            $perimeter, BrainResourceRegistryService::EXPORT, null, '', VisibilityEnum::Restricted,
        ), 404);

        if ($offboarding->company_id !== $company->id) {
            abort(404);
        }

        $exportPath = $offboarding->export_path;

        if (! is_string($exportPath) || $exportPath === '' || ! $storage->hasIndex($exportPath)) {
            abort(404);
        }

        try {
            $zipPath = $this->exports->zipExportDirectory($offboarding, $company->slug);
        } catch (InvalidArgumentException $exception) {
            abort(422, $exception->getMessage());
        }

        return response()
            ->download($zipPath, $company->slug.'-export.zip', ['Cache-Control' => 'private, no-store'])
            ->deleteFileAfterSend(true);
    }
}
