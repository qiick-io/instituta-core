# Database sizing

How much memory Instituta needs from MySQL 8.4, which settings matter, and what makes the requirement grow. The numbers come from local tests on 22 December 2026. [How they were measured](#how-this-was-measured)

SQLite and PostgreSQL installs are outside these measurements.

## Which size to choose

The 1 GB rows need both [#771](https://github.com/qiick-io/instituta-core/pull/771) and [#772](https://github.com/qiick-io/instituta-core/pull/772). They describe the workload under [Measured results](#measured-results): 64,000 sections and runs of up to five minutes. The row for 4 workers was measured with two CPUs for MySQL. Other content, traffic or hardware can need more.

| Database memory | Concurrent PHP workers | Queue workers | Conditions |
| --- | ---: | ---: | --- |
| **1 GB (minimum)** | up to 4 | 1 | The [1 GB settings](#settings-for-1-gb) |
| **1 GB** | up to 16 | 1 | The 1 GB settings and the [allocator settings](#allocator-settings) |
| **2 GB (recommended)** | up to 16 | 1–2 | A buffer pool of up to 768 MB |

A PHP worker is one process that can serve a request, such as a PHP-FPM child. Count them across all web replicas. Agents calling MCP use the same workers, so 50 agents behind 4 workers put the load of 4 workers on the database.

Choose 2 GB if you cannot change the MySQL settings and expect more than 4 concurrent requests. Managed services rarely let you change the allocator.

### Laravel Cloud

Laravel Cloud's documentation does not list the buffer pool or the other memory settings of its MySQL sizes, and Instituta's limits were not tested there. The 1 GB size allows 102 connections. [Laravel Cloud connection limits](https://laravel.com/cloud/docs/resources/databases/laravel-mysql#connection-limits)

- On the 1 GB size, start a trial with at most 4 PHP workers in total and one queue worker. This limit is unverified on Laravel Cloud.
- Watch **Memory** in the cluster metrics during the trial. MySQL keeps its caches in memory, so usage climbs after a restart and stays high when the cluster is idle, [even with one connection](#growth-with-one-connection).
- Move to 2 GB if memory passes 90% during normal work, or if the cluster restarts.

## Settings for 1 GB

```ini
[mysqld]
innodb_buffer_pool_size = 384M
innodb_log_buffer_size  = 16M
performance_schema      = OFF
table_open_cache        = 400
max_connections         = 60
binlog_format           = ROW
```

| Setting | Why it matters |
| --- | --- |
| `innodb_buffer_pool_size` | The data cache and the largest fixed cost. MySQL fills it and keeps it. |
| `performance_schema` | Takes about 225 MB at 102 connections. Turn it on only while you investigate a problem. |
| `table_open_cache` | Authorization queries open many tables. At the default of 4,000 the cache grew to about 125 MB and stayed there. At 400, throughput was about the same. |
| `innodb_log_buffer_size` | The 8.4 default is 64 MB. Instituta writes in small transactions. |
| `max_connections` | A limit, not a reservation. Set it to the PHP workers plus the queue workers, the scheduler and a margin for administration. |
| `binlog_format` | Usage rollups run under `READ COMMITTED`. When binary logging is enabled, `ROW` or `MIXED` is required. With binary logging on, `STATEMENT` makes the rollup `UPDATE` fail. |

Leave `sort_buffer_size`, `join_buffer_size` and `tmp_table_size` at their defaults. Every connection can use them at the same time.

### Allocator settings

On Linux, MySQL's memory comes from the C library, which keeps freed memory per thread. With 16 workers and the settings above, the process grew past 1 GB although MySQL itself used far less. These environment variables make it return the memory:

```bash
MALLOC_ARENA_MAX=2
MALLOC_MMAP_THRESHOLD_=131072
MALLOC_TRIM_THRESHOLD_=131072
```

Pass them with `-e` to `docker run`, or with `Environment=` in a systemd override for `mysqld`. They apply to glibc, which the official `mysql` image uses. Without them, a host with more CPU cores keeps more memory.

## Measured results

A container with a hard limit of 1 GB (1,024 MiB) and no swap, the settings above, 64,000 sections and a constant mix of pages and MCP calls. "Before" is commit `c192a0cb`. "After" includes #771 and #772 as first proposed. Their review changes (how #771 counts common words and how #772 counts areas on Dashboard) came later, and the container runs were not repeated.

| PHP workers | Allocator | Before | After |
| ---: | --- | --- | --- |
| 4 | Default, 2 CPUs | Killed after 16 s | 898 MiB peak over 5 minutes |
| 8 | Default, 2 CPUs | Not measured | 1,015 MiB peak over 80 s, at the limit |
| 8 | Tuned | Killed after 8 s | 637 MiB peak over 1 minute |
| 16 | Tuned | Killed after 9 s | 745 MiB peak over 5 minutes |
| 16 | Default, 10 CPUs | Not measured | Killed after 15 s |

With 1 GB and stock settings, MySQL was still killed within 15 seconds at 8 workers after the changes, with a buffer pool of 128 MB and of 512 MB. The settings are part of the requirement.

With 2 GB, a 768 MB buffer pool, 2 CPUs and otherwise stock settings, 16 workers peaked at 1,836 MiB over 90 seconds and the growth was levelling off.

An import of 2,000 files (10,000 sections) by one worker used at most 4 MiB on its connection.

### Growth with one connection

High memory does not need concurrent requests. On 26 December 2026 one agent called 13 MCP operations in turn, 20 times over, on 12,000 sections and 31,000 activity entries. MySQL 8.4.13 ran with one CPU, 102 connections and a limit of 2 GB, so that growth was visible.

| MySQL settings | After a restart | After 20 rounds |
| --- | ---: | ---: |
| Stock (128 MB buffer pool) | 457 MiB | 725 MiB |
| Stock, 512 MB buffer pool | 496 MiB | 783 MiB |
| Stock, `table_open_cache = 400` | 394 MiB | 518 MiB |
| Stock, `performance_schema = OFF` | 225 MiB | 468 MiB |
| Stock, `tmp_table_size` 1 MB, sort and join buffers 128 KB | 459 MiB | 746 MiB |
| Stock, cache in files and jobs run at once instead of in MySQL | 459 MiB | 754 MiB |
| [Settings for 1 GB](#settings-for-1-gb) | 200 MiB | 311 MiB |

Most of the growth is the table cache. Each request opens a new connection, and MySQL keeps separate table caches for groups of connections until all 4,000 places are used. `FLUSH TABLES` empties the cache, but the process keeps the memory. Moving the cache and the queue out of MySQL, or lowering the buffers per connection, made no measurable difference. The runs vary by about 50 MiB.

### Performance Schema statement peaks

The highest `MAX_TOTAL_MEMORY` of any single statement in the operation, for an organisation owner and for a product member. Use it to compare operations, not to predict the size of the MySQL process. It leaves out:

- file buffers of joins that spill to disk, about 16 MiB for each such join
- open table definitions and other caches shared by all connections
- memory that the allocator keeps after a statement ends

The container results above include all three.

| Operation | Owner before | Owner after | Product member after |
| --- | ---: | ---: | ---: |
| Dashboard | 41 MiB | 11 MiB | 11 MiB |
| Review → Proposals | 39 MiB | 12 MiB | 10 MiB |
| Review → Gaps | 32 MiB | 12 MiB | 10 MiB |
| Explorer | 32 MiB | 12 MiB | 10 MiB |
| Graph | 37 MiB | 12 MiB | 10 MiB |
| Resolved | 32 MiB | 17 MiB | 14 MiB |
| Sources | 32 MiB | 12 MiB | 11 MiB |
| `instituta_context`, long question | 120 MiB | 17 MiB | 18 MiB |
| `instituta_search`, long question | 119 MiB | 18 MiB | 18 MiB |
| `instituta_changes` | 23 MiB | 23 MiB | 35 MiB |
| `instituta_propose` | 24 MiB | 9 MiB | 11 MiB |
| `instituta_read` | 8 MiB | 8 MiB | 8 MiB |

For a product member, Sources, Dashboard and `instituta_propose` previously reached 43–49 MiB and spent 2–3 seconds on each scope check.

The "before" column was measured with 48,000 sections and the "after" columns with 64,000. The `instituta_context` and `instituta_search` rows are from the final version of #771, with 48,000 sections.

## What grows with the brain

Memory per request depends mostly on the number of concurrent workers. The size of the brain sets the disk space and how much of the data fits in the buffer pool.

| What | Size in the test | Grows with |
| --- | ---: | --- |
| Sections, items, links and the keyword index | 350 MB for 64,000 sections | Content |
| Item history and snapshots | 135 MB for 16,000 revisions | Edits. Snapshots expire after 90 days. |
| Revision word index for pinned search | 83 MB for 7,500 revisions of 30,000 sections (about 11 KB each) | Edits. Rows go with their revision, not with snapshot expiry. |
| Change feed | 95 MB for 48,000 changes | Edits |
| Proposals | 91 MB for 12,000 proposals of 4 KB | Reviews |
| Activity log | 109 MB for 60,000 entries | Use, up to its retention period |
| MCP call log | 69 MB for 60,000 calls | Agent traffic, up to its retention period |

These parts of a request do grow with content: `instituta_context` and `instituta_search` with common words, the item lists behind Dashboard, Explorer and Graph, and the Review badge, which checks every open proposal and gap. Plan for 2 GB above 64,000 sections, because larger brains were not tested on 1 GB.

### Semantic search

Keep `AI_EMBEDDINGS_ENABLED=false` on MySQL. Each vector takes about 16 KB, and ranking 100 sections took 34 seconds on a busy test machine. MCP stops a statement after 8 seconds. Use PostgreSQL with pgvector for semantic search. [Issue #767](https://github.com/qiick-io/instituta-core/issues/767)

### Semantic lesson recall pilot

The pilot is off by default. Set an absolute cosine floor measured for the local model and dimensions. Use reviewed wording to select a candidate floor and the held-out paraphrases and controls to verify it. The pilot makes embedding requests and ranks vectors only when its switch is on and the floor is greater than zero and at most one. [Five-dataset comparison](../../evals/README.md#semantic-lesson-recall)

Configure the application and workers through their deployment environment. The default OpenAI-compatible URL points to a local Ollama endpoint. If the endpoint requires authentication, the maintainer sets `OPENAI_COMPATIBLE_API_KEY` as a deployment secret.

| Environment variable | Value |
| --- | --- |
| `AI_EMBEDDINGS_ENABLED` | `false` for lesson-only recall |
| `AI_LESSON_RECALL_ENABLED` | `true` |
| `AI_LESSON_RECALL_COSINE_FLOOR` | The measured absolute cosine floor |
| `AI_DEFAULT_FOR_EMBEDDINGS` | `openai-compatible` |
| `OPENAI_COMPATIBLE_URL` | `http://127.0.0.1:11434/v1`, or the local model server's compatible URL |
| `OPENAI_COMPATIBLE_API_KEY` | Only if the endpoint requires a key |
| `AI_PRIVATE_ORIGINS` | If needed, allow the exact numeric origin of the local AI endpoint. Loopback on port 11434 is allowed by default |
| `AI_EMBEDDINGS_PROVIDER_MODEL` | The measured local model. The shipped default is `nomic-embed-text` |
| `AI_EMBEDDINGS_DIMENSIONS` | The measured model's vector length. The shipped default is `768` |
| `AI_EMBEDDINGS_MODEL_VERSION` | `1`, or a new version if the same model name already exists with different dimensions |

The pilot sends the approved situation and takeaway as one input. Each eligible live opening sends a second kind of input, `Task keywords:` followed by up to 32 distinct lowercase letter-only words from `q`, in their original order, after stop-word filtering, privacy screening and removal of the standard dispatcher footer. Without an embedding response, context and search use keywords. Focus and pinned recall stay lexical, and `lesson_focus` stays local. If whole-brain section embeddings are independently enabled, a context opening that already embeds its `q` can reuse that vector. [Outbound data by switch](../privacy.md#outbound-destinations)

After deploying the additive migration and refreshing application config and workers, run `php artisan instituta:embed-lessons --limit=25`. Follow the printed `--after` cursor for further batches. New approvals queue their own embedding. A repeat backfill skips completed revisions for the active model. Start another pass without a cursor to pick up any failed or temporarily ineligible rows. The command caps each run at 100 inspected revisions and one provider request per revision. Each request contains two fields of at most 280 characters. The output and application log record attempted requests, provider-reported input tokens, stored vectors and failures. A local endpoint consumes its own CPU or GPU time. Live lesson-only context uses one request and one cosine ranking query over at most 200 existing recall candidates.

The lesson-only pilot is suitable for the current roughly 70 lesson vectors on MySQL. It limits JSON cosine scoring to the eligible lesson revisions. The whole-brain section search warning above still applies. On MySQL 8.4, the migration adds the two nullable columns with `ALGORITHM=INSTANT` and creates their indexes and cascade constraints together with `ALGORITHM=INPLACE, LOCK=NONE`. Index creation reads the table, and neither operation copies it. Foreign-key validation is disabled only on the migration connection while it adds the constraints to the newly empty columns. The connection's setting is restored immediately. [MySQL online DDL](https://dev.mysql.com/doc/refman/8.4/en/innodb-online-ddl-operations.html)

PostgreSQL with pgvector uses the existing vector type and exact scorer. SQLite is suitable for the offline evaluation. Set `AI_LESSON_RECALL_ENABLED=false` and refresh config and workers to return to lexical recall. Stored vectors remain available if the pilot is enabled again.

## Background work

| Work | Limit |
| --- | --- |
| Source sync | 25 items per transaction. A sync waits while MySQL runs 8 or more statements or half of the buffer pool holds unwritten changes. |
| Embeddings | One section per job, so the number of queue workers is the limit. |
| Scheduler | `instituta:sync-due` never overlaps itself and only queues work. |
| Queue workers | The Docker image starts one. Each extra worker counts as a PHP worker in the size table. |

Run one queue worker on 1 GB.

## Dashboard statistics

The Value and Activity tabs of the Dashboard read daily totals, never the call log. This was measured on 23 December 2026 with MySQL 8.4 and the [1 GB settings](#settings-for-1-gb), 1,000,000 calls, 232,000 item rows, 55,000 call rows, 5,000 items and 40 requests per row. The times add up every request of a tab as if they ran one after another, without network time.

| Tab, as an owner | 14 days, p50 / p95 | 90 days, p50 / p95 |
| --- | --- | --- |
| Value | 611 / 964 ms | 906 / 1,272 ms |
| Activity | 421 / 466 ms | 650 / 1,732 ms |

MySQL used 607 MB and the PHP process 74 MB at most.

**Limit of this measurement:** the computer had 10 cores and a load average between 57 and 97 from other work, so these times are pessimistic and vary a lot. The goal of 500 ms at the 95th percentile is not proven. Measure again on an idle server before you rely on it.

## How this was measured

The [load test guide](../mcp-load-test.md) creates the MySQL server and the fixture. Extra rows were added for proposals, gap reports, changes, links, activity and call logs. The peak of each statement comes from [`scripts/performance/memory.php`](../mcp-load-test.md#statement-memory). The process figures are the container's anonymous memory, sampled four times a second.

The host was a shared 10-core Apple Silicon machine under other load, with PHP, MySQL and the load generator together. Use the memory figures. Do not use the run times to predict production latency. The limits were not verified on Laravel Cloud.
