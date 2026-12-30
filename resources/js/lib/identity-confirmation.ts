import { http, router } from '@inertiajs/react';
import type {
    StepUpConfirmation,
    StepUpTransport,
} from '@/components/step-up-dialog-support';
import { login } from '@/routes';
import { begin, verify } from '@/routes/access/step-up';

type IdentityChallenge = {
    code: 'identity_confirmation_required';
    context: string;
    purpose?: string;
    typed_name?: string | null;
};

export type IdentityPrompt = {
    challenge: IdentityChallenge;
    expired: boolean;
    signal?: AbortSignal;
    finish: (confirmation?: StepUpConfirmation) => void;
};

const EVENT_NAME = 'instituta:identity-confirmation';
const PROOF = 'X-Identity-Confirmation';
const NAME = 'X-Identity-Confirmation-Name';

function identityChallenge(body: unknown): IdentityChallenge | undefined {
    if (
        typeof body !== 'object' ||
        body === null ||
        !('code' in body) ||
        body.code !== 'identity_confirmation_required' ||
        !('context' in body) ||
        typeof body.context !== 'string'
    ) {
        return;
    }

    return body as IdentityChallenge;
}

export function listenForIdentityConfirmation(
    listener: (prompt: IdentityPrompt) => void,
): () => void {
    const receive = (event: Event) =>
        listener((event as CustomEvent<IdentityPrompt>).detail);
    window.addEventListener(EVENT_NAME, receive);

    return () => window.removeEventListener(EVENT_NAME, receive);
}

/** Holds the calling form and its request in memory while the shared dialog is open. */
function confirmIdentity(
    challenge: IdentityChallenge,
    expired: boolean,
    signal?: AbortSignal,
): Promise<StepUpConfirmation> {
    return new Promise((resolve, reject) => {
        signal?.throwIfAborted();

        function finish(confirmation?: StepUpConfirmation) {
            signal?.removeEventListener('abort', cancel);
            if (confirmation) {
                resolve(confirmation);
            } else {
                reject(
                    new DOMException('Confirmation cancelled', 'AbortError'),
                );
            }
        }

        function cancel() {
            finish();
        }

        signal?.addEventListener('abort', cancel, { once: true });
        window.dispatchEvent(
            new CustomEvent<IdentityPrompt>(EVENT_NAME, {
                detail: { challenge, finish, expired, signal },
            }),
        );
    });
}

async function postStepUp<ResponseData>(
    url: string,
    data: object,
    signal: AbortSignal,
): Promise<ResponseData> {
    const response = await fetch(url, {
        method: 'POST',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            ...csrfHeaders(),
        },
        body: JSON.stringify(data),
        signal,
    });

    if (!response.ok) {
        if (response.status === 401) {
            const failure = await response.json().catch(() => null);
            if (failure?.code === 'step_up_session_terminated') {
                router.clearHistory();
                window.location.assign(login.url());
            }
        }

        throw response.status;
    }

    return (await response.json()) as ResponseData;
}

type StepUpAttempt = Awaited<ReturnType<StepUpTransport['begin']>>;

export function identityTransport(context: string): StepUpTransport {
    return {
        methods: async (canUsePasskey, signal) =>
            (
                await postStepUp<{
                    methods: Awaited<ReturnType<StepUpTransport['methods']>>;
                }>(
                    begin.url(),
                    { context, can_use_passkey: canUsePasskey },
                    signal,
                )
            ).methods,
        begin: (method, typedName, signal) =>
            postStepUp<StepUpAttempt>(
                begin.url(),
                { context, method, typed_name: typedName },
                signal,
            ),
        verify: (attempt, credentials, signal) =>
            postStepUp(verify.url(), { attempt, ...credentials }, signal),
        // Instituta has no linked identity provider, so no method redirects.
        followProvider: () => undefined,
        problem: (error) => {
            switch (error) {
                case 401:
                case 419:
                    return 'session-ended';
                case 403:
                case 404:
                    return 'blocked';
                case 423:
                    return 'expired';
                case 429:
                    return 'throttled';
                default:
                    return 'invalid';
            }
        },
    };
}

function proofHeaders(
    challenge: IdentityChallenge,
    confirmation: StepUpConfirmation,
): Record<string, string> {
    return {
        ...(confirmation.proof ? { [PROOF]: confirmation.proof } : {}),
        ...(challenge.typed_name
            ? { [NAME]: encodeURIComponent(challenge.typed_name) }
            : {}),
    };
}

/** Retries an unchanged request only after the server challenges it and the person confirms. */
export function identityHttpClient(): ReturnType<typeof http.getClient> {
    const client = http.getClient();

    return {
        async request(config) {
            if (
                config.headers?.Purpose === 'prefetch' ||
                config.headers?.purpose === 'prefetch'
            ) {
                return client.request(config);
            }

            let request = config;

            for (let retry = 0; ; retry++) {
                try {
                    return await client.request(request);
                } catch (error) {
                    if (
                        !(error instanceof Error) ||
                        !('response' in error) ||
                        typeof error.response !== 'object' ||
                        error.response === null ||
                        !('status' in error.response) ||
                        error.response.status !== 423 ||
                        !('data' in error.response) ||
                        typeof error.response.data !== 'string' ||
                        retry > 2
                    ) {
                        throw error;
                    }

                    let payload: unknown;
                    try {
                        payload = JSON.parse(error.response.data);
                    } catch {
                        throw error;
                    }
                    const challenge = identityChallenge(payload);
                    if (!challenge) {
                        throw error;
                    }

                    try {
                        const confirmation = await confirmIdentity(
                            challenge,
                            retry > 0,
                            config.signal,
                        );
                        request = {
                            ...config,
                            headers: {
                                ...config.headers,
                                ...proofHeaders(challenge, confirmation),
                            },
                        };
                    } catch (cancelled) {
                        if (
                            cancelled instanceof DOMException &&
                            cancelled.name === 'AbortError'
                        ) {
                            return client.request({
                                ...config,
                                signal: AbortSignal.abort(),
                            });
                        }
                        throw cancelled;
                    }
                }
            }
        },
    };
}

/** Uses the same confirmation flow for JSON consumers outside Inertia. */
export async function identityFetch(
    url: string,
    options: RequestInit = {},
): Promise<Response> {
    let response = await fetch(url, options);

    for (let retry = 0; response.status === 423 && retry < 3; retry++) {
        const challenge = identityChallenge(
            await response
                .clone()
                .json()
                .catch(() => null),
        );
        if (!challenge) {
            break;
        }

        const confirmation = await confirmIdentity(
            challenge,
            retry > 0,
            options.signal ?? undefined,
        );
        const headers = new Headers(options.headers);
        for (const [name, value] of Object.entries(
            proofHeaders(challenge, confirmation),
        )) {
            headers.set(name, value);
        }
        response = await fetch(url, { ...options, headers });
    }

    return response;
}

/** The registry's notification client keeps its own copy private, so confirmation requests carry theirs. */
export function csrfHeaders(): Record<string, string> {
    const cookieMatch = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    if (cookieMatch) {
        return { 'X-XSRF-TOKEN': decodeURIComponent(cookieMatch[1]) };
    }

    const metaToken = document
        .querySelector('meta[name="csrf-token"]')
        ?.getAttribute('content');

    return metaToken ? { 'X-CSRF-TOKEN': metaToken } : {};
}
