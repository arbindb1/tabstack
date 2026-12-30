import { ChevronRight, Table2 } from 'lucide-react';
import { useEffect, useEffectEvent, useRef, useState } from 'react';
import type { MouseEvent } from 'react';
import { toast } from 'sonner';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { cn } from '@/lib/utils';

type Column = {
    name: string;
    type: string;
    nullable: boolean;
};

type Table = {
    name: string;
    columns: Column[];
};

type ContextMenu = { table: string; x: number; y: number };

export default function SchemaExplorer({
    schemaUrl,
    reloadKey = 0,
    activeTable,
    onSelectTable,
    onTablesLoaded,
    onExportTable,
    onImportTable,
}: {
    schemaUrl: string;
    reloadKey?: number;
    activeTable?: string | null;
    onSelectTable?: (table: string) => void;
    onTablesLoaded?: (tables: Table[]) => void;
    onExportTable?: (table: string) => void;
    onImportTable?: (table: string) => void;
}) {
    const [tables, setTables] = useState<Table[] | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [search, setSearch] = useState('');
    const [menu, setMenu] = useState<ContextMenu | null>(null);
    const menuOrigin = useRef<HTMLElement | null>(null);

    const reportTables = useEffectEvent((loaded: Table[]) =>
        onTablesLoaded?.(loaded),
    );

    useEffect(() => {
        let cancelled = false;

        setTables(null);
        setError(null);

        fetch(schemaUrl, { headers: { Accept: 'application/json' } })
            .then((response) => {
                if (!response.ok) {
                    throw new Error('Failed to load schema');
                }

                return response.json();
            })
            .then((body: { tables: Table[] }) => {
                if (!cancelled) {
                    setTables(body.tables);
                    reportTables(body.tables);
                }
            })
            .catch(() => {
                if (!cancelled) {
                    setError(
                        'Could not load tables. Reload the schema to try again.',
                    );
                    reportTables([]);
                }
            });

        return () => {
            cancelled = true;
        };
    }, [schemaUrl, reloadKey]);

    function openMenu(event: MouseEvent<HTMLElement>, table: string) {
        event.preventDefault();
        menuOrigin.current = event.currentTarget.querySelector('[data-name]');
        setMenu({ table, x: event.clientX, y: event.clientY });
    }

    function copyName(name: string) {
        // The clipboard API is missing on insecure (plain http) origins.
        Promise.resolve()
            .then(() => navigator.clipboard.writeText(name))
            .then(() => toast.success(`Copied ${name}`))
            .catch(() => toast.error('Could not copy the name.'));
    }

    const needle = search.trim().toLowerCase();
    const matches = tables?.filter((table) =>
        table.name.toLowerCase().includes(needle),
    );
    const status = error
        ? error
        : tables === null
          ? 'Loading tables…'
          : tables.length === 0
            ? 'No tables found.'
            : matches?.length === 0
              ? 'No tables match your search.'
              : null;

    return (
        <div className="flex min-h-0 flex-1 flex-col">
            <div className="shrink-0 p-2">
                <input
                    type="search"
                    value={search}
                    onChange={(event) => setSearch(event.target.value)}
                    placeholder="Search tables…"
                    aria-label="Search tables"
                    className="h-6 w-full rounded border border-ts-control bg-ts-app px-2 text-xs text-ts-text outline-none placeholder:text-ts-text-null focus:border-ts-focus"
                />
            </div>
            <h2 className="shrink-0 px-3 pb-1 text-xs font-semibold text-ts-text-muted">
                Tables
            </h2>

            <div className="ts-scroll min-h-0 flex-1 overflow-auto px-1 pb-2">
                {status ? (
                    <p
                        role="status"
                        className={cn(
                            'px-2 py-1 text-xs',
                            error ? 'text-ts-danger' : 'text-ts-text-muted',
                        )}
                    >
                        {status}
                    </p>
                ) : (
                    matches?.map((table) => (
                        <TableNode
                            key={table.name}
                            table={table}
                            active={table.name === activeTable}
                            onSelect={onSelectTable}
                            onContextMenu={openMenu}
                        />
                    ))
                )}
            </div>

            {/* One menu for all rows, anchored where the pointer was. */}
            <DropdownMenu
                open={menu !== null}
                onOpenChange={(open) => !open && setMenu(null)}
                modal={false}
            >
                <DropdownMenuTrigger asChild>
                    <span
                        aria-hidden
                        className="pointer-events-none fixed"
                        style={{ left: menu?.x, top: menu?.y }}
                    />
                </DropdownMenuTrigger>
                <DropdownMenuContent
                    // The hidden trigger has no text to name the menu.
                    aria-labelledby={undefined}
                    aria-label={`Actions for ${menu?.table}`}
                    align="start"
                    sideOffset={0}
                    onCloseAutoFocus={(event) => {
                        event.preventDefault();
                        menuOrigin.current?.focus();
                    }}
                    className="w-44 border-ts-hairline bg-ts-toolbar text-ts-text"
                >
                    <DropdownMenuItem
                        disabled={!onSelectTable}
                        onSelect={() => menu && onSelectTable?.(menu.table)}
                    >
                        Open in new tab
                    </DropdownMenuItem>
                    <DropdownMenuItem
                        onSelect={() => menu && onExportTable?.(menu.table)}
                    >
                        Export…
                    </DropdownMenuItem>
                    <DropdownMenuItem
                        onSelect={() => menu && onImportTable?.(menu.table)}
                    >
                        Import CSV…
                    </DropdownMenuItem>
                    <DropdownMenuItem
                        onSelect={() => menu && copyName(menu.table)}
                    >
                        Copy name
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>
        </div>
    );
}

