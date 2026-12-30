<?php

namespace App\Services\Transfer;

use Generator;
use InvalidArgumentException;

/**
 * Reads CSV records. Unlike fgetcsv it reports whether a field was quoted, so
 * that an unquoted NULL marker and the quoted text stay different.
 */
class CsvReader
{
    /**
     * @return Generator<int, list<array{0: string, 1: bool}>> fields as [text, quoted], keyed by line number
     */
    public function records(string $content, string $delimiter): Generator
    {
        $length = strlen($content);
        $line = 1;
        $start = 1;
        $record = [];
        $i = str_starts_with($content, "\xEF\xBB\xBF") ? 3 : 0;

        while ($i < $length) {
            $quoted = $content[$i] === '"';
            $text = '';

            if ($quoted) {
                $i++;

                while (true) {
                    $end = strpos($content, '"', $i);

                    if ($end === false) {
                        throw new InvalidArgumentException("Line {$start}: a quoted field is never closed.");
                    }

                    $part = substr($content, $i, $end - $i);
                    $line += substr_count($part, "\n");
                    $text .= $part;
                    $i = $end + 1;

                    if (($content[$i] ?? '') !== '"') {
                        break;
                    }

                    $text .= '"';
                    $i++;
                }
            }

            $plain = strcspn($content, $delimiter."\r\n", $i);
            $text .= substr($content, $i, $plain);
            $i += $plain;
            $record[] = [$text, $quoted];

            $next = $content[$i] ?? '';

            if ($next === $delimiter) {
                $i++;

                // A trailing delimiter means one more, empty, field.
                if ($i < $length) {
                    continue;
                }

                $record[] = ['', false];
            } elseif ($next !== '') {
                $i += $next === "\r" && ($content[$i + 1] ?? '') === "\n" ? 2 : 1;
                $line++;
            }

            // Blank lines are not rows.
            if ($record !== [['', false]]) {
                yield $start => $record;
            }

            $record = [];
            $start = $line;
        }

        if ($record !== []) {
            yield $start => $record;
        }
    }

    /** The candidate that appears most often in the first line, outside quotes. */
    public function detectDelimiter(string $content): string
    {
        $first = (string) preg_replace('/"[^"]*"/', '', substr($content, 0, 8192));
        $first = (string) strtok($first, "\r\n");
        $counts = [];

        foreach (CsvExportService::DELIMITERS as $name => $delimiter) {
            $counts[$name] = substr_count($first, $delimiter);
        }

        arsort($counts);

        return (string) array_key_first($counts);
    }
}
