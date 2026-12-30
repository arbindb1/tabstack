import { useEffect, useRef, useState } from 'react';
import { destroy, index, store, update } from '@/routes/connections/tabs';
import { api } from './api';

export type Tab = {
    id: number;
    type: 'table' | 'sql';
    label: string;
    table_name: string | null;
    sql_body: string | null;
    is_active: boolean;
};

const SAVE_DELAY_MS = 800;

export function useTabs(connectionId: number) {
    const [tabs, setTabs] = useState<Tab[]>([]);
    const [activeId, setActiveId] = useState<number | null>(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);

    // Writes run one at a time so the server sees them in the order made.
    const queue = useRef<Promise<unknown>>(Promise.resolve());
    const unsaved = useRef(new Map<number, { sql: string; timer: number }>());
    const opening = useRef(new Set<string>());

    useEffect(() => {
        const controller = new AbortController();

        api<{ tabs: Tab[] }>(index.url(connectionId), {
            signal: controller.signal,
        })
            .then((response) => {
                if (!response.ok) {
                    throw new Error('Failed to load tabs');
                }

                const loaded = response.data.tabs;
                const active = loaded.find((tab) => tab.is_active) ?? loaded[0];

                setTabs(loaded);
                setActiveId(active?.id ?? null);
                setLoading(false);
            })
            .catch(() => {
                if (!controller.signal.aborted) {
                    setError('Could not load saved tabs.');
                    setLoading(false);
                }
            });

        return () => controller.abort();
    }, [connectionId]);

    function enqueue<T>(
        request: () => Promise<{ ok: boolean; data: T }>,
        failure: string,
    ): Promise<T | null> {
        const result = queue.current.then(async () => {
            try {
                const response = await request();

                if (response.ok) {
                    setError(null);

                    return response.data;
                }
            } catch {
                // Reported below.
            }

            setError(failure);

            return null;
        });

        queue.current = result;

        return result;
    }

    function patch(tabId: number, body: Record<string, unknown>) {
        return api<unknown>(
            update.url({ connection: connectionId, tab: tabId }),
            { method: 'PATCH', body },
        );
    }

    /** Save any SQL still waiting on the debounce timer. */
    function flushSql(tabId: number) {
        const pending = unsaved.current.get(tabId);

        if (!pending) {
            return;
        }

        window.clearTimeout(pending.timer);
        unsaved.current.delete(tabId);
        void enqueue(
            () => patch(tabId, { sql_body: pending.sql }),
            'Could not save the query.',
        );
    }

    function updateSql(tabId: number, sql: string) {
        setTabs((current) =>
            current.map((tab) =>
                tab.id === tabId ? { ...tab, sql_body: sql } : tab,
            ),
        );

        window.clearTimeout(unsaved.current.get(tabId)?.timer);
        unsaved.current.set(tabId, {
            sql,
            timer: window.setTimeout(() => flushSql(tabId), SAVE_DELAY_MS),
        });
    }

    // Do not lose the last keystrokes when leaving the page.
    useEffect(() => {
        const pending = unsaved.current;

        function flushAll() {
            for (const [tabId, { sql, timer }] of pending) {
                window.clearTimeout(timer);
                void api(update.url({ connection: connectionId, tab: tabId }), {
                    method: 'PATCH',
                    body: { sql_body: sql },
                    keepalive: true,
                });
            }

            pending.clear();
        }

        window.addEventListener('pagehide', flushAll);

        return () => {
            window.removeEventListener('pagehide', flushAll);
            flushAll();
        };
    }, [connectionId]);

    function activate(tabId: number) {
        setActiveId(tabId);
        void enqueue(
            () => patch(tabId, { is_active: true }),
            'Could not save the active tab.',
        );
    }

    function selectTab(tabId: number) {
        if (tabId !== activeId) {
            activate(tabId);
        }
    }

    async function createTab(
        attributes: Pick<Tab, 'type' | 'label' | 'table_name'> & {
            sql_body?: string;
        },
    ) {
        const data = await enqueue(
            () =>
                api<{ tab: Tab }>(store.url(connectionId), {
                    method: 'POST',
                    body: attributes,
                }),
            'Could not open a new tab.',
        );

        if (data) {
            setTabs((current) => [...current, data.tab]);
            setActiveId(data.tab.id);
        }
    }

    function openSqlTab() {
        const numbers = tabs.map((tab) =>
            Number(/^Query (\d+)$/.exec(tab.label)?.[1] ?? 0),
        );

        void createTab({
            type: 'sql',
            label: `Query ${Math.max(0, ...numbers) + 1}`,
            table_name: null,
        });
    }

    /** Open a new SQL tab already holding a saved query. */
    function openSqlTabWith(label: string, sql: string) {
        void createTab({
            type: 'sql',
            label,
            table_name: null,
            sql_body: sql,
        });
    }

    function openTable(table: string) {
        const existing = tabs.find(
            (tab) => tab.type === 'table' && tab.table_name === table,
        );

        if (existing) {
            selectTab(existing.id);

            return;
        }

        if (opening.current.has(table)) {
            return;
        }

        opening.current.add(table);
        void createTab({
            type: 'table',
            label: table,
            table_name: table,
        }).finally(() => opening.current.delete(table));
    }

    async function closeTab(tabId: number) {
        const position = tabs.findIndex((tab) => tab.id === tabId);
        const closed = tabs[position];

        if (!closed) {
            return;
        }

        const remaining = tabs.filter((tab) => tab.id !== tabId);
        const pending = unsaved.current.get(tabId);

        window.clearTimeout(pending?.timer);
        unsaved.current.delete(tabId);
        setTabs((current) => current.filter((tab) => tab.id !== tabId));

        const deleted = enqueue(
            () =>
                api<unknown>(
                    destroy.url({ connection: connectionId, tab: tabId }),
                    { method: 'DELETE' },
                ),
            'Could not close the tab.',
        );

        if (tabId === activeId) {
            const next = remaining[position] ?? remaining[position - 1];

            if (next) {
                activate(next.id);
            } else {
                setActiveId(null);
            }
        }

        if ((await deleted) === null) {
            setTabs((current) => current.toSpliced(position, 0, closed));

            if (pending) {
                updateSql(tabId, pending.sql);
            }
        }
    }

    return {
        tabs,
        activeId,
        loading,
        error,
        selectTab,
        openSqlTab,
        openSqlTabWith,
        openTable,
        closeTab,
        updateSql,
        flushSql,
    };
}
