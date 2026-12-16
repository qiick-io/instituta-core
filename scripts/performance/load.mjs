import { randomUUID } from 'node:crypto';
import { readFile } from 'node:fs/promises';
import { setTimeout as delay } from 'node:timers/promises';
import { runAgency } from './agency.mjs';

const [origin, manifestPath, mode = 'full', configuration, repetitions] =
    process.argv.slice(2);
const isSmoke = mode === 'smoke';
const isFirstImportOnly = mode === 'agency-import';
const isAgency = mode === 'agency' || isFirstImportOnly;
const concurrencyLevels = isAgency
    ? [Number(configuration ?? 12)]
    : isSmoke
      ? [2]
      : (configuration ?? '10,25,50').split(',').map(Number);
const cycles = Number(repetitions ?? (isSmoke ? 1 : 3));
const runId = randomUUID().slice(0, 8);
const interruption = new AbortController();
for (const signal of ['SIGINT', 'SIGTERM']) {
    process.once(signal, () => interruption.abort());
}
const incidentQuestion =
    'Find harbor release checklist requirements, including staging deployment verification, rollback approval, credential rotation, incident escalation, cache invalidation, database restore, accessibility review, and contract compatibility.';
// Small allowance above the indexed 352-section request baselines, including candidate and frequency lookups.
const smokeQueryCeilings = { context: 103, search: 97, read: 62, propose: 160 };

if (
    !/^http:\/\/127\.0\.0\.1:[0-9]+$/.test(origin ?? '') ||
    !manifestPath ||
    !['full', 'smoke', 'agency', 'agency-import'].includes(mode) ||
    (isAgency && (concurrencyLevels[0] < 6 || concurrencyLevels[0] > 12)) ||
    !Number.isInteger(cycles) ||
    cycles < 1 ||
    cycles > 20 ||
    concurrencyLevels.some(
        (level) => !Number.isInteger(level) || level < 1 || level > 50,
    )
) {
    throw new Error(
        'Usage: node scripts/performance/load.mjs http://127.0.0.1:<port> <fixture.json> [full|smoke|agency|agency-import] [concurrency csv] [cycles]',
    );
}

const manifest = JSON.parse(await readFile(manifestPath, 'utf8'));

if (manifest.agents.length < Math.max(...concurrencyLevels)) {
    throw new Error(
        'The benchmark needs a distinct fixture principal for each concurrent agent.',
    );
}

// Require the fixture router before sending any credentials, and never follow redirects.
async function fixtureIsReady(timeoutMs) {
    try {
        const response = await fetch(`${origin}/__instituta_performance`, {
            redirect: 'error',
            signal: AbortSignal.any([
                AbortSignal.timeout(timeoutMs),
                interruption.signal,
            ]),
        });
        const ready = await response.json();
        return (
            response.ok &&
            ready.ready === true &&
            ready.database === manifest.database
        );
    } catch {
        return false;
    }
}

let isReady = false;
for (
    let attempt = 0;
    attempt < 30 && !isReady && !interruption.signal.aborted;
    attempt++
) {
    isReady = await fixtureIsReady(1000);

    if (!isReady) {
        await delay(200);
    }
}

if (!isReady) {
    throw new Error(
        'The local fixture router did not confirm the expected database.',
    );
}

