/// <reference types="node" />
import { readFileSync } from 'node:fs';
import { describe, expect, it, vi } from 'vite-plus/test';

const SET_ID = '01a2aeed-5fd3-70ed-9c77-33a2f7cd9420';

type Listener = (event: object) => void;

/** Runs the real worker file with a stand-in for the browser. */
function startWorker() {
    const listeners: Record<string, Listener> = {};
    const showNotification = vi.fn();
    const openWindow = vi.fn();
    const worker = {
        addEventListener: (name: string, listener: Listener) => {
            listeners[name] = listener;
        },
        registration: { showNotification },
        clients: { openWindow },
    };
    // oxlint-disable-next-line typescript/no-implied-eval -- the worker is a plain script, not a module
    new Function('self', readFileSync('public/sw.js', 'utf8'))(worker);

    /** Delivers a push, then taps the notification it showed. */
    function receive(text: string | null) {
        listeners.push({
            data: text === null ? null : { json: () => JSON.parse(text) },
            waitUntil: vi.fn(),
        });
        const [title, options] = showNotification.mock.lastCall as [
            string,
            { body: string; data: object },
        ];
        listeners.notificationclick({
            notification: { data: options.data, close: vi.fn() },
            waitUntil: vi.fn(),
        });

        return { title, body: options.body };
    }

    return { receive, showNotification, openWindow };
}

describe('service worker', () => {
    it('builds the address of a decision list itself', () => {
        const { receive, openWindow } = startWorker();
        const shown = receive(
            JSON.stringify({
                title: '4 decisions wait for you',
                body: 'Reference 9420',
                id: SET_ID,
                url: 'https://evil.example',
                navigate: 'https://evil.example',
            }),
        );

        expect(shown).toEqual({
            title: '4 decisions wait for you',
            body: 'Reference 9420',
        });
        expect(openWindow.mock.calls).toEqual([
            [`/review/decisions/${SET_ID}`],
        ]);
    });

    it('opens the notification settings for a test message', () => {
        const { receive, openWindow } = startWorker();
        receive(JSON.stringify({ title: 'Works', body: 'Tap' }));

        expect(openWindow.mock.calls).toEqual([
            ['/settings/profile#phone-notifications'],
        ]);
    });

    it.each([
        ['an address', { title: 'T', body: 'B', id: 'https://evil.example' }],
        ['a path', { title: 'T', body: 'B', id: `${SET_ID}/../../logout` }],
        ['a second line', { title: 'T', body: 'B', id: `${SET_ID}\n` }],
        ['another type', { title: 'T', body: 'B', id: [SET_ID] }],
        ['no ID value', { title: 'T', body: 'B', id: null }],
        ['no text', { id: SET_ID }],
    ])('shows a general notification for %s', (_case, message) => {
        const { receive, openWindow } = startWorker();

        expect(receive(JSON.stringify(message))).toEqual({
            title: 'Instituta',
            body: '',
        });
        expect(openWindow).not.toHaveBeenCalled();
    });

    it.each([
        ['text that is not JSON', 'hello'],
        ['an empty push', null],
    ])('still shows a notification for %s', (_case, text) => {
        const { receive, showNotification, openWindow } = startWorker();
        receive(text);

        expect(showNotification).toHaveBeenCalledOnce();
        expect(openWindow).not.toHaveBeenCalled();
    });
});
