import { Upload } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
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
import { errorMessage, upload } from '@/components/workspace/api';
import { csv, sql } from '@/routes/connections/import';
import { preview as csvPreview } from '@/routes/connections/import/csv';
import CsvImportForm, { initialCsvOptions, toFields } from './csv-import-form';
import type { Preview, TableColumns } from './csv-import-form';
import { SelectField } from './fields';
import Segmented from './segmented';

type SqlResult = {
    executed: number;
    failed: number;
    rolled_back: boolean;
    errors: { line: number; message: string }[];
};

export default function ImportDialog({
    connectionId,
    driver,
    tables,
    initialTable,
    maxBytes,
    onClose,
    onImported,
}: {
    connectionId: number;
    driver: string;
    tables: TableColumns[];
    initialTable: string | null;
    maxBytes: number;
    onClose: () => void;
    /** Called whenever the database may have changed. */
    onImported: () => void;
}) {
    const [format, setFormat] = useState<'csv' | 'sql'>('csv');
    const [file, setFile] = useState<File | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [confirm, setConfirm] = useState<string | null>(null);
    const [sqlMode, setSqlMode] = useState('atomic');
    const [sqlResult, setSqlResult] = useState<SqlResult | null>(null);
    const [preview, setPreview] = useState<Preview | null>(null);
    const [options, setOptions] = useState(() =>
        initialCsvOptions(initialTable, tables),
    );

    function reset() {
        setError(null);
        setConfirm(null);
        setSqlResult(null);
    }

    async function loadPreview(
        source: File,
        change: Partial<typeof options> = {},
    ) {
        const next = { ...options, ...change };
        setOptions(next);
        reset();
        setBusy(true);

        const response = await upload<Preview>(csvPreview.url(connectionId), {
            file: source,
            header: next.header,
            encoding: next.encoding,
            delimiter: next.delimiter || null,
        });

        setBusy(false);

        if (!response.ok) {
            setPreview(null);
            setError(errorMessage(response, 'Could not read the file.'));

            return;
        }

        setPreview(response.data);
        setOptions((current) => ({
            ...current,
            delimiter: response.data.delimiter,
            // Column choices are rebuilt for the new columns.
            targets: null,
        }));
    }

    function chooseFile(chosen: File | null) {
        reset();
        setPreview(null);
        setFile(null);

        if (!chosen) {
            return;
        }

        if (chosen.size > maxBytes) {
            setError(
                `The file is larger than ${Math.floor(maxBytes / 1048576)} MB.`,
            );

            return;
        }

        setFile(chosen);

        if (format === 'csv') {
            const suggested = chosen.name
                .replace(/\..*$/, '')
                .replace(/\W+/g, '_')
                .replace(/^(?=\d)/, 't_')
                .slice(0, 63);

            void loadPreview(chosen, {
                delimiter: '',
                newTable: suggested,
                targets: null,
            });
        }
    }

    async function run(confirmed = false) {
        if (!file) {
            return;
        }

        reset();
        setBusy(true);

        const fields =
            format === 'sql'
                ? { file, mode: sqlMode, confirmed }
                : {
                      ...toFields(options, preview!, tables),
                      file,
                      confirmed,
                  };
        const response = await upload<
            SqlResult & {
                imported: number;
                table: string;
                reason?: string;
            }
        >(
            format === 'sql' ? sql.url(connectionId) : csv.url(connectionId),
            fields,
        );

        setBusy(false);

        if (response.status === 409) {
            setConfirm(response.data.reason ?? 'This import destroys data.');
        } else if (!response.ok) {
            setError(errorMessage(response, 'The import failed.'));

            // MySQL may have changed the schema before failing.
            onImported();
        } else if (format === 'sql') {
            setSqlResult(response.data);
            onImported();
        } else {
            toast.success(
                `Imported ${response.data.imported.toLocaleString()} rows into ${response.data.table}.`,
            );
            onImported();
            onClose();
        }
    }

    const ready =
        file !== null &&
        (format === 'sql' ||
            (preview !== null &&
                toFields(options, preview, tables).columns.length > 0 &&
                (options.create ? options.newTable : options.table) !== ''));

    return (
        <Dialog open onOpenChange={(open) => !open && !busy && onClose()}>
            <DialogContent className="ts-scroll max-h-[85vh] overflow-y-auto border-ts-hairline bg-ts-toolbar text-ts-text sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle className="text-sm">Import</DialogTitle>
                    <DialogDescription className="text-xs text-ts-text-muted">
                        Load a file into this database. Up to{' '}
                        {Math.floor(maxBytes / 1048576)} MB.
                    </DialogDescription>
                </DialogHeader>

                <Segmented
                    label="Format"
                    value={format}
                    onChange={(value) => {
                        setFormat(value);
                        setFile(null);
                        setPreview(null);
                        reset();
                    }}
                    options={[
                        ['csv', 'CSV'],
                        ['sql', 'SQL file'],
                    ]}
                />

                <label className="block text-xs">
                    <span className="mb-1 block text-ts-text-muted">
                        {format === 'csv'
                            ? 'CSV file (.csv, .tsv, .txt, .gz)'
                            : 'SQL file (.sql, .sql.gz)'}
                    </span>
                    <input
                        // A new input per format clears the old file name.
                        key={format}
                        type="file"
                        accept={
                            format === 'csv' ? '.csv,.tsv,.txt,.gz' : '.sql,.gz'
                        }
                        disabled={busy}
                        onChange={(event) =>
                            chooseFile(event.target.files?.[0] ?? null)
                        }
                        className="w-full rounded border border-ts-control bg-ts-app p-1.5 file:mr-2 file:rounded file:border-0 file:bg-ts-pill-active file:px-2 file:py-0.5 file:text-ts-on-accent"
                    />
                </label>

                {format === 'sql' && (
                    <div>
                        <SelectField
                            label="If a statement fails"
                            value={sqlMode}
                            onChange={setSqlMode}
                            options={[
                                ['atomic', 'Stop and roll back everything'],
                                ['stop', 'Stop, keep what already ran'],
                                ['continue', 'Skip it and continue'],
                            ]}
                        />
                        {driver === 'mysql' && sqlMode === 'atomic' && (
                            <p className="mt-1 text-xs text-ts-text-muted">
                                MySQL cannot roll back CREATE, DROP or ALTER.
                            </p>
                        )}
                    </div>
                )}

                {format === 'csv' && file && preview && (
                    <CsvImportForm
                        driver={driver}
                        tables={tables}
                        preview={preview}
                        options={options}
                        onChange={(change) => {
                            reset();
                            setOptions({ ...options, ...change });
                        }}
                        onReparse={(change) => void loadPreview(file, change)}
                    />
                )}

                {error && (
                    <p
                        role="alert"
                        className="text-xs break-words text-ts-danger"
                    >
                        {error}
                    </p>
                )}

                {sqlResult && (
                    <div role="status" className="space-y-1 text-xs">
                        <p
                            className={
                                sqlResult.failed
                                    ? 'text-ts-danger'
                                    : 'text-ts-success'
                            }
                        >
                            {sqlResult.executed} statements ran,{' '}
                            {sqlResult.failed} failed.
                            {sqlResult.rolled_back &&
                                ' Changes were rolled back.'}
                        </p>
                        <ul className="ts-scroll max-h-32 overflow-auto font-mono">
                            {sqlResult.errors.map((failure) => (
                                <li key={failure.line} className="break-words">
                                    Line {failure.line}: {failure.message}
                                </li>
                            ))}
                        </ul>
                    </div>
                )}

                {confirm && (
                    <div
                        role="alert"
                        className="flex flex-wrap items-center gap-2 rounded border border-red-600/40 bg-red-600/10 p-2 text-xs"
                    >
                        <p className="min-w-0 flex-1">{confirm}</p>
                        <Button
                            variant="destructive"
                            size="sm"
                            onClick={() => void run(true)}
                        >
                            Import anyway
                        </Button>
                    </div>
                )}

                <DialogFooter>
                    <Button
                        variant="outline"
                        size="sm"
                        disabled={busy}
                        onClick={onClose}
                    >
                        Close
                    </Button>
                    <Button
                        size="sm"
                        disabled={busy || !ready || confirm !== null}
                        onClick={() => void run()}
                    >
                        {busy ? <Spinner /> : <Upload />}
                        Import
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
