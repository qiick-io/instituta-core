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
  --connection-memory-limit=256M --global-connection-memory-tracking=ON --global-connection-memory-limit=1536M
```

Wait for MySQL's final `ready for connections` message after database initialization. Run the migrations and seed the database. The default fixture has 30,000 sections and 50 distinct key principals. Choose 20,000–50,000 sections in multiples of four for a full run.

```bash
docker logs "$mysql_container" --tail 20
php artisan migrate --no-interaction
php scripts/performance/seed.php "$work_dir/fixture.json" 30000 50
```

The fixture has four organisations, eight companies, 24 products and 88 indexed sources. It varies trust, visibility, item status, section length and product inheritance, and publishes one revision snapshot per organisation. Each agent has an organisation, company or product credential. Writers open review proposals through the native store. The runner uses a product context followed by a pinned section batch alongside scope-wide and area-filtered searches, single-section and whole-item reads, and review proposals. Keyword retrieval runs without an embedding provider.

Organisation-wide context and search also run a long natural-language query that exercises the ranking path from the eight-second incident. [PR #666](https://github.com/qiick-io/instituta-core/pull/666)

Run the server and benchmark in Bash. The development server's worker count is part of the measurement. Run with enough workers to accept the highest tested concurrency without a PHP accept queue.

```bash
set -m
PHP_CLI_SERVER_WORKERS=50 php -d opcache.enable_cli=1 -S 127.0.0.1:8137 -t public scripts/performance/http.php \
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

Stop the server started above, preserve any reports needed for analysis and remove the disposable MySQL instance and credential manifest.

```bash
kill -- "-$server_pid" 2>/dev/null || true
trap - EXIT
docker stop "$mysql_container"
docker rm -v "$mysql_container"
rm "$work_dir/fixture.json"
```
