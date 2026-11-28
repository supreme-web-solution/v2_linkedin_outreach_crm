/** Small JSON requests for windows that must stay open while they talk to the server. */

export type JsonResult<T> =
    | { ok: true; data: T }
    | { ok: false; message: string };

const fallback = 'Something went wrong. Please try again.';

function xsrf(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : '';
}

export async function jsonRequest<T>(
    url: string,
    body?: unknown,
): Promise<JsonResult<T>> {
    try {
        const res = await fetch(url, {
            method: body === undefined ? 'GET' : 'POST',
            headers: {
                Accept: 'application/json',
                ...(body === undefined
                    ? {}
                    : {
                          'Content-Type': 'application/json',
                          'X-XSRF-TOKEN': xsrf(),
                      }),
            },
            body: body === undefined ? undefined : JSON.stringify(body),
        });
        const data = await res.json().catch(() => null);

        if (res.ok && data) {
            return { ok: true, data: data as T };
        }

        if (res.status === 419) {
            return {
                ok: false,
                message:
                    'Your session expired. Refresh the page and try again.',
            };
        }

        if (res.status === 429) {
            return {
                ok: false,
                message: 'Too many tries. Wait a minute and try again.',
            };
        }

        // Only our own validation messages are worth showing.
        return {
            ok: false,
            message:
                res.status === 422 && data?.message ? data.message : fallback,
        };
    } catch {
        return { ok: false, message: fallback };
    }
}
