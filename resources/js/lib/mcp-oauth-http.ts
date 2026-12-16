import { HttpResponseError } from '@inertiajs/core';
import { http } from '@inertiajs/react';
import type { ComponentProps } from 'react';
import type { StepUpDialog } from '@/components/step-up-dialog';
import { begin, verify } from '@/routes/mcp-oauth/step-up';

type Transport = ComponentProps<typeof StepUpDialog>['transport'];
type OAuthRequest = Parameters<ReturnType<typeof http.getClient>['request']>[0];

export async function oauthRequest<T>(request: OAuthRequest): Promise<T> {
    const response = await http.getClient().request({
        ...request,
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            ...request.headers,
        },
    });

    return (response.data ? JSON.parse(response.data) : undefined) as T;
}

export function oauthResponseStatus(error: unknown): number | undefined {
    return error instanceof HttpResponseError
        ? error.response.status
        : undefined;
}

/** Keeps the action target and the resulting proof in memory. */
export function oauthStepUpTransport(
    purpose: string,
    target: string,
): Transport {
    return {
        async methods(canUsePasskey, signal) {
            const result = await oauthRequest<{
                methods: Awaited<ReturnType<Transport['methods']>>;
            }>({
                ...begin(),
                signal,
                data: { purpose, target, can_use_passkey: canUsePasskey },
            });

            return result.methods;
        },
        begin(method, _typedName, signal) {
            return oauthRequest({
                ...begin(),
                signal,
                data: { purpose, target, method },
            });
        },
        verify(attempt, credentials, signal) {
            return oauthRequest({
                ...verify(),
                signal,
                data: { attempt, ...credentials },
            });
        },
        followProvider(url) {
            window.location.assign(url);
        },
        problem(error) {
            switch (oauthResponseStatus(error)) {
                case 401:
                case 419:
                    return 'session-ended';
                case 403:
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
