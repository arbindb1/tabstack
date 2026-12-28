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
        <div className="flex h-8 shrink-0 items-stretch border-b border-ts-hairline bg-ts-toolbar">
            <div
                role="tablist"
                className="flex min-w-0 [scrollbar-width:none] overflow-x-auto"
            >
                {tabs.map((tab) => {
                    const active = tab.id === activeId;
                    const Icon = tab.type === 'table' ? Table2 : SquareTerminal;

                    return (
                        <div
                            key={tab.id}
                            ref={active ? activeRef : undefined}
                            className={cn(
                                'flex shrink-0 items-center border-r border-ts-hairline pr-1 text-xs',
                                active
                                    ? 'bg-ts-tab-active text-ts-text'
                                    : 'text-ts-text-muted hover:bg-ts-grid-header',
                            )}
                        >
                            <button
                                type="button"
                                role="tab"
                                aria-selected={active}
                                title={tab.label}
                                onClick={() => onSelect(tab.id)}
                                className="flex h-full items-center gap-1.5 pr-1 pl-2.5 outline-none focus-visible:ring-1 focus-visible:ring-ts-focus focus-visible:ring-inset"
                            >
                                <Icon className="size-3 shrink-0 opacity-60" />
                                <span className="max-w-48 truncate">
                                    {tab.label}
                                </span>
                            </button>
                            <button
                                type="button"
                                aria-label={`Close ${tab.label}`}
                                onClick={() => onClose(tab.id)}
                                className="rounded p-0.5 outline-none hover:bg-ts-control focus-visible:ring-1 focus-visible:ring-ts-focus"
                            >
                                <X className="size-3" />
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
                className="shrink-0 px-2.5 text-ts-text-muted outline-none hover:bg-ts-grid-header hover:text-ts-text focus-visible:ring-1 focus-visible:ring-ts-focus focus-visible:ring-inset disabled:opacity-50"
            >
                <Plus className="size-3.5" />
            </button>
        </div>
    );
}
