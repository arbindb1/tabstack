import { cn } from '@/lib/utils';

export default function Segmented<T extends string>({
    label,
    value,
    onChange,
    options,
}: {
    label: string;
    value: T;
    onChange: (value: T) => void;
    options: [T, string][];
}) {
    return (
        <div role="group" aria-label={label} className="flex gap-1">
            {options.map(([key, text]) => (
                <button
                    key={key}
                    type="button"
                    aria-pressed={value === key}
                    onClick={() => onChange(key)}
                    className={cn(
                        'flex-1 rounded-full py-1 text-xs font-medium outline-none focus-visible:ring-2 focus-visible:ring-ts-focus',
                        value === key
                            ? 'bg-ts-pill-active text-ts-on-accent'
                            : 'text-ts-text-muted hover:bg-ts-grid-header',
                    )}
                >
                    {text}
                </button>
            ))}
        </div>
    );
}
