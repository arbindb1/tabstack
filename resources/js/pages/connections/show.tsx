import { Head, Link } from '@inertiajs/react';
import {
    Download,
    Menu,
    Moon,
    Palette,
    PanelLeft,
    PanelRight,
    Plug,
    RefreshCw,
    SquareTerminal,
    Sun,
    Upload,
} from 'lucide-react';
import { useEffect, useEffectEvent, useState } from 'react';
import SchemaExplorer from '@/components/schema-explorer';
import ThemeDialog from '@/components/theme/theme-dialog';
import type { TableColumns } from '@/components/transfer/csv-import-form';
import ExportDialog from '@/components/transfer/export-dialog';
import ImportDialog from '@/components/transfer/import-dialog';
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
import SaveQueryDialog from '@/components/workspace/save-query-dialog';
import SavedQueriesPanel from '@/components/workspace/saved-queries-panel';
import SqlEditorView from '@/components/workspace/sql-editor-view';
import TabBar from '@/components/workspace/tab-bar';
import TableDataView from '@/components/workspace/table-data-view';
import { useSavedQueries } from '@/components/workspace/use-saved-queries';
import type {
    SavedQuery,
    SavedQueryDraft,
} from '@/components/workspace/use-saved-queries';
import { useTabs } from '@/components/workspace/use-tabs';
import { useAppearance } from '@/hooks/use-appearance';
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
    maxUploadBytes,
}: {
    connection: Connection;
    maxUploadBytes: number;
}) {
    return (
        <>
            <Head title={connection.name} />
            <Workspace
                key={connection.id}
                connection={connection}
                maxUploadBytes={maxUploadBytes}
            />
        </>
    );
}

