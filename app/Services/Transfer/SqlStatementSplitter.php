<?php

namespace App\Services\Transfer;

/**
 * Splits a SQL script into statements, respecting quotes, comments, dollar
 * quotes, the MySQL client's DELIMITER and SQLite trigger bodies.
 */
class SqlStatementSplitter
{
    /**
     * @return list<array{sql: string, line: int}>
     */
    public function split(string $script, string $driver): array
    {
        $mysql = $driver === 'mysql';
        $pgsql = $driver === 'pgsql';
        $script = str_starts_with($script, "\xEF\xBB\xBF") ? substr($script, 3) : $script;
        $length = strlen($script);

        $statements = [];
        $delimiter = ';';
        $line = 1;
        $start = 0;
        // The statement's SQL syntax only: no literals or comments.
        $code = '';

        $finish = function (int $end) use (&$statements, &$start, &$code, &$line, $script): void {
            if (trim($code) !== '') {
                $sql = substr($script, $start, $end - $start);
                $statements[] = [
                    'sql' => $this->trimLeadingComments($sql),
                    'line' => $line + substr_count($sql, "\n", 0, strlen($sql) - strlen($this->trimLeadingComments($sql))),
                ];
            }

            $line += substr_count($script, "\n", $start, $end - $start);
            $code = '';
        };

        $i = 0;

        while ($i < $length) {
            $char = $script[$i];
            $next = $script[$i + 1] ?? '';

            if ($mysql && trim($code) === '' && ($char === 'D' || $char === 'd')
                && preg_match('/\GDELIMITER[ \t]+(\S+)[^\n]*\n?/i', $script, $match, 0, $i)) {
                $delimiter = $match[1];
                $i += strlen($match[0]);
                $line += substr_count($script, "\n", $start, $i - $start);
                $start = $i;
                $code = '';

                continue;
            }

            if (substr_compare($script, $delimiter, $i, strlen($delimiter)) === 0) {
                if ($driver === 'sqlite' && $this->insideTrigger($code)) {
                    $code .= ';';
                    $i++;

                    continue;
                }

                $finish($i);
                $i += strlen($delimiter);
                $start = $i;

                continue;
            }

            if (($char === '-' && $next === '-' && (! $mysql || ($script[$i + 2] ?? ' ') <= ' ')) || ($mysql && $char === '#')) {
                $i += strcspn($script, "\n", $i);
                $code .= ' ';
            } elseif ($char === '/' && $next === '*') {
                $end = strpos($script, '*/', $i + 2);
                $end = $end === false ? $length : $end + 2;
                // MySQL executes /*! ... */, so that counts as a statement.
                $code .= $mysql && preg_match('/\G\/\*M?!/', $script, $match, 0, $i) ? ' x ' : ' ';
                $i = $end;
            } elseif ($char === "'" || $char === '"' || $char === '`' || ($char === '[' && $driver === 'sqlite')) {
                $close = $char === '[' ? ']' : $char;
                $escapes = ($mysql && $char !== '`')
                    || ($pgsql && $char === "'" && $i > 0 && ($script[$i - 1] === 'E' || $script[$i - 1] === 'e'));
                $stop = $escapes ? $close.'\\' : $close;

                for ($i++; $i < $length; $i++) {
                    $i += strcspn($script, $stop, $i);

                    if ($i >= $length || $script[$i] === $close) {
                        break;
                    }

                    $i++;
                }

                $i++;
                $code .= ' ? ';
            } elseif ($pgsql && $char === '$' && preg_match('/\G\$(?:[A-Za-z_]\w*)?\$/', $script, $match, 0, $i)) {
                $end = strpos($script, $match[0], $i + strlen($match[0]));
                $i = $end === false ? $length : $end + strlen($match[0]);
                $code .= ' ? ';
            } elseif (ctype_alpha($char) || $char === '_') {
                $word = strspn($script, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_', $i);
                $code .= substr($script, $i, $word);
                $i += $word;
            } else {
                $code .= $char;
                $i++;
            }
        }

        $finish($length);

        return $statements;
    }

    /** Whether a ";" here belongs to the body of a CREATE TRIGGER. */
    private function insideTrigger(string $code): bool
    {
        if (preg_match('/^\s*CREATE\s+(TEMP\s+|TEMPORARY\s+)?TRIGGER\b/i', $code) !== 1) {
            return false;
        }

        // One END closes the body; every CASE has an END of its own.
        $ends = preg_match_all('/\bEND\b/i', $code);
        $cases = preg_match_all('/\bCASE\b/i', $code);

        return ! (preg_match('/\bEND\s*$/i', $code) === 1 && $ends === $cases + 1);
    }

    private function trimLeadingComments(string $sql): string
    {
        return trim((string) preg_replace('/^(\s+|--[^\n]*(\n|$)|#[^\n]*(\n|$)|\/\*(?!M?!).*?\*\/)+/s', '', $sql));
    }
}
