import type { KeyboardEvent, ReactNode } from 'react';
import { cn } from '@/lib/utils';

const MAX_TITLE_LENGTH = 1000;

type Row = Record<string, unknown>;

export function Cell({ value }: { value: unknown }) {
    const text =
        value === null || value === undefined
            ? null
            : typeof value === 'string'
              ? value
              : (JSON.stringify(value) ?? '');

    if (text === null || text === '') {
        return (
            <span className="text-ts-text-null select-none group-aria-selected:text-ts-on-selected/70">
                {text === null ? 'NULL' : 'EMPTY'}
            </span>
        );
    }

    return (
        <div
            className="max-w-xs truncate"
            title={text.slice(0, MAX_TITLE_LENGTH)}
        >
            {text}
        </div>
    );
}

export default function DataGrid({
    label,
    columns,
    rows,
    numericColumns,
    selectedRowIndex = null,
    onRowSelect,
    renderCell,
    onCellDoubleClick,
}: {
    /** Accessible name of the table. */
    label: string;
    columns: string[];
    rows: Row[];
    /** Right-aligned even when the driver returns their values as strings. */
    numericColumns?: Set<string>;
    selectedRowIndex?: number | null;
    onRowSelect?: (row: Row, rowIndex: number) => void;
    /** Replaces a cell's content; return undefined to keep the default. */
    renderCell?: (row: Row, column: string) => ReactNode;
    onCellDoubleClick?: (row: Row, column: string) => void;
}) {
    // One row is tabbable; the arrow keys move from there.
    const tabbableIndex = selectedRowIndex ?? 0;

    function onRowKeyDown(
        event: KeyboardEvent<HTMLTableRowElement>,
        rowIndex: number,
    ) {
        // Keys typed in a cell editor bubble up to the row.
        if (event.target !== event.currentTarget) {
            return;
        }

        const next =
            event.key === 'ArrowDown'
                ? rowIndex + 1
                : event.key === 'ArrowUp'
                  ? rowIndex - 1
                  : event.key === 'Enter' || event.key === ' '
                    ? rowIndex
                    : null;

        if (next === null || !rows[next]) {
            return;
        }

        event.preventDefault();
        onRowSelect?.(rows[next], next);

        const sibling = event.currentTarget.parentElement?.children[next];
        (sibling as HTMLElement | undefined)?.focus();
    }

    return (
        <table
            role={onRowSelect ? 'grid' : undefined}
            aria-label={label}
            className="w-max min-w-full border-separate border-spacing-0 text-left font-mono text-(length:--ts-code-size) leading-(--ts-code-line) text-ts-data tabular-nums"
        >
            <thead>
                <tr>
                    {columns.map((column) => (
                        <th
                            key={column}
                            scope="col"
                            className="sticky top-0 z-10 border-r border-b border-ts-gridline bg-ts-grid-header px-2 py-1 text-center font-medium whitespace-nowrap text-ts-text"
                        >
                            {column}
                        </th>
                    ))}
                </tr>
            </thead>
            <tbody>
                {rows.map((row, rowIndex) => {
                    const selected = rowIndex === selectedRowIndex;

                    return (
                        <tr
                            key={rowIndex}
                            aria-selected={onRowSelect ? selected : undefined}
                            tabIndex={
                                onRowSelect
                                    ? rowIndex === tabbableIndex
                                        ? 0
                                        : -1
                                    : undefined
                            }
                            onClick={() => onRowSelect?.(row, rowIndex)}
                            onKeyDown={
                                onRowSelect
                                    ? (event) => onRowKeyDown(event, rowIndex)
                                    : undefined
                            }
                            className={cn(
                                'group outline-none focus-visible:outline-1 focus-visible:-outline-offset-1 focus-visible:outline-ts-focus',
                                selected
                                    ? 'bg-ts-row-selected text-ts-on-selected focus-visible:outline-ts-on-selected'
                                    : 'even:bg-(--ts-stripe) hover:bg-ts-text/10',
                            )}
                        >
                            {columns.map((column) => (
                                <td
                                    key={column}
                                    className={cn(
                                        'h-(--ts-row-height) border-r border-b border-ts-gridline px-2 py-0.5 whitespace-nowrap',
                                        (typeof row[column] === 'number' ||
                                            numericColumns?.has(column)) &&
                                            'text-right [&>div]:ml-auto',
                                    )}
                                    onDoubleClick={() =>
                                        onCellDoubleClick?.(row, column)
                                    }
                                >
                                    {renderCell?.(row, column) ?? (
                                        <Cell value={row[column]} />
                                    )}
                                </td>
                            ))}
                        </tr>
                    );
                })}
            </tbody>
        </table>
    );
}
