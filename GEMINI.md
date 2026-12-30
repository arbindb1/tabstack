# TabStack: context for Gemini

Web-based TablePlus clone: save MySQL, PostgreSQL and SQLite connections, browse the schema, view and edit table rows in tabs, run SQL with an execution timer. Scope and phases: [PRD.md](PRD.md). Short project rules: [CLAUDE.md](CLAUDE.md).

## Stack

- Laravel 13, PHP 8.3, Fortify auth (with 2FA and passkeys)
- Inertia.js v3 + React 19 (TypeScript, React Compiler)
- Tailwind CSS 4, Radix UI, lucide-react, sonner
- Vite+ (`vp`), Wayfinder
- Pest 4, Pint, PHPStan (Larastan) level 7

## Commands

| Task                      | Command                                                                   |
| ------------------------- | ------------------------------------------------------------------------- |
| First setup               | `composer setup`                                                          |
| Dev (server, queue, Vite) | `composer dev`                                                            |
| Tests                     | `php artisan test`                                                        |
| PHP lint / check          | `composer lint` / `composer lint:check`                                   |
| PHPStan                   | `composer types:check -- --memory-limit=1G` (crashes at the default 128M) |
| JS/TS lint / fix          | `npm run check` / `npm run check:fix`                                     |
| TS types                  | `npm run types:check`                                                     |
| Build                     | `npm run build`                                                           |

The machine is Windows. PHP comes from Herd and is on the PowerShell path, not the Git Bash path.

## Core rules

- Never interpolate raw user input into SQL. Use bindings. Allowlist-validate user-supplied table and column names.
- Encrypt saved connection credentials with the `encrypted` cast. Never store or log plaintext credentials.
- The SQL editor runs the user's own SQL by design. It still goes through `QueryExecutionService` checks.
- Keep replies short, with no fluff.

## Where things are

| Path                                          | Contents                                                             |
| --------------------------------------------- | -------------------------------------------------------------------- |
| `app/Services/DynamicConnectionService.php`   | Opens runtime connections; redacts and sanitizes failures            |
| `app/Services/SchemaIntrospectionService.php` | Schema tree, table allowlist, primary keys                           |
| `app/Services/TableDataService.php`           | Paginated rows, single-cell update                                   |
| `app/Services/QueryExecutionService.php`      | One statement, destructive-query confirmation, timer                 |
| `app/Support/SqlitePathGuard.php`             | Limits which SQLite files can be opened                              |
| `app/Http/Controllers`                        | Connections, tabs, table data, SQL query, settings                   |
| `routes/connections.php`                      | All connection, tab, table and query routes                          |
| `resources/js/pages/connections`              | List, create, edit, workspace (`show.tsx`)                           |
| `resources/js/components/workspace`           | Tab bar, data grid, cell editor, SQL editor, `api.ts`, `use-tabs.ts` |
| `resources/js/components/schema-explorer.tsx` | Sidebar tree                                                         |
| `tests/Feature`                               | Pest feature tests                                                   |

## Data model (application database, SQLite by default)

- `database_connections`: `id, user_id, name, driver, host, port, database, username, password, timestamps`. `host` to `password` are encrypted.
- `tabs`: `id, database_connection_id, type (table|sql), label, table_name, sql_body, position, is_active, timestamps`
- The other tables (users, cache, jobs, passkeys) come from the Laravel starter kit.

## API

All routes need a signed-in, verified user. Another user's connection returns 403. No realtime events.

| Method and path                              | Behavior                                                                                                                  |
| -------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------- |
| resource `/connections`                      | Connection CRUD and workspace page                                                                                        |
| `POST /connections/test`                     | `{success, message}`; message is sanitized                                                                                |
| `GET /connections/{c}/schema`                | Tables and columns                                                                                                        |
| `GET, POST /connections/{c}/tabs`            | List or open tabs                                                                                                         |
| `PATCH, DELETE /connections/{c}/tabs/{tab}`  | Rename, edit SQL, reorder, activate, close                                                                                |
| `GET /connections/{c}/tables/{table}/rows`   | `page`, `per_page` (max 200); unknown table 404                                                                           |
| `PATCH /connections/{c}/tables/{table}/rows` | `primary_key`, `column`, `value` (nullable). No primary key, wrong keys or database error: 422. Unknown table or row: 404 |
| `POST /connections/{c}/query`                | `sql`, `confirmed`. Destructive and unconfirmed: 409 with `requires_confirmation`. Error: 422                             |

## Behavior worth knowing

