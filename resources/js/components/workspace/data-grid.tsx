import type { ReactNode } from 'react';
import { Badge } from '@/components/ui/badge';

const MAX_TITLE_LENGTH = 1000;

export function Cell({ value }: { value: unknown }) {
    if (value === null || value === undefined) {
        return (
            <Badge variant="secondary" className="text-muted-foreground">
                NULL
            </Badge>
        );
    }

    const text =
        typeof value === 'string' ? value : (JSON.stringify(value) ?? '');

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
    columns,
    rows,
    renderCell,
    onCellDoubleClick,
}: {
    columns: string[];
    rows: Record<string, unknown>[];
    /** Replaces a cell's content; return undefined to keep the default. */
    renderCell?: (row: Record<string, unknown>, column: string) => ReactNode;
    onCellDoubleClick?: (row: Record<string, unknown>, column: string) => void;
}) {
    return (
        <table className="w-max min-w-full border-separate border-spacing-0 text-left text-sm tabular-nums">
            <thead>
                <tr>
                    {columns.map((column) => (
                        <th
                            key={column}
                            scope="col"
                            className="sticky top-0 border-r border-b bg-muted px-3 py-1.5 font-medium whitespace-nowrap"
                        >
                            {column}
                        </th>
                    ))}
                </tr>
            </thead>
            <tbody>
                {rows.map((row, rowIndex) => (
                    <tr key={rowIndex} className="hover:bg-accent/50">
                        {columns.map((column) => (
                            <td
                                key={column}
                                className="border-r border-b px-3 py-1 whitespace-nowrap"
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
                ))}
            </tbody>
        </table>
    );
}
