# MCP and REST load test

Run the benchmark from the repository root with PHP 8.4, Composer dependencies, Node 26 and Docker. It creates a disposable MySQL 8.4 database, loads invented documents and issues short-lived fixture credentials. Choose unused local ports and a database and container name specific to your worktree.

```bash
umask 077
work_dir="$(mktemp -d)"
mysql_container=instituta-perf-my-worktree
export APP_ENV=testing APP_DEBUG=false APP_URL=http://127.0.0.1:8137
export DB_CONNECTION=mysql DB_URL= DB_HOST=127.0.0.1 DB_PORT=13387 DB_SOCKET=
export DB_DATABASE=instituta_perf_my_worktree DB_USERNAME=instituta DB_PASSWORD=fixture-app-only
export CACHE_STORE=database SESSION_DRIVER=array QUEUE_CONNECTION=sync MAIL_MAILER=array
export APP_KEY="$(php artisan key:generate --show)"
mysql_admin_password=fixture-admin-only

docker run --name "$mysql_container" --memory=3g -d \
  -p "127.0.0.1:$DB_PORT:3306" \
  -e MYSQL_DATABASE="$DB_DATABASE" -e MYSQL_ROOT_HOST=% -e MYSQL_ROOT_PASSWORD="$mysql_admin_password" \
  -e MYSQL_USER="$DB_USERNAME" -e MYSQL_PASSWORD="$DB_PASSWORD" \
  mysql:8.4 --sql-require-primary-key=ON --slow-query-log=ON \
  --log-output=TABLE,FILE --log-slow-extra=ON --slow-query-log-file=/var/lib/mysql/instituta-perf-slow.log \
  --long-query-time=0.1 --max-digest-length=32768 \
  --innodb-buffer-pool-size=128M --temptable-max-ram=128M --temptable-max-mmap=0 --tmp-table-size=8M \
  --connection-memory-limit=96M --global-connection-memory-tracking=ON --global-connection-memory-limit=1536M
```

Wait for MySQL's final `ready for connections` message after database initialization. Set the benchmark memory limits, then run the migrations and seed the database. The seeder defaults to 30,000 sections and 50 distinct key principals. Choose 20,000–50,000 sections in multiples of four for a full run.

```bash
docker logs "$mysql_container" --tail 20
docker exec -e MYSQL_PWD="$mysql_admin_password" "$mysql_container" mysql -u root -e \
  'SET GLOBAL innodb_buffer_pool_size=536870912; SET GLOBAL connection_memory_limit=268435456;'
php artisan migrate --no-interaction
php scripts/performance/seed.php "$work_dir/fixture.json" 24000 50
```

The fixture has four organisations, eight companies, 24 products and 88 indexed sources. It varies trust, visibility, item status, section length and product inheritance, and publishes one revision snapshot per organisation. Each agent has an organisation, company or product credential. Writers open review proposals through the native store. The runner uses a product context followed by a pinned section batch alongside scope-wide and area-filtered searches, single-section and whole-item reads, and review proposals. Keyword retrieval runs without an embedding provider.

