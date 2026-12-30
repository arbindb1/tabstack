import { Bookmark, Table2 } from 'lucide-react';
import { useId, useRef, useState } from 'react';
import type { KeyboardEvent } from 'react';
import { cn } from '@/lib/utils';
import { complete } from './sql-completion';
import type { Completion } from './sql-completion';
import type { SavedQuery } from './use-saved-queries';

const PADDING = 8;
const LIST_WIDTH = 256;
const OPTION_HEIGHT = 24;

type Popup = Completion & { index: number; left: number; top: number };

/** Screen position just under the caret. Lines never wrap, so this is exact. */
function caretPosition(textarea: HTMLTextAreaElement, rows: number) {
    const before = textarea.value.slice(0, textarea.selectionStart);
    const lines = before.split('\n');
    const context = document.createElement('canvas').getContext('2d');
    const style = getComputedStyle(textarea);
    // Both follow the chosen text size.
    const lineHeight = parseFloat(style.lineHeight) || 20;
    const padding = parseFloat(style.paddingTop) || PADDING;
    let width = 0;

    if (context) {
        context.font = `${style.fontSize} ${style.fontFamily}`;
        // Tabs are drawn eight characters wide.
        width = context.measureText(
            lines[lines.length - 1].replaceAll('\t', ' '.repeat(8)),
        ).width;
    }

    const box = textarea.getBoundingClientRect();
    const left = box.left + padding + width - textarea.scrollLeft;
    const top =
        box.top + padding + lines.length * lineHeight - textarea.scrollTop;
    const height = rows * OPTION_HEIGHT + PADDING;

    return {
        left: Math.max(
            PADDING,
            Math.min(left, window.innerWidth - LIST_WIDTH - PADDING),
        ),
        // Flip above the line when there is no room below it.
        top:
            top + height > window.innerHeight ? top - lineHeight - height : top,
    };
}

export default function SqlTextarea({
    value,
    onChange,
    onCaretChange,
    onScrollTop,
    tables,
    queries,
    driver,
    onQueryUsed,
    textareaRef,
}: {
    value: string;
    onChange: (sql: string) => void;
    onCaretChange: (caret: number) => void;
    onScrollTop: (scrollTop: number) => void;
    tables: string[];
    queries: SavedQuery[];
    driver: string;
    onQueryUsed: (query: SavedQuery) => void;
    textareaRef: React.RefObject<HTMLTextAreaElement | null>;
}) {
    const [popup, setPopup] = useState<Popup | null>(null);
    const listId = useId();
    // Accepting inserts text, which must not open the popup again.
    const accepting = useRef(false);

    function suggest(textarea: HTMLTextAreaElement, manual = false) {
        const caret = textarea.selectionStart;
        const completion =
            caret === textarea.selectionEnd
                ? complete({
                      sql: textarea.value,
                      caret,
                      tables,
                      queries,
                      driver,
                      manual,
                  })
                : null;

        setPopup(
            completion && {
                ...completion,
                index: 0,
                ...caretPosition(textarea, completion.items.length),
            },
        );
    }

    function accept(index: number) {
        const textarea = textareaRef.current;
        const item = popup?.items[index];

        if (!textarea || !popup || !item) {
            return;
        }

        setPopup(null);
        textarea.focus();
        textarea.setSelectionRange(popup.start, textarea.selectionEnd);

        // execCommand keeps the browser's undo history; setting state does not.
        accepting.current = true;

        if (!document.execCommand('insertText', false, item.insert)) {
            textarea.setRangeText(
                item.insert,
                textarea.selectionStart,
                textarea.selectionEnd,
                'end',
            );
            onChange(textarea.value);
        }

        accepting.current = false;
        onCaretChange(textarea.selectionStart);

        if (item.kind === 'query') {
            const used = queries.find((query) => query.name === item.label);

            if (used) {
                onQueryUsed(used);
            }
        }
    }

    function onKeyDown(event: KeyboardEvent<HTMLTextAreaElement>) {
        const modified = event.ctrlKey || event.metaKey || event.altKey;

        if (event.code === 'Space' && event.ctrlKey) {
            event.preventDefault();
            suggest(event.currentTarget, true);

            return;
        }

        if (!popup || event.nativeEvent.isComposing) {
            return;
        }

        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            const step = event.key === 'ArrowDown' ? 1 : -1;

            event.preventDefault();
            setPopup({
                ...popup,
                index:
                    (popup.index + step + popup.items.length) %
                    popup.items.length,
            });
        } else if (
            (event.key === 'Enter' || event.key === 'Tab') &&
            !modified &&
            !event.shiftKey
        ) {
            event.preventDefault();
            accept(popup.index);
        } else if (event.key === 'Escape') {
            event.preventDefault();
            setPopup(null);
        } else if (
            ['ArrowLeft', 'ArrowRight', 'Home', 'End', 'Enter'].includes(
                event.key,
            )
        ) {
            setPopup(null);
        }
    }

    return (
        <>
            <textarea
                ref={textareaRef}
                value={value}
                onChange={(event) => {
                    onChange(event.target.value);

                    if (!accepting.current) {
                        suggest(event.target);
                    }
                }}
                onKeyDown={onKeyDown}
                onSelect={(event) =>
                    onCaretChange(event.currentTarget.selectionStart)
                }
                onScroll={(event) => {
                    setPopup(null);
                    onScrollTop(event.currentTarget.scrollTop);
                }}
                onMouseDown={() => setPopup(null)}
                onBlur={() => setPopup(null)}
                aria-label="SQL query"
                aria-autocomplete="list"
                aria-controls={popup ? listId : undefined}
                aria-activedescendant={
                    popup ? `${listId}-${popup.index}` : undefined
                }
                placeholder="SELECT * FROM …"
                spellCheck={false}
                // Wrapped lines would drift away from their numbers.
                wrap="off"
                className="ts-scroll min-w-0 flex-1 resize-none bg-transparent p-2 text-ts-code outline-none placeholder:text-ts-text-null focus-visible:ring-1 focus-visible:ring-ts-focus focus-visible:ring-inset"
            />

            {popup && (
                <ul
                    id={listId}
                    role="listbox"
                    aria-label="Suggestions"
                    style={{
                        left: popup.left,
                        top: popup.top,
                        width: LIST_WIDTH,
                    }}
                    className="fixed z-50 rounded border border-ts-control bg-ts-toolbar p-1 font-mono text-xs text-ts-text shadow-lg"
                >
                    {popup.items.map((item, index) => (
                        <li
                            key={`${item.kind}-${index}-${item.label}`}
                            id={`${listId}-${index}`}
                            role="option"
                            aria-selected={index === popup.index}
                            // Keep focus in the textarea.
                            onMouseDown={(event) => {
                                event.preventDefault();
                                accept(index);
                            }}
                            className={cn(
                                'flex h-6 cursor-pointer items-center gap-1.5 rounded px-1.5',
                                index === popup.index
                                    ? 'bg-ts-row-selected text-ts-on-selected'
                                    : 'hover:bg-ts-grid-header',
                            )}
                        >
                            {item.kind === 'table' ? (
                                <Table2 className="size-3 shrink-0 opacity-60" />
                            ) : (
                                <Bookmark className="size-3 shrink-0 opacity-60" />
                            )}
                            <span className="truncate">{item.label}</span>
                            <span className="ml-auto shrink-0 text-[10px] opacity-70">
                                {item.kind === 'table' ? 'table' : 'saved'}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </>
    );
}
