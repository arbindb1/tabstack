import { ChevronLeft, ChevronRight, RefreshCw, X } from 'lucide-react';
import { useEffect, useEffectEvent, useState } from 'react';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { cn } from '@/lib/utils';
import { rows as tableRows } from '@/routes/connections/tables';
import { update as updateCell } from '@/routes/connections/tables/rows';
import { api, errorMessage } from './api';
import CellEditor from './cell-editor';
import DataGrid, { Cell } from './data-grid';
import type { InspectorField } from './row-inspector';

type Row = Record<string, unknown>;

type CellRef = { row: Row; column: string };

type Page = {
    columns: { name: string; type: string }[];
    rows: Row[];
    primary_key_columns: string[];
    total: number;
    page: number;
    per_page: number;
};

const PAGE_SIZES = [50, 100, 200];

const NUMERIC_TYPE =
    /^((tiny|small|medium|big)?int(eger|2|4|8)?|decimal|numeric|float[48]?|double|real|money)\b/i;

const BAR_BUTTON =
    'flex h-6 items-center gap-1 rounded border border-ts-control px-1.5 text-ts-text outline-none hover:bg-ts-grid-header focus-visible:ring-1 focus-visible:ring-ts-focus disabled:pointer-events-none disabled:opacity-40';

function inspectorValue(value: unknown): InspectorField['value'] {
    if (value === null || value === undefined) {
        return null;
    }

    return typeof value === 'object'
        ? JSON.stringify(value)
        : (value as InspectorField['value']);
}

// JavaScript rounds larger integers, so writing one back could hit another row.
function isRounded(value: unknown): boolean {
    return Number.isInteger(value) && !Number.isSafeInteger(value);
}

