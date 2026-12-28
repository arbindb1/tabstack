import { Plus, SquareTerminal, Table2, X } from 'lucide-react';
import { useEffect, useRef } from 'react';
import type { KeyboardEvent } from 'react';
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

    const hasActive = tabs.some((tab) => tab.id === activeId);

    // Arrow keys, Home and End move between tabs and select them.
    function onTabKeyDown(event: KeyboardEvent, index: number) {
        const next = {
            ArrowLeft: (index - 1 + tabs.length) % tabs.length,
            ArrowRight: (index + 1) % tabs.length,
            Home: 0,
            End: tabs.length - 1,
        }[event.key];

        if (
            next === undefined ||
            event.altKey ||
            event.ctrlKey ||
            event.metaKey
        ) {
            return;
        }

        event.preventDefault();
        onSelect(tabs[next].id);
        document.getElementById(`workspace-tab-${tabs[next].id}`)?.focus();
    }

    return (
        <div className="flex h-8 shrink-0 items-stretch border-b border-ts-hairline bg-ts-toolbar">
            <div
                role="tablist"
                aria-label="Open tabs"
                className="flex min-w-0 [scrollbar-width:none] overflow-x-auto"
            >
                {tabs.map((tab, index) => {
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
                                id={`workspace-tab-${tab.id}`}
                                // Only visited tabs have a panel to point to.
                                aria-controls={
                                    active
                                        ? `workspace-panel-${tab.id}`
                                        : undefined
                                }
                                tabIndex={
                                    active || (!hasActive && index === 0)
                                        ? 0
                                        : -1
                                }
                                onKeyDown={(event) =>
                                    onTabKeyDown(event, index)
                                }
                                aria-selected={active}
                                title={tab.label}
                                onClick={() => onSelect(tab.id)}
                                className={cn(
                                    'flex h-full items-center gap-1.5 pr-1 pl-2.5 outline-none focus-visible:ring-1 focus-visible:ring-inset',
                                    active
                                        ? 'focus-visible:ring-white'
                                        : 'focus-visible:ring-ts-focus',
                                )}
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
