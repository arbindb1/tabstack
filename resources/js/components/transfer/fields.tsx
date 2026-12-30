import type { ReactNode } from 'react';

export const CONTROL =
    'h-7 w-full min-w-0 rounded border border-ts-control bg-ts-app px-2 text-xs text-ts-text outline-none focus-visible:ring-1 focus-visible:ring-ts-focus disabled:opacity-50';

export function SelectField({
    label,
    value,
    onChange,
    options,
    disabled,
}: {
    label: string;
    value: string;
    onChange: (value: string) => void;
    /** [value, label] pairs. */
    options: string[][];
    disabled?: boolean;
}) {
    return (
        <label className="block min-w-0 text-xs">
            <span className="mb-1 block text-ts-text-muted">{label}</span>
            <select
                value={value}
                disabled={disabled}
                onChange={(event) => onChange(event.target.value)}
                className={CONTROL}
            >
                {options.map(([key, text]) => (
                    <option key={key} value={key}>
                        {text}
                    </option>
                ))}
            </select>
        </label>
    );
}

export function CheckField({
    label,
    checked,
    onChange,
    hint,
    disabled,
}: {
    label: string;
    checked: boolean;
    onChange: (checked: boolean) => void;
    hint?: ReactNode;
    disabled?: boolean;
}) {
    return (
        <label className="flex items-start gap-2 self-end py-1 text-xs">
            <input
                type="checkbox"
                checked={checked}
                disabled={disabled}
                onChange={(event) => onChange(event.target.checked)}
                className="mt-0.5 size-3.5 shrink-0 accent-ts-pill-active"
            />
            <span>
                {label}
                {hint && (
                    <span className="block text-ts-text-muted">{hint}</span>
                )}
            </span>
        </label>
    );
}
