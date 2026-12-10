<?php

return [

    /*
     * Directories that SQLite connections may open files from (comma-separated).
     * Empty means any readable file is allowed.
     */
    'sqlite_allowed_dirs' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('TABSTACK_SQLITE_ALLOWED_DIRS', ''))
    ))),

    /*
     * Whether a saved connection may open TabStack's own SQLite database.
     */
    'allow_app_database' => (bool) env('TABSTACK_ALLOW_APP_DATABASE', false),

];
