<?php

namespace App\Support;

/**
 * Makes values read from a database safe to send as JSON.
 */
class ResultValue
{
    /** Bytes of a binary value that are shown, as hexadecimal. */
    private const MAX_BINARY_BYTES = 2048;

    /**
     * Binary data and text in another encoding cannot be JSON; they become
     * "0x…" hexadecimal, like in the CSV export.
     */
    public static function normalize(mixed $value): mixed
    {
        if (is_resource($value)) {
            $value = (string) stream_get_contents($value);
        }

        if (! is_string($value) || mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        return '0x'.bin2hex(substr($value, 0, self::MAX_BINARY_BYTES))
            .(strlen($value) > self::MAX_BINARY_BYTES ? '…' : '');
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @return array<array-key, mixed>
     */
    public static function row(array $row): array
    {
        return array_map(self::normalize(...), $row);
    }
}
