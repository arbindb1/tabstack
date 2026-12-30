import { CheckField, CONTROL, SelectField } from './fields';

export type TableColumns = { name: string; columns: { name: string }[] };

export type Preview = {
    delimiter: string;
    columns: { name: string; type: string }[];
    rows: string[][];
    total: number;
};

/** What one CSV column is loaded into; an empty name skips it. */
type Target = { name: string; type: string };

export type CsvOptions = {
    create: boolean;
    table: string;
    newTable: string;
    ifExists: 'fail' | 'replace';
    addId: boolean;
    delimiter: string;
    header: boolean;
    encoding: string;
    nullAs: string;
    mode: string;
    emptyTable: boolean;
    /** null until the user changes a column; then the defaults are not used. */
    targets: Target[] | null;
};

export function initialCsvOptions(
    initialTable: string | null,
    tables: TableColumns[],
): CsvOptions {
    return {
        create: tables.length === 0,
        table: initialTable ?? tables[0]?.name ?? '',
        newTable: '',
        ifExists: 'fail',
        addId: true,
        delimiter: '',
        header: true,
        encoding: 'utf-8',
        nullAs: 'empty',
        mode: 'insert',
        emptyTable: false,
        targets: null,
    };
}

/** A valid identifier made from a CSV header. */
function cleanName(name: string, index: number): string {
    const clean = name
        .trim()
        .replace(/\W+/g, '_')
        .replace(/^(?=\d)/, 'c_')
        .slice(0, 63);

    return clean || `column_${index + 1}`;
}

/** Match by name for an existing table, keep every column for a new one. */
function targetsFor(
    options: CsvOptions,
    preview: Preview,
    tables: TableColumns[],
): Target[] {
    if (options.targets) {
        return options.targets;
    }

    if (options.create) {
        return preview.columns.map((column, i) => ({
            name: cleanName(column.name, i),
            type: column.type,
        }));
    }

    const known =
        tables.find((table) => table.name === options.table)?.columns ?? [];

    return preview.columns.map((column, i) => ({
        name:
            (options.header
                ? known.find(
                      (other) =>
                          other.name.toLowerCase() ===
                          column.name.trim().toLowerCase(),
                  )?.name
                : known[i]?.name) ?? '',
        type: column.type,
    }));
}

export function toFields(
    options: CsvOptions,
    preview: Preview,
    tables: TableColumns[],
) {
    return {
        table: options.create ? options.newTable : options.table,
        create: options.create,
        if_exists: options.ifExists,
        add_id: options.addId,
        columns: targetsFor(options, preview, tables)
            .map((target, index) => ({ index, ...target }))
            .filter((column) => column.name !== ''),
        delimiter: options.delimiter || preview.delimiter,
        header: options.header,
        encoding: options.encoding,
        null_as: options.nullAs,
        mode: options.mode,
        empty_table: !options.create && options.emptyTable,
    };
}