function TableNode({
    table,
    active,
    onSelect,
    onContextMenu,
}: {
    table: Table;
    active: boolean;
    onSelect?: (table: string) => void;
    onContextMenu: (event: MouseEvent<HTMLElement>, table: string) => void;
}) {
    const [open, setOpen] = useState(false);

    return (
        <Collapsible open={open} onOpenChange={setOpen}>
            <div
                onContextMenu={(event) => onContextMenu(event, table.name)}
                className={cn(
                    'flex h-6 items-center rounded font-mono text-xs',
                    active
                        ? 'bg-ts-row-selected text-ts-on-selected'
                        : 'hover:bg-ts-grid-header',
                )}
            >
                <CollapsibleTrigger
                    aria-label={`Toggle columns of ${table.name}`}
                    className={cn(
                        'shrink-0 rounded p-0.5 outline-none focus-visible:ring-1',
                        active
                            ? 'focus-visible:ring-ts-on-selected'
                            : 'focus-visible:ring-ts-focus',
                    )}
                >
                    <ChevronRight
                        className={cn(
                            'size-3 transition-transform motion-reduce:transition-none',
                            open && 'rotate-90',
                        )}
                    />
                </CollapsibleTrigger>
                <button
                    data-name
                    type="button"
                    title={table.name}
                    aria-current={active || undefined}
                    onClick={() => onSelect?.(table.name)}
                    className={cn(
                        'flex h-full min-w-0 flex-1 items-center gap-1.5 rounded pr-2 pl-0.5 text-left outline-none focus-visible:ring-1',
                        active
                            ? 'focus-visible:ring-ts-on-selected'
                            : 'focus-visible:ring-ts-focus',
                    )}
                >
                    <Table2 className="size-3 shrink-0 opacity-60" />
                    <span className="truncate">{table.name}</span>
                </button>
            </div>
            <CollapsibleContent className="ml-2.5 border-l border-ts-hairline pl-2">
                {table.columns.map((column) => (
                    <div
                        key={column.name}
                        className="flex items-center justify-between gap-2 px-1.5 py-0.5 font-mono text-xs"
                    >
                        <span className="min-w-0 truncate" title={column.name}>
                            {column.name}
                        </span>
                        <span
                            className="max-w-1/2 shrink-0 truncate text-[10px] text-ts-text-muted"
                            title={column.type}
                        >
                            {column.type}
                            {column.nullable ? '?' : ''}
                        </span>
                    </div>
                ))}
            </CollapsibleContent>
        </Collapsible>
    );
}
