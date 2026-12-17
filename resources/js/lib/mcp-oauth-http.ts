import { HttpResponseError } from '@inertiajs/core';
import { http } from '@inertiajs/react';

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