export default function TableDataView({
    connectionId,
    table,
    onRowSelect,
}: {
    connectionId: number;
    table: string;
    /** Receives the selected row's fields, or null when nothing is selected. */
    onRowSelect?: (fields: InspectorField[] | null) => void;
}) {
    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(PAGE_SIZES[0]);
    const [refresh, setRefresh] = useState(0);
    const [result, setResult] = useState<{
        key: string;
        data: Page | null;
        error: string | null;
    }>({ key: '', data: null, error: null });

    const [editing, setEditing] = useState<CellRef | null>(null);
    const [saving, setSaving] = useState<(CellRef & { value: unknown }) | null>(
        null,
    );
    const [saveError, setSaveError] = useState<string | null>(null);
    const [selectedRow, setSelectedRow] = useState<Row | null>(null);

    const url = tableRows.url(
        { connection: connectionId, table: encodeURIComponent(table) },
        { query: { page, per_page: perPage } },
    );
    const key = `${url}#${refresh}`;
    const loading = result.key !== key;
    const data = result.data;
    const error = loading ? null : result.error;

    useEffect(() => {
        const controller = new AbortController();

        function fail(message: string) {
            setResult({ key, data: null, error: message });
        }

        api<Page>(url, { signal: controller.signal })
            .then((response) => {
                if (!response.ok) {
                    fail(
                        errorMessage(
                            response,
                            'Could not load rows. Refresh to try again.',
                        ),
                    );

                    return;
                }

                const { total, per_page } = response.data;
                const lastPage = Math.max(1, Math.ceil(total / per_page));

                // Rows can disappear between requests.
                if (response.data.page > lastPage) {
                    setPage(lastPage);

                    return;
                }

                setResult({ key, data: response.data, error: null });
            })
            .catch(() => {
                if (!controller.signal.aborted) {
                    fail('Could not load rows. Refresh to try again.');
                }
            });

        return () => controller.abort();
    }, [url, key]);

    const first = data?.rows.length ? (data.page - 1) * data.per_page + 1 : 0;
    const last = data?.rows.length ? first + data.rows.length - 1 : 0;

    const primaryKey = data?.primary_key_columns ?? [];
    const readOnly = data !== null && primaryKey.length === 0;
    const busy = loading || saving !== null;

    // A reload brings new row objects, so an old selection stops matching.
    const selectedIndex =
        !loading && data && selectedRow ? data.rows.indexOf(selectedRow) : -1;
    const selected = selectedIndex === -1 ? null : selectedRow;

    const reportSelection = useEffectEvent((row: Row | null) => {
        onRowSelect?.(
            row && data
                ? data.columns.map(({ name, type }) => ({
                      name,
                      type,
                      value: inspectorValue(row[name]),
                  }))
                : null,
        );
    });

    useEffect(() => reportSelection(selected), [selected]);

    function startEditing(row: Row, column: string) {
        const editable =
            !busy &&
            primaryKey.length > 0 &&
            !primaryKey.includes(column) &&
            !isRounded(row[column]) &&
            primaryKey.every(
                (key) => row[key] !== null && !isRounded(row[key]),
            );

        if (editable) {
            setEditing({ row, column });
        }
    }

    async function save({ row, column }: CellRef, value: string | null) {
        setEditing(null);
        setSaveError(null);
        setSaving({ row, column, value });

        const response = await api<{ updated: number; row: Row }>(
            updateCell.url({
                connection: connectionId,
                table: encodeURIComponent(table),
            }),
            {
                method: 'PATCH',
                body: {
                    primary_key: Object.fromEntries(
                        primaryKey.map((key) => [key, row[key]]),
                    ),
                    column,
                    value,
                },
            },
        ).catch(() => null);

        setSaving(null);

        if (!response?.ok) {
            setSaveError(
                response
                    ? errorMessage(
                          response,
                          'Could not save the cell. Try again.',
                      )
                    : 'Could not reach the server. Check your connection and try again.',
            );

            return;
        }

        setSelectedRow((current) =>
            current === row ? response.data.row : current,
        );
        setResult((current) =>
            current.data
                ? {
                      ...current,
                      data: {
                          ...current.data,
                          rows: current.data.rows.map((existing) =>
                              existing === row ? response.data.row : existing,
                          ),
                      },
                  }
                : current,
        );
    }

    function renderCell(row: Row, column: string) {
        if (saving?.row === row && saving.column === column) {
            return (
                <div className="flex items-center gap-1 opacity-60">
                    <Spinner />
                    <Cell value={saving.value} />
                </div>
            );
        }

        if (editing?.row === row && editing.column === column) {
            return (
                <CellEditor
                    column={column}
                    initialValue={row[column]}
                    onCommit={(value) => void save(editing, value)}
                    onCancel={() => setEditing(null)}
                />
            );
        }
    }

    return (
        <div className="flex h-full min-h-0 flex-col">
            {saveError && (
                <div
                    role="alert"
                    className="flex shrink-0 items-start gap-2 border-b border-ts-hairline bg-red-600/10 px-3 py-1.5 text-xs text-ts-danger"
                >
                    <p className="min-w-0 flex-1 break-words">{saveError}</p>
                    <button
                        type="button"
                        aria-label="Dismiss error"
                        onClick={() => setSaveError(null)}
                        className="rounded p-0.5 outline-none hover:bg-red-600/20 focus-visible:ring-1 focus-visible:ring-ts-focus"
                    >
                        <X className="size-4" />
                    </button>
                </div>
            )}

            <div
                className={cn(
                    'ts-scroll min-h-0 flex-1 overflow-auto',
                    loading && data && 'opacity-60',
                )}
            >
                {error ? (
                    <p role="alert" className="p-4 text-xs text-ts-danger">
                        {error}
                    </p>
                ) : !data ? (
                    <p className="flex items-center gap-2 p-4 text-xs text-ts-text-muted">
                        <Spinner /> Loading rows…
                    </p>
                ) : (
                    <>
                        <DataGrid
                            label={`Rows of ${table}`}
                            columns={data.columns.map((column) => column.name)}
                            rows={data.rows}
                            numericColumns={
                                new Set(
                                    data.columns
                                        .filter(({ type }) =>
                                            NUMERIC_TYPE.test(type),
                                        )
                                        .map(({ name }) => name),
                                )
                            }
                            selectedRowIndex={selected ? selectedIndex : null}
                            onRowSelect={setSelectedRow}
                            renderCell={renderCell}
                            onCellDoubleClick={startEditing}
                        />
                        {data.rows.length === 0 && (
                            <p className="p-4 text-xs text-ts-text-muted">
                                This table has no rows.
                            </p>
                        )}
                    </>
                )}
            </div>

            <div className="@container shrink-0 border-t border-ts-hairline bg-ts-toolbar">
                <div className="grid h-8 grid-cols-[1fr_auto_1fr] items-center gap-2 px-2 text-xs">
                    <div className="flex min-w-0 items-center gap-2">
                        <span className="shrink-0 rounded bg-ts-pill-active px-2.5 py-0.5 font-medium text-ts-on-accent">
                            Data
                        </span>
                        {readOnly && (
                            <span
                                className="truncate text-ts-text-muted"
                                title="Read-only (no primary key)"
                            >
                                Read-only (no primary key)
                            </span>
                        )}
                    </div>

                    <span className="whitespace-nowrap text-ts-text-muted tabular-nums">
                        {data
                            ? `${first.toLocaleString()}–${last.toLocaleString()} of ${data.total.toLocaleString()} rows`
                            : '—'}
                    </span>

                    <div className="flex items-center justify-end gap-1">
                        <button
                            type="button"
                            title="Previous page"
                            disabled={busy || page <= 1}
                            onClick={() => setPage(page - 1)}
                            className={BAR_BUTTON}
                        >
                            <ChevronLeft className="size-3.5" />
                            <span className="@max-xl:sr-only">Prev</span>
                        </button>
                        <button
                            type="button"
                            title="Next page"
                            disabled={busy || !data || last >= data.total}
                            onClick={() => setPage(page + 1)}
                            className={BAR_BUTTON}
                        >
                            <span className="@max-xl:sr-only">Next</span>
                            <ChevronRight className="size-3.5" />
                        </button>
                        <Select
                            disabled={saving !== null}
                            value={String(perPage)}
                            onValueChange={(value) => {
                                setPerPage(Number(value));
                                setPage(1);
                            }}
                        >
                            <SelectTrigger
                                size="sm"
                                aria-label="Rows per page"
                                className="gap-1 rounded border-ts-control px-2 text-xs data-[size=sm]:h-6"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent className="border-ts-hairline bg-ts-toolbar text-ts-text">
                                {PAGE_SIZES.map((size) => (
                                    <SelectItem
                                        key={size}
                                        value={String(size)}
                                        className="text-xs"
                                    >
                                        {size}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <button
                            type="button"
                            title="Refresh"
                            disabled={busy}
                            onClick={() => setRefresh(refresh + 1)}
                            className={BAR_BUTTON}
                        >
                            <RefreshCw
                                className={cn(
                                    'size-3.5',
                                    loading && 'animate-spin',
                                )}
                            />
                            <span className="@max-xl:sr-only">Refresh</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    );
}
