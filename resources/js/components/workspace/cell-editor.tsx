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
                className="w-64 resize rounded border bg-background px-1 font-sans text-sm outline-none focus:border-ring"
            />
            <button
                type="button"
                aria-pressed={isNull}
                title="Set to NULL"
                // Keeps the textarea focused, so Enter still commits.
                onMouseDown={(event) => event.preventDefault()}
                onClick={() => setIsNull(!isNull)}
                className={cn(
                    'rounded border px-1.5 text-xs leading-5',
                    isNull
                        ? 'bg-primary text-primary-foreground'
                        : 'text-muted-foreground hover:bg-accent',
                )}
            >
                NULL
            </button>
        </div>
    );
}