function Workspace({
    connection,
    maxUploadBytes,
}: {
    connection: Connection;
    maxUploadBytes: number;
}) {
    const {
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
    } = useTabs(connection.id);

    const saved = useSavedQueries(connection.id);
    const [sidebar, setSidebar] = useState<'items' | 'queries'>('items');
    const [draft, setDraft] = useState<SavedQueryDraft | null>(null);

    const [leftOpen, setLeftOpen] = useState(true);
    const [rightOpen, setRightOpen] = useState(true);
    const [reloadKey, setReloadKey] = useState(0);
    const [tables, setTables] = useState<TableColumns[]>([]);
    const tableNames = tables.map((table) => table.name);
    // Bumped after an import, so that open table views load again.
    const [dataVersion, setDataVersion] = useState(0);
    // An open export or import dialog, and the table it was opened for.
    const [transfer, setTransfer] = useState<{
        kind: 'export' | 'import';
        table: string | null;
    } | null>(null);
    const [themeOpen, setThemeOpen] = useState(false);
    const { resolvedAppearance, updateAppearance } = useAppearance();
    const otherMode = resolvedAppearance === 'dark' ? 'light' : 'dark';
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

    // Fill an empty SQL tab; otherwise open a new one so no work is replaced.
    function applyQuery(query: SavedQuery) {
        if (activeTab?.type === 'sql' && !activeTab.sql_body?.trim()) {
            updateSql(activeTab.id, query.sql_body);
        } else {
            openSqlTabWith(query.name, query.sql_body);
        }

        saved.markUsed(query);
    }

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
        <div className="flex min-h-96 flex-1 flex-col bg-ts-workspace text-ts-text [contain:size]">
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
                    <button
                        type="button"
                        aria-label="Import"
                        title="Import CSV or SQL"
                        onClick={() =>
                            setTransfer({
                                kind: 'import',
                                table: activeTab?.table_name ?? null,
                            })
                        }
                        className={TOOL_BUTTON}
                    >
                        <Upload className="size-3.5" />
                    </button>
                    <button
                        type="button"
                        aria-label="Export"
                        title="Export SQL dump or CSV"
                        disabled={tables.length === 0}
                        onClick={() =>
                            setTransfer({
                                kind: 'export',
                                table: activeTab?.table_name ?? null,
                            })
                        }
                        className={TOOL_BUTTON}
                    >
                        <Download className="size-3.5" />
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
                        aria-label={`Switch to ${otherMode} mode`}
                        title={`Switch to ${otherMode} mode`}
                        onClick={() => updateAppearance(otherMode)}
                        className={TOOL_BUTTON}
                    >
                        {otherMode === 'light' ? (
                            <Sun className="size-3.5" />
                        ) : (
                            <Moon className="size-3.5" />
                        )}
                    </button>
                    <button
                        type="button"
                        aria-label="Appearance"
                        title="Appearance and colours"
                        onClick={() => setThemeOpen(true)}
                        className={TOOL_BUTTON}
                    >
                        <Palette className="size-3.5" />
                    </button>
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
                            className="w-48 border-ts-hairline bg-ts-toolbar text-ts-text"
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
                                onSelect={() =>
                                    setTransfer({
                                        kind: 'import',
                                        table: activeTab?.table_name ?? null,
                                    })
                                }
                            >
                                Import…
                            </DropdownMenuItem>
                            <DropdownMenuItem
                                disabled={tables.length === 0}
                                onSelect={() =>
                                    setTransfer({
                                        kind: 'export',
                                        table: null,
                                    })
                                }
                            >
                                Export database…
                            </DropdownMenuItem>
                            <DropdownMenuItem
                                onSelect={() => setThemeOpen(true)}
                            >
                                Appearance…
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
                    <div className="flex gap-1 p-2 pb-0">
                        {(['items', 'queries'] as const).map((view) => (
                            <button
                                key={view}
                                type="button"
                                aria-pressed={sidebar === view}
                                onClick={() => setSidebar(view)}
                                className={cn(
                                    'flex-1 rounded-full py-0.5 text-xs font-medium capitalize outline-none focus-visible:ring-1 focus-visible:ring-ts-focus',
                                    sidebar === view
                                        ? 'bg-ts-pill-active text-ts-on-accent'
                                        : 'text-ts-text-muted hover:bg-ts-grid-header',
                                )}
                            >
                                {view}
                            </button>
                        ))}
                    </div>
                    {/* Kept mounted: it also loads the names for completion. */}
                    <div
                        className={cn(
                            'flex min-h-0 flex-1 flex-col',
                            sidebar !== 'items' && 'hidden',
                        )}
                    >
                        <SchemaExplorer
                            schemaUrl={schema.url(connection.id)}
                            reloadKey={reloadKey}
                            activeTable={activeTab?.table_name}
                            onSelectTable={loading ? undefined : openTable}
                            onTablesLoaded={setTables}
                            onExportTable={(table) =>
                                setTransfer({ kind: 'export', table })
                            }
                            onImportTable={(table) =>
                                setTransfer({ kind: 'import', table })
                            }
                        />
                    </div>
                    {sidebar === 'queries' && (
                        <SavedQueriesPanel
                            queries={saved.queries}
                            error={saved.error}
                            onUse={loading ? undefined : applyQuery}
                            onEdit={(query) =>
                                setDraft({
                                    id: query.id,
                                    name: query.name,
                                    note: query.note ?? '',
                                    sql_body: query.sql_body,
                                    all_connections:
                                        query.database_connection_id === null,
                                })
                            }
                            onDelete={(id) => void saved.remove(id)}
                        />
                    )}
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
                            className="shrink-0 border-b border-ts-hairline bg-red-600/10 px-3 py-1.5 text-xs text-ts-danger"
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
                                                key={dataVersion}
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
                                                driver={connection.driver}
                                                tables={tableNames}
                                                queries={saved.queries}
                                                onQueryUsed={saved.markUsed}
                                                onSaveQuery={(sql) =>
                                                    setDraft({
                                                        name: '',
                                                        note: '',
                                                        sql_body: sql,
                                                        all_connections: false,
                                                    })
                                                }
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

            <ThemeDialog open={themeOpen} onOpenChange={setThemeOpen} />

            {transfer?.kind === 'export' && (
                <ExportDialog
                    connectionId={connection.id}
                    driver={connection.driver}
                    tables={tableNames}
                    initialTable={transfer.table}
                    onClose={() => setTransfer(null)}
                />
            )}
            {transfer?.kind === 'import' && (
                <ImportDialog
                    connectionId={connection.id}
                    driver={connection.driver}
                    tables={tables}
                    initialTable={transfer.table}
                    maxBytes={maxUploadBytes}
                    onClose={() => setTransfer(null)}
                    onImported={() => {
                        reloadSchema();
                        setDataVersion((version) => version + 1);
                    }}
                />
            )}

            <SaveQueryDialog
                draft={draft}
                onClose={() => setDraft(null)}
                onSave={saved.save}
            />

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
