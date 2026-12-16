<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProposeBrainChangeAction;
use App\Actions\UpdateProposalStatusAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Data\ProposeBrainChangeData;
use App\Data\UpdateProposalStatusData;
use App\Enums\ProposalMaterialisationStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\SourceAdapterEnum;
use App\Enums\SourceProviderEnum;
use App\Models\Organisation;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Services\BrainRequestScopeService;
use App\Services\SourceRegistryService;
use App\Services\SourceSyncService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/database.php';

const FIRST_IMPORT_DOCUMENTS = 2_000;
const SEARCH_WAIT_SECONDS = 12;

function agencyMilliseconds(): int
{
    return (int) (microtime(true) * 1000);
}

/** @return list<string> Exact file markers that search must return. */
function agencyDocuments(string $folder, string $marker, int $count): array
{
    $paths = [];

    for ($position = 0; $position < $count; $position++) {
        $word = $marker.'doc'.$position;
        $path = $word.'.md';
        $topic = ['release checklist', 'design review', 'database restore', 'incident handoff'][$position % 4];
        $body = "# $word\n\n## Overview\n\nThe Harbor agency records this $topic for project $position.\n\n## Verification\n\nCheck the staging evidence and record any open decisions before sign-off.\n";

        if (file_put_contents($folder.'/'.$path, $body) !== strlen($body)) {
            throw new RuntimeException('Could not write an invented source document.');
        }

        $paths[] = $path;
    }

    return $paths;
}

