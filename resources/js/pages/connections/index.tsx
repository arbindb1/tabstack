import { Form, Head, Link, router } from '@inertiajs/react';
import { LogOut, Menu, Palette, Plus, Search, Settings } from 'lucide-react';
import { useState } from 'react';
import type { MouseEvent } from 'react';
import DatabaseConnectionController from '@/actions/App/Http/Controllers/DatabaseConnectionController';
import ThemeDialog from '@/components/theme/theme-dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { logout } from '@/routes';
import { create, edit, show } from '@/routes/connections';
import { edit as editProfile } from '@/routes/profile';

type Connection = {
    id: number;
    name: string;
    driver: string;
    host?: string | null;
    database: string;
    created_at: string;
};

const DRIVERS = [
    { key: 'mysql', label: 'MySQL', short: 'Ms', color: 'bg-ts-mysql' },
    { key: 'pgsql', label: 'PostgreSQL', short: 'Pg', color: 'bg-ts-pgsql' },
    { key: 'sqlite', label: 'SQLite', short: 'Sl', color: 'bg-ts-sqlite' },
];

function driverInfo(key: string) {
    return (
        DRIVERS.find((driver) => driver.key === key) ?? {
            key,
            label: key,
            short: key.slice(0, 2),
            color: 'bg-ts-control',
        }
    );
}

function DriverBadge({ driver }: { driver: string }) {
    const { short, color } = driverInfo(driver);

    return (
        <span
            aria-hidden="true"
            className={`flex size-8 shrink-0 items-center justify-center rounded-full text-xs font-semibold text-white ${color}`}
        >
            {short}
        </span>
    );
}

const actionClass =
    'rounded border border-ts-control bg-ts-toolbar px-2 py-0.5 text-xs text-ts-text outline-none hover:bg-ts-grid-header focus-visible:ring-2 focus-visible:ring-ts-focus disabled:opacity-50';

