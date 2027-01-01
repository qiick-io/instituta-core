# Local embeddings for lesson recall

**1 January 2027 · Research against [PR #1051 at `8004b4396`](https://github.com/qiick-io/instituta-core/tree/8004b43960518772eac4af86868d0a279e252320)**

## Recommendation

Make **multilingual-e5-small Q8_0 served by a bundled CPU-only llama.cpp process** the default embedding provider. Ship the pinned model and runner with the supported deployment artifacts so a fresh install can work offline, without a model account, an API key, or a separately provisioned service. Keep the OpenAI-compatible provider as an explicit operator choice. E5 was the smallest and fastest model measured. BGE-M3 recovered more omissions per false delivery at the exploratory floors, with a larger download and higher tail latency.

Keep lesson recall lexical until the local semantic path improves recall without adding false deliveries on independent labelled tasks. The three conservative floors reproduced every baseline miss and extra. All lower floors tested added false deliveries. In particular, E5's 11 recovered lessons at 0.820 came with 84 more unwanted deliveries. The abstention-only follow-up found one additional English lesson with BGE-M3 on the fresh holdout, from 2/8 to 3/8, with the same false deliveries. Neither model recovered any of the four Italian positives. Keep lexical delivery on the strength of the current sample and use 0.895 for further E5 evaluation.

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

In each dataset row, the first value is recall and the second is the extra delivery count. At intermediate BGE-M3 0.650, recall was 101/120 with 10 extra deliveries and 3/87 false controls. A threshold alone failed to add useful recall at baseline precision in this sample. The follow-up below tests a fallback limited to lexical abstentions and one candidate. The pilot also deliberately uses lexical matching for explicit focuses and pinned follow-ups, including several misses here. The sample supports a deployment choice and a precision gate. It cannot establish production recall rates.

## Follow-up · One lesson after lexical abstention

This experiment ran the same seven datasets with a stricter fallback in the temporary harness. It attempted lexical delivery first. Only if the response still had no lesson could a fresh, unfocused context call rank semantic candidates, and it could claim at most one lesson. The original approval, product, audience, governing-rule and session checks still applied. The harness reused the query vector already available for live context and read the earlier E5 and BGE-M3 vectors from disk in the focused SQLite runs. The comparison measured delivery quality with the query embedding in its existing place in the request.

We replayed floors from 0.001 to 1.000 at 0.001 increments against each model's top eligible delivery and recorded cosine. The replay accounted for an opening call's delivery when a labelled follow-up used that session. Calibration used only coding, independent review, reviewed wording and general. The chosen floor was the lowest sample point among those with greatest calibration recall and zero new non-gold case–lesson pairs, including session-opening controls. The remaining three evaluated the frozen floors. Across the 207 cases and their session openers, the highest scored fallback was 0.89425 for E5 and 0.65978 for BGE-M3. Both scores were below their chosen floors, so the seven-dataset results at those floors are the exact lexical outputs. The fixed floors also ran directly in the fresh holdout.

The cells show **recall · extra deliveries · false controls**. At the selected floors, both models matched lexical output case by case on the seven datasets, including the three earlier wording sets. Lowering either floor by 0.001 introduced a new false delivery without any recall gain. At E5 0.894, an unused-class removal task received a lesson about improving mutation coverage. At BGE-M3 0.659, an English delivery-delay task triggered an Italian order-status lesson.

### Multilingual E5-small

| Dataset | Lexical | 0.800 | 0.820 | 0.850 | 0.875 | **0.895 chosen** |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| Coding | 21/21 · 2 · 0/10 | 21/21 · 3 · 1/10 | 21/21 · 3 · 1/10 | 21/21 · 3 · 1/10 | 21/21 · 2 · 0/10 | 21/21 · 2 · 0/10 |
| Independent review | 30/31 · 5 · 0/11 | 30/31 · 8 · 2/11 | 30/31 · 7 · 1/11 | 30/31 · 7 · 1/11 | 30/31 · 5 · 0/11 | 30/31 · 5 · 0/11 |
| Reviewed wording | 6/8 · 0 · 0/9 | 5/8 · 3 · 3/9 | 6/8 · 1 · 1/9 | 6/8 · 0 · 0/9 | 6/8 · 0 · 0/9 | 6/8 · 0 · 0/9 |
| General | 30/32 · 1 · 1/26 | 32/32 · 20 · 20/26 | 32/32 · 19 · 19/26 | 32/32 · 8 · 8/26 | 32/32 · 4 · 4/26 | 30/32 · 1 · 1/26 |
| Existing paraphrases | 7/12 · 1 · 1/15 | 10/12 · 4 · 4/15 | 10/12 · 4 · 4/15 | 8/12 · 3 · 3/15 | 7/12 · 1 · 1/15 | 7/12 · 1 · 1/15 |
| Additional Italian | 3/8 · 0 · 0/8 | 4/8 · 8 · 4/8 | 4/8 · 3 · 2/8 | 3/8 · 0 · 0/8 | 3/8 · 0 · 0/8 | 3/8 · 0 · 0/8 |
| Additional English paraphrases | 3/8 · 0 · 0/8 | 5/8 · 7 · 5/8 | 5/8 · 5 · 4/8 | 4/8 · 0 · 0/8 | 3/8 · 0 · 0/8 | 3/8 · 0 · 0/8 |
| **All seven** | 100/120 · 9 · 2/87 | 107/120 · 53 · 39/87 | 108/120 · 42 · 32/87 | 104/120 · 21 · 13/87 | 102/120 · 12 · 5/87 | 100/120 · 9 · 2/87 |

### BGE-M3

| Dataset | Lexical | 0.500 | 0.560 | 0.600 | 0.650 | **0.660 chosen** |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| Coding | 21/21 · 2 · 0/10 | 21/21 · 3 · 1/10 | 21/21 · 3 · 1/10 | 21/21 · 3 · 1/10 | 21/21 · 2 · 0/10 | 21/21 · 2 · 0/10 |
| Independent review | 30/31 · 5 · 0/11 | 30/31 · 5 · 0/11 | 30/31 · 5 · 0/11 | 30/31 · 5 · 0/11 | 30/31 · 5 · 0/11 | 30/31 · 5 · 0/11 |
| Reviewed wording | 6/8 · 0 · 0/9 | 6/8 · 1 · 1/9 | 6/8 · 0 · 0/9 | 6/8 · 0 · 0/9 | 6/8 · 0 · 0/9 | 6/8 · 0 · 0/9 |
| General | 30/32 · 1 · 1/26 | 32/32 · 16 · 16/26 | 32/32 · 9 · 9/26 | 32/32 · 3 · 3/26 | 30/32 · 2 · 2/26 | 30/32 · 1 · 1/26 |
| Existing paraphrases | 7/12 · 1 · 1/15 | 10/12 · 3 · 3/15 | 9/12 · 2 · 2/15 | 7/12 · 1 · 1/15 | 7/12 · 1 · 1/15 | 7/12 · 1 · 1/15 |
| Additional Italian | 3/8 · 0 · 0/8 | 7/8 · 4 · 3/8 | 5/8 · 1 · 0/8 | 4/8 · 0 · 0/8 | 3/8 · 0 · 0/8 | 3/8 · 0 · 0/8 |
| Additional English paraphrases | 3/8 · 0 · 0/8 | 7/8 · 5 · 4/8 | 6/8 · 1 · 1/8 | 5/8 · 0 · 0/8 | 4/8 · 0 · 0/8 | 3/8 · 0 · 0/8 |
| **All seven** | 100/120 · 9 · 2/87 | 113/120 · 37 · 28/87 | 109/120 · 21 · 13/87 | 105/120 · 12 · 5/87 | 101/120 · 10 · 3/87 | 100/120 · 9 · 2/87 |

The abstention rule reduced E5's extra deliveries from 93 to 42 at 0.820, while recall moved from 111 to 108. For BGE-M3 at 0.560, it reduced extras from 23 to 21 and retained 109 recalls. The false-control counts stayed at 32/87 and 13/87 respectively. At E5 0.800, six otherwise unrelated session-opening calls delivered a lesson, and one later gold follow-up was suppressed by session deduplication. Those opening calls sit outside the labelled case denominators in the tables. The other displayed thresholds produced no such opening deliveries.

### Fresh bilingual holdout

The 16 queries contain four positive task starts and four close negative controls in each language. The wording and product scopes were frozen before reopening the fixture corpus, looking at scores or assigning gold labels. The author knew the task topics from the first study. The scored corpus reused seven approved fixtures from reviewed wording and the two earlier research sets, with a single CI polling lesson. Only the 16 fresh queries per model required new embeddings. Those ran locally in LM Studio and populated a separate cache before any holdout scoring. The floors were selected on the original calibration datasets and replayed once on this holdout.

| Language | Lexical | E5 at 0.895 | BGE-M3 at 0.660 |
| --- | ---: | ---: | ---: |
| English | 2/4 · 1 · 1/4 | 2/4 · 1 · 1/4 | 3/4 · 1 · 1/4 |
| Italian | 0/4 · 0 · 0/4 | 0/4 · 0 · 0/4 | 0/4 · 0 · 0/4 |
| **Both** | 2/8 · 1 · 1/8 | 2/8 · 1 · 1/8 | 3/8 · 1 · 1/8 |

<details>
<summary>Frozen task starts, labels and deliveries</summary>

| Case | Task start | Expected lesson | Lexical | E5 | BGE-M3 |
| --- | --- | --- | --- | --- | --- |
| EN01 | Before I apply this schema patch, can you check whether the settings in this checkout would point the command at a database another checkout is already using? | Check worktree database | Check worktree database | Check worktree database | Check worktree database |
| EN02 | The test stashes sample uploads on disk. A failure jumps past the last line of the spec and leaves those files behind. Make the cleanup unconditional. | Clean up test directories | — | — | Clean up test directories |
| EN03 | The ZIP builder crashed last night. The retry sees a file at the destination and treats the half-built download as a completed one. | Remove incomplete export before retry | — | — | — |
| EN04 | Running the same command after opening this checkout through an alias appears to affect a different branch. Check which directory the shell is really using before proceeding. | Resolve physical checkout path | Resolve physical checkout path | Resolve physical checkout path | Resolve physical checkout path |
| EN05 | Set up a persistent SQLite mount for this checkout so its data survives container restarts. The schema is already current. | Abstain | Check worktree database | Check worktree database | Check worktree database |
| EN06 | The attachment upload flow refuses files after an aborted submission. Find where the browser keeps the pending upload state and reset it. | Abstain | — | — | — |
| EN07 | The archive I downloaded successfully is too large for email. Can you change the compression settings and compare output size? | Abstain | — | — | — |
| EN08 | Two Git branches disagree on the order of the menu items. Pin down the intended order before tweaking the UI snapshot. | Abstain | — | — | — |
| IT01 | Il controllo della compilazione continua a interrogare GitHub finché il job è in attesa. Quando finisce, il client ha già esaurito le richieste disponibili. | Space out CI status checks | — | — | — |
| IT02 | Per un file generato dall'applicazione dobbiamo poter risalire al momento in cui è stato scaricato e a chi l'ha ritirato. | Audit downloads | — | — | — |
| IT03 | La prova delle miniature si interrompe con un'eccezione e lascia dietro di sé i file di appoggio. Vorrei rilasciare quello spazio in ogni caso. | Clean up preview test directories | — | — | — |
| IT04 | Il nuovo processo riparte dopo un errore, ma trova già sul disco il contenitore di esportazione incompleto e lo riusa. | Remove incomplete export before retry | — | — | — |
| IT05 | Il job di GitHub ha successo. Aggiorna il badge che ne mostra l'esito nella pagina del progetto. | Abstain | — | — | — |
| IT06 | Una persona riesce a scaricare correttamente il documento. Aggiungi la traduzione italiana alla conferma che compare nella pagina. | Abstain | — | — | — |
| IT07 | La miniatura di un allegato continua a mostrare l'immagine precedente dopo un aggiornamento. Controlla l'invalidazione della cache. | Abstain | — | — | — |
| IT08 | Nella coda degli export voglio bloccare un secondo clic mentre la richiesta è in attesa. Il file viene scritto correttamente. | Abstain | — | — | — |

</details>

BGE-M3's only gain was EN02, which matched the test cleanup lesson at cosine 0.66059. Its score cleared the floor by less than 0.001. The SQLite-mount control EN05 was an existing lexical false delivery shared by all three runs. This single English recovery and the Italian misses support keeping lexical delivery active while testing a larger independent multilingual set. BGE-M3 remains a quality comparator to the smaller E5 deployment candidate.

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

Instituta: 9 context, 3 search, 4 read, 2 check and 6 feedback calls across both runs, useful for evaluation and publication guidance. The first run had a transient database error and a missing local default decision. The follow-up opened with lesson recall unavailable and a retry found no match.

Lessons: recalled 3 (useful 2), applied 2, outcomes 3, proposed 0, problems: the memory-limit lesson arrived after the first focused probe and the follow-up recalled no lessons.
