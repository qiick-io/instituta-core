<?php

declare(strict_types=1);

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use App\Services\SessionPerimeterService;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Prints the peak memory of every MySQL statement behind each heavy page and MCP tool.
 *
 * Each operation runs in its own process and session. Performance Schema supplies the peak per statement.
 */
require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/database.php';

const LARGEST_STATEMENTS = 3;

$pages = [
    'dashboard' => '/dashboard',
    'explorer' => '/explorer',
    'graph' => '/graph',
    'resolved' => '/resolved',
    'proposals' => '/review/proposals',
    'proposals-search' => '/review/proposals?search=proposal-11',
    'gaps' => '/review/gaps',
    'gaps-search' => '/review/gaps?search=harbor',
    'sources' => '/settings/sources',
    'api-keys' => '/settings/api-keys',
    'clients' => '/clients',
    'tables' => '/tables',
    'global-search' => '/search?query=harbor',
];
$incidentQuestion = 'Find harbor release checklist requirements, including staging deployment verification, rollback approval, credential rotation, incident escalation, cache invalidation, database restore, accessibility review, and contract compatibility.';
$tools = [
    'mcp-context' => ['instituta_context', ['q' => $incidentQuestion]],
    'mcp-context-product' => ['instituta_context', ['q' => 'harbor release checklist rollback', 'product_id' => ':product']],
    'mcp-search' => ['instituta_search', ['q' => $incidentQuestion, 'mode' => 'keyword']],
    'mcp-search-common' => ['instituta_search', ['q' => 'harbor', 'limit' => 50]],
    'mcp-read' => ['instituta_read', ['id' => ':item']],
    'mcp-changes' => ['instituta_changes', ['since' => now()->subDays(3)->toIso8601String(), 'limit' => 50]],
    'mcp-propose' => ['instituta_propose', ['action' => 'create', 'target' => 'native', 'title' => 'Memory probe', 'path' => 'notes/memory-'.bin2hex(random_bytes(4)).'.md', 'body' => "# Memory probe\n\nRecord the result."]],
    'mcp-feedback' => ['instituta_feedback', ['kind' => 'missing', 'summary' => 'Memory probe']],
];

[$script, $manifestPath, $operation, $agentNumber] = [...$argv, null, null, null];

if ($manifestPath === null) {
    throw new InvalidArgumentException('Usage: php scripts/performance/memory.php <manifest.json> [operation] [agent number]');
}

if ($operation === null) {
    foreach ([...array_keys($pages), ...array_keys($tools)] as $name) {
        passthru(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, $script, $manifestPath, $name])));
    }

    return;
}

$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$app->instance('request', Request::create('/'));
$kernel->bootstrap();
restore_exception_handler();
$connection = performanceDatabase();
$manifest = json_decode((string) file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);
$agent = $manifest['agents'][(int) $agentNumber];

