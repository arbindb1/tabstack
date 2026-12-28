import { SquareTerminal, Table2 } from 'lucide-react';
import { useState } from 'react';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { cn } from '@/lib/utils';
import type { Tab } from './use-tabs';

type Props = {
    tabs: Tab[];
    tables: string[];
    onSelectTab: (tabId: number) => void;
    onSelectTable?: (table: string) => void;
};

export default function QuickOpen({
    open,
    onOpenChange,
    ...props
}: Props & { open: boolean; onOpenChange: (open: boolean) => void }) {
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                aria-describedby={undefined}
                className="dark top-[20%] translate-y-0 gap-2 border-ts-hairline bg-ts-toolbar p-3 text-ts-text sm:max-w-md"
            >
                <DialogTitle className="text-xs font-medium">
                    Jump to table or tab
                </DialogTitle>
                {/* Unmounts on close, so the search starts empty each time. */}
                <Results {...props} onDone={() => onOpenChange(false)} />
            </DialogContent>
        </Dialog>
    );
}

function Results({
    tabs,
    tables,
    onSelectTab,
    onSelectTable,
    onDone,
}: Props & { onDone: () => void }) {
    const [search, setSearch] = useState('');
    const [highlighted, setHighlighted] = useState(0);

    const openTables = new Set(
        tabs.filter((tab) => tab.type === 'table').map((tab) => tab.table_name),
    );
    const entries = [
        ...tabs.map((tab) => ({
            key: `tab-${tab.id}`,
            label: tab.label,
            kind: 'Open tab',
            Icon: tab.type === 'table' ? Table2 : SquareTerminal,
            run: () => onSelectTab(tab.id),
        })),
        ...(onSelectTable ? tables : [])
            .filter((name) => !openTables.has(name))
            .map((name) => ({
                key: `table-${name}`,
                label: name,
                kind: 'Table',
                Icon: Table2,
                run: () => onSelectTable?.(name),
            })),
    ].filter((entry) =>
        entry.label.toLowerCase().includes(search.trim().toLowerCase()),
    );
    const current = Math.min(highlighted, entries.length - 1);

    function choose(position: number) {
        const entry = entries[position];

        if (entry) {
            entry.run();
            onDone();
        }
    }

    return (
        <>
            <input
                autoFocus
                value={search}
                onChange={(event) => {
                    setSearch(event.target.value);
                    setHighlighted(0);
                }}
                onKeyDown={(event) => {
                    const step =
                        event.key === 'ArrowDown'
                            ? 1
                            : event.key === 'ArrowUp'
                              ? -1
                              : 0;

                    if (step !== 0 && entries.length > 0) {
                        event.preventDefault();
                        setHighlighted(
                            (current + step + entries.length) % entries.length,
                        );
                    } else if (event.key === 'Enter') {
                        event.preventDefault();
                        choose(current);
                    }
                }}
                role="combobox"
                aria-label="Table or tab name"
                aria-expanded
                aria-controls="quick-open-results"
                aria-activedescendant={entries[current]?.key}
                placeholder="Type a name..."
                className="h-7 w-full rounded border border-ts-control bg-ts-app px-2 font-mono text-xs outline-none placeholder:text-ts-text-null focus:border-ts-focus"
            />
            <div
                id="quick-open-results"
                role="listbox"
                className="ts-scroll max-h-64 overflow-auto"
            >
                {entries.map((entry, position) => (
                    <button
                        key={entry.key}
                        id={entry.key}
                        ref={(node) => {
                            if (position === current) {
                                node?.scrollIntoView({ block: 'nearest' });
                            }
                        }}
                        type="button"
                        role="option"
                        aria-selected={position === current}
                        tabIndex={-1}
                        onMouseMove={() => setHighlighted(position)}
                        onClick={() => choose(position)}
                        className={cn(
                            'flex w-full items-center gap-2 rounded px-2 py-1 text-left font-mono text-xs',
                            position === current && 'bg-ts-row-selected',
                        )}
                    >
                        <entry.Icon className="size-3.5 shrink-0 text-ts-text-muted" />
                        <span className="min-w-0 flex-1 truncate">
                            {entry.label}
                        </span>
                        <span className="shrink-0 font-sans text-ts-text-muted">
                            {entry.kind}
                        </span>
                    </button>
                ))}
            </div>
            {entries.length === 0 && (
                <p className="px-2 pb-1 text-xs text-ts-text-muted">
                    No matching table or tab.
                </p>
            )}
        </>
    );
}
