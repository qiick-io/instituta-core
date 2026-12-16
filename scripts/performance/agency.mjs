import { spawn } from 'node:child_process';
import { mkdir, mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const writerScript = fileURLToPath(
    new URL('./agency-writer.php', import.meta.url),
);
const developerCount = 6;
const readsPerWrite = 99;
const dailyWrites = [
    ['propose', 0],
    ['sync', 0],
    ['publish', 0],
    ['import', 1],
    ['propose', 1],
    ['import', 2],
    ['publish', 1],
];

/** Use the same fixed cohort for the idle control, daily load and first import. */
export async function runAgency({
    origin,
    manifest,
    runId,
    concurrency,
    isFirstImportOnly,
    runStage,
    describe,
    signal,
}) {
    // The fixture distributes its principal list across four organisations in round-robin order.
    const developers = manifest.agents
        .filter((_agent, position) => position % 4 === 0)
        .slice(0, developerCount);
    if (
        developers.length !== developerCount ||
        developers[0].scopeType !== 'organisation'
    ) {
        throw new Error(
            'Seed at least six developer principals in the first fixture organisation.',
        );
    }

    const agents = Array.from(
        { length: concurrency },
        (_unused, position) => developers[position % developerCount],
    );
    const {
        INSTITUTA_PERF_MYSQL_ADMIN_USER: adminUser,
        INSTITUTA_PERF_MYSQL_ADMIN_PASSWORD: adminPassword,
        ...fixtureEnvironment
    } = process.env;
    if (!adminUser || !adminPassword) {
        throw new Error(
            'Provide the fixture administrator credentials for the MySQL lock counters.',
        );
    }

    const folder = await mkdtemp(join(tmpdir(), 'instituta-perf-agency-'));
    const owner = agents[0];
    const write = (operation, sequence = 0) =>
        new Promise((resolve) => {
            const startedAtMs = Date.now();
            const fail = (error) =>
                resolve({
                    operation,
                    outcome: 'failed',
                    message: error.message,
                    startedAtMs,
                    finishedAtMs: Date.now(),
                });
            const writer = spawn('php', [writerScript], {
                env: {
                    ...fixtureEnvironment,
                    INSTITUTA_LOCAL_SOURCE_ROOT: folder,
                    ...(operation === 'counters'
                        ? { DB_USERNAME: adminUser, DB_PASSWORD: adminPassword }
                        : {}),
                },
                signal,
            });
            let output = '';
            let diagnostics = '';
            writer.stdout.setEncoding('utf8').on('data', (text) => {
                output += text;
            });
            writer.stderr.setEncoding('utf8').on('data', (text) => {
                diagnostics += text;
            });
            writer.on('error', fail);
            writer.on('close', (status) => {
                try {
                    if (status !== 0) {
                        throw new Error(
                            `The fixture ${operation} process exited ${status}. ${diagnostics.slice(-1000)}`,
                        );
                    }

                    resolve(JSON.parse(output.trim()));
                } catch (error) {
                    fail(error);
                }
            });
            writer.stdin.on('error', fail);
            writer.stdin.end(
                JSON.stringify({
                    operation,
                    sequence,
                    origin,
                    folder,
                    runId,
                    key: owner.key,
                    scope: owner.scope,
                }),
            );
        });

    const maximumReads = readsPerWrite * dailyWrites.length;
    const readOptions = {
        agents,
        isReadOnly: true,
        maximumReads,
        burstPauseMs: 350,
    };
    const cycles = Math.ceil(maximumReads / agents.length);
    const counters = async () => {
        if (signal.aborted) {
            return {};
        }

        const result = await write('counters');
        if (signal.aborted) {
            return {};
        }

        if (result.outcome === 'failed' || Object.keys(result).length !== 3) {
            throw new Error(
                result.message ??
                    'MySQL did not report all three InnoDB lock counters.',
            );
        }

        return result;
    };

    function summarize(stage, name, writes, before, after) {
        const overlapping = stage.samples.filter((sample) =>
            writes.some(
                (write) =>
                    sample.startedAtMs <
                        (write.committedAtMs ?? write.finishedAtMs) &&
                    sample.startedAtMs + sample.milliseconds >=
                        write.startedAtMs,
            ),
        );
        const lockCounters = Object.fromEntries(
            Object.entries(after).map(([field, value]) => [
                field,
                Number(value) - Number(before[field]),
            ]),
        );
        return {
            ...stage,
            workload: name,
            writes,
            lockCounters,
            overlappingReads: Object.fromEntries(
                Object.entries(
                    Object.groupBy(overlapping, (sample) => sample.tool),
                ).map(([tool, samples]) => [tool, describe(samples)]),
            ),
        };
    }

    try {
        await Promise.all(
            ['daily', 'first'].map((directory) =>
                mkdir(join(folder, directory)),
            ),
        );
        const prepared = await write('prepare');
        if (signal.aborted) {
            return [];
        }

        if (prepared.outcome !== 'ok') {
            throw new Error(prepared.message);
        }

        process.stderr.write('Measuring agency idle reads\n');
        const idleBefore = await counters();
        const idle = summarize(
            await runStage('mcp', agents.length, cycles, readOptions),
            'idle',
            [],
            idleBefore,
            await counters(),
        );

        if (signal.aborted) {
            return [idle];
        }

        const stages = [idle];
        if (!isFirstImportOnly) {
            process.stderr.write(
                'Measuring agency daily reads with one write per 99 reads\n',
            );
            const dailyBefore = await counters();
            const events = [];
            let writeQueue = Promise.resolve();
            const dailyReads = await runStage('mcp', agents.length, cycles, {
                ...readOptions,
                onRequest: (issued) => {
                    if (issued % readsPerWrite === 0) {
                        const [operation, sequence] =
                            dailyWrites[issued / readsPerWrite];
                        writeQueue = writeQueue.then(async () => {
                            if (!signal.aborted) {
                                events.push(await write(operation, sequence));
                            }
                        });
                    }
                },
            });
            await writeQueue;
            stages.push(
                summarize(
                    dailyReads,
                    'daily',
                    events,
                    dailyBefore,
                    await counters(),
                ),
            );
        }

        if (signal.aborted) {
            return stages;
        }

        process.stderr.write(
            'Measuring agency reads during the first import\n',
        );
        const importBefore = await counters();
        let isImportRunning = true;
        const importOperation = write('first-import');
        importOperation.then(
            () => {
                isImportRunning = false;
            },
            () => {
                isImportRunning = false;
            },
        );
        const importReads = await runStage('mcp', agents.length, cycles, {
            ...readOptions,
            keepReading: () => isImportRunning,
        });
        const firstImport = summarize(
            importReads,
            'first-import',
            [await importOperation],
            importBefore,
            await counters(),
        );

        return [...stages, firstImport];
    } finally {
        await rm(folder, { recursive: true, force: true });
    }
}