// Include a multi-term product context with no area filter and a normal context-to-session read.
const cases = [
    {
        name: 'product-context',
        tool: 'context',
        getArguments: (agent) => ({
            q: 'harbor release checklist rollback staging deployment',
            product_id: agent.product,
        }),
    },
    {
        name: 'pinned-batch-read',
        tool: 'read',
        getArguments: (agent, session) => ({
            sections: [
                agent.probe,
                { item: agent.probe.item, anchor: 'implementation' },
                { item: agent.probe.item, anchor: 'verification' },
            ],
            ...(session ? { session } : {}),
        }),
    },
    {
        name: 'product-search',
        tool: 'search',
        getArguments: (agent) => ({
            q: 'harbor release checklist',
            product_id: agent.product,
            mode: 'keyword',
        }),
    },
    {
        name: 'single-section-read',
        tool: 'read',
        getArguments: (agent) => ({
            id: agent.probe.item,
            anchor: agent.probe.anchor,
        }),
    },
    {
        name: 'scope-context',
        tool: 'context',
        getArguments: (agent) => ({
            q:
                agent.scopeType === 'organisation'
                    ? incidentQuestion
                    : 'rollback checklist verify',
            budget: 2000,
        }),
    },
    {
        name: 'scope-search',
        tool: 'search',
        getArguments: (agent) => ({
            q:
                agent.scopeType === 'organisation'
                    ? incidentQuestion
                    : 'compatibility deployment',
            limit: 12,
        }),
    },
    {
        name: 'whole-item-read',
        tool: 'read',
        getArguments: (agent) => ({ id: agent.probe.item }),
    },
    {
        name: 'area-context',
        tool: 'context',
        getArguments: (agent) => ({
            q: 'operating policy harbor',
            product_id: agent.product,
            area: 'rules',
            budget: 1600,
        }),
    },
    {
        name: 'area-search',
        tool: 'search',
        getArguments: (agent) => ({
            q: 'harbor',
            product_id: agent.product,
            area: 'rules',
        }),
    },
    {
        name: 'review-proposal',
        tool: 'propose',
        getArguments: (_agent, _session, requestId) => ({
            action: 'create',
            target: 'native',
            title: 'Review the harbor deployment checklist',
            path: `notes/harbor-${runId}-${requestId}.md`,
            body: '# Harbor deployment checklist\n\nRecord the staging verification with a reviewer before promoting the release.',
        }),
    },
];

function buildRequest(surface, agent, tool, parameters, requestId) {
    if (surface === 'mcp') {
        return [
            '/mcp',
            {
                jsonrpc: '2.0',
                id: requestId,
                method: 'tools/call',
                params: {
                    name: `instituta_${tool}`,
                    arguments: parameters,
                    _meta: {
                        'io.modelcontextprotocol/protocolVersion':
                            manifest.protocolVersion,
                        'io.modelcontextprotocol/clientCapabilities': {},
                        'io.modelcontextprotocol/clientInfo': {
                            name: 'instituta-performance',
                            version: '1',
                        },
                    },
                },
            },
        ];
    }

    if (tool === 'context' || tool === 'search') {
        const query = new URLSearchParams({
            scope: agent.scope,
            ...parameters,
        });
        return [`/api/v1/${tool}?${query}`];
    }

    if (tool === 'propose') {
        return ['/api/v1/proposals', parameters];
    }

    if (parameters.sections) {
        return ['/api/v1/sections', parameters];
    }

    const anchor = parameters.anchor ? `/sections/${parameters.anchor}` : '';
    return [`/api/v1/items/${parameters.id}${anchor}`];
}

function hasExpectedResult(tool, payload, parameters) {
    if (!payload || payload.error) {
        return false;
    }

    switch (tool) {
        case 'context':
            return (
                payload.q === parameters.q &&
                ['sections', 'rules', 'resolved'].some(
                    (field) => payload[field]?.length > 0,
                )
            );
        case 'search':
            return payload.results?.length > 0;
        case 'read':
            if (parameters.sections) {
                return (
                    payload.sections?.length === parameters.sections.length &&
                    payload.sections.every(
                        (entry, index) =>
                            entry.item === parameters.sections[index].item &&
                            entry.section?.anchor ===
                                parameters.sections[index].anchor,
                    )
                );
            }

            return parameters.anchor
                ? (payload.section ?? payload).anchor === parameters.anchor
                : (payload.item ?? payload).id === parameters.id;
        case 'propose':
            return payload.status === 'open' && typeof payload.id === 'string';
        default:
            throw new Error(`Unknown tool ${tool}`);
    }
}

