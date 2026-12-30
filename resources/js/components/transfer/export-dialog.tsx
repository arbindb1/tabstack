import { Download } from 'lucide-react';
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
import { download } from '@/components/workspace/api';
import { csv, sql } from '@/routes/connections/export';
import { CheckField, SelectField } from './fields';
import Segmented from './segmented';

export default function ExportDialog({
    connectionId,
    driver,
    tables,
    initialTable,
    onClose,
}: {
    connectionId: number;
    driver: string;
    tables: string[];
    /** Preselected table; null exports from every table. */
    initialTable: string | null;
    onClose: () => void;
}) {
    const [format, setFormat] = useState<'sql' | 'csv'>('sql');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const [selected, setSelected] = useState<string[]>(
        initialTable ? [initialTable] : tables,
    );
    const [dump, setDump] = useState({
        content: 'both',
        drop_if_exists: true,
        if_not_exists: false,
        insert_mode: 'insert',
        batch_size: 100,
        transaction: true,
        disable_foreign_keys: true,
        gzip: false,
    });

    const [table, setTable] = useState(initialTable ?? tables[0] ?? '');
    const [file, setFile] = useState({
        delimiter: 'comma',
        null_as: 'empty',
        header: true,
        bom: false,
        crlf: false,
        quote_all: false,
        escape_formulas: false,
    });

    const structure = dump.content !== 'data';
    const data = dump.content !== 'structure';
    const nothing = format === 'sql' ? selected.length === 0 : table === '';

    async function run() {
        setBusy(true);
        setError(null);

        const failure = await download(
            format === 'sql' ? sql.url(connectionId) : csv.url(connectionId),
            format === 'sql'
                ? {
                      ...dump,
                      // All selected means "all", including tables not listed.
                      tables: selected.length === tables.length ? [] : selected,
                  }
                : { ...file, table },
        );

        setBusy(false);

        if (failure) {
            setError(failure);
        } else {
            toast.success('Export downloaded.');
            onClose();
        }
    }

    return (
        <Dialog open onOpenChange={(open) => !open && !busy && onClose()}>
            <DialogContent className="ts-scroll max-h-[85vh] overflow-y-auto border-ts-hairline bg-ts-toolbar text-ts-text sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle className="text-sm">Export</DialogTitle>
                    <DialogDescription className="text-xs text-ts-text-muted">
                        Download tables from this database.
                    </DialogDescription>
                </DialogHeader>

                <Segmented
                    label="Format"
                    value={format}
                    onChange={(value) => {
                        setFormat(value);
                        setError(null);
                    }}
                    options={[
                        ['sql', 'SQL dump'],
                        ['csv', 'CSV'],
                    ]}
                />

                {format === 'sql' ? (
                    <div className="space-y-3">
                        <fieldset className="text-xs">
                            <legend className="mb-1 flex w-full items-center gap-3">
                                <span className="text-ts-text-muted">
                                    Tables ({selected.length} of {tables.length}
                                    )
                                </span>
                                <button
                                    type="button"
                                    onClick={() => setSelected(tables)}
                                    className="ml-auto underline"
                                >
                                    All
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setSelected([])}
                                    className="underline"
                                >
                                    None
                                </button>
                            </legend>
                            <div className="ts-scroll max-h-32 overflow-auto rounded border border-ts-control bg-ts-app p-2 font-mono">
                                {tables.map((name) => (
                                    <CheckField
                                        key={name}
                                        label={name}
                                        checked={selected.includes(name)}
                                        onChange={(checked) =>
                                            setSelected(
                                                checked
                                                    ? [...selected, name]
                                                    : selected.filter(
                                                          (other) =>
                                                              other !== name,
                                                      ),
                                            )
                                        }
                                    />
                                ))}
                            </div>
                        </fieldset>

                        <div className="grid grid-cols-2 gap-2">
                            <SelectField
                                label="Include"
                                value={dump.content}
                                onChange={(content) =>
                                    setDump({ ...dump, content })
                                }
                                options={[
                                    ['both', 'Structure and data'],
                                    ['structure', 'Structure only'],
                                    ['data', 'Data only'],
                                ]}
                            />
                            <SelectField
                                label="Rows per INSERT"
                                disabled={!data}
                                value={String(dump.batch_size)}
                                onChange={(value) =>
                                    setDump({
                                        ...dump,
                                        batch_size: Number(value),
                                    })
                                }
                                options={[
                                    ['1', '1 (easiest to edit)'],
                                    ['100', '100'],
                                    ['500', '500'],
                                    ['1000', '1000 (fastest)'],
                                ]}
                            />
                            <CheckField
                                label="DROP TABLE IF EXISTS"
                                hint="Replaces existing tables on import"
                                disabled={!structure}
                                checked={structure && dump.drop_if_exists}
                                onChange={(drop_if_exists) =>
                                    setDump({
                                        ...dump,
                                        drop_if_exists,
                                        if_not_exists: drop_if_exists
                                            ? false
                                            : dump.if_not_exists,
                                    })
                                }
                            />
                            <CheckField
                                label="CREATE … IF NOT EXISTS"
                                hint="Keeps existing tables"
                                disabled={!structure}
                                checked={structure && dump.if_not_exists}
                                onChange={(if_not_exists) =>
                                    setDump({
                                        ...dump,
                                        if_not_exists,
                                        drop_if_exists: if_not_exists
                                            ? false
                                            : dump.drop_if_exists,
                                    })
                                }
                            />
                            <CheckField
                                label="Skip duplicate rows"
                                hint={
                                    driver === 'mysql'
                                        ? 'INSERT IGNORE'
                                        : driver === 'sqlite'
                                          ? 'INSERT OR IGNORE'
                                          : 'ON CONFLICT DO NOTHING'
                                }
                                disabled={!data}
                                checked={data && dump.insert_mode === 'ignore'}
                                onChange={(ignore) =>
                                    setDump({
                                        ...dump,
                                        insert_mode: ignore
                                            ? 'ignore'
                                            : 'insert',
                                    })
                                }
                            />
                            <CheckField
                                label="Wrap in a transaction"
                                checked={dump.transaction}
                                onChange={(transaction) =>
                                    setDump({ ...dump, transaction })
                                }
                            />
                            {driver !== 'pgsql' && (
                                <CheckField
                                    label="Disable foreign key checks"
                                    checked={dump.disable_foreign_keys}
                                    onChange={(disable_foreign_keys) =>
                                        setDump({
                                            ...dump,
                                            disable_foreign_keys,
                                        })
                                    }
                                />
                            )}
                            <CheckField
                                label="Compress (.sql.gz)"
                                checked={dump.gzip}
                                onChange={(gzip) => setDump({ ...dump, gzip })}
                            />
                        </div>
                        <p className="text-xs text-ts-text-muted">
                            {driver === 'mysql'
                                ? 'Views, stored routines and triggers are not included.'
                                : 'Views and stored routines are not included.'}
                        </p>
                    </div>
                ) : (
                    <div className="grid grid-cols-2 gap-2">
                        <SelectField
                            label="Table"
                            value={table}
                            onChange={setTable}
                            options={tables.map((name) => [name, name])}
                        />
                        <SelectField
                            label="Delimiter"
                            value={file.delimiter}
                            onChange={(delimiter) =>
                                setFile({ ...file, delimiter })
                            }
                            options={[
                                ['comma', 'Comma ,'],
                                ['semicolon', 'Semicolon ;'],
                                ['tab', 'Tab'],
                                ['pipe', 'Pipe |'],
                            ]}
                        />
                        <SelectField
                            label="Write NULL as"
                            value={file.null_as}
                            onChange={(null_as) =>
                                setFile({ ...file, null_as })
                            }
                            options={[
                                ['empty', 'Empty field'],
                                ['null', 'NULL'],
                                ['backslash_n', '\\N'],
                            ]}
                        />
                        <CheckField
                            label="Column names in first row"
                            checked={file.header}
                            onChange={(header) => setFile({ ...file, header })}
                        />
                        <CheckField
                            label="Quote every field"
                            checked={file.quote_all}
                            onChange={(quote_all) =>
                                setFile({ ...file, quote_all })
                            }
                        />
                        <CheckField
                            label="Windows line endings"
                            checked={file.crlf}
                            onChange={(crlf) => setFile({ ...file, crlf })}
                        />
                        <CheckField
                            label="UTF-8 BOM"
                            hint="So Excel reads accents correctly"
                            checked={file.bom}
                            onChange={(bom) => setFile({ ...file, bom })}
                        />
                        <CheckField
                            label="Block spreadsheet formulas"
                            hint="Prefixes ' to cells starting with = + - @"
                            checked={file.escape_formulas}
                            onChange={(escape_formulas) =>
                                setFile({ ...file, escape_formulas })
                            }
                        />
                    </div>
                )}

                {error && (
                    <p role="alert" className="text-xs text-ts-danger">
                        {error}
                    </p>
                )}

                <DialogFooter>
                    <Button
                        variant="outline"
                        size="sm"
                        disabled={busy}
                        onClick={onClose}
                    >
                        Cancel
                    </Button>
                    <Button
                        size="sm"
                        disabled={busy || nothing}
                        onClick={() => void run()}
                    >
                        {busy ? <Spinner /> : <Download />}
                        Export
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
