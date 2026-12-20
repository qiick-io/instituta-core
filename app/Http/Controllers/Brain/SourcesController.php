<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Actions\RegisterSourceAction;
use App\Actions\RemoveSourceAction;
use App\Actions\UpdateSourceAction;
use App\Brain\Exceptions\DenylistHitException;
use App\Data\SourceFormData;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Http\Requests\Brain\StoreSourceRequest;
use App\Http\Requests\Brain\UpdateSourceRequest;
use App\Models\GitCredential;
use App\Models\Source;
use App\Models\User;
use App\Services\BrainSourcesService;
use App\Services\GitAllowedHostService;
use App\Services\SessionPerimeterService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Sources of the session perimeter: everyone in it reads the list, owners add, edit and remove
 * sources (#201) through the same registry and denylist as `instituta:source:add`.
 */
final class SourcesController extends Controller
{
    public function __construct(
        private readonly SessionPerimeterService $sessions,
        private readonly BrainSourcesService $sources,
        private readonly GitAllowedHostService $gitHosts,
    ) {}

    public function index(Request $request): Response
    {
        $perimeter = $this->sessions->optionalPerimeter($request);
        $creation = $this->sources->creationOptions($perimeter);
        $canManageConnections = Gate::allows('viewAny', GitCredential::class);
        $isConnectionsTab = $request->query('tab') === 'connections';
        abort_if($isConnectionsTab && ! $canManageConnections, 403);

        return Inertia::render('brain/sources', [
            'sources' => $perimeter === null ? [] : $this->sources->list(
                $perimeter,
                Gate::allows('manageTrustInPerimeter', [Source::class, $perimeter]),
                Gate::allows('managePersonalDataInPerimeter', [Source::class, $perimeter]),
            ),
            'hasPerimeter' => $perimeter !== null,
            'canManage' => $creation !== null,
            'sourceCreation' => $creation,
            'gitCredentials' => $creation['gitCredentials'] ?? [],
            'canManageGitCredentials' => $canManageConnections,
            'connections' => $isConnectionsTab && $perimeter !== null ? $this->sources->connections($perimeter) : [],
            'activeTab' => $isConnectionsTab ? 'connections' : 'sources',
            'firstSync' => fn () => $this->sources->firstSync($perimeter, $request->session()->get(BrainSourcesService::FIRST_SYNC_SOURCE_SESSION_KEY)),
            'allowedHosts' => $this->gitHosts->allowedHosts(),
        ]);
    }

    public function store(StoreSourceRequest $request, RegisterSourceAction $registerSource): RedirectResponse
    {
        $perimeter = $this->sessions->requirePerimeter($request);
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        try {
            $source = $registerSource->execute($perimeter, SourceFormData::fromValidated($request->validated()), actor: $actor);
        } catch (DenylistHitException|InvalidArgumentException $exception) {
            return back()->withErrors(['name' => $exception->getMessage()]);
        }

        $request->session()->put(BrainSourcesService::FIRST_SYNC_SOURCE_SESSION_KEY, $source->id);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Source added. Its first sync was queued.')]);

        return to_route(match ($request->validated('return_to')) {
            'explorer' => 'explorer.index',
            'graph' => 'graph',
            default => 'repositories.index',
        });
    }

    public function update(UpdateSourceRequest $request, Source $source, UpdateSourceAction $updateSource): RedirectResponse
    {
        try {
            $actor = $request->user();
            $updateSource->execute(
                $source,
                SourceFormData::fromValidated($request->validated()),
                $actor instanceof User ? $actor : null,
                $request->attributes->get(RequireIdentityConfirmationMiddleware::APPROVED_ACTION) === $request->route()?->getName(),
            );
        } catch (DenylistHitException|InvalidArgumentException $exception) {
            return back()->withErrors(['name' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Source updated.')]);

        return to_route('repositories.index');
    }

    public function destroy(Request $request, Source $source, RemoveSourceAction $removeSource): RedirectResponse
    {
        Gate::authorize('delete', $source);

        $actor = $request->user();
        $removeSource->execute($source, $actor instanceof User ? $actor : null);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Source removed.')]);

        return to_route('repositories.index');
    }
}
