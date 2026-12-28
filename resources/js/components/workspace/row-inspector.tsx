import { useState } from 'react';

export type InspectorField = {
    name: string;
    type: string;
    value: string | number | boolean | null;
};

export default function RowInspector({
    fields = null,
}: {
    fields?: InspectorField[] | null;
}) {
    const [search, setSearch] = useState('');
    const needle = search.trim().toLowerCase();
    const matches =
        fields?.filter((field) => field.name.toLowerCase().includes(needle)) ??
        null;

    return (
        <aside
            aria-label="Row inspector"
            className="flex w-64 shrink-0 flex-col border-l border-ts-hairline bg-ts-sidebar"
        >
            <div className="shrink-0 border-b border-ts-hairline p-2">
                <input
                    type="search"
                    value={search}
                    onChange={(event) => setSearch(event.target.value)}
                    placeholder="Search field..."
                    aria-label="Search field"
                    className="h-6 w-full rounded border border-ts-control bg-ts-app px-2 text-xs text-ts-text outline-none placeholder:text-ts-text-null focus:border-ts-focus"
                />
            </div>

            {matches === null ? (
                <p className="flex flex-1 items-center justify-center p-4 text-xs text-ts-text-muted">
                    No row selected
                </p>
            ) : (
                <div className="ts-scroll min-h-0 flex-1 space-y-2 overflow-auto p-2">
                    {matches.map((field) => (
                        <div key={field.name} className="font-mono text-xs">
                            <div className="mb-0.5 flex items-baseline justify-between gap-2">
                                <span
                                    className="min-w-0 truncate"
                                    title={field.name}
                                >
                                    {field.name}
                                </span>
                                <span
                                    className="max-w-1/2 shrink-0 truncate text-[10px] text-ts-text-muted"
                                    title={field.type}
                                >
                                    {field.type}
                                </span>
                            </div>
                            <div className="rounded border border-ts-control bg-ts-app px-2 py-1 break-words whitespace-pre-wrap">
                                {field.value === null || field.value === '' ? (
                                    <span className="text-ts-text-null">
                                        {field.value === null
                                            ? 'NULL'
                                            : 'EMPTY'}
                                    </span>
                                ) : (
                                    String(field.value)
                                )}
                            </div>
                        </div>
                    ))}
                </div>
            )}
        </aside>
    );
}
