import { useState } from 'react';
import type { FormEvent } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import type { SavedQueryDraft } from './use-saved-queries';

const FIELD =
    'w-full rounded border border-ts-control bg-ts-app px-2 py-1 text-xs text-ts-text outline-none placeholder:text-ts-text-null focus:border-ts-focus';

export default function SaveQueryDialog({
    draft,
    onClose,
    onSave,
}: {
    draft: SavedQueryDraft | null;
    onClose: () => void;
    onSave: (draft: SavedQueryDraft) => Promise<string | null>;
}) {
    return (
        <Dialog
            open={draft !== null}
            onOpenChange={(open) => !open && onClose()}
        >
            <DialogContent className="border-ts-hairline bg-ts-toolbar text-ts-text">
                {draft && (
                    <SaveQueryForm
                        initial={draft}
                        onClose={onClose}
                        onSave={onSave}
                    />
                )}
            </DialogContent>
        </Dialog>
    );
}

function SaveQueryForm({
    initial,
    onClose,
    onSave,
}: {
    initial: SavedQueryDraft;
    onClose: () => void;
    onSave: (draft: SavedQueryDraft) => Promise<string | null>;
}) {
    const [draft, setDraft] = useState(initial);
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);

    async function submit(event: FormEvent) {
        event.preventDefault();
        setSaving(true);

        const failure = await onSave(draft);

        setSaving(false);

        if (failure) {
            setError(failure);
        } else {
            onClose();
        }
    }

    return (
        <form onSubmit={submit} className="flex min-w-0 flex-col gap-3">
            <DialogHeader>
                <DialogTitle className="text-sm">
                    {draft.id === undefined ? 'Save query' : 'Edit saved query'}
                </DialogTitle>
                <DialogDescription className="text-xs text-ts-text-muted">
                    Reuse it from the Queries sidebar, or type its name at the
                    start of a statement.
                </DialogDescription>
            </DialogHeader>

            <label className="flex flex-col gap-1 text-xs">
                Name
                <input
                    autoFocus
                    required
                    maxLength={100}
                    value={draft.name}
                    onChange={(event) =>
                        setDraft({ ...draft, name: event.target.value })
                    }
                    placeholder="Recent customers"
                    className={FIELD}
                />
            </label>

            <label className="flex flex-col gap-1 text-xs">
                Note (optional)
                <input
                    maxLength={1000}
                    value={draft.note}
                    onChange={(event) =>
                        setDraft({ ...draft, note: event.target.value })
                    }
                    placeholder="What it is for, or what to change before running"
                    className={FIELD}
                />
            </label>

            <label className="flex flex-col gap-1 text-xs">
                SQL
                <textarea
                    required
                    rows={6}
                    spellCheck={false}
                    value={draft.sql_body}
                    onChange={(event) =>
                        setDraft({ ...draft, sql_body: event.target.value })
                    }
                    className={`${FIELD} ts-scroll resize-y font-mono`}
                />
            </label>

            <label className="flex items-center gap-2 text-xs">
                <input
                    type="checkbox"
                    checked={draft.all_connections}
                    onChange={(event) =>
                        setDraft({
                            ...draft,
                            all_connections: event.target.checked,
                        })
                    }
                />
                Show on all my connections
            </label>

            {error && (
                <p role="alert" className="text-xs text-ts-danger">
                    {error}
                </p>
            )}

            <DialogFooter>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    className="focus-visible:ring-ts-focus"
                    onClick={onClose}
                >
                    Cancel
                </Button>
                <Button
                    type="submit"
                    size="sm"
                    disabled={saving}
                    className="bg-ts-pill-active text-ts-on-accent hover:bg-ts-row-selected focus-visible:ring-white"
                >
                    Save query
                </Button>
            </DialogFooter>
        </form>
    );
}