- Destructive means DROP, TRUNCATE, ALTER, or DELETE/UPDATE without WHERE.
- UI: table click in the sidebar focuses or creates its tab; SQL saves 800 ms after the last edit; Ctrl/Cmd+Enter runs; double-click a non-key cell to edit.
- `UpdateTableCellRequest` validates the raw JSON body, so string trimming and empty-to-null do not change the stored value.

Environment variables (names only): `APP_KEY` (losing it makes saved credentials unreadable), `APP_URL` (an `https://` value forces HTTPS links), `DB_CONNECTION`, `DB_DATABASE`, `TABSTACK_SQLITE_ALLOWED_DIRS`, `TABSTACK_ALLOW_APP_DATABASE`.

## Current state (2026-12-28)

- Branch `main`. PRD phases 1 to 4 are implemented.
- `php artisan test`: 117 passed, 360 assertions. Lint, PHPStan and TS checks were not re-run on this date.

### Open items and known limitations

- `AppServiceProvider::configureDefaults()` is no longer called since commit `0f6ee2f`. Production therefore lacks the destructive-command block and the strong password rules, and `CarbonImmutable` is not set.
- `bootstrap/app.php` trusts all proxies (`trustProxies(at: '*')`). Only safe if the app is reachable through the proxy alone.
- The destructive check is a safety prompt, not a security boundary. It misses ATTACH, VACUUM INTO, CREATE OR REPLACE, REPLACE and `WHERE 1=1`. ATTACH also bypasses the SQLite path restriction.
- The schema tree can list tables from other schemas that then return 404.
- Query errors after a successful connect in table data and schema tree are not sanitized.
- MySQL and PostgreSQL have not been tested against a live server.
- The workspace UI has no automated tests and has not been exercised in a browser.
- The grid shows at most 1,000 query result rows; the server returns all of them.
- Ctrl/Cmd+W may close the browser tab instead of the workspace tab.

Out of scope: teams and permissions, SSH tunneling, ER diagrams.

Added 2026-12-30: export and import (`app/Services/Transfer`, `TransferController`, routes `connections/{c}/export/{sql,csv}` and `connections/{c}/import/{sql,csv}`) and appearance settings (`resources/js/lib/theme.ts`). See the project documentation for details.

## Working rules after changing files

These are the owner's standing rules. All three outputs are local only; never commit them.

1. **Project documentation:** update `docs/documentation/TabStack-Documentation.docx` in place, including a dated changelog entry.
2. **Deployment steps** (code, config or database changes): `docs/deployment/YYYY-MM-DD_<slug>-deployment.md` with sections Summary, Before, During (exact commands), After (checks and expected results), Rollback, Notes and open items.
3. **PDF change report:** `docs/change-reports/YYYY-MM-DD_<slug>.pdf` with title, date, branch, type, status, problem, root cause for bugs, one row per changed file, how to test, risks. Write HTML (A4), then print with headless Edge:
   `msedge.exe --headless=new --disable-gpu --no-pdf-header-footer --print-to-pdf="<out.pdf>" "file:///<in.html>"`

In all of them, say what was verified by running it and what is inferred. No secrets or personal data. Commit or push only when asked.

## Skills

The repo has no skills of its own. These files on this machine were written for Claude; read the one that fits the task and follow its guidance. Skip Claude-specific tool names. Root: `C:\Users\Arbin\.claude\`

Below, `<skills>` = `skills\synced\1c91dee3-b604-4cfe-82db-0b1a3f8b461f_f1ad590b-b6cc-4011-a729-b70d568132df` and `<plugins>` = `plugins\synced\1c91dee3-b604-4cfe-82db-0b1a3f8b461f_f1ad590b-b6cc-4011-a729-b70d568132df`.

| Task                               | File                                                                                  |
| ---------------------------------- | ------------------------------------------------------------------------------------- |
| New or reshaped UI                 | `<plugins>\2ca4e30e-2482-4c94-8644-6c26adf27391\skills\frontend-design\SKILL.md`      |
| Accessibility audit                | `<plugins>\afe29730-8d0c-470c-801a-a52a510c0510\skills\accessibility-review\SKILL.md` |
| Design feedback                    | `<plugins>\afe29730-8d0c-470c-801a-a52a510c0510\skills\design-critique\SKILL.md`      |
| Components and tokens              | `<plugins>\afe29730-8d0c-470c-801a-a52a510c0510\skills\design-system\SKILL.md`        |
| Button, error and empty-state text | `<plugins>\afe29730-8d0c-470c-801a-a52a510c0510\skills\ux-copy\SKILL.md`              |
| Word documents                     | `<skills>\docx\SKILL.md` (or `tools\docx-builder\build-doc.js`)                       |
| PDF files                          | `<skills>\pdf\SKILL.md`                                                               |
