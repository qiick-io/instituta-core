<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Models\BrainArea;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\User;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Parallel admin calls over MCP (#796): one record per request, and retention that never shrinks. */
it('creates one record per request and keeps the longest retention when calls overlap', function (): void {
    if (DB::connection()->getDriverName() !== 'mysql' || ! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
        $this->markTestSkipped('Needs MySQL and the pcntl and posix extensions.');
    }

    $runtimeConfig = ['instituta.mcp.enabled' => true, 'cache.default' => 'database', 'app.key' => 'base64:'.base64_encode(random_bytes(32))];
    config($runtimeConfig);
    $this->withoutVite();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $keys = [];
    foreach (range(1, 6) as $number) {
        // Each key belongs to another organisation, so only the settings rows make the retention calls wait.
        $organisation = Organisation::factory()->create();
        $owner = User::factory()->create();
        $principal = app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
        grantInstanceSuperAdmin($owner);
        $keys[] = app(CreateApiKeyAction::class)->execute(principal: $principal, name: 'Admin agent', scopeType: ScopeTypeEnum::Organisation, scopeId: $organisation->id,
            role: RoleEnum::Owner, maxVisibility: VisibilityEnum::Internal, scopes: ['brain:read', 'admin:write'], createdBy: $owner)['plain'];
    }
    $organisationId = Organisation::query()->orderBy('id')->firstOrFail()->id;
    app(SettingsRepositoryService::class)->save(['activity_retention_days' => 400, 'activity_keep_latest' => 1000, 'activity_max_rows' => null]);
    $directory = sys_get_temp_dir().'/admin-write-'.bin2hex(random_bytes(6));
    mkdir($directory);

    DB::disconnect();
    $startAt = microtime(true) + 3;
    $retryKey = (string) Str::uuid7();
    $workers = [];
    foreach ($keys as $number => $key) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            $results = [];
            try {
                $this->refreshApplication();
                config($runtimeConfig);
                $call = fn (string $plain, string $tool, array $arguments, array $headers = []): array => $this->postJson('/mcp',
                    ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]],
                    ['Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer '.$plain, ...$headers])->json('result');
                usleep((int) max(0, ($startAt - microtime(true)) * 1_000_000));
                $results[] = $call($keys[0], 'instituta_structure_update', ['action' => 'create', 'kind' => 'client', 'name' => 'Harbor Coffee']);
                usleep((int) max(0, ($startAt + 3 - microtime(true)) * 1_000_000));
                $results[] = $call($keys[0], 'instituta_structure_update', ['action' => 'create', 'kind' => 'area', 'name' => 'Recipes'], ['Idempotency-Key' => $retryKey]);
                usleep((int) max(0, ($startAt + 6 - microtime(true)) * 1_000_000));
                $results[] = $call($key, 'instituta_settings_update', ['changes' => [['key' => 'activity_retention_days', 'value' => 500 + $number, 'expected_value' => 400]]]);
            } catch (Throwable $exception) {
                $results[] = ['isError' => true, 'content' => [['text' => $exception->getMessage()]]];
            }
            file_put_contents($directory.'/'.$number, json_encode($results));
            // Skip the parent's shutdown handlers, which would drop the shared database.
            posix_kill(getmypid(), SIGKILL);
        }
        $workers[] = $pid;
    }
    // Hold the organisation while every worker opens its transaction, so all but one start before the record exists.
    DB::reconnect();
    foreach ([0, 3] as $offset) {
        usleep((int) max(0, ($startAt + $offset - 0.5 - microtime(true)) * 1_000_000));
        DB::transaction(static function () use ($organisationId): void {
            Organisation::query()->lockForUpdate()->findOrFail($organisationId);
            usleep(2_000_000);
        });
    }
    foreach ($workers as $pid) {
        pcntl_waitpid($pid, $status);
    }
    DB::reconnect();

    $results = array_map(static fn (int $number): array => json_decode((string) file_get_contents($directory.'/'.$number), true), array_keys($keys));
    array_map(unlink(...), glob($directory.'/*') ?: []);
    rmdir($directory);
    $changed = array_column($results, 2);
    $summary = json_encode($results);

    // Without a header, and as a retry with an Idempotency-Key.
    foreach ([array_column($results, 0), array_column($results, 1)] as $created) {
        expect(array_filter($created, static fn (array $result): bool => $result['isError'] ?? false))->toBe([], (string) $summary)
            ->and(count(array_filter($created, static fn (array $result): bool => ! $result['structuredContent']['already_exists'])))->toBe(1);
    }
    expect(BrainArea::query()->sole()->key)->toBe('recipes')
        ->and(Company::query()->where('slug', 'harbor-coffee')->count())->toBe(1);

    // One call replaces the value it read. The others see that it changed and write nothing.
    $applied = array_values(array_filter($changed, static fn (array $result): bool => ! ($result['isError'] ?? false)));
    expect($applied)->toHaveCount(1, (string) $summary)
        ->and((new SettingsRepositoryService)->activityRetentionDays())->toBe($applied[0]['structuredContent']['settings'][0]['value']);
    foreach (array_filter($changed, static fn (array $result): bool => $result['isError'] ?? false) as $refused) {
        expect($refused['content'][0]['text'])->toStartWith('[stale_base]');
    }
});