export default function CsvImportForm({
    driver,
    tables,
    preview,
    options,
    onChange,
    onReparse,
}: {
    driver: string;
    tables: TableColumns[];
    preview: Preview;
    options: CsvOptions;
    onChange: (change: Partial<CsvOptions>) => void;
    /** For settings that change how the file is read. */
    onReparse: (change: Partial<CsvOptions>) => void;
}) {
    const targets = targetsFor(options, preview, tables);
    const known =
        tables.find((table) => table.name === options.table)?.columns ?? [];

    const setTarget = (index: number, change: Partial<Target>) =>
        onChange({
            targets: targets.map((target, i) =>
                i === index ? { ...target, ...change } : target,
            ),
        });

    return (
        <div className="space-y-3 text-xs">
            <div className="grid grid-cols-3 gap-2">
                <SelectField
                    label="Delimiter"
                    value={options.delimiter || preview.delimiter}
                    onChange={(delimiter) => onReparse({ delimiter })}
                    options={[
                        ['comma', 'Comma ,'],
                        ['semicolon', 'Semicolon ;'],
                        ['tab', 'Tab'],
                        ['pipe', 'Pipe |'],
                    ]}
                />
                <SelectField
                    label="Encoding"
                    value={options.encoding}
                    onChange={(encoding) => onReparse({ encoding })}
                    options={[
                        ['utf-8', 'UTF-8'],
                        ['windows-1252', 'Windows-1252'],
                    ]}
                />
                <SelectField
                    label="Read as NULL"
                    value={options.nullAs}
                    onChange={(nullAs) => onChange({ nullAs })}
                    options={[
                        ['empty', 'Empty field'],
                        ['null', 'NULL'],
                        ['backslash_n', '\\N'],
                        ['never', 'Nothing'],
                    ]}
                />
                <CheckField
                    label="First row has column names"
                    checked={options.header}
                    onChange={(header) => onReparse({ header })}
                />
                <SelectField
                    label="Import into"
                    value={options.create ? 'new' : 'existing'}
                    onChange={(value) =>
                        onChange({ create: value === 'new', targets: null })
                    }
                    options={[
                        ...(tables.length
                            ? [['existing', 'Existing table']]
                            : []),
                        ['new', 'New table'],
                    ]}
                />
                {options.create ? (
                    <label className="block min-w-0">
                        <span className="mb-1 block text-ts-text-muted">
                            New table name
                        </span>
                        <input
                            value={options.newTable}
                            onChange={(event) =>
                                onChange({ newTable: event.target.value })
                            }
                            className={CONTROL}
                        />
                    </label>
                ) : (
                    <SelectField
                        label="Table"
                        value={options.table}
                        onChange={(table) => onChange({ table, targets: null })}
                        options={tables.map(({ name }) => [name, name])}
                    />
                )}
            </div>

            {options.create ? (
                <div className="grid grid-cols-2 gap-2">
                    <CheckField
                        label="Drop and recreate if it exists"
                        hint={
                            driver === 'mysql'
                                ? 'On MySQL the old table is not restored if the import fails'
                                : 'Deletes the old table and its rows'
                        }
                        checked={options.ifExists === 'replace'}
                        onChange={(replace) =>
                            onChange({
                                ifExists: replace ? 'replace' : 'fail',
                            })
                        }
                    />
                    <CheckField
                        label="Add an id primary key"
                        hint="Needed to edit rows later"
                        checked={options.addId}
                        onChange={(addId) => onChange({ addId })}
                    />
                </div>
            ) : (
                <div className="grid grid-cols-2 gap-2">
                    <SelectField
                        label="Rows that already exist"
                        value={options.mode}
                        onChange={(mode) => onChange({ mode })}
                        options={[
                            ['insert', 'Fail the import'],
                            ['skip', 'Skip them'],
                            ['update', 'Update them (by primary key)'],
                        ]}
                    />
                    <CheckField
                        label="Delete all rows first"
                        checked={options.emptyTable}
                        onChange={(emptyTable) => onChange({ emptyTable })}
                    />
                </div>
            )}

            <div>
                <p className="mb-1 text-ts-text-muted">
                    {preview.total.toLocaleString()} rows. First{' '}
                    {preview.rows.length} shown.
                </p>
                <div className="ts-scroll max-h-56 overflow-auto rounded border border-ts-control bg-ts-app">
                    <table className="w-max min-w-full font-mono">
                        <thead>
                            <tr className="align-top">
                                {preview.columns.map((column, i) => (
                                    <th
                                        key={i}
                                        scope="col"
                                        className="min-w-32 border-r border-b border-ts-gridline bg-ts-grid-header p-1 text-left font-normal"
                                    >
                                        <span className="mb-1 block max-w-48 truncate font-semibold">
                                            {column.name}
                                        </span>
                                        {options.create ? (
                                            <span className="flex gap-1">
                                                <input
                                                    aria-label={`Column name for ${column.name}`}
                                                    placeholder="skip"
                                                    value={targets[i].name}
                                                    onChange={(event) =>
                                                        setTarget(i, {
                                                            name: event.target
                                                                .value,
                                                        })
                                                    }
                                                    className={CONTROL}
                                                />
                                                <select
                                                    aria-label={`Type of ${column.name}`}
                                                    value={targets[i].type}
                                                    onChange={(event) =>
                                                        setTarget(i, {
                                                            type: event.target
                                                                .value,
                                                        })
                                                    }
                                                    className={CONTROL}
                                                >
                                                    <option value="text">
                                                        Text
                                                    </option>
                                                    <option value="integer">
                                                        Integer
                                                    </option>
                                                    <option value="decimal">
                                                        Decimal
                                                    </option>
                                                </select>
                                            </span>
                                        ) : (
                                            <select
                                                aria-label={`Table column for ${column.name}`}
                                                value={targets[i].name}
                                                onChange={(event) =>
                                                    setTarget(i, {
                                                        name: event.target
                                                            .value,
                                                    })
                                                }
                                                className={CONTROL}
                                            >
                                                <option value="">(skip)</option>
                                                {known.map(({ name }) => (
                                                    <option
                                                        key={name}
                                                        value={name}
                                                    >
                                                        {name}
                                                    </option>
                                                ))}
                                            </select>
                                        )}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {preview.rows.map((row, rowIndex) => (
                                <tr key={rowIndex}>
                                    {preview.columns.map((_, i) => (
                                        <td
                                            key={i}
                                            className="max-w-48 truncate border-r border-b border-ts-gridline px-1.5 py-0.5"
                                        >
                                            {row[i]}
                                        </td>
                                    ))}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    );
}
