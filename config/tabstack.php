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

    /*
     * Seconds a statement from the SQL editor may run before the server is
     * asked to stop it; 0 means no limit. MySQL applies it to SELECT only,
     * and SQLite has no such limit.
     */
    'query_timeout' => (int) env('TABSTACK_QUERY_TIMEOUT', 60),

    /*
     * How exports and imports run:
     *   after_response  in the web process, once the response has been sent
     *   queue           on the queue; needs a worker (php artisan queue:work)
     *                   whose timeout and retry_after exceed the longest transfer
     *   sync            inside the request
     */
    'transfer_dispatch' => env('TABSTACK_TRANSFER_DISPATCH', 'after_response'),

];
