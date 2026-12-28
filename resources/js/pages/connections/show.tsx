import { Head, Link } from '@inertiajs/react';
import {
    Menu,
    PanelLeft,
    PanelRight,
    Plug,
    RefreshCw,
    SquareTerminal,
} from 'lucide-react';
import { useEffect, useEffectEvent, useState } from 'react';
import SchemaExplorer from '@/components/schema-explorer';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import QuickOpen from '@/components/workspace/quick-open';
import RowInspector from '@/components/workspace/row-inspector';
import type { InspectorField } from '@/components/workspace/row-inspector';
import SqlEditorView from '@/components/workspace/sql-editor-view';
import TabBar from '@/components/workspace/tab-bar';
import TableDataView from '@/components/workspace/table-data-view';
import { useTabs } from '@/components/workspace/use-tabs';
import { cn } from '@/lib/utils';
import { edit, index, schema } from '@/routes/connections';

type Connection = {
    id: number;
    name: string;
    driver: string;
    database: string;
};

const DRIVER_COLORS: Record<string, string> = {
    mysql: 'bg-ts-mysql',
    pgsql: 'bg-ts-pgsql',
    sqlite: 'bg-ts-sqlite',
};

const TOOL_BUTTON =
    'flex size-6 items-center justify-center rounded text-ts-text-muted outline-none hover:bg-ts-control hover:text-ts-text focus-visible:ring-1 focus-visible:ring-ts-focus disabled:pointer-events-none disabled:opacity-40';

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

    const [leftOpen, setLeftOpen] = useState(true);
    const [rightOpen, setRightOpen] = useState(true);
    const [reloadKey, setReloadKey] = useState(0);
    const [tableNames, setTableNames] = useState<string[]>([]);
    const [quickOpen, setQuickOpen] = useState(false);
    // The selected row of each table tab, for the inspector.
    const [inspected, setInspected] = useState<
        Record<number, InspectorField[] | null>
    >({});

    // A view mounts on first visit and then stays, keeping its results.
    const [visited, setVisited] = useState<number[]>([]);

    if (activeId !== null && !visited.includes(activeId)) {
        setVisited([...visited, activeId]);
    }

    const activeTab = tabs.find((tab) => tab.id === activeId);

    const reloadSchema = () => setReloadKey((key) => key + 1);

    const onKeyDown = useEffectEvent((event: KeyboardEvent) => {
        const key = event.key.toLowerCase();
        const command = event.metaKey || event.ctrlKey;

        if (key === 'p' && command && !event.shiftKey && !event.altKey) {
            event.preventDefault();
            setQuickOpen(true);

            return;
        }

        // Some browsers keep Ctrl/Cmd+W for themselves, so Alt+W also works.
        // `code` is used because macOS Option changes the typed character.
        const isClose =
            !event.shiftKey &&
            ((key === 'w' && command && !event.altKey) ||
                (event.code === 'KeyW' && event.altKey && !command));

        if (isClose && !quickOpen && activeId !== null) {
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
        <div className="dark flex min-h-96 flex-1 flex-col bg-ts-workspace text-ts-text [contain:size]">
            <header className="grid h-9 shrink-0 grid-cols-[1fr_minmax(0,auto)_1fr] items-center gap-3 border-b border-ts-hairline bg-ts-toolbar px-2">
                <div className="flex items-center gap-1">
                    <Link
                        href={index()}
                        aria-label="All connections"
                        title="All connections"
                        className={TOOL_BUTTON}
                    >
                        <Plug className="size-3.5" />
                    </Link>
                    <button
                        type="button"
                        aria-label="Reload schema"
                        title="Reload schema"
                        onClick={reloadSchema}
                        className={TOOL_BUTTON}
                    >
                        <RefreshCw className="size-3.5" />
                    </button>
                    <button
                        type="button"
                        aria-label="New SQL tab"
                        title="New SQL tab"
                        disabled={loading}
                        onClick={openSqlTab}
                        className={TOOL_BUTTON}
                    >
                        <SquareTerminal className="size-3.5" />
                    </button>
                </div>

                <div className="flex min-w-0 items-center gap-2 rounded border border-ts-hairline bg-ts-app px-2 py-0.5 font-mono text-xs">
                    <span
                        className={cn(
                            'shrink-0 rounded-sm px-1 text-[10px] font-semibold text-white uppercase',
                            DRIVER_COLORS[connection.driver] ?? 'bg-ts-control',
                        )}
                    >
                        {connection.driver}
                    </span>
                    <span aria-hidden className="text-ts-text-null">
                        |
                    </span>
                    <span
                        className="truncate"
                        title={`${connection.name} : ${connection.database}`}
                    >
                        {connection.name} : {connection.database}
                        {activeTab && ` : ${activeTab.label}`}
                    </span>
                </div>

                <div className="flex items-center justify-end gap-1">
                    <button
                        type="button"
                        aria-label="Toggle left sidebar"
                        aria-pressed={leftOpen}
                        title="Toggle left sidebar"
                        onClick={() => setLeftOpen(!leftOpen)}
                        className={cn(TOOL_BUTTON, leftOpen && 'text-ts-text')}
                    >
                        <PanelLeft className="size-3.5" />
                    </button>
                    <button
                        type="button"
                        aria-label="Toggle right sidebar"
                        aria-pressed={rightOpen}
                        title="Toggle right sidebar"
                        onClick={() => setRightOpen(!rightOpen)}
                        className={cn(TOOL_BUTTON, rightOpen && 'text-ts-text')}
                    >
                        <PanelRight className="size-3.5" />
                    </button>
                    <DropdownMenu>
                        <DropdownMenuTrigger
                            aria-label="Menu"
                            title="Menu"
                            className={TOOL_BUTTON}
                        >
                            <Menu className="size-3.5" />
                        </DropdownMenuTrigger>
                        <DropdownMenuContent
                            align="end"
                            className="dark w-48 border-ts-hairline bg-ts-toolbar text-ts-text"
                        >
                            <DropdownMenuItem
                                disabled={loading}
                                onSelect={openSqlTab}
                            >
                                New SQL tab
                            </DropdownMenuItem>
                            <DropdownMenuItem onSelect={reloadSchema}>
                                Reload schema
                            </DropdownMenuItem>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem
                                onSelect={() => setLeftOpen(!leftOpen)}
                            >
                                {leftOpen ? 'Hide' : 'Show'} left sidebar
                            </DropdownMenuItem>
                            <DropdownMenuItem
                                onSelect={() => setRightOpen(!rightOpen)}
                            >
                                {rightOpen ? 'Hide' : 'Show'} right sidebar
                            </DropdownMenuItem>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem asChild>
                                <Link
                                    href={edit(connection.id)}
                                    className="w-full"
                                >
                                    Edit connection
                                </Link>
                            </DropdownMenuItem>
                            <DropdownMenuItem asChild>
                                <Link href={index()} className="w-full">
                                    All connections
                                </Link>
                            </DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                </div>
            </header>

            <div className="flex min-h-0 flex-1">
                {/* Hidden rather than unmounted, to keep the loaded schema. */}
                <aside
                    className={cn(
                        'flex w-60 shrink-0 flex-col border-r border-ts-hairline bg-ts-sidebar',
                        !leftOpen && 'hidden',
                    )}
                >
                    <div className="p-2 pb-0">
                        <p className="rounded-full bg-ts-pill-active py-0.5 text-center text-xs font-medium text-white">
                            Items
                        </p>
                    </div>
                    <SchemaExplorer
                        schemaUrl={schema.url(connection.id)}
                        reloadKey={reloadKey}
                        activeTable={activeTab?.table_name}
                        onSelectTable={loading ? undefined : openTable}
                        onTablesLoaded={setTableNames}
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
                            className="shrink-0 border-b border-ts-hairline bg-red-600/10 px-3 py-1.5 text-xs text-red-400"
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
                                        id={`workspace-panel-${tab.id}`}
                                        aria-labelledby={`workspace-tab-${tab.id}`}
                                        className={cn(
                                            'h-full',
                                            tab.id !== activeId && 'hidden',
                                        )}
                                    >
                                        {tab.type === 'table' ? (
                                            <TableDataView
                                                connectionId={connection.id}
                                                table={tab.table_name ?? ''}
                                                onRowSelect={(fields) =>
                                                    setInspected((current) => ({
                                                        ...current,
                                                        [tab.id]: fields,
                                                    }))
                                                }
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
                            <div className="flex h-full flex-col items-center justify-center gap-3 p-4 text-center text-xs text-ts-text-muted">
                                {loading ? (
                                    <p>Loading tabs…</p>
                                ) : (
                                    <>
                                        <p>
                                            Select a table from the sidebar or
                                            open a new SQL tab.
                                        </p>
                                        <button
                                            type="button"
                                            onClick={openSqlTab}
                                            className="flex items-center gap-1.5 rounded border border-ts-control px-3 py-1.5 text-ts-text outline-none hover:bg-ts-grid-header focus-visible:ring-1 focus-visible:ring-ts-focus"
                                        >
                                            <SquareTerminal className="size-3.5" />
                                            New SQL tab
                                        </button>
                                    </>
                                )}
                            </div>
                        )}
                    </div>
                </div>

                {rightOpen && (
                    <RowInspector
                        fields={activeId === null ? null : inspected[activeId]}
                    />
                )}
            </div>

            <QuickOpen
                open={quickOpen}
                onOpenChange={setQuickOpen}
                tabs={tabs}
                tables={tableNames}
                onSelectTab={selectTab}
                onSelectTable={loading ? undefined : openTable}
            />
        </div>
    );
}

ShowConnection.layout = {
    breadcrumbs: [
        { title: 'Connections', href: index() },
        { title: 'Workspace', href: '' },
    ],
};
