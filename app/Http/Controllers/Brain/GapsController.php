<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Actions\DecideGapReportAction;
use App\Actions\DismissGapsAction;
use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Database\ReviewMySqlConnection;
use App\Exceptions\ContractException;
use App\Exceptions\McpDatabaseTimeoutException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Brain\BulkDismissGapsRequest;
use App\Http\Requests\Brain\IndexBrainGapsRequest;
use App\Models\User;
use App\Services\GapReportQueryService;
use App\Services\SessionPerimeterService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Inertia\Inertia;
use Inertia\Response;
use PDOException;

/**
 * The owners' list of gap reports (#229): read them, turn one into a proposal (the propose
 * drawer, which links it) or dismiss it. Members and guests see that the list is for owners.
 */
final class GapsController extends Controller
{
    public function __construct(
        private readonly SessionPerimeterService $sessions,
        private readonly GapReportQueryService $gapReports,
        private readonly DecideGapReportAction $decide,
        private readonly DismissGapsAction $dismissGaps,
    ) {}

    public function index(IndexBrainGapsRequest $request): Response
    {
        $perimeter = $this->sessions->optionalPerimeter($request);
        $isOwner = $perimeter !== null && $perimeter->role === RoleEnum::Owner;
        $status = $request->statusFilter();
        // The badge and notifications reload independently. Only read the list when Inertia asks for it.
        $loadPage = fn () => $isOwner ? $this->loadPage($request, $perimeter) : null;

        return Inertia::render('brain/gaps', [
            'gaps' => fn () => $loadPage()?->items() ?? [],
            'pagination' => function () use ($loadPage): array {
                $page = $loadPage();

                return ['previous' => $page?->previousPageUrl(), 'next' => $page?->nextPageUrl()];
            },
            'hasGapLoadError' => fn (): bool => $isOwner && $loadPage() === null,
            'hasPerimeter' => $perimeter !== null,
            'isOwner' => $isOwner,
            'statusFilter' => $status->value,
        ]);
    }

    /**
     * Memoize both success and interruption for the three props that use the list.
     *
     * @return Paginator<int, covariant array<string, mixed>>|null
     */
    private function loadPage(IndexBrainGapsRequest $request, PerimeterData $perimeter): ?Paginator
    {
        return once(function () use ($request, $perimeter) {
            try {
                return $this->gapReports->listForUi($perimeter, $request->statusFilter(), $request->string('search')->trim()->substr(0, 200)->toString());
            } catch (PDOException $exception) {
                if (! McpDatabaseTimeoutException::isDatabaseTimeout($exception)
                    && ($exception->errorInfo[1] ?? null) !== ReviewMySqlConnection::LOST_CONNECTION_DURING_QUERY) {
                    throw $exception;
                }

                report($exception);

                return null;
            }
        });
    }

    /**
     * Dismisses a report; converting happens when the proposal it opened is stored.
     */
    public function destroy(Request $request, string $gap): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $perimeter = $this->sessions->requirePerimeter($request);
        abort_unless($perimeter->role === RoleEnum::Owner, 403);

        $gapReport = $this->gapReports->findInPerimeter($perimeter, $gap);
        abort_if($gapReport === null, 404);

        try {
            $this->decide->execute($gapReport, $user);
        } catch (ContractException $exception) {
            return back()->withErrors(['gap' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Gap dismissed.')]);

        return redirect()->route('review.gaps.index');
    }

    /**
     * Dismisses the selected open reports of the current Gaps page.
     */
    public function bulkDismiss(BulkDismissGapsRequest $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $perimeter = $this->sessions->requirePerimeter($request);
        abort_unless($perimeter->role === RoleEnum::Owner, 403);

        try {
            $this->dismissGaps->execute($perimeter, $user, $request->gapIds());
        } catch (ContractException $exception) {
            return back()->withErrors(['gap' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Gaps dismissed.')]);

        return redirect()->route('review.gaps.index');
    }
}