if (isset($pages[$operation])) {
    config(['session.driver' => 'array']);
    $user = User::query()->where('email', 'agent-'.(int) $agentNumber.'@harbor.invalid')->firstOrFail()->forceFill(['email_verified_at' => now()]);
    $session = $app->make('session')->driver();
    $session->setId($sessionId = str_repeat('a', 40));
    $session->put(SessionPerimeterService::SESSION_SCOPE_TYPE, $agent['scopeType']);
    $session->put(SessionPerimeterService::SESSION_SCOPE_ID, $agent['scope']);
    $session->save();
    $cookie = $app->make('encrypter')->encrypt(CookieValuePrefix::create($session->getName(), $app->make('encrypter')->getKey()).$sessionId, false);
    Auth::guard('web')->setUser($user);
    $visit = static function (array $headers = []) use ($app, $kernel, $pages, $operation, $session, $cookie): array {
        $request = Request::create($pages[$operation], cookies: [$session->getName() => $cookie]);
        $request->headers->add(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $app->make(HandleInertiaRequests::class)->version($request), 'Accept' => 'application/json', ...$headers]);
        $response = $kernel->handle($request);

        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true)];
    };
    $run = static function () use ($visit): int {
        [$status, $page] = $visit();

        foreach ($page['deferredProps'] ?? [] as $properties) {
            [$deferredStatus] = $visit(['X-Inertia-Partial-Component' => $page['component'], 'X-Inertia-Partial-Data' => implode(',', $properties)]);
            $status = max($status, $deferredStatus);
        }

        return $status;
    };
} else {
    [$tool, $arguments] = $tools[$operation];
    $arguments = array_map(static fn (mixed $value): mixed => match ($value) {
        ':product' => $agent['product'],
        ':item' => $agent['probe']['item'],
        default => $value,
    }, $arguments);
    $run = static function () use ($kernel, $tool, $arguments, $agent, $manifest): int {
        $response = $kernel->handle(Request::create('/mcp', 'POST', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$agent['key'], 'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'CONTENT_TYPE' => 'application/json', 'HTTP_MCP_PROTOCOL_VERSION' => $manifest['protocolVersion'],
            'HTTP_MCP_METHOD' => 'tools/call', 'HTTP_MCP_NAME' => $tool,
        ], content: json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => $tool, 'arguments' => $arguments,
            '_meta' => ['io.modelcontextprotocol/protocolVersion' => $manifest['protocolVersion'], 'io.modelcontextprotocol/clientCapabilities' => (object) [],
                'io.modelcontextprotocol/clientInfo' => ['name' => 'instituta-memory', 'version' => '1']],
        ]], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true);

        return isset($payload['error']) || ($payload['result']['isError'] ?? false) ? 500 : $response->getStatusCode();
    };
}

// A second session reads each peak after the statement. The application keeps its own prepared statements,
// which hold their parameters in memory: a long IN list costs far more prepared than as text.
config(['database.connections.observer' => $connection->getConfig()]);
$observer = DB::connection('observer');
$observerThread = $observer->selectOne('SELECT PS_CURRENT_THREAD_ID() AS id')->id;
// An MCP call can reconnect, so the measurement covers every session except this one instead of one thread.
// That is only correct on a server nobody else uses, and it clears the shared statement history.
$sessions = $observer->scalar("SELECT COUNT(*) FROM performance_schema.threads WHERE TYPE = 'FOREGROUND'
    AND PROCESSLIST_COMMAND <> 'Daemon' AND THREAD_ID <> ?", [$observerThread]);

if ($sessions > 1) {
    throw new RuntimeException('Another MySQL session is open. Measure on an idle server used by nothing else.');
}

$statements = [];
DB::listen(static function (QueryExecuted $query) use ($observer, $observerThread, &$statements): void {
    if ($query->connection === $observer) {
        return;
    }

    $measured = $observer->selectOne('SELECT MAX(MAX_TOTAL_MEMORY) AS memory, SUM(ROWS_EXAMINED) AS examined, SUM(ROWS_SENT) AS sent, SUM(SORT_ROWS) AS sorted,
        SUM(CREATED_TMP_TABLES) AS temporary_tables, SUM(CREATED_TMP_DISK_TABLES) AS disk_tables
        FROM performance_schema.events_statements_history_long WHERE THREAD_ID <> ?', [$observerThread]);
    $observer->statement('TRUNCATE performance_schema.events_statements_history_long');
    $statements[] = [$measured, $query];
});
$observer->statement('TRUNCATE performance_schema.events_statements_history_long');
$status = $run();
usort($statements, static fn (array $left, array $right): int => $right[0]->memory <=> $left[0]->memory);
printf("%s status=%d database=%dms statements=%d php_peak=%.1fMiB\n", $operation, $status, array_sum(array_map(static fn (array $statement): float => $statement[1]->time, $statements)), count($statements), memory_get_peak_usage() / 1048576);

foreach (array_slice($statements, 0, LARGEST_STATEMENTS) as [$measured, $query]) {
    printf("  %.1fMiB %dms bindings=%d examined=%d sent=%d sorted=%d temporary=%d disk=%d %s\n", $measured->memory / 1048576, $query->time, count($query->bindings), $measured->examined, $measured->sent, $measured->sorted,
        $measured->temporary_tables, $measured->disk_tables, getenv('MEMORY_FULL_SQL') ? $query->toRawSql() : mb_substr($query->sql, 0, 130));
}
