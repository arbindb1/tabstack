import { ChevronLeft, ChevronRight, RefreshCw, X } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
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

type Row = Record<string, unknown>;

type CellRef = { row: Row; column: string };

type Page = {
    columns: { name: string }[];
    rows: Row[];
    primary_key_columns: string[];
    total: number;
    page: number;
    per_page: number;
};

const PAGE_SIZES = [50, 100, 200];

// JavaScript rounds larger integers, so writing one back could hit another row.
function isRounded(value: unknown): boolean {
    return Number.isInteger(value) && !Number.isSafeInteger(value);
}

export default function TableDataView({
    connectionId,
    table,
}: {
    connectionId: number;
    table: string;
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
                    fail(errorMessage(response, 'Could not load rows.'));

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
                    fail('Could not load rows.');
                }
            });

        return () => controller.abort();
    }, [url, key]);

    const first = data?.rows.length ? (data.page - 1) * data.per_page + 1 : 0;
    const last = data?.rows.length ? first + data.rows.length - 1 : 0;

    const primaryKey = data?.primary_key_columns ?? [];
    const readOnly = data !== null && primaryKey.length === 0;
    const busy = loading || saving !== null;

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
                    ? errorMessage(response, 'Could not save the cell.')
                    : 'Could not reach the server.',
            );

            return;
        }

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
                    className="flex shrink-0 items-start gap-2 border-b bg-red-600/10 px-3 py-1.5 text-sm text-red-600 dark:text-red-400"
                >
                    <p className="min-w-0 flex-1 break-words">{saveError}</p>
                    <button
                        type="button"
                        aria-label="Dismiss error"
                        onClick={() => setSaveError(null)}
                        className="rounded p-0.5 hover:bg-red-600/20"
                    >
                        <X className="size-4" />
                    </button>
                </div>
            )}

            <div
                className={cn(
                    'min-h-0 flex-1 overflow-auto',
                    loading && data && 'opacity-60',
                )}
            >
                {error ? (
                    <p
                        role="alert"
                        className="p-4 text-sm text-red-600 dark:text-red-400"
                    >
                        {error}
                    </p>
                ) : !data ? (
                    <p className="flex items-center gap-2 p-4 text-sm text-muted-foreground">
                        <Spinner /> Loading rows…
                    </p>
                ) : (
                    <>
                        <DataGrid
                            columns={data.columns.map((column) => column.name)}
                            rows={data.rows}
                            renderCell={renderCell}
                            onCellDoubleClick={startEditing}
                        />
                        {data.rows.length === 0 && (
                            <p className="p-4 text-sm text-muted-foreground">
                                This table is empty.
                            </p>
                        )}
                    </>
                )}
            </div>

            <div className="flex shrink-0 flex-wrap items-center gap-3 border-t px-3 py-1.5 text-sm">
                <span className="text-muted-foreground tabular-nums">
                    {data
                        ? `${first.toLocaleString()}–${last.toLocaleString()} of ${data.total.toLocaleString()}`
                        : '—'}
                </span>
                {readOnly && (
                    <span className="text-xs text-muted-foreground">
                        Read-only (no primary key)
                    </span>
                )}

                <div className="ml-auto flex items-center gap-2">
                    <Button
                        variant="outline"
                        size="sm"
                        disabled={busy || page <= 1}
                        onClick={() => setPage(page - 1)}
                    >
                        <ChevronLeft /> Prev
                    </Button>
                    <Button
                        variant="outline"
                        size="sm"
                        disabled={busy || !data || last >= data.total}
                        onClick={() => setPage(page + 1)}
                    >
                        Next <ChevronRight />
                    </Button>
                    <Select
                        disabled={saving !== null}
                        value={String(perPage)}
                        onValueChange={(value) => {
                            setPerPage(Number(value));
                            setPage(1);
                        }}
                    >
                        <SelectTrigger size="sm" aria-label="Rows per page">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {PAGE_SIZES.map((size) => (
                                <SelectItem key={size} value={String(size)}>
                                    {size}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <Button
                        variant="outline"
                        size="sm"
                        disabled={busy}
                        onClick={() => setRefresh(refresh + 1)}
                    >
                        <RefreshCw className={cn(loading && 'animate-spin')} />
                        Refresh
                    </Button>
                </div>
            </div>
        </div>
    );
}
