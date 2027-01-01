import { randomUUID } from 'node:crypto';
import { readFile } from 'node:fs/promises';

const [origin, manifestPath, requestedBursts = '5'] = process.argv.slice(2);
const burstCount = Number(requestedBursts);
const clients = 10;
const task =
    'Prepare the harbor database restore and verify the snapshot inventory.';
const unrelatedTask =
    'Review the Beacon keyboard navigation and accessibility checklist.';

if (
    !origin ||
    !manifestPath ||
    !Number.isSafeInteger(burstCount) ||
    burstCount < 1
) {
    throw new Error(
        'Usage: node scripts/performance/mcp-burst.mjs <loopback origin> <fixture.json> [bursts]',
    );
}

const url = new URL(origin);
if (
    url.protocol !== 'http:' ||
    url.hostname !== '127.0.0.1' ||
    url.pathname !== '/'
) {
    throw new Error('Use the loopback PHP performance router.');
}

const manifest = JSON.parse(await readFile(manifestPath, 'utf8'));
const ready = await fetch(new URL('/__instituta_performance', url), {
    redirect: 'error',
});
if (
    !ready.ok ||
    !/^instituta_perf_[a-z0-9_]+$/.test(manifest.database) ||
    (await ready.json()).database !== manifest.database
) {
    throw new Error(
        'The performance router must use the same fixture database as the manifest.',
    );
}
const agent = manifest.agents.find(
    (entry) => entry.scopeType === 'organisation' && entry.canPropose,
);
if (!agent) {
    throw new Error(
        'The fixture needs an organisation credential that can propose.',
    );
}

const samples = [];
const run = randomUUID();
let sequence = 0;

async function call(tool, args, stage = tool) {
    const id = ++sequence;
    const started = performance.now();
    let outcome = 'ok';
    let queries = null;
    let payload;
    try {
        const response = await fetch(new URL('/mcp', url), {
            method: 'POST',
            redirect: 'error',
            signal: AbortSignal.timeout(25_000),
            headers: {
                Authorization: `Bearer ${agent.key}`,
                Accept: 'application/json, text/event-stream',
                'Content-Type': 'application/json',
                'MCP-Protocol-Version': manifest.protocolVersion,
                'Mcp-Method': 'tools/call',
                'Mcp-Name': `instituta_${tool}`,
            },
            body: JSON.stringify({
                jsonrpc: '2.0',
                id,
                method: 'tools/call',
                params: {
                    name: `instituta_${tool}`,
                    arguments: args,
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
            }),
        });
        queries = Number(response.headers.get('X-Performance-Queries'));
        const body = await response.json();
        if (!response.ok || body.error || body.result?.isError) {
            outcome =
                body.result?.content?.[0]?.text?.match(/^\[([a-z_]+)\]/)?.[1] ??
                body.error?.data?.code ??
                `http_${response.status}`;
        } else {
            payload = body.result?.structuredContent;
            if (!payload || body.id !== id) {
                outcome = 'unexpected_response';
            } else if (
                tool === 'context' &&
                payload.lessons_reason === 'unavailable'
            ) {
                outcome = 'recall_unavailable';
            } else if (tool === 'context' && !payload.session) {
                outcome = 'session_missing';
            }
        }
    } catch (error) {
        outcome = error.name;
    } finally {
        samples.push({
            stage,
            outcome,
            queries,
            milliseconds: performance.now() - started,
            lessons: payload?.lessons?.length ?? 0,
        });
    }
    return payload;
}

for (let burst = 0; burst < burstCount; burst++) {
    // All clients are in the same organisation on the same credential, with a session per task.
    const sessions = await Promise.all(
        Array.from({ length: clients }, (_, position) =>
            call(
                'context',
                {
                    q: position % 2 === 0 ? task : unrelatedTask,
                    product_id: agent.product,
                    activity_type: 'coding',
                    budget: 8000,
                },
                'context_start',
            ),
        ),
    );
    const mixed = [
        (session) =>
            call(
                'context',
                session
                    ? {
                          session,
                          lesson_focus:
                              'Verify the harbor database restore snapshot inventory.',
                      }
                    : {
                          q: task,
                          product_id: agent.product,
                          activity_type: 'coding',
                          lesson_focus:
                              'Verify the harbor database restore snapshot inventory.',
                      },
                'context_focus',
            ),
        (session) => call('search', { q: 'harbor release checklist', session }),
        (session) => call('read', { id: agent.probe.item, session }),
        () =>
            call('feedback', {
                kind: 'missing',
                summary:
                    'Synthetic benchmark feedback for the harbor checklist.',
            }),
        () =>
            call('propose', {
                action: 'create',
                target: 'native',
                title: 'Review the harbor deployment checklist',
                path: `notes/harbor-${run}-${sequence}.md`,
                body: '# Harbor checklist\n\nVerify staging before the release.',
            }),
    ];
    await Promise.all(
        sessions.map((pack, position) =>
            mixed[position % mixed.length](pack?.session),
        ),
    );
}

function percentile(values, fraction) {
    const sorted = values.toSorted((first, second) => first - second);
    return Math.round(sorted[Math.ceil(sorted.length * fraction) - 1] ?? 0);
}

function summarize(rows) {
    const outcomes = Object.fromEntries(
        Object.entries(Object.groupBy(rows, (row) => row.outcome)).map(
            ([outcome, entries]) => [outcome, entries.length],
        ),
    );
    const latencies = rows.map((row) => row.milliseconds);
    const partial =
        (outcomes.recall_unavailable ?? 0) + (outcomes.session_missing ?? 0);
    return {
        calls: rows.length,
        p50Ms: percentile(latencies, 0.5),
        p95Ms: percentile(latencies, 0.95),
        p50Queries: percentile(
            rows.flatMap((row) => (row.queries === null ? [] : [row.queries])),
            0.5,
        ),
        errorRate: (rows.length - (outcomes.ok ?? 0) - partial) / rows.length,
        partialRate: partial / rows.length,
        lessons: rows.reduce((total, row) => total + row.lessons, 0),
        outcomes,
    };
}
console.log(
    JSON.stringify(
        {
            concurrency: clients,
            bursts: burstCount,
            total: summarize(samples),
            stages: Object.fromEntries(
                Object.entries(Object.groupBy(samples, (row) => row.stage)).map(
                    ([stage, rows]) => [stage, summarize(rows)],
                ),
            ),
        },
        null,
        2,
    ),
);
