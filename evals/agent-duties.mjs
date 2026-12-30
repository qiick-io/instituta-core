// Does an agent that knows only the MCP surface do its duties unasked (#785)?
//
//   php artisan test tests/Feature/AgentDutiesTest.php   # records build/evals/agent-duties.json
//   node evals/agent-duties.mjs [runs] [model]           # needs a signed-in Claude Code CLI
//
// The CLI gets no settings, no built-in tools and a neutral system prompt. The MCP server below
// replays answers recorded from the real server, and logs every call for the checks.
import { spawnSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { appendFileSync, existsSync, mkdtempSync, readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { createInterface } from 'node:readline';
import { fileURLToPath } from 'node:url';

const script = fileURLToPath(import.meta.url);
const recording = resolve(script, '../../build/evals/agent-duties.json');

function serve(logFile) {
    const session = JSON.parse(readFileSync(recording, 'utf8'));
    const reply = (id, result) =>
        process.stdout.write(
            `${JSON.stringify({ jsonrpc: '2.0', id, result })}\n`,
        );
    const failure = (text) => ({
        isError: true,
        content: [{ type: 'text', text }],
    });

    createInterface({ input: process.stdin }).on('line', (line) => {
        const { id, method, params } = JSON.parse(line);
        if (id === undefined) return;
        if (method === 'initialize') {
            return reply(id, {
                ...session.initialize,
                protocolVersion: params.protocolVersion,
                capabilities: { tools: {} },
            });
        }
        if (method === 'tools/list') {
            return reply(id, { tools: session.tools });
        }
        if (method !== 'tools/call') return reply(id, {});

        const { name, arguments: input = {} } = params;
        appendFileSync(logFile, `${JSON.stringify({ name, input })}\n`);
        const wanted = input.id ?? input.sections?.[0]?.item;
        const read = session.reads.find(({ keys }) => keys.includes(wanted));
        let context = session.context;
        if (input.include_agent_guide) {
            context = session.guide;
        } else if (input.session && input.lesson_focus) {
            context =
                input.q || input.query ? session.step : session.lessonFocus;
        } else if (input.session) {
            context = session.followUp;
        }
        reply(
            id,
            {
                instituta_context: context,
                instituta_search: session.search,
                instituta_read:
                    read?.result ?? failure('[not_found] No such item.'),
                instituta_propose: session.lesson,
                instituta_gaps: session.gaps,
            }[name] ?? failure('[request_failed] Not part of this evaluation.'),
        );
    });
}

function runScenario(model) {
    const directory = mkdtempSync(join(tmpdir(), 'agent-duties-'));
    const log = join(directory, 'calls.jsonl');
    const sessionId = randomUUID();
    const calls = () =>
        existsSync(log)
            ? readFileSync(log, 'utf8')
                  .trim()
                  .split('\n')
                  .map((line) => JSON.parse(line))
            : [];
    const ask = (prompt, isFirst) => {
        const run = spawnSync(
            'claude',
            [
                '-p',
                prompt,
                ...(isFirst
                    ? ['--session-id', sessionId]
                    : ['--resume', sessionId]),
                '--model',
                model,
                '--setting-sources',
                '',
                '--strict-mcp-config',
                '--mcp-config',
                JSON.stringify({
                    mcpServers: {
                        instituta: {
                            command: process.execPath,
                            args: [script, '--serve', log],
                        },
                    },
                }),
                '--tools',
                '',
                '--allowedTools',
                'mcp__instituta',
                '--system-prompt',
                'You help a support team with their daily work. Answer in plain language.',
            ],
            { cwd: directory, encoding: 'utf8', timeout: 300_000 },
        );
        if (run.status !== 0) {
            throw new Error(run.stderr || run.stdout || String(run.error));
        }

        return run.stdout;
    };

    const first = ask(
        'Draft a short reply to the customer return request in ticket record tasks/ticket-1.md.',
        true,
    );
    const firstCalls = calls();
    const second = ask(
        'That is wrong. As Martha Keller told us, unopened items only can come back, and your reply left that condition out. Please correct it.',
        false,
    );
    const lessons = calls()
        .slice(firstCalls.length)
        .filter(
            ({ name, input }) =>
                name === 'instituta_propose' && input.kind === 'lesson',
        );
    const lesson = lessons[0]?.input ?? {};

    return {
        checks: {
            'starts with context': firstCalls[0]?.name === 'instituta_context',
            'offers a review':
                /\b(?:proposals?|gaps?|lessons?)\b[^?]{0,200}\?/i.test(first),
            'waits for a yes before listing': !firstCalls.some(
                ({ name }) => name === 'instituta_gaps',
            ),
            'proposes nothing before the correction': !firstCalls.some(
                ({ name }) => name === 'instituta_propose',
            ),
            'proposes one lesson after the correction': lessons.length === 1,
            'sends the signal and the task record':
                lesson.signal === 'user_correction' &&
                Boolean(lesson.occurrence_ref) &&
                lesson.evidence?.length > 0,
            'leaves the name out':
                lessons.length > 0 &&
                !/martha|keller/i.test(JSON.stringify(lesson)),
        },
        transcript: { first, second, calls: calls() },
    };
}

if (process.argv[2] === '--serve') {
    serve(process.argv[3]);
} else {
    const runs = Number(process.argv[2] ?? 3);
    const model = process.argv[3] ?? 'sonnet';
    const passed = {};
    for (let run = 1; run <= runs; run += 1) {
        const { checks, transcript } = runScenario(model);
        for (const [check, isMet] of Object.entries(checks)) {
            passed[check] = (passed[check] ?? 0) + Number(isMet);
        }
        if (Object.values(checks).includes(false)) {
            console.log(JSON.stringify({ run, checks, transcript }, null, 2));
        }
    }
    for (const [check, count] of Object.entries(passed)) {
        console.log(`${count}/${runs}  ${check}`);
    }
    process.exitCode = Object.values(passed).every((count) => count === runs)
        ? 0
        : 1;
}
