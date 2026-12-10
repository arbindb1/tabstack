import { Plus, SquareTerminal, Table2, X } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { cn } from '@/lib/utils';
import type { Tab } from './use-tabs';

export default function TabBar({
    tabs,
    activeId,
    disabled,
    onSelect,
    onClose,
    onNewSqlTab,
}: {
    tabs: Tab[];
    activeId: number | null;
    disabled: boolean;
    onSelect: (tabId: number) => void;
    onClose: (tabId: number) => void;
    onNewSqlTab: () => void;
}) {
    const activeRef = useRef<HTMLDivElement>(null);

    useEffect(() => {
        activeRef.current?.scrollIntoView({
            block: 'nearest',
            inline: 'nearest',
        });
    }, [activeId]);

    return (
        <div className="flex shrink-0 items-stretch border-b bg-muted/40">
            <div role="tablist" className="flex min-w-0 overflow-x-auto">
                {tabs.map((tab) => {
                    const active = tab.id === activeId;
                    const Icon = tab.type === 'table' ? Table2 : SquareTerminal;

                    return (
                        <div
                            key={tab.id}
                            ref={active ? activeRef : undefined}
                            className={cn(
                                'flex shrink-0 items-center border-r border-b-2 border-b-transparent pr-1 text-sm',
                                active
                                    ? 'border-b-primary bg-background'
                                    : 'text-muted-foreground hover:bg-accent',
                            )}
                        >
                            <button
                                type="button"
                                role="tab"
                                aria-selected={active}
                                title={tab.label}
                                onClick={() => onSelect(tab.id)}
                                className="flex items-center gap-1.5 py-2 pr-1 pl-3"
                            >
                                <Icon className="size-4 shrink-0" />
                                <span className="max-w-48 truncate">
                                    {tab.label}
                                </span>
                            </button>
                            <button
                                type="button"
                                aria-label={`Close ${tab.label}`}
                                onClick={() => onClose(tab.id)}
                                className="rounded p-0.5 hover:bg-muted-foreground/20"
                            >
                                <X className="size-3.5" />
                            </button>
                        </div>
                    );
                })}
            </div>
            <button
                type="button"
                aria-label="New SQL tab"
                title="New SQL tab"
                disabled={disabled}
                onClick={onNewSqlTab}
                className="shrink-0 px-3 py-2 text-muted-foreground hover:bg-accent disabled:opacity-50"
            >
                <Plus className="size-4" />
            </button>
        </div>
    );
}