Organisation-wide context and search also run a long natural-language query that exercises the ranking path from the eight-second incident. [PR #666](https://github.com/qiick-io/instituta-core/pull/666)

Run the server and benchmark in Bash. Keep the same PHP worker count across compared revisions. If agent concurrency exceeds the worker count, the measured latency includes the server queue.

```bash
set -m
PHP_CLI_SERVER_WORKERS=10 php -d opcache.enable_cli=1 -S 127.0.0.1:8137 -t public scripts/performance/http.php \
  > "$work_dir/server.log" 2>&1 &
server_pid=$!
trap 'kill -- "-$server_pid" 2>/dev/null || true' EXIT

node scripts/performance/load.mjs "$APP_URL" "$work_dir/fixture.json" full > "$work_dir/load.json"
DB_USERNAME=root DB_PASSWORD="$mysql_admin_password" \
  php scripts/performance/slow-queries.php "$work_dir/load.json" > "$work_dir/slow.json"
```

`load.json` contains individual measurements and summaries per surface, tool and concurrency. The default runs each surface at 10, 25 and 50 closed-loop agents after a warm-up. Optional arguments after `full` override the concurrency levels and cycles per agent, such as `full 25 6`. Latency percentiles use successful calls and the nearest-rank method. Error counts include HTTP failures, MCP error results and unexpected payloads. PHP peak memory is sampled before sending the response. The runner exits nonzero for unexpected responses or an MCP p95 of 300 ms or more at 25 agents. Collect `slow.json` even when the runner exits nonzero.

`slow.json` lists every fixture query the MySQL slow log records above 100 ms within the run window. Each digest includes a representative SQL statement and a non-executing `EXPLAIN FORMAT=JSON` plan. Match the UTC timestamps to the stage boundaries in `load.json`. The report also includes allocated InnoDB data and index bytes. Keep the fixture manifest private and label comparisons with PHP worker count, cache configuration, hardware and MySQL version. See the [MySQL slow log](https://dev.mysql.com/doc/refman/8.4/en/slow-query-log.html) and [PHP worker settings](https://www.php.net/manual/en/features.commandline.webserver.php).

The MySQL memory settings allow internal temporary tables to spill to disk and bound the memory tracked for the fixture user. If MySQL exits during a stage, the client retains the partial results and skips later stages. Keep the stopped container until the evidence is collected. Copy the file log with `docker cp "$mysql_container:/var/lib/mysql/instituta-perf-slow.log" "$work_dir/slow.log"` or restart the same container to read its log table and collect plans. See [MySQL internal temporary tables](https://dev.mysql.com/doc/refman/8.4/en/internal-temporary-tables.html).

The existing MySQL PR job uses 352 sections, two principals and one workload cycle per surface. Run the same check locally with an empty fixture database, `CACHE_STORE=array`, two PHP workers and `smoke` in place of `full`. The smoke run requires one keyword ranking query per context or search, caps the total queries per tool and requires a session for each pinned batch. The query counter covers Laravel query events. HTTP timing and the slow log include MySQL work outside those events.

The smoke run uses `CACHE_STORE=array`, and the fixture router then stops the clock for each request. The authorization memo expires with every second, so with a running clock a request that crosses a second repeats up to four lookups. With the clock stopped, repeated runs on a fresh fixture give the same maxima.

The ceilings use the highest query count seen across both surfaces on the indexed 352-section fixture, plus a small allowance. A count above the ceiling comes from a change to the query path, so find the added query before you change the ceiling.

| Tool | Observed maximum | Allowance | Ceiling |
| --- | ---: | ---: | ---: |
| Context | 95 | 3 | 98 |
| Search | 65 | 3 | 68 |
| Read | 43 | 3 | 46 |
| Propose | 118 | 3 | 121 |

After an intentional query-path change, run the smoke test against a fresh fixture and save its JSON output. Inspect each stage's `tools.*.maxQueries` and the per-sample counts to explain the difference. Update the table and `smokeQueryCeilings` in `scripts/performance/load.mjs` together if the new query count needs a different ceiling. Keep the one-ranking-query and pinned-session assertions in place and rerun the smoke test to verify the change.

Store local manifests outside the repository as shown above. If you keep one inside the worktree, use `.instituta-perf/fixture.json` in the ignored `.instituta-perf/` directory.

## Sources and changes regressions

Run the focused checks against the disposable MySQL 8.4 schema configured above.

```bash
php artisan test tests/Feature/SourceItemsTest.php tests/Feature/BrainChangesTest.php \
  tests/Feature/Brain/ResourceGrantPerimeterTest.php tests/Feature/Brain/AuthorizationMemoTest.php \
  tests/Feature/HttpMcpTest.php tests/Feature/Errors/HttpErrorPageTest.php
```

The Sources test uses a diagnostic larger than a 256 KiB sort buffer and checks that 66 sources fit into two metadata queries. The changes tests check a pending publication and follow the continuation cursor through 10,000 invisible changes for a product key. The authorization test counts queries before and after a repeated actor and grant lookup, then revokes a grant on the same request. The disconnect tests inject a PDO connection failure and verify HTTP 503 with `Retry-After` on web, REST and MCP.

On a 60,000-section fixture, capture statements for the Sources page and a 50-row `instituta_changes` call during a draft publication. Replay the captured SQL and bound parameters with `EXPLAIN ANALYZE`. Compare `ROWS_EXAMINED` in the same MySQL session's `performance_schema.events_statements_history`. The Sources sort should carry only source IDs and names. A product source lookup can use the covering `items_source_id_product_id_index` before probing item authorization. The feed seeks from the cursor and checks up to four batches of 256 candidates per call, with one extra row per batch to check whether the scan can continue. Count each authorized batch separately when the cursor crosses invisible changes.

## Statement memory

`memory.php` opens each heavy page and calls each MCP tool once, then prints the three statements with the highest peak memory. Run it as a user who can read and truncate Performance Schema tables, on a dedicated MySQL server that nothing else uses. The script clears the shared statement history and stops if it finds another session. Start MySQL with a statement history long enough for one request:

```bash
--performance-schema-consumer-events-statements-history-long=ON \
--performance-schema-events-statements-history-long-size=20000
```

```bash
php scripts/performance/memory.php "$work_dir/fixture.json"
php scripts/performance/memory.php "$work_dir/fixture.json" sources 1
```

The optional arguments select one operation and one agent of the fixture. Agent 0 owns an organisation, agent 1 is a member of a product and agent 2 is a guest of a company. Set `MEMORY_FULL_SQL=1` to print complete statements.

Laravel reports only successful statements. If a statement fails or times out, its peak is included in the figure of the next successful one, so a line can show a peak that its own SQL did not cause. The figures are `MAX_TOTAL_MEMORY` from Performance Schema. They exclude the file buffers of joins that spill to disk, which appear as `memory/mysys/IO_CACHE` in `performance_schema.memory_summary_global_by_event_name`. See [database sizing](deployment/database-sizing.md) for measured results.

## Agency workload

Seed the full fixture and start the same HTTP server, then run `agency` against six developer principals with six to twelve sessions in the first fixture organisation. The three phases measure the read-only control, daily load and first import. Daily load schedules 693 MCP reads and seven staff operations across native proposal creation, reviewer acceptance, source sync and small imports. The first import ingests 2,000 invented Markdown files through the local source synchroniser with readers active.

```bash
run_evals() {
  for dataset in v1 v2 v3 v4; do
    DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL= CACHE_STORE=array \
      php artisan instituta:evals "$dataset" --no-interaction --output="$work_dir/evals-$1/$dataset" || return
  done
}

run_evals before
INSTITUTA_PERF_MYSQL_ADMIN_USER=root INSTITUTA_PERF_MYSQL_ADMIN_PASSWORD="$mysql_admin_password" \
  node scripts/performance/load.mjs "$APP_URL" "$work_dir/fixture.json" agency 12 > "$work_dir/agency.json"
DB_USERNAME=root DB_PASSWORD="$mysql_admin_password" \
  php scripts/performance/slow-queries.php "$work_dir/agency.json" > "$work_dir/agency-slow.json"
run_evals after
```

Each phase reports read percentiles and InnoDB row lock waits, wait time and deadlocks. The report also measures reads that overlap actual writes, proposal and ingestion latency, and time to the first successful keyword lookup after a publish or sync. The first import checks its boundary documents. Search freshness probes are separate from the 693 daily workload reads. Run the deterministic MCP eval datasets before and after the agency workload. Each eval runs against its own in-memory fixture.

Use `agency-import 6` in place of `agency 12` to run a fresh six-session read control and first import.

Stop the server started above, preserve any reports needed for analysis and remove the disposable MySQL instance and credential manifest.

```bash
kill -- "-$server_pid" 2>/dev/null || true
trap - EXIT
docker stop "$mysql_container"
docker rm -v "$mysql_container"
rm "$work_dir/fixture.json"
```
