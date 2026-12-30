import { useEffect, useState } from 'react';
import { toast } from 'sonner';
import {
    destroy,
    index,
    store,
    update,
    use as countUse,
} from '@/routes/connections/saved-queries';
import { api, errorMessage } from './api';
import type { ApiResponse } from './api';

export type SavedQuery = {
    id: number;
    database_connection_id: number | null;
    name: string;
    note: string | null;
    sql_body: string;
    use_count: number;
};

export type SavedQueryDraft = {
    id?: number;
    name: string;
    note: string;
    sql_body: string;
    all_connections: boolean;
};

/** Most used first, then by name. */
function ranked(queries: SavedQuery[]): SavedQuery[] {
    return queries.toSorted(
        (a, b) => b.use_count - a.use_count || a.name.localeCompare(b.name),
    );
}

export function useSavedQueries(connectionId: number) {
    const [queries, setQueries] = useState<SavedQuery[]>([]);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        const controller = new AbortController();

        api<{ queries: SavedQuery[] }>(index.url(connectionId), {
            signal: controller.signal,
        })
            .then((response) => {
                if (!response.ok) {
                    throw new Error('Failed to load saved queries');
                }

                setQueries(ranked(response.data.queries));
            })
            .catch(() => {
                if (!controller.signal.aborted) {
                    setError('Could not load saved queries. Reload the page.');
                }
            });

        return () => controller.abort();
    }, [connectionId]);

    function put(query: SavedQuery) {
        setQueries((current) =>
            ranked([...current.filter((item) => item.id !== query.id), query]),
        );
    }

    /** Returns an error message, or null when saved. */
    async function save({
        id,
        ...body
    }: SavedQueryDraft): Promise<string | null> {
        const fallback = 'Could not save the query.';
        let response: ApiResponse<{ query: SavedQuery }>;

        try {
            response = await api<{ query: SavedQuery }>(
                id === undefined
                    ? store.url(connectionId)
                    : update.url({ connection: connectionId, savedQuery: id }),
                { method: id === undefined ? 'POST' : 'PATCH', body },
            );
        } catch {
            return fallback;
        }

        if (!response.ok) {
            return errorMessage(response, fallback);
        }

        put(response.data.query);

        return null;
    }

    async function remove(id: number) {
        const response = await api<unknown>(
            destroy.url({ connection: connectionId, savedQuery: id }),
            { method: 'DELETE' },
        ).catch(() => null);

        if (response?.ok) {
            setQueries((current) => current.filter((item) => item.id !== id));
        } else {
            toast.error('Could not delete the query.');
        }
    }

    /** Count a reuse. Only the ranking depends on it, so failures are silent. */
    function markUsed({ id }: SavedQuery) {
        void api<{ query: SavedQuery }>(
            countUse.url({ connection: connectionId, savedQuery: id }),
            { method: 'POST' },
        )
            .then((response) => {
                if (response.ok) {
                    put(response.data.query);
                }
            })
            .catch(() => {});
    }

    return { queries, error, save, remove, markUsed };
}
