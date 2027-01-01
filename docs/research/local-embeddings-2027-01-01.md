# Local embeddings for lesson recall

**1 January 2027 · Research against [PR #1051 at `8004b4396`](https://github.com/qiick-io/instituta-core/tree/8004b43960518772eac4af86868d0a279e252320)**

## Recommendation

Make **multilingual-e5-small Q8_0 served by a bundled CPU-only llama.cpp process** the default embedding provider. Ship the pinned model and runner with the supported deployment artifacts so a fresh install can work offline, without a model account, an API key, or a separately provisioned service. Keep the OpenAI-compatible provider as an explicit operator choice. E5 was the smallest and fastest model measured. BGE-M3 recovered more omissions per false delivery at the exploratory floors, with a larger download and higher tail latency.

Keep lesson recall lexical until the local semantic path improves recall without adding false deliveries on independent labelled tasks. The three conservative floors reproduced every baseline miss and extra. All lower floors tested added false deliveries. In particular, E5's 11 recovered lessons at 0.820 came with 84 more unwanted deliveries. Use 0.895 as the conservative E5 evaluation point for this artifact, then recalibrate the shipping runtime and corpus before enabling semantic delivery.

## Recall and latency

The comparison retained PR #1051's five [labelled datasets and evaluation harness](../../evals/README.md#lesson-capture). It added 16 Italian task starts and 16 English paraphrases, each with eight expected deliveries and eight abstention controls. The new cases used synthetic, approved lessons and tested close topical negatives, different products and a narrow credential. Examples include an Italian report about an interrupted archive export, an English request to recover the checkout behind a shortcut, and a negative about changing archive compression. The original cases include short focuses, pinned follow-ups, cross-language wording, and activity and audience boundaries.

The worktree had no active `.env` or cached database configuration. Each run used a fresh SQLite `:memory:` test database with `DB_URL` cleared. A temporary test adapter replaced the harness's hosted request with unauthenticated calls to LM Studio on loopback. It supplied real vectors through the SDK's test gateway and cached them for floor replays. Fixture approval, backfill, context requests, eligibility, cosine SQL, ranking and delivery still used the PR code. The comparison exercised seven focused Pest cases per complete run. The PR's unmodified five-case lexical run also passed. An initial E5 attempt had two backfill failures while the other models were loading. The successful rerun at the same floor supplied the reported results.

### Conservative floors

Calibrated on the coding, independent review, reviewed wording and general datasets. Screened cached cosines against same-product candidate lessons that the lexical result had omitted, then rounded above the highest sampled non-gold candidate per model. The real harness verified each floor across all seven datasets, including the three held-out wording sets. This is a conservative empirical starting point for each artifact and input format.

| Model and artifact | Licence | Dimensions | GGUF size | Floor | Recall | False controls | Extra deliveries | CPU p50 / p95 |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Lexical reference | | | | | 100/120 (83.3%) | 2/87 | 9 | |
| [multilingual-e5-small Q8_0][e5-gguf] | MIT | 384 | 132.44 MB | 0.895 | 100/120 (83.3%) | 2/87 | 9 | 8.9 / 12.9 ms |
| [BGE-M3 Q8_0][bge-gguf] | MIT | 1,024 | 634.55 MB | 0.706 | 100/120 (83.3%) | 2/87 | 9 | 23.1 / 39.4 ms |
| [Nomic Embed Text v2 MoE Q8_0][nomic-gguf] | Apache-2.0 | 768 | 512.23 MB | 0.539 | 100/120 (83.3%) | 2/87 | 9 | 21.8 / 27.1 ms |

Recall counts gold deliveries. False controls count negative calls that returned at least one lesson. Extra deliveries count all non-gold lessons, including those delivered alongside a correct result. All three conservative runs matched the lexical result case by case. Unrelated opening calls used to establish follow-up sessions yielded no extra deliveries at any reported floor and sit outside the 87 labelled controls.

The Apple M1 Pro host had 16 GiB RAM. LM Studio CLI `dcefd5a` used llama.cpp runtime 2.91.0 with `lms load --gpu off --context-length 512`. Latency is warm wall time for one embedding over loopback, including HTTP and response transfer, following five warm-up requests per model. The same 40 distinct task starts ran serially for each model, taking every other entry from the sorted, deduplicated unfocused, non-follow-up task texts. E5 used `query: ` and `passage: `, BGE-M3 used plain text in dense mode, and Nomic used `search_query: ` and `search_document: `. Passages were the approved situation and takeaway joined by a blank line. The three models were unloaded after the run. [E5 model card][e5-card] · [BGE-M3 model card][bge-card] · [Nomic model card][nomic-card]

### Sensitivity to a lower floor

| Dataset | Lexical | E5 0.820 | BGE-M3 0.560 | Nomic 0.450 |
| --- | ---: | ---: | ---: | ---: |
| Coding | 21/21 · 2 | 21/21 · 5 | 21/21 · 3 | 21/21 · 4 |
| Independent review | 30/31 · 5 | 31/31 · 10 | 30/31 · 5 | 30/31 · 5 |
| Reviewed wording | 6/8 · 0 | 6/8 · 1 | 6/8 · 0 | 6/8 · 1 |
| General | 30/32 · 1 | 32/32 · 52 | 32/32 · 11 | 30/32 · 6 |
| Existing paraphrases | 7/12 · 1 | 10/12 · 9 | 9/12 · 2 | 9/12 · 3 |
| Additional Italian | 3/8 · 0 | 5/8 · 5 | 5/8 · 1 | 4/8 · 2 |
| Additional English paraphrases | 3/8 · 0 | 6/8 · 11 | 6/8 · 1 | 5/8 · 0 |
| **Recall and extra deliveries** | **100/120 · 9** | **111/120 · 93** | **109/120 · 23** | **105/120 · 21** |
| **False controls** | **2/87** | **32/87** | **13/87** | **11/87** |

In each dataset row, the first value is recall and the second is the extra delivery count. At intermediate BGE-M3 0.650, recall was 101/120 with 10 extra deliveries and 3/87 false controls. A threshold alone failed to add useful recall at baseline precision in this sample. The most useful next comparison is semantic retrieval only when lexical recall abstains, with one additional candidate at most and a new holdout. The pilot also deliberately uses lexical matching for explicit focuses and pinned follow-ups, including several misses here. The sample supports a deployment choice and a precision gate. It cannot establish production recall rates.

## In-process PHP with ONNX Runtime

TransformersPHP 0.6.2 resolves an ONNX graph and tokenizer from a versioned cache and calls native ONNX Runtime through PHP FFI. Its Composer installer supplies platform-specific native libraries, including ONNX Runtime 1.21.0 in the macOS ARM64 package measured here. PHP needs `ext-ffi` and `ffi.enable=true` for standard FPM requests with this library. Its documentation excludes FFI preloading. The library's platform manifest covers Linux x86-64 and ARM64, so build and verify inside each target. [Context7 TransformersPHP documentation][context7] · [TransformersPHP 0.6.2 setup][transformers] · [PHP FFI settings][ffi]

- **Docker self-host.** The current PHP FPM Dockerfile has no FFI build step. An image under our control can compile FFI using `libffi-dev` and `docker-php-ext-install ffi`, retain the required runtime library, and set `ffi.enable=true` in the relevant PHP configuration. Check extension loading and the first real inference on both CLI and FPM. [Instituta Dockerfile](../../Dockerfile) · [Official PHP image](https://hub.docker.com/_/php)
- **Laravel Cloud.** The documented PHP extension list omits FFI and the build add-on catalogue has no FFI option. Turning on an INI setting cannot supply a missing extension. The supported managed runtime therefore gives no documented path for in-process TransformersPHP. A default Composer `ext-ffi` requirement would block operators on that runtime. No Cloud deployment was attempted. [Cloud PHP extensions][cloud-extensions] · [Cloud build add-ons][cloud-add-ons]
- **Model files.** Pre-stage the pinned ONNX graph, tokenizer and config at build or install time. The tested [Xenova export][onnx] uses a 118.31 MB quantized graph and a 17.08 MB tokenizer JSON, about 135.39 MB together. Use a version-specific, read-only path and verify artifact digests. The Composer package can download missing files on first use, so exercise the runner with networking denied and ship a complete bundle. Treat deploy or runtime scratch as ephemeral on Cloud and bake the artifact into the build. Include upstream licence and notices. [TransformersPHP model download and cache][transformers] · [Cloud filesystem][cloud-filesystem]

### PHP prototype measurements

An isolated macOS ARM64 PHP 8.6.1 probe ran the quantized E5 ONNX graph without contacting an inference service. It used masked mean pooling and scalar L2 normalization. The library's documented `normalize: true` returned a vector with norm 4.53 in the first probe. Scalar normalization produced 384 finite coordinates with norm 1.00. The ONNX export and PHP tokenizer are a different inference path from the GGUF comparison. A complete recall replay and threshold calibration would be required for production use.

| Process and operation | Time | Process memory |
| --- | --- | --- |
| FPM, first request in one child | 856 ms setup + 51 ms first embedding | 620 MiB RSS after inference, from 10 MiB before setup |
| FPM, next three requests in the same child | 634–811 ms setup + 13–19 ms embedding | 481–723 MiB RSS after inference |
| Long-lived CLI, analogous to a queue worker | 1,104 ms setup + 45 ms first embedding | 930 MiB RSS after 40 queries, from 25 MiB before setup |
| Long-lived CLI, next 40 individual queries | 5.8 ms p50 / 250.6 ms p95 | 584 MiB peak PHP heap |

The FPM requests each rebuilt the PHP pipeline despite running in the same child. Disk cache and OPcache can help with files and PHP code. They do not retain the ONNX session and tokenizer pipeline across conventional FPM requests. A dedicated queue worker can keep that pipeline for its lifetime, then release it on recycling. The repeated-query CLI probe exhausted a 512 MiB PHP limit and completed with 1 GiB. The RSS figures include the runtime's native allocations. Budget them per active process and leave room for Laravel, other workers and concurrent requests. The long tail and memory growth warrant a sustained load test before capacity planning. These figures are local measurements with disk cache warm and do not predict Linux or Cloud instance performance.

## The bundled local process

| Deployment | How the app reaches the model | Lifetime and cost |
| --- | --- | --- |
| Docker Compose | Ship a pinned CPU `llama-server` with the verified E5 GGUF. Start it with embeddings mode and mean pooling. Put app, backfill worker and embedding service on a private Compose network with no published embedding port. Use `http://embeddings:8080/v1` and a model-ready health check. | One warm model per service replica. PHP workers share it. Model weights can be built into the release image or supplied by a verified read-only volume for an air-gapped install. |
| Laravel Cloud | Stage a compatible Linux runner, libraries and GGUF at build time. Configure an App cluster custom background process bound to `127.0.0.1` and use `http://127.0.0.1:8080/v1`. Verify executable compatibility, memory, readiness and wake behaviour on a preview deployment. | One process per App replica. It shares CPU and memory with web traffic and reloads on replica startup or wake. A separate worker cluster or Managed Queue has its own loopback. A co-located backfill worker can use the App process. An isolated worker needs its own local runner or explicitly configured private routing. |

This uses the published llama.cpp embeddings interface and the Cloud mechanism for a custom background process on the App cluster. The production runner and Cloud process topology are deployment proposals. The benchmark used LM Studio as the local CPU server. [llama.cpp server][llama-server] · [Cloud workers and background processes][cloud-workers] · [Cloud compute and scaling][cloud-compute]

### Synchronous query vector and success criteria

Keep one synchronous vector request for an eligible live context call. The PR checks the live read, releases the database read transaction for inference, then reselects the vault and perimeter before ranking. Reuse that vector for the request, and keep approval, evidence, activity, permission and reviewed-content hash checks in Instituta. Continue to backfill approved lesson vectors through the queue. A queue alone cannot provide a vector for the current response. A long-lived runner keeps the model warm for both paths and lets the application bound its loopback wait. A timeout, overload or absent model should preserve lexical recall for that request without contacting an external provider. Explicit opt-in can still route to an external provider. [Query embedding flow][query-path] · [Reviewed lesson backfill][backfill-path]

Version the model artifact, preprocessing and dimensions together. A backend or preprocessing change requires a fresh index for that version and a new floor. Keep the offline success measures in a reproducible evaluation report or CI artifact, with per-case misses and extras. Require a positive recall gain, zero new false deliveries versus lexical on the held-out cases, and preserved lesson eligibility before enabling the enhancement. Then track useful recall through existing lesson outcome metrics and benchmark p95 on supported Linux targets. The current report establishes the offline reference.

[e5-gguf]: https://huggingface.co/kmgk/multilingual-e5-small-Q8_0-GGUF/tree/3d1b12791a22b9aebd049178d82901a8e2b32124
[bge-gguf]: https://huggingface.co/ggml-org/bge-m3-Q8_0-GGUF/tree/9eba04c5d75ba5a1595e45de734d36bef4e5cb98
[nomic-gguf]: https://huggingface.co/nomic-ai/nomic-embed-text-v2-moe-GGUF/tree/ffbcf4c99e5d617dda10ec8c0e9f75754b0cbb80
[e5-card]: https://huggingface.co/intfloat/multilingual-e5-small
[bge-card]: https://huggingface.co/BAAI/bge-m3
[nomic-card]: https://huggingface.co/nomic-ai/nomic-embed-text-v2-moe
[onnx]: https://huggingface.co/Xenova/multilingual-e5-small/tree/761b726dd34fb83930e26aab4e9ac3899aa1fa78
[context7]: https://context7.com/codewithkyrian/transformers-php
[transformers]: https://github.com/CodeWithKyrian/transformers-php/blob/0.6.2/docs/getting-started.md
[ffi]: https://www.php.net/manual/en/ffi.configuration.php
[cloud-extensions]: https://laravel.com/cloud/docs/environments#php-extensions
[cloud-add-ons]: https://laravel.com/cloud/docs/build-add-ons#available-add-ons
[cloud-filesystem]: https://laravel.com/cloud/docs/environments#filesystem
[cloud-workers]: https://laravel.com/cloud/docs/workers#app-cluster-background-processes
[cloud-compute]: https://laravel.com/cloud/docs/compute
[llama-server]: https://github.com/ggml-org/llama.cpp/blob/master/tools/server/README.md
[query-path]: https://github.com/qiick-io/instituta-core/blob/8004b43960518772eac4af86868d0a279e252320/app/Services/IndexedContractService.php#L3065
[backfill-path]: https://github.com/qiick-io/instituta-core/blob/8004b43960518772eac4af86868d0a279e252320/app/Actions/EmbedAgentLessonAction.php#L63

Instituta: 6 context, 2 search, 3 read, 1 check and 5 feedback calls, useful for lesson evaluation and publication guidance, one context and one feedback call returned a transient database error, and the local default decision was missing from search.

Lessons: recalled 3 (useful 2), applied 2, outcomes 3, proposed 0, problems: the memory-limit lesson arrived after the focused probe.
