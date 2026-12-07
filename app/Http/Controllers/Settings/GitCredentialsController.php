<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\CreateGitCredentialAction;
use App\Actions\RevokeGitCredentialAction;
use App\Actions\UpdateGitCredentialAction;
use App\Data\GitCredentialFormData;
use App\Data\TestGitCredentialConnectionData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\StoreGitCredentialRequest;
use App\Http\Requests\Settings\TestGitCredentialRequest;
use App\Http\Requests\Settings\UpdateGitCredentialRequest;
use App\Models\GitCredential;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\User;
use App\Services\GitAllowedHostService;
use App\Services\GitCredentialsService;
use App\Services\PerimeterScopeColumnsService;
use App\Services\SessionPerimeterService;
use App\Services\TestGitCredentialConnectionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Instance → Integrations: organisation Git credentials (#492).
 */
final class GitCredentialsController extends Controller
{
    public function __construct(
        private readonly SessionPerimeterService $sessions,
        private readonly GitCredentialsService $credentials,
        private readonly GitAllowedHostService $hosts,
        private readonly PerimeterScopeColumnsService $scopeColumns,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', GitCredential::class);

        $organisation = $this->organisation($request);

        return Inertia::render('settings/integrations', [
            'canManageGitCredentials' => true,
            'credentials' => $organisation === null ? [] : $this->credentials->listFor($organisation),
            'allowedHosts' => $this->hosts->allowedHosts(),
            'hasOrganisation' => $organisation !== null,
            'canAddSource' => Gate::allows('create', [Source::class, $this->sessions->optionalPerimeter($request)]),
            'integrationsUrl' => route('integrations.index'),
        ]);
    }

    public function store(StoreGitCredentialRequest $request, CreateGitCredentialAction $create): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $organisation = $this->organisation($request);
        abort_if($organisation === null, 403);

        try {
            $credential = $create->execute(
                $organisation,
                GitCredentialFormData::fromValidated($request->validated(), requiresSecret: true),
                $user,
            );
        } catch (InvalidArgumentException $exception) {
            return back()->withErrors(['name' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Git credential saved.')]);

        return $this->afterSave($credential, $request->validated('source_remote_url'));
    }

    public function update(
        UpdateGitCredentialRequest $request,
        GitCredential $gitCredential,
        UpdateGitCredentialAction $update,
    ): RedirectResponse {
        Gate::authorize('update', $gitCredential);

        $user = $request->user();
        abort_unless($user instanceof User, 401);

        try {
            $gitCredential = $update->execute(
                $gitCredential,
                GitCredentialFormData::fromValidated($request->validated(), requiresSecret: false),
                $user,
            );
        } catch (InvalidArgumentException $exception) {
            return back()->withErrors(['name' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Git credential updated.')]);

        return $this->afterSave($gitCredential, $request->validated('source_remote_url'));
    }

    public function destroy(
        Request $request,
        GitCredential $gitCredential,
        RevokeGitCredentialAction $revoke,
    ): RedirectResponse {
        Gate::authorize('delete', $gitCredential);

        $user = $request->user();
        $revoke->execute($gitCredential, $user instanceof User ? $user : null);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Git credential revoked.')]);

        return to_route('integrations.index');
    }

    /**
     * Probe a typed or authorised stored secret without changing the saved credential.
     */
    public function test(
        TestGitCredentialRequest $request,
        TestGitCredentialConnectionService $tester,
        ?GitCredential $gitCredential = null,
    ): JsonResponse {
        $result = $tester->execute(TestGitCredentialConnectionData::fromValidated($request->validated(), $gitCredential));

        return response()->json($result);
    }

    private function organisation(Request $request): ?Organisation
    {
        $perimeter = $this->sessions->optionalPerimeter($request);

        if ($perimeter === null) {
            return null;
        }

        [$organisationId] = $this->scopeColumns->columnsFor($perimeter);

        return is_string($organisationId) ? Organisation::query()->find($organisationId) : null;
    }

    /** Start a draft after saving the credential, with no credential secret in the response. */
    private function afterSave(GitCredential $credential, mixed $remoteUrl): RedirectResponse
    {
        if (! is_string($remoteUrl)) {
            return to_route('integrations.index');
        }

        Inertia::flash('sourceDraft', [
            'remoteUrl' => $remoteUrl,
            'gitCredentialId' => $credential->id,
            'provider' => $credential->host === 'github.com' ? 'github' : 'git',
        ]);

        return to_route('repositories.index');
    }
}