/** @param list<string> $paths */
function agencySearchable(string $origin, string $key, string $scope, string $source, array $paths): int
{
    $deadline = microtime(true) + SEARCH_WAIT_SECONDS;
    $pending = array_fill_keys($paths, true);
    $retries = 0;

    while ($pending !== [] && microtime(true) < $deadline) {
        foreach (array_keys($pending) as $path) {
            try {
                $response = Http::acceptJson()->withToken($key)->withoutRedirecting()->timeout(4)
                    ->get($origin.'/api/v1/search', ['q' => pathinfo($path, PATHINFO_FILENAME), 'scope' => $scope, 'mode' => 'keyword']);
                $hits = $response->successful() ? $response->json('results', []) : [];
            } catch (ConnectionException) {
                $hits = [];
            }

            $retries++;
            foreach ($hits as $hit) {
                if (($hit['citation']['source'] ?? null) === $source && basename((string) ($hit['citation']['path'] ?? '')) === $path) {
                    unset($pending[$path]);

                    break;
                }
            }
        }

        if ($pending !== []) {
            usleep(200_000);
        }
    }

    if ($pending !== []) {
        throw new RuntimeException('Search never returned '.implode(', ', array_keys($pending)).'.');
    }

    return $retries;
}

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
restore_exception_handler();
$database = performanceDatabase();
$input = json_decode((string) stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$operation = $input['operation'];
$startedAtMs = agencyMilliseconds();

try {
    if ($operation === 'counters') {
        $rows = $database->select("SHOW GLOBAL STATUS WHERE Variable_name IN ('Innodb_row_lock_waits', 'Innodb_row_lock_time')");
        $deadlocks = $database->selectOne("SELECT `COUNT` AS deadlocks, STATUS AS status FROM information_schema.INNODB_METRICS WHERE NAME = 'lock_deadlocks'");
        if ($deadlocks === null || $deadlocks->status !== 'enabled') {
            throw new RuntimeException('MySQL did not enable the InnoDB deadlock counter.');
        }

        echo json_encode([...array_column($rows, 'Value', 'Variable_name'), 'Innodb_deadlocks' => $deadlocks->deadlocks], JSON_THROW_ON_ERROR).PHP_EOL;

        exit;
    }

    $origin = $input['origin'];
    $folder = realpath($input['folder']);
    $runId = $input['runId'];

    if (! preg_match('/\Ahttp:\/\/127\.0\.0\.1:[0-9]+\z/', $origin) || $folder === false
        || ! str_starts_with(basename($folder), 'instituta-perf-agency-') || ! preg_match('/\A[0-9a-f]{8}\z/', $runId)) {
        throw new RuntimeException('Use the private agency fixture folder and loopback HTTP server.');
    }

    $organisation = Organisation::query()->where('slug', 'perf-harbor-0')->sole();
    if ($organisation->id !== $input['scope']) {
        throw new RuntimeException('Use the fixture organisation owner credential for freshness probes.');
    }

    $sequence = (int) $input['sequence'];
    $nativeMarker = 'agencynative'.$runId.'entry'.$sequence;
    $paths = [];
    $documentCount = 0;
    $sourceId = null;

    if ($operation === 'prepare') {
        agencyDocuments($folder.'/first', 'agencyfirst'.$runId, FIRST_IMPORT_DOCUMENTS);
        foreach (['author', 'reviewer'] as $staffRole) {
            $staff = User::query()->create([
                'first_name' => ucfirst($staffRole), 'email' => "agency-$runId-$staffRole@harbor.invalid",
            ]);
            app(GrantOrganisationAccessAction::class)->execute($staff, $organisation, RoleEnum::Owner);
        }
    } elseif (in_array($operation, ['propose', 'publish'], true)) {
        // Use the web guard with a different staff principal at submission and review.
        $staffRole = $operation === 'propose' ? 'author' : 'reviewer';
        $actor = User::query()->where('email', "agency-$runId-$staffRole@harbor.invalid")->sole();
        $principal = $actor->principals()->where('organisation_id', $organisation->id)->sole();
        $perimeter = app(BrainRequestScopeService::class)->forScope($principal, ScopeTypeEnum::Organisation, $organisation->id)
            ?? throw new RuntimeException('The staff fixture has no organisation grant.');
        auth('web')->setUser($actor);

        if ($operation === 'propose') {
            $details = $sequence === 0
                ? 'Check that the revised keyboard navigation drawer retains focus on return from the deployment preview.'
                : 'Record the backup inventory, staging restore time, and the accountable owner of the release rollback decision.';
            $proposal = app(ProposeBrainChangeAction::class)->execute($perimeter, null, ProposeBrainChangeData::fromInput([
                'action' => 'create', 'target' => 'native', 'title' => $nativeMarker, 'path' => 'notes/'.$nativeMarker.'.md',
                'body' => "# $nativeMarker\n\n$details\n",
            ]), 'web', $actor);

            if ($proposal->status !== ProposalStatusEnum::Open) {
                throw new RuntimeException('The native proposal should wait for review.');
            }
        } else {
            $proposal = Proposal::query()->where('organisation_id', $organisation->id)->where('title', $nativeMarker)->sole();
            $accepted = app(UpdateProposalStatusAction::class)->execute($perimeter, $proposal, new UpdateProposalStatusData(ProposalStatusEnum::Accepted), $actor);
            if ($accepted->materialisation_status !== ProposalMaterialisationStatusEnum::Applied || $accepted->source_id === null) {
                throw new RuntimeException('The reviewed proposal did not publish.');
            }

            $sourceId = $accepted->source_id;
            $paths = [basename($accepted->path)];
            $documentCount = 1;
        }
    } elseif (in_array($operation, ['sync', 'import', 'first-import'], true)) {
        $isFirstImport = $operation === 'first-import';
        $sourceFolder = $folder.($isFirstImport ? '/first' : '/daily');
        $sourceName = 'Agency '.$runId.($isFirstImport ? ' first import' : ' daily notes');
        $source = Source::query()->where('organisation_id', $organisation->id)->where('name', $sourceName)->first()
            ?? app(SourceRegistryService::class)->add($organisation, $sourceName, SourceProviderEnum::Local,
                localPath: $sourceFolder, ref: null, adapter: SourceAdapterEnum::Markdown, syncIntervalMinutes: 0);
        $documentCount = $isFirstImport ? FIRST_IMPORT_DOCUMENTS : ($operation === 'sync' ? 2 : 8);
        $marker = $isFirstImport ? 'agencyfirst'.$runId : 'agencydaily'.$runId.'batch'.$sequence;
        $paths = $isFirstImport
            ? [$marker.'doc0.md', $marker.'doc'.(FIRST_IMPORT_DOCUMENTS - 1).'.md']
            : array_slice(agencyDocuments($sourceFolder, $marker, $documentCount), -1);
        $sync = app(SourceSyncService::class)->sync($source);

        if ((int) ($sync['items_upserted'] ?? 0) < $documentCount) {
            throw new RuntimeException('The source sync did not index the expected documents.');
        }

        $sourceId = $source->id;
    } else {
        throw new RuntimeException('Unknown agency fixture operation.');
    }

    $committedAtMs = agencyMilliseconds();
    $searchProbes = $sourceId === null ? 0 : agencySearchable($origin, $input['key'], $organisation->id, $sourceId, $paths);
    $finishedAtMs = agencyMilliseconds();
    echo json_encode([
        'operation' => $operation, 'outcome' => 'ok', 'documents' => $documentCount,
        'startedAtMs' => $startedAtMs, 'committedAtMs' => $committedAtMs, 'finishedAtMs' => $finishedAtMs,
        'milliseconds' => $committedAtMs - $startedAtMs, 'searchProbes' => $searchProbes,
        'searchableAfterMs' => $searchProbes > 0 ? $finishedAtMs - $startedAtMs : null,
    ], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $exception) {
    echo json_encode([
        'operation' => $operation, 'outcome' => 'failed', 'startedAtMs' => $startedAtMs, 'finishedAtMs' => agencyMilliseconds(),
        'sqlCode' => $exception instanceof QueryException ? ($exception->errorInfo[1] ?? null) : null,
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE).PHP_EOL;
}