export default function ConnectionsIndex({
    connections,
}: {
    connections: Connection[];
}) {
    const [search, setSearch] = useState('');
    const [selectedId, setSelectedId] = useState<number | null>(null);
    const [themeOpen, setThemeOpen] = useState(false);

    const term = search.trim().toLowerCase();
    const matches = connections.filter((connection) =>
        [
            connection.name,
            connection.host,
            connection.database,
            driverInfo(connection.driver).label,
        ].some((value) => value?.toLowerCase().includes(term)),
    );

    // First mouse click selects the row; clicking the selected row opens it.
    // Keyboard activation (detail 0) and modified clicks keep link behaviour.
    const handleRowClick = (event: MouseEvent, id: number) => {
        const modified = event.ctrlKey || event.metaKey || event.shiftKey;

        if (event.detail > 0 && !modified && selectedId !== id) {
            event.preventDefault();
            setSelectedId(id);
        }
    };

    return (
        <>
            <Head title="Connections" />

            <div className="flex min-h-96 flex-1 [contain:size]">
                <aside className="hidden w-44 shrink-0 flex-col items-center justify-center gap-3 border-r border-ts-hairline bg-ts-sidebar px-3 text-center sm:flex">
                    <div aria-hidden="true" className="flex flex-col gap-1">
                        <span className="h-2 w-6 rounded-t bg-ts-focus" />
                        <span className="h-2 w-10 rounded-sm bg-ts-pill-active" />
                        <span className="h-2 w-10 rounded-sm bg-ts-row-selected" />
                    </div>
                    <div>
                        <h1 className="text-base font-semibold">TabStack</h1>
                        <p className="text-xs text-ts-text-muted">
                            Your databases, in the browser
                        </p>
                    </div>
                </aside>

                <section className="flex min-w-0 flex-1 flex-col bg-ts-workspace">
                    <div className="flex items-center gap-2 border-b border-ts-hairline bg-ts-toolbar p-2">
                        <DropdownMenu>
                            <DropdownMenuTrigger
                                aria-label="New connection"
                                title="New connection"
                                className="flex size-8 shrink-0 items-center justify-center rounded border border-ts-control outline-none hover:bg-ts-grid-header focus-visible:ring-2 focus-visible:ring-ts-focus"
                            >
                                <Plus className="size-4" />
                            </DropdownMenuTrigger>
                            <DropdownMenuContent
                                align="start"
                                className="min-w-44 border-ts-control bg-ts-card text-ts-text"
                            >
                                {DRIVERS.map((driver) => (
                                    <DropdownMenuItem
                                        key={driver.key}
                                        asChild
                                        className="cursor-pointer gap-2 focus:bg-ts-row-selected focus:text-ts-on-selected"
                                    >
                                        <Link
                                            href={create({
                                                query: { driver: driver.key },
                                            })}
                                        >
                                            <DriverBadge driver={driver.key} />
                                            {driver.label}
                                        </Link>
                                    </DropdownMenuItem>
                                ))}
                            </DropdownMenuContent>
                        </DropdownMenu>

                        <label className="relative flex-1">
                            <span className="sr-only">Search connections</span>
                            <Search className="pointer-events-none absolute top-1/2 left-2 size-4 -translate-y-1/2 text-ts-text-muted" />
                            <input
                                type="search"
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="Search for connection…"
                                className="h-8 w-full rounded border border-ts-control bg-ts-app pr-2 pl-8 text-sm outline-none placeholder:text-ts-text-muted focus:border-ts-focus focus:ring-1 focus:ring-ts-focus"
                            />
                        </label>

                        <DropdownMenu>
                            <DropdownMenuTrigger className="flex h-8 shrink-0 items-center gap-1.5 rounded px-2 text-sm text-ts-text-muted outline-none hover:bg-ts-grid-header hover:text-ts-text focus-visible:ring-2 focus-visible:ring-ts-focus">
                                <Menu className="size-4" />
                                Menu
                            </DropdownMenuTrigger>
                            <DropdownMenuContent
                                align="end"
                                className="min-w-40 border-ts-control bg-ts-card text-ts-text"
                            >
                                <DropdownMenuItem
                                    onSelect={() => setThemeOpen(true)}
                                    className="w-full cursor-pointer gap-2 focus:bg-ts-row-selected focus:text-ts-on-selected"
                                >
                                    <Palette />
                                    Appearance
                                </DropdownMenuItem>
                                <DropdownMenuItem
                                    asChild
                                    className="w-full cursor-pointer gap-2 focus:bg-ts-row-selected focus:text-ts-on-selected"
                                >
                                    <Link href={editProfile()}>
                                        <Settings />
                                        Settings
                                    </Link>
                                </DropdownMenuItem>
                                <DropdownMenuItem
                                    asChild
                                    className="w-full cursor-pointer gap-2 focus:bg-ts-row-selected focus:text-ts-on-selected"
                                >
                                    <Link
                                        href={logout()}
                                        as="button"
                                        onClick={() => router.flushAll()}
                                    >
                                        <LogOut />
                                        Log out
                                    </Link>
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </div>

                    {matches.length === 0 ? (
                        <p
                            role="status"
                            className="p-6 text-center text-sm text-ts-text-muted"
                        >
                            {connections.length === 0
                                ? 'No connections yet. Select + to add one.'
                                : 'No connections match your search.'}
                        </p>
                    ) : (
                        <ul className="ts-scroll min-h-0 flex-1 overflow-y-auto">
                            {matches.map((connection) => {
                                const selected = selectedId === connection.id;

                                return (
                                    <li
                                        key={connection.id}
                                        onFocus={() =>
                                            setSelectedId(connection.id)
                                        }
                                        className={`flex items-center gap-2 border-b border-ts-gridline pr-3 ${selected ? 'bg-ts-row-selected text-ts-on-selected' : 'hover:bg-ts-grid-header'}`}
                                    >
                                        <Link
                                            href={show(connection.id)}
                                            onClick={(e) =>
                                                handleRowClick(e, connection.id)
                                            }
                                            aria-current={selected || undefined}
                                            className={`flex min-w-0 flex-1 items-center gap-3 px-3 py-2 outline-none focus-visible:ring-2 focus-visible:ring-inset ${selected ? 'focus-visible:ring-ts-on-selected' : 'focus-visible:ring-ts-focus'}`}
                                        >
                                            <DriverBadge
                                                driver={connection.driver}
                                            />
                                            <span className="min-w-0">
                                                <span className="sr-only">
                                                    {
                                                        driverInfo(
                                                            connection.driver,
                                                        ).label
                                                    }{' '}
                                                    connection:{' '}
                                                </span>
                                                <span className="block truncate text-sm font-medium">
                                                    {connection.name}
                                                </span>
                                                <span
                                                    className={`block truncate font-mono text-xs ${selected ? '' : 'text-ts-text-muted'}`}
                                                >
                                                    {connection.host ||
                                                        driverInfo(
                                                            connection.driver,
                                                        ).label}{' '}
                                                    : {connection.database}
                                                </span>
                                            </span>
                                        </Link>

                                        <Link
                                            href={edit(connection.id)}
                                            aria-label={`Edit ${connection.name}`}
                                            className={actionClass}
                                        >
                                            Edit
                                        </Link>

                                        <Form
                                            {...DatabaseConnectionController.destroy.form(
                                                connection.id,
                                            )}
                                        >
                                            {({ processing }) => (
                                                <button
                                                    type="submit"
                                                    disabled={processing}
                                                    aria-label={`Delete ${connection.name}`}
                                                    className={`${actionClass} text-ts-danger`}
                                                >
                                                    Delete
                                                </button>
                                            )}
                                        </Form>
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                </section>
            </div>

            <ThemeDialog open={themeOpen} onOpenChange={setThemeOpen} />
        </>
    );
}
