export type Suggestion = {
    kind: 'table' | 'query';
    label: string;
    insert: string;
};

export type Completion = {
    /** Index in the SQL where the accepted suggestion starts replacing. */
    start: number;
    items: Suggestion[];
};

const MAX_SUGGESTIONS = 8;

// Typing one of these whole must not offer a saved query in its place.
const STATEMENT_STARTERS = new Set(
    'alter create delete desc describe drop explain insert select set show truncate update use with'.split(
        ' ',
    ),
);

// Words that are not suggested as tables, and are quoted if a table uses one.
const KEYWORDS = new Set(
    'add all alter and any as asc between by case check column create cross default delete desc describe distinct drop else end exists explain false foreign from full group having in index inner insert interval into is join key left like limit not null offset on or order outer primary references right select set show table then to truncate union unique update user using values view when where with'.split(
        ' ',
    ),
);

const AFTER_TABLE_KEYWORD =
    /\b(?:from|join|update|into|table|describe|desc|truncate)\s+$/i;

// `FROM a, b x, ` — another table is expected after the comma.
const AFTER_FROM_COMMA =
    /\bfrom\s+(?:[\w$`"]+(?:\s+(?:as\s+)?[\w$]+)?\s*,\s*)+$/i;

/** True when the end of `text` is inside a string literal or a comment. */
function inStringOrComment(text: string, driver: string): boolean {
    // MySQL reads "…" as a string; the others read it as an identifier.
    const stringQuotes = driver === 'mysql' ? `'"` : `'`;
    const tokens =
        driver === 'mysql'
            ? /'(?:\\.|[^'\\])*'?|"(?:\\.|[^"\\])*"?|`[^`]*`?|(?:--|#)[^\n]*\n?|\/\*[\s\S]*?(?:\*\/|$)/g
            : /'[^']*'?|"[^"]*"?|`[^`]*`?|--[^\n]*\n?|\/\*[\s\S]*?(?:\*\/|$)/g;

    for (const match of text.matchAll(tokens)) {
        const token = match[0];

        if (match.index + token.length < text.length) {
            continue;
        }

        if (stringQuotes.includes(token[0])) {
            return token.length === 1 || !token.endsWith(token[0]);
        }

        if (token.startsWith('/*')) {
            return !token.endsWith('*/');
        }

        return (
            (token.startsWith('--') || token.startsWith('#')) &&
            !token.endsWith('\n')
        );
    }

    return false;
}

/** The table name as it must be written in SQL for this driver. */
function identifier(name: string, driver: string, quote: boolean): string {
    const plain =
        /^[A-Za-z_][A-Za-z0-9_$]*$/.test(name) &&
        !KEYWORDS.has(name.toLowerCase()) &&
        // PostgreSQL folds unquoted names to lower case.
        !(driver === 'pgsql' && /[A-Z]/.test(name));

    if (plain && !quote) {
        return name;
    }

    const mark = driver === 'mysql' ? '`' : '"';

    return mark + name.replaceAll(mark, mark + mark) + mark;
}

/** 0 = name starts with the word, 1 = a later part of it does, -1 = neither. */
function rank(name: string, word: string): number {
    const lower = name.toLowerCase();

    if (lower.startsWith(word)) {
        return 0;
    }

    return lower.split(/[_\s-]+/).some((part) => part.startsWith(word))
        ? 1
        : -1;
}

function matching<T>(entries: T[], name: (entry: T) => string, word: string) {
    return entries
        .map((entry) => ({ entry, rank: rank(name(entry), word) }))
        .filter((match) => match.rank !== -1)
        .sort(
            (a, b) =>
                a.rank - b.rank || name(a.entry).localeCompare(name(b.entry)),
        )
        .map((match) => match.entry);
}

/**
 * What to suggest for the word ending at the caret. `manual` is Ctrl+Space,
 * which also lists everything when no word has been typed yet.
 */
export function complete({
    sql,
    caret,
    tables,
    queries,
    driver,
    manual = false,
}: {
    sql: string;
    caret: number;
    tables: string[];
    queries: { name: string; sql_body: string }[];
    driver: string;
    manual?: boolean;
}): Completion | null {
    // Never complete in the middle of a word.
    if (/^[\p{L}\p{N}_$]/u.test(sql.slice(caret))) {
        return null;
    }

    const before = sql.slice(0, caret);
    const typed = /[\p{L}\p{N}_$]*$/u.exec(before)?.[0] ?? '';
    const word = typed.toLowerCase();
    let start = caret - typed.length;

    const quote = driver === 'mysql' ? '`' : '"';
    const quoted = before[start - 1] === quote;

    if (quoted) {
        start -= 1;
    }

    const lead = before.slice(0, start);

    // After a dot comes a column, not a table.
    if (lead.endsWith('.') || inStringOrComment(lead, driver)) {
        return null;
    }

    const tableExpected =
        quoted || AFTER_TABLE_KEYWORD.test(lead) || AFTER_FROM_COMMA.test(lead);
    const atStatementStart = /(?:^|;)\s*$/.test(lead);

    let offerTables = true;
    let offerQueries = true;

    if (!manual) {
        const tooShort = word.length < (tableExpected ? 1 : 2);

        if (tooShort || /^\d/.test(word)) {
            return null;
        }

        // A finished name needs no popup, and Enter must give a new line.
        if (tables.some((table) => table.toLowerCase() === word)) {
            return null;
        }

        offerTables = tableExpected || !KEYWORDS.has(word);
        offerQueries = !STATEMENT_STARTERS.has(word);
    }

    const items: Suggestion[] = matching(
        offerTables ? tables : [],
        (table) => table,
        word,
    ).map((table) => ({
        kind: 'table',
        label: table,
        insert: identifier(table, driver, quoted),
    }));

    // A whole saved query only makes sense where a statement begins.
    if (offerQueries && atStatementStart && !quoted) {
        items.unshift(
            ...matching(queries, (query) => query.name, word).map(
                (query): Suggestion => ({
                    kind: 'query',
                    label: query.name,
                    insert: query.sql_body,
                }),
            ),
        );
    }

    return items.length === 0
        ? null
        : { start, items: items.slice(0, MAX_SUGGESTIONS) };
}
