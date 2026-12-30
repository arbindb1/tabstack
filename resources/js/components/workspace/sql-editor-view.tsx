import { Bookmark, Download, Play } from 'lucide-react';
import { useEffect, useEffectEvent, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { query } from '@/routes/connections';
import { api, errorMessage, saveFile } from './api';
import { toCsv } from './to-csv';
import DataGrid from './data-grid';
import SqlTextarea from './sql-textarea';
import type { SavedQuery } from './use-saved-queries';

type QueryResult = {
    columns: string[];
    rows: Record<string, unknown>[];
    row_count: number;
    elapsed_ms: number;
};

// A query has no LIMIT of its own; rendering every row can freeze the browser.
const MAX_RENDERED_ROWS = 1000;

export default function SqlEditorView({
    connectionId,
    active,
    sql,
    onChange,
    onSave,
    driver,
    tables,
    queries,
    onSaveQuery,
    onQueryUsed,
}: {
    connectionId: number;
    active: boolean;
    sql: string;
    onChange: (sql: string) => void;
    onSave: () => void;
    driver: string;
    tables: string[];
    queries: SavedQuery[];
    onSaveQuery: (sql: string) => void;
    onQueryUsed: (query: SavedQuery) => void;
}) {
    const [running, setRunning] = useState(false);
    const [result, setResult] = useState<QueryResult | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [confirm, setConfirm] = useState<{
        sql: string;
        reason: string;
    } | null>(null);
    const [selectedRow, setSelectedRow] = useState<
        QueryResult['rows'][number] | null
    >(null);
    const [caret, setCaret] = useState(0);
    const gutterRef = useRef<HTMLPreElement>(null);
    const textareaRef = useRef<HTMLTextAreaElement>(null);

    const beforeCaret = sql.slice(0, caret);
    const line = beforeCaret.split('\n').length;
    const column = beforeCaret.length - beforeCaret.lastIndexOf('\n');
    const lineNumbers = Array.from(
        { length: sql.split('\n').length },
        (_, index) => index + 1,
    ).join('\n');

    const rows = result?.rows.slice(0, MAX_RENDERED_ROWS) ?? [];
    const selectedIndex = selectedRow ? rows.indexOf(selectedRow) : -1;

    async function execute(statement: string, confirmed = false) {
        if (running || statement.trim() === '') {
            return;
        }

        onSave();
        setConfirm(null);
        setError(null);
        setResult(null);
        setRunning(true);

        const response = await api<QueryResult & { reason?: string }>(
            query.url(connectionId),
            {
                method: 'POST',
                body: confirmed
                    ? { sql: statement, confirmed }
                    : { sql: statement },
            },
        ).catch(() => null);

        setRunning(false);

        if (!response) {
            setError(
                'Could not reach the server. Check your connection and try again.',
            );
        } else if (response.ok) {
            setResult(response.data);
        } else if (response.status === 409) {
            setConfirm({
                sql: statement,
                reason:
                    response.data.reason ?? 'This statement is destructive.',
            });
        } else {
            setError(errorMessage(response, 'Could not run the query.'));
        }
    }

    /** Save the highlighted text, or the whole editor when nothing is. */
    function saveQuery() {
        const textarea = textareaRef.current;
        const selected = textarea
            ? sql.slice(textarea.selectionStart, textarea.selectionEnd)
            : '';
        const statement = selected.trim() || sql.trim();

        if (statement !== '') {
            onSaveQuery(statement);
        }
    }

    const onKeyDown = useEffectEvent((event: KeyboardEvent) => {
        if (
            event.key.toLowerCase() === 's' &&
            (event.metaKey || event.ctrlKey) &&
            !event.shiftKey &&
            !event.altKey
        ) {
            event.preventDefault();

            if (!event.repeat && !confirm) {
                saveQuery();
            }

            return;
        }

        if (event.key === 'Enter' && (event.metaKey || event.ctrlKey)) {
            event.preventDefault();

            if (!event.repeat && !confirm) {
                void execute(sql);
            }
        }
    });

    useEffect(() => {
        if (!active) {
            return;
        }

        window.addEventListener('keydown', onKeyDown);

        return () => window.removeEventListener('keydown', onKeyDown);
    }, [active]);

    return (
        <div className="flex h-full min-h-0 flex-col">
            {/* The bottom padding keeps the resize grip clear of the text. */}
            <div className="flex h-2/5 min-h-24 shrink-0 resize-y overflow-hidden bg-ts-app pb-2 font-mono text-(length:--ts-code-size) leading-(--ts-code-line)">
                <pre
                    ref={gutterRef}
                    aria-hidden
                    // Extra bottom room matches the textarea's scrollbar.
                    className="min-w-10 shrink-0 overflow-hidden border-r border-ts-hairline px-2 pt-2 pb-6 text-right font-mono text-ts-text-null select-none"
                >
                    {lineNumbers}
                </pre>
                <SqlTextarea
                    textareaRef={textareaRef}
                    value={sql}
                    onChange={onChange}
                    onCaretChange={setCaret}
                    onScrollTop={(scrollTop) => {
                        if (gutterRef.current) {
                            gutterRef.current.scrollTop = scrollTop;
                        }
                    }}
                    tables={tables}
                    queries={queries}
                    driver={driver}
                    onQueryUsed={onQueryUsed}
                />
            </div>

            <div className="flex h-8 shrink-0 items-center gap-3 overflow-hidden border-y border-ts-hairline bg-ts-toolbar px-2 text-xs whitespace-nowrap text-ts-text-muted tabular-nums">
                <span className="truncate">
                    line {line}, column {column}, location {beforeCaret.length}
                </span>

                <div className="ml-auto flex items-center gap-3">
                    {result && (
                        <>
                            <span>{result.elapsed_ms} ms</span>
                            <span className="text-ts-text">
                                {result.row_count.toLocaleString()}{' '}
                                {result.row_count === 1 ? 'row' : 'rows'}
                            </span>
                        </>
                    )}
                    <span>Ctrl/⌘ + Enter</span>
                    {result && result.columns.length > 0 && (
                        <Button
                            size="sm"
                            variant="outline"
                            title="Download these results as CSV"
                            onClick={() =>
                                saveFile(
                                    new Blob(
                                        [toCsv(result.columns, result.rows)],
                                        { type: 'text/csv;charset=utf-8' },
                                    ),
                                    'query_results.csv',
                                )
                            }
                            className="h-6 gap-1 rounded px-2.5 text-xs focus-visible:ring-ts-focus has-[>svg]:px-2"
                        >
                            <Download className="size-3" />
                            CSV
                        </Button>
                    )}
                    <Button
                        size="sm"
                        variant="outline"
                        disabled={sql.trim() === ''}
                        onClick={saveQuery}
                        title="Save query (Ctrl/⌘ + S)"
                        className="h-6 gap-1 rounded px-2.5 text-xs focus-visible:ring-ts-focus has-[>svg]:px-2"
                    >
                        <Bookmark className="size-3" />
                        Save
                    </Button>
                    <Button
                        size="sm"
                        disabled={running || sql.trim() === ''}
                        onClick={() => void execute(sql)}
                        className="h-6 gap-1 rounded bg-ts-pill-active px-2.5 text-xs text-ts-on-accent hover:opacity-90 focus-visible:ring-ts-focus has-[>svg]:px-2"
                    >
                        {running ? (
                            <Spinner className="size-3" />
                        ) : (
                            <Play className="size-3" />
                        )}
                        Run
                    </Button>
                </div>
            </div>

            <div className="ts-scroll min-h-0 flex-1 overflow-auto">
                {error ? (
                    <p
                        role="alert"
                        className="m-2 rounded border border-red-600/30 bg-red-600/10 p-2 font-mono text-xs break-words whitespace-pre-wrap text-ts-danger"
                    >
                        {error}
                    </p>
                ) : result && result.columns.length > 0 ? (
                    <>
                        <DataGrid
                            label="Query results"
                            columns={result.columns}
                            rows={rows}
                            selectedRowIndex={
                                selectedIndex === -1 ? null : selectedIndex
                            }
                            onRowSelect={setSelectedRow}
                        />
                        {result.rows.length > MAX_RENDERED_ROWS && (
                            <p className="p-2 text-xs text-ts-text-muted">
                                Showing the first{' '}
                                {MAX_RENDERED_ROWS.toLocaleString()} rows.
                            </p>
                        )}
                    </>
                ) : (
                    <p className="p-3 text-xs text-ts-text-muted">
                        {running
                            ? 'Running query…'
                            : result
                              ? 'Statement ran. No rows returned.'
                              : 'Run a query to see results.'}
                    </p>
                )}
            </div>

            <Dialog
                open={active && confirm !== null}
                onOpenChange={(open) => !open && setConfirm(null)}
            >
                <DialogContent className="border-ts-hairline bg-ts-toolbar text-ts-text">
                    <DialogHeader>
                        <DialogTitle className="text-sm">
                            Run destructive statement?
                        </DialogTitle>
                        <DialogDescription className="text-xs text-ts-text-muted">
                            {confirm?.reason}
                        </DialogDescription>
                    </DialogHeader>
                    <pre className="ts-scroll max-h-40 overflow-auto rounded border border-ts-control bg-ts-app p-2 font-mono text-xs whitespace-pre-wrap">
                        {confirm?.sql}
                    </pre>
                    <DialogFooter>
                        <Button
                            variant="outline"
                            size="sm"
                            className="focus-visible:ring-ts-focus"
                            onClick={() => setConfirm(null)}
                        >
                            Cancel
                        </Button>
                        <Button
                            variant="destructive"
                            size="sm"
                            className="focus-visible:ring-white"
                            onClick={() =>
                                confirm && void execute(confirm.sql, true)
                            }
                        >
                            Run statement
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
