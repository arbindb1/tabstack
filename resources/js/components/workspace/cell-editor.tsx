import { useState } from 'react';
import { cn } from '@/lib/utils';

export default function CellEditor({
    column,
    initialValue,
    onCommit,
    onCancel,
}: {
    column: string;
    initialValue: unknown;
    onCommit: (value: string | null) => void;
    onCancel: () => void;
}) {
    const wasNull = initialValue === null || initialValue === undefined;
    const initialText = wasNull
        ? ''
        : typeof initialValue === 'string'
          ? initialValue
          : (JSON.stringify(initialValue) ?? '');

    const [text, setText] = useState(initialText);
    const [isNull, setIsNull] = useState(wasNull);

    function commit() {
        if (isNull === wasNull && (isNull || text === initialText)) {
            onCancel();
        } else {
            onCommit(isNull ? null : text);
        }
    }

    return (
        <div
            className="flex items-start gap-1"
            onKeyDown={(event) => {
                if (event.key === 'Escape') {
                    event.preventDefault();
                    onCancel();
                }
            }}
            onBlur={(event) => {
                // Focus stays put when only the window loses it.
                if (
                    !event.currentTarget.contains(event.relatedTarget) &&
                    !event.currentTarget.contains(document.activeElement)
                ) {
                    onCancel();
                }
            }}
        >
            <textarea
                autoFocus
                rows={text.includes('\n') ? 4 : 1}
                value={isNull ? '' : text}
                placeholder={isNull ? 'NULL' : ''}
                aria-label={`Edit ${column}`}
                onFocus={(event) => event.currentTarget.select()}
                onChange={(event) => {
                    setText(event.target.value);
                    setIsNull(false);
                }}
                onKeyDown={(event) => {
                    // Shift+Enter inserts a line break.
                    if (
                        event.key === 'Enter' &&
                        !event.shiftKey &&
                        !event.nativeEvent.isComposing
                    ) {
                        event.preventDefault();
                        commit();
                    }
                }}
                className="ts-scroll w-64 resize rounded-sm border border-ts-focus bg-ts-app px-1 text-left font-mono text-xs leading-4 text-ts-text ring-1 ring-ts-focus outline-none placeholder:text-ts-text-null"
            />
            <button
                type="button"
                aria-pressed={isNull}
                title="Set to NULL"
                // Keeps the textarea focused, so Enter still commits.
                onMouseDown={(event) => event.preventDefault()}
                onClick={() => setIsNull(!isNull)}
                className={cn(
                    'rounded-sm border px-1 text-[10px] leading-4 font-semibold outline-none focus-visible:ring-1 focus-visible:ring-ts-focus',
                    isNull
                        ? 'border-ts-focus bg-ts-pill-active text-ts-on-accent'
                        : 'border-ts-control bg-ts-toolbar text-ts-text-muted hover:text-ts-text',
                )}
            >
                NULL
            </button>
        </div>
    );
}
