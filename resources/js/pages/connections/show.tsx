import { Head } from '@inertiajs/react';
import { SquareTerminal } from 'lucide-react';
import { useEffect, useEffectEvent, useState } from 'react';
import SchemaExplorer from '@/components/schema-explorer';
import { Button } from '@/components/ui/button';
import SqlEditorView from '@/components/workspace/sql-editor-view';
import TabBar from '@/components/workspace/tab-bar';
import TableDataView from '@/components/workspace/table-data-view';
import { useTabs } from '@/components/workspace/use-tabs';
import { cn } from '@/lib/utils';
import { index, schema } from '@/routes/connections';

type Connection = {
    id: number;
    name: string;
    driver: string;
    database: string;
};

export default function ShowConnection({
    connection,
}: {
    connection: Connection;
}) {
    return (
        <>
            <Head title={connection.name} />
            <Workspace key={connection.id} connection={connection} />
        </>
    );
}

function Workspace({ connection }: { connection: Connection }) {
    const {
        tabs,
        activeId,
        loading,
        error,
        selectTab,
        openSqlTab,
        openTable,
        closeTab,
        updateSql,
        flushSql,
    } = useTabs(connection.id);

    // A view mounts on first visit and then stays, keeping its results.
    const [visited, setVisited] = useState<number[]>([]);

    if (activeId !== null && !visited.includes(activeId)) {
        setVisited([...visited, activeId]);
    }

    const activeTab = tabs.find((tab) => tab.id === activeId);

    const onKeyDown = useEffectEvent((event: KeyboardEvent) => {
        const isClose =
            event.key.toLowerCase() === 'w' &&
            (event.metaKey || event.ctrlKey) &&
            !event.shiftKey &&
            !event.altKey;

        if (isClose && activeId !== null) {
            event.preventDefault();

            if (!event.repeat) {
                void closeTab(activeId);
            }
        }
    });

    useEffect(() => {
        window.addEventListener('keydown', onKeyDown);

        return () => window.removeEventListener('keydown', onKeyDown);
    }, []);

    return (
        // Size containment makes the panes scroll instead of the whole page.
        <div className="flex min-h-96 flex-1 [contain:size]">
            <aside className="w-64 shrink-0 overflow-auto border-r p-2">
                <p className="truncate px-2 text-sm font-semibold">
                    {connection.name}
                </p>
                <p className="mb-2 truncate px-2 text-xs text-muted-foreground">
                    {connection.driver} · {connection.database}
                </p>
                <SchemaExplorer
                    schemaUrl={schema.url(connection.id)}
                    activeTable={activeTab?.table_name}
                    onSelectTable={loading ? undefined : openTable}
                />
            </aside>

            <div className="flex min-w-0 flex-1 flex-col">
                <TabBar
                    tabs={tabs}
                    activeId={activeId}
                    disabled={loading}
                    onSelect={selectTab}
                    onClose={(tabId) => void closeTab(tabId)}
                    onNewSqlTab={openSqlTab}
                />

                {error && (
                    <p
                        role="alert"
                        className="shrink-0 border-b bg-red-600/10 px-3 py-1.5 text-sm text-red-600 dark:text-red-400"
                    >
                        {error}
                    </p>
                )}

                <div className="min-h-0 flex-1">
                    {tabs.map(
                        (tab) =>
                            visited.includes(tab.id) && (
                                <div
                                    key={tab.id}
                                    role="tabpanel"
                                    className={cn(
                                        'h-full',
                                        tab.id !== activeId && 'hidden',
                                    )}
                                >
                                    {tab.type === 'table' ? (
                                        <TableDataView
                                            connectionId={connection.id}
                                            table={tab.table_name ?? ''}
                                        />
                                    ) : (
                                        <SqlEditorView
                                            connectionId={connection.id}
                                            active={tab.id === activeId}
                                            sql={tab.sql_body ?? ''}
                                            onChange={(sql) =>
                                                updateSql(tab.id, sql)
                                            }
                                            onSave={() => flushSql(tab.id)}
                                        />
                                    )}
                                </div>
                            ),
                    )}

                    {!activeTab && (
                        <div className="flex h-full flex-col items-center justify-center gap-3 p-4 text-center text-sm text-muted-foreground">
                            {loading ? (
                                <p>Loading tabs…</p>
                            ) : (
                                <>
                                    <p>
                                        Select a table from the sidebar or open
                                        a new SQL tab.
                                    </p>
                                    <Button
                                        variant="outline"
                                        onClick={openSqlTab}
                                    >
                                        <SquareTerminal /> New SQL tab
                                    </Button>
                                </>
                            )}
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
}

ShowConnection.layout = {
    breadcrumbs: [
        { title: 'Connections', href: index() },
        { title: 'Workspace', href: '' },
    ],
};