async function call(surface, agent, scenario, session, requestId) {
    const parameters = scenario.getArguments(agent, session, requestId);
    const [path, body] = buildRequest(
        surface,
        agent,
        scenario.tool,
        parameters,
        requestId,
    );
    let outcome;
    let payload;
    let peakBytes;
    let queries;
    let keywordRankings;
    let httpStatus;
    const started = performance.now();
    const startedAtMs = Date.now();

    try {
        const response = await fetch(`${origin}${path}`, {
            method: body ? 'POST' : 'GET',
            body: body && JSON.stringify(body),
            redirect: 'error',
            signal: AbortSignal.any([
                AbortSignal.timeout(30_000),
                interruption.signal,
            ]),
            headers: {
                Authorization: `Bearer ${agent.key}`,
                Accept:
                    surface === 'mcp'
                        ? 'application/json, text/event-stream'
                        : 'application/json',
                ...(body ? { 'Content-Type': 'application/json' } : {}),
                ...(surface === 'mcp'
                    ? {
                          'MCP-Protocol-Version': manifest.protocolVersion,
                          'Mcp-Method': body.method,
                          'Mcp-Name': body.params.name,
                      }
                    : {}),
            },
        });
        httpStatus = response.status;
        peakBytes =
            Number(response.headers.get('X-Performance-Peak-Bytes')) || null;
        queries = Number(response.headers.get('X-Performance-Queries')) || null;
        keywordRankings = Number(
            response.headers.get('X-Performance-Keyword-Rankings'),
        );
        const result = await response.json();
        payload = surface === 'mcp' ? result.result?.structuredContent : result;

        if (!response.ok) {
            outcome =
                result.error?.data?.error ??
                (typeof result.error === 'string'
                    ? result.error
                    : `http_${response.status}`);
        } else if (
            surface === 'mcp' &&
            (result.error || result.result?.isError || result.id !== requestId)
        ) {
            outcome =
                result.result?.content?.[0]?.text?.match(
                    /^\[([a-z_]+)\]/,
                )?.[1] ?? 'rpc_error';
        } else if (
            !peakBytes ||
            !queries ||
            !hasExpectedResult(scenario.tool, payload, parameters)
        ) {
            outcome = 'unexpected_response';
        }
    } catch (error) {
        outcome = interruption.signal.aborted ? 'interrupted' : error.name;
    }

    const milliseconds = performance.now() - started;
    const scenarioName =
        parameters.q === incidentQuestion
            ? `incident-${scenario.tool}`
            : scenario.name;
    return {
        sample: {
            scenario: scenarioName,
            tool: scenario.tool,
            scope: agent.scopeType,
            startedAtMs,
            milliseconds,
            httpStatus,
            peakBytes,
            queries,
            keywordRankings,
            hasSession: Boolean(parameters.session),
            outcome: outcome ?? 'ok',
        },
        session: outcome ? null : payload?.session,
    };
}

function percentile(values, proportion) {
    const ordered = values.toSorted((left, right) => left - right);
    return ordered.length
        ? Number(ordered[Math.ceil(ordered.length * proportion) - 1].toFixed(2))
        : null;
}

function describe(samples) {
    const successes = samples.filter((sample) => sample.outcome === 'ok');
    const latencies = successes.map((sample) => sample.milliseconds);
    const peakMemory = samples
        .filter(
            (sample) =>
                sample.peakBytes !== null && sample.peakBytes !== undefined,
        )
        .map((sample) => sample.peakBytes / 1024 ** 2);
    const errors = Object.groupBy(
        samples.filter((sample) => sample.outcome !== 'ok'),
        (sample) => sample.outcome,
    );

    return {
        calls: samples.length,
        errors: samples.length - successes.length,
        errorRate: (samples.length - successes.length) / samples.length,
        errorClasses: Object.fromEntries(
            Object.entries(errors).map(([outcome, matching]) => [
                outcome,
                matching.length,
            ]),
        ),
        p50Ms: percentile(latencies, 0.5),
        p95Ms: percentile(latencies, 0.95),
        p99Ms: percentile(latencies, 0.99),
        p95PeakMiB: percentile(peakMemory, 0.95),
        maxPeakMiB: percentile(peakMemory, 1),
        maxQueries: percentile(
            samples
                .filter((sample) => sample.queries)
                .map((sample) => sample.queries),
            1,
        ),
    };
}

let requestId = 0;

