/** RFC 4180 CSV of a query result; NULL becomes an empty field. */
export function toCsv(
    columns: string[],
    rows: Record<string, unknown>[],
): string {
    const field = (value: unknown) => {
        if (value === null || value === undefined) {
            return '';
        }

        const text = typeof value === 'string' ? value : JSON.stringify(value);

        return text === '' || /[",\r\n]/.test(text)
            ? `"${text.replaceAll('"', '""')}"`
            : text;
    };

    return [columns, ...rows.map((row) => columns.map((name) => row[name]))]
        .map((values) => values.map(field).join(','))
        .join('\r\n');
}
