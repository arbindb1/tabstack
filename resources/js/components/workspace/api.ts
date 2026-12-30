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

type Field = string | number | boolean | Blob | null;

/** Multipart POST. Booleans become 1/0, which Laravel accepts. */
export async function upload<T>(
    url: string,
    fields: Record<string, Field | Record<string, Field>[]>,
): Promise<ApiResponse<T>> {
    const form = new FormData();
    const append = (name: string, value: Field) => {
        if (value !== null) {
            form.append(
                name,
                value instanceof Blob
                    ? value
                    : String(
                          typeof value === 'boolean' ? Number(value) : value,
                      ),
            );
        }
    };

    Object.entries(fields).forEach(([name, value]) => {
        if (Array.isArray(value)) {
            value.forEach((item, i) =>
                Object.entries(item).forEach(([key, inner]) =>
                    append(`${name}[${i}][${key}]`, inner),
                ),
            );
        } else {
            append(name, value);
        }
    });

    try {
        const response = await fetch(url, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-XSRF-TOKEN': xsrfToken(),
            },
            body: form,
        });
        const data = await response.json().catch(() => ({}));

        return { ok: response.ok, status: response.status, data };
    } catch {
        return {
            ok: false,
            status: 0,
            data: {
                error: 'Could not reach the server.',
            } as ApiResponse<T>['data'],
        };
    }
}

export function saveFile(blob: Blob, filename: string): void {
    const link = document.createElement('a');

    link.href = URL.createObjectURL(blob);
    link.download = filename;
    link.click();
    // Revoking at once can cancel the download in some browsers.
    setTimeout(() => URL.revokeObjectURL(link.href), 30_000);
}

/** POST and save the returned file. Resolves to an error message, or null. */
export async function download(
    url: string,
    body: unknown,
): Promise<string | null> {
    try {
        const response = await fetch(url, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': xsrfToken(),
            },
            body: JSON.stringify(body),
        });

        if (!response.ok) {
            const data = await response.json().catch(() => ({}));

            return errorMessage(
                { ok: false, status: response.status, data },
                'The export failed.',
            );
        }

        const name = /filename="?([^";]+)"?/.exec(
            response.headers.get('Content-Disposition') ?? '',
        )?.[1];

        saveFile(await response.blob(), name ?? 'export');

        return null;
    } catch {
        return 'Could not reach the server.';
    }
}