async function runStage(surface, concurrency, stageCycles, options = {}) {
    const startedAt = new Date().toISOString();
    const agents = options.agents ?? manifest.agents.slice(0, concurrency);
    const stageCases = options.isReadOnly
        ? cases.filter((scenario) => scenario.tool !== 'propose')
        : cases;
    let issued = 0;
    const results = await Promise.all(
        agents.map(async (agent, position) => {
            const samples = [];

            workload: for (
                let cycle = 0;
                !interruption.signal.aborted &&
                (cycle < stageCycles || options.keepReading?.());
                cycle++
            ) {
                let session = null;
                // Rotate the agent's starting pair to avoid a fleet of synchronized, identical requests.
                const offset = (position % 5) * 2;

                for (
                    let index = 0;
                    index < stageCases.length && !interruption.signal.aborted;
                    index++
                ) {
                    const scenario =
                        stageCases[(index + offset) % stageCases.length];

                    if (scenario.tool === 'propose' && !agent.canPropose) {
                        continue;
                    }

                    if (
                        options.maximumReads !== undefined &&
                        issued >= options.maximumReads &&
                        !options.keepReading?.()
                    ) {
                        break workload;
                    }

                    options.onRequest?.(issued);
                    issued++;
                    const result = await call(
                        surface,
                        agent,
                        scenario,
                        session,
                        ++requestId,
                    );
                    samples.push(result.sample);

                    if (scenario.name === 'product-context') {
                        session = result.session;
                    }
                }

                if (options.burstPauseMs) {
                    await delay(options.burstPauseMs);
                }
            }

            return samples;
        }),
    );

    const samples = results.flat();
    return {
        surface,
        concurrency,
        startedAt,
        finishedAt: new Date().toISOString(),
        samples,
        tools: Object.fromEntries(
            Object.entries(
                Object.groupBy(samples, (sample) => sample.tool),
            ).map(([tool, matching]) => [tool, describe(matching)]),
        ),
        scenarios: Object.fromEntries(
            Object.entries(
                Object.groupBy(samples, (sample) => sample.scenario),
            ).map(([name, matching]) => [name, describe(matching)]),
        ),
    };
}

const startedAt = new Date().toISOString();
const stages = [];
const failures = [];

if (isAgency) {
    stages.push(
        ...(await runAgency({
            origin,
            manifest,
            runId,
            concurrency: concurrencyLevels[0],
            isFirstImportOnly,
            runStage,
            describe,
            signal: interruption.signal,
        })),
    );
}

measure: for (const surface of isAgency ? [] : ['mcp', 'api']) {
    if (mode === 'full') {
        await runStage(surface, Math.min(2, ...concurrencyLevels), 1);
    }

    for (const concurrency of concurrencyLevels) {
        if (interruption.signal.aborted) {
            break measure;
        }

        process.stderr.write(
            `Measuring ${surface} at ${concurrency} concurrent agents\n`,
        );
        stages.push(await runStage(surface, concurrency, cycles));

        if (interruption.signal.aborted) {
            break measure;
        }

        if (!(await fixtureIsReady(5000))) {
            failures.push(
                `Fixture stopped responding after ${surface}/${concurrency}. Remaining stages were skipped.`,
            );
            break measure;
        }
    }
}

if (interruption.signal.aborted) {
    failures.push(
        'The run was interrupted. The last stage may contain partial measurements.',
    );
}

for (const stage of stages) {
    for (const write of stage.writes ?? []) {
        if (write.outcome !== 'ok') {
            failures.push(
                `${stage.workload}/${write.operation}: ${write.message}`,
            );
        }
    }

    for (const [tool, measurements] of Object.entries(stage.tools)) {
        if (measurements.errors > 0) {
            failures.push(
                `${stage.surface}/${stage.concurrency}/${tool}: ${measurements.errors} errors`,
            );
        }

        if (
            stage.surface === 'mcp' &&
            stage.concurrency === 25 &&
            (measurements.p95Ms === null || measurements.p95Ms >= 300)
        ) {
            failures.push(
                `mcp/25/${tool}: p95 ${measurements.p95Ms} ms exceeds the <300 ms target`,
            );
        }
    }

    if (isSmoke) {
        for (const sample of stage.samples) {
            if (
                ['context', 'search'].includes(sample.tool) &&
                sample.keywordRankings !== 1
            ) {
                failures.push(
                    `${stage.surface}/${sample.scenario}: expected one keyword ranking query, observed ${sample.keywordRankings}`,
                );
            }

            if (sample.scenario === 'pinned-batch-read' && !sample.hasSession) {
                failures.push(
                    `${stage.surface}: product context did not supply a session for the pinned batch`,
                );
            }

            if (sample.queries > smokeQueryCeilings[sample.tool]) {
                failures.push(
                    `${stage.surface}/${sample.scenario}: ${sample.queries} queries exceed the ${smokeQueryCeilings[sample.tool]}-query ceiling`,
                );
            }
        }
    }
}

process.stdout.write(
    `${JSON.stringify({ startedAt, finishedAt: new Date().toISOString(), sections: manifest.sections, cycles, stages, failures }, null, 2)}\n`,
);
process.exitCode = Number(failures.length > 0);
