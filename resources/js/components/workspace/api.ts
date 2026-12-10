function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : '';
}

export type ApiResponse<T> = {
    ok: boolean;
    status: number;
    data: T & { error?: string; message?: string };
};

export async function api<T>(
    url: string,
    {
        method = 'GET',
        body,
        signal,
        keepalive,
    }: {
        method?: 'GET' | 'POST' | 'PATCH' | 'DELETE';
        body?: unknown;
        signal?: AbortSignal;
        keepalive?: boolean;
    } = {},
): Promise<ApiResponse<T>> {
    const response = await fetch(url, {
        method,
        signal,
        keepalive,
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-XSRF-TOKEN': xsrfToken(),
        },
        body: body === undefined ? undefined : JSON.stringify(body),
    });

    const data = await response.json().catch(() => ({}));

    return { ok: response.ok, status: response.status, data };
}

export function errorMessage(
    response: ApiResponse<unknown>,
    fallback: string,
): string {
    if (response.status === 419) {
        return 'Your session expired. Reload the page.';
    }

    return response.data.error ?? response.data.message ?? fallback;
}
