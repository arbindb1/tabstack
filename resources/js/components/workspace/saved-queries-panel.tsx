import { Pencil, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import type { SavedQuery } from './use-saved-queries';

const ICON_BUTTON =
    'flex size-5 items-center justify-center rounded text-ts-text-muted outline-none hover:bg-ts-control hover:text-ts-text focus-visible:ring-1 focus-visible:ring-ts-focus';

export default function SavedQueriesPanel({
    queries,
    error,
    onUse,
    onEdit,
    onDelete,
}: {
    queries: SavedQuery[];
    error: string | null;
    onUse?: (query: SavedQuery) => void;
    onEdit: (query: SavedQuery) => void;
    onDelete: (id: number) => void;
}) {
    const [search, setSearch] = useState('');
    const [deleting, setDeleting] = useState<SavedQuery | null>(null);

    const needle = search.trim().toLowerCase();
    const matches = queries.filter((query) =>
        [query.name, query.note, query.sql_body].some((text) =>
            text?.toLowerCase().includes(needle),
        ),
    );

    return (
        <div className="flex min-h-0 flex-1 flex-col">
            <div className="shrink-0 p-2">
                <input
                    type="search"
                    value={search}
                    onChange={(event) => setSearch(event.target.value)}
                    placeholder="Search saved queries…"
                    aria-label="Search saved queries"
                    className="h-6 w-full rounded border border-ts-control bg-ts-app px-2 text-xs text-ts-text outline-none placeholder:text-ts-text-null focus:border-ts-focus"
                />
            </div>

            <div className="ts-scroll min-h-0 flex-1 overflow-auto px-1 pb-2">
                {error ? (
                    <p
                        role="status"
                        className="px-2 py-1 text-xs text-ts-danger"
                    >
                        {error}
                    </p>
                ) : matches.length === 0 ? (
                    <p
                        role="status"
                        className="px-2 py-1 text-xs text-ts-text-muted"
                    >
                        {queries.length === 0
                            ? 'No saved queries yet. Write one in an SQL tab, then press Save or Ctrl/⌘ + S.'
                            : 'No saved queries match your search.'}
                    </p>
                ) : (
                    <ul>
                        {matches.map((query) => (
                            <li
                                key={query.id}
                                className="group flex items-start gap-1 rounded hover:bg-ts-grid-header"
                            >
                                <button
                                    type="button"
                                    disabled={!onUse}
                                    onClick={() => onUse?.(query)}
                                    title={query.sql_body}
                                    className="min-w-0 flex-1 rounded px-2 py-1 text-left outline-none focus-visible:ring-1 focus-visible:ring-ts-focus"
                                >
                                    <span className="block truncate text-xs">
                                        {query.name}
                                    </span>
                                    <span className="block truncate font-mono text-[10px] text-ts-text-muted">
                                        {query.note ?? query.sql_body}
                                    </span>
                                </button>
                                <div className="flex shrink-0 gap-0.5 py-1 pr-1 opacity-0 group-focus-within:opacity-100 group-hover:opacity-100">
                                    <button
                                        type="button"
                                        aria-label={`Edit ${query.name}`}
                                        title="Edit"
                                        onClick={() => onEdit(query)}
                                        className={ICON_BUTTON}
                                    >
                                        <Pencil className="size-3" />
                                    </button>
                                    <button
                                        type="button"
                                        aria-label={`Delete ${query.name}`}
                                        title="Delete"
                                        onClick={() => setDeleting(query)}
                                        className={ICON_BUTTON}
                                    >
                                        <Trash2 className="size-3" />
                                    </button>
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
            </div>

            <Dialog
                open={deleting !== null}
                onOpenChange={(open) => !open && setDeleting(null)}
            >
                <DialogContent className="border-ts-hairline bg-ts-toolbar text-ts-text">
                    <DialogHeader>
                        <DialogTitle className="text-sm">
                            Delete saved query?
                        </DialogTitle>
                        <DialogDescription className="text-xs text-ts-text-muted">
                            “{deleting?.name}” will be removed. This cannot be
                            undone.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button
                            variant="outline"
                            size="sm"
                            className="focus-visible:ring-ts-focus"
                            onClick={() => setDeleting(null)}
                        >
                            Cancel
                        </Button>
                        <Button
                            variant="destructive"
                            size="sm"
                            className="focus-visible:ring-white"
                            onClick={() => {
                                if (deleting) {
                                    onDelete(deleting.id);
                                }

                                setDeleting(null);
                            }}
                        >
                            Delete query
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
