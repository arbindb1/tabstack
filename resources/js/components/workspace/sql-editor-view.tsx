import { Play } from 'lucide-react';
import { useEffect, useEffectEvent, useState } from 'react';
import { Badge } from '@/components/ui/badge';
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
import { api, errorMessage } from './api';
import DataGrid from './data-grid';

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
}: {
    connectionId: number;
    active: boolean;
    sql: string;
    onChange: (sql: string) => void;
    onSave: () => void;
}) {
    const [running, setRunning] = useState(false);
    const [result, setResult] = useState<QueryResult | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [confirm, setConfirm] = useState<{
        sql: string;
        reason: string;
    } | null>(null);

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
            setError('Could not reach the server.');
        } else if (response.ok) {
            setResult(response.data);
        } else if (response.status === 409) {
            setConfirm({
                sql: statement,
                reason:
                    response.data.reason ?? 'This statement is destructive.',
            });
        } else {
            setError(errorMessage(response, 'Query execution failed.'));
        }
    }

    const onKeyDown = useEffectEvent((event: KeyboardEvent) => {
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
            <textarea
                value={sql}
                onChange={(event) => onChange(event.target.value)}
                aria-label="SQL query"
                placeholder="SELECT * FROM …"
                spellCheck={false}
                className="h-2/5 min-h-24 shrink-0 resize-y bg-background p-3 font-mono text-sm outline-none"
            />

            <div className="flex shrink-0 items-center gap-2 border-y bg-muted/40 px-3 py-1.5">
                <Button
                    size="sm"
                    disabled={running || sql.trim() === ''}
                    onClick={() => void execute(sql)}
                >
                    {running ? <Spinner /> : <Play />}
                    Run
                </Button>
                <span className="text-xs text-muted-foreground">
                    Ctrl/⌘ + Enter
                </span>

                {result && (
                    <div className="ml-auto flex items-center gap-2 tabular-nums">
                        <Badge variant="outline">{result.elapsed_ms} ms</Badge>
                        <Badge variant="secondary">
                            {result.row_count.toLocaleString()}{' '}
                            {result.row_count === 1 ? 'row' : 'rows'}
                        </Badge>
                    </div>
                )}
            </div>

            <div className="min-h-0 flex-1 overflow-auto">
                {error ? (
                    <p
                        role="alert"
                        className="m-3 rounded-md border border-red-600/30 bg-red-600/10 p-3 font-mono text-sm break-words whitespace-pre-wrap text-red-600 dark:text-red-400"
                    >
                        {error}
                    </p>
                ) : result && result.columns.length > 0 ? (
                    <>
                        <DataGrid
                            columns={result.columns}
                            rows={result.rows.slice(0, MAX_RENDERED_ROWS)}
                        />
                        {result.rows.length > MAX_RENDERED_ROWS && (
                            <p className="p-3 text-sm text-muted-foreground">
                                Showing the first{' '}
                                {MAX_RENDERED_ROWS.toLocaleString()} rows.
                            </p>
                        )}
                    </>
                ) : (
                    <p className="p-3 text-sm text-muted-foreground">
                        {running
                            ? 'Running query…'
                            : result
                              ? 'Statement executed. No result rows.'
                              : 'Run a query to see results.'}
                    </p>
                )}
            </div>

            <Dialog
                open={active && confirm !== null}
                onOpenChange={(open) => !open && setConfirm(null)}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Run destructive statement?</DialogTitle>
                        <DialogDescription>{confirm?.reason}</DialogDescription>
                    </DialogHeader>
                    <pre className="max-h-40 overflow-auto rounded-md bg-muted p-3 text-xs whitespace-pre-wrap">
                        {confirm?.sql}
                    </pre>
                    <DialogFooter>
                        <Button
                            variant="outline"
                            onClick={() => setConfirm(null)}
                        >
                            Cancel
                        </Button>
                        <Button
                            variant="destructive"
                            onClick={() =>
                                confirm && void execute(confirm.sql, true)
                            }
                        >
                            Run anyway
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
