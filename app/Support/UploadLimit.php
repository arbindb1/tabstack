<?php

namespace App\Support;

/**
 * Largest import file: the app's own cap, or PHP's when that is smaller.
 */
class UploadLimit
{
    private const MAX = 32 * 1024 * 1024;

    public static function bytes(): int
    {
        $limits = [self::MAX];

        foreach (['upload_max_filesize', 'post_max_size'] as $setting) {
            $value = ini_parse_quantity((string) ini_get($setting));

            if ($value > 0) {
                $limits[] = $value;
            }
        }

        return min($limits);
    }
}
