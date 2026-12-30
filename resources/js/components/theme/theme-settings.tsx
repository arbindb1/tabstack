import { Monitor, Moon, RotateCcw, Sun } from 'lucide-react';
import { useAppearance } from '@/hooks/use-appearance';
import type { Appearance } from '@/hooks/use-appearance';
import {
    CODE_FONTS,
    CODE_SIZES,
    COLOR_FIELDS,
    contrast,
    DEFAULT_THEME,
    INTERFACE_SIZES,
    palette,
    PRESETS,
    ROW_HEIGHTS,
    UI_FONTS,
} from '@/lib/theme';
import type { ColorKey, PresetKey, ThemeSettings } from '@/lib/theme';
import { cn } from '@/lib/utils';
import { CheckField, SelectField } from '@/components/transfer/fields';

const MODES = [
    { value: 'light', label: 'Light', icon: Sun },
    { value: 'dark', label: 'Dark', icon: Moon },
    { value: 'system', label: 'System', icon: Monitor },
] as const;

const BUTTON =
    'flex items-center justify-center gap-1.5 rounded border border-ts-control px-2 py-1 text-xs outline-none focus-visible:ring-2 focus-visible:ring-ts-focus disabled:opacity-40';

export default function ThemeSettingsPanel() {
    const {
        appearance,
        resolvedAppearance: mode,
        updateAppearance,
        theme,
        updateTheme,
    } = useAppearance();
    const colors = palette(theme, mode);
    const customised = Object.keys(theme.colors[mode]).length > 0;
    const set = (change: Partial<ThemeSettings>) =>
        updateTheme({ ...theme, ...change });

    const setColor = (key: ColorKey, value: string) =>
        set({
            colors: {
                ...theme.colors,
                [mode]: { ...theme.colors[mode], [key]: value },
            },
        });

    // Pairs a custom colour can make hard to read.
    const faint = [
        { label: 'Text', ratio: contrast(colors.text, colors.workspace) },
        { label: 'Table data', ratio: contrast(colors.dataText, colors.app) },
        { label: 'SQL text', ratio: contrast(colors.codeText, colors.app) },
    ].filter(({ ratio }) => ratio < 4.5);

    return (
        <div className="space-y-5 text-xs text-ts-text">
            <section>
                <h3 className="mb-2 font-semibold">Mode</h3>
                <div className="grid grid-cols-3 gap-1.5">
                    {MODES.map(({ value, label, icon: Icon }) => (
                        <button
                            key={value}
                            type="button"
                            aria-pressed={appearance === value}
                            onClick={() =>
                                updateAppearance(value as Appearance)
                            }
                            className={cn(
                                BUTTON,
                                appearance === value
                                    ? 'border-ts-pill-active bg-ts-pill-active text-ts-on-accent'
                                    : 'hover:bg-ts-grid-header',
                            )}
                        >
                            <Icon className="size-3.5" />
                            {label}
                        </button>
                    ))}
                </div>
            </section>

            <section>
                <h3 className="mb-2 font-semibold">Theme</h3>
                <div className="grid grid-cols-2 gap-1.5 sm:grid-cols-3">
                    {(Object.keys(PRESETS) as PresetKey[]).map((key) => {
                        const preview = PRESETS[key][mode];

                        return (
                            <button
                                key={key}
                                type="button"
                                aria-pressed={theme.preset === key}
                                // A theme replaces hand-picked colours.
                                onClick={() =>
                                    set({
                                        preset: key,
                                        colors: DEFAULT_THEME.colors,
                                    })
                                }
                                className={cn(
                                    'rounded border p-2 text-left outline-none focus-visible:ring-2 focus-visible:ring-ts-focus',
                                    theme.preset === key
                                        ? 'border-ts-focus ring-1 ring-ts-focus'
                                        : 'border-ts-control',
                                )}
                                style={{
                                    background: preview.workspace,
                                    color: preview.text,
                                }}
                            >
                                <span className="mb-1.5 flex gap-1">
                                    {[
                                        preview.sidebar,
                                        preview.accent,
                                        preview.selection,
                                        preview.text,
                                    ].map((color, i) => (
                                        <span
                                            key={i}
                                            className="size-3 rounded-full border border-black/20"
                                            style={{ background: color }}
                                        />
                                    ))}
                                </span>
                                {PRESETS[key].label}
                            </button>
                        );
                    })}
                </div>
            </section>

            <section>
                <div className="mb-2 flex items-center justify-between gap-2">
                    <h3 className="font-semibold">Colours for {mode} mode</h3>
                    <button
                        type="button"
                        disabled={!customised}
                        onClick={() =>
                            set({
                                colors: { ...theme.colors, [mode]: {} },
                            })
                        }
                        className={cn(BUTTON, 'hover:bg-ts-grid-header')}
                    >
                        <RotateCcw className="size-3" />
                        Reset colours
                    </button>
                </div>
                {(['Text', 'Backgrounds', 'Highlights'] as const).map(
                    (group) => (
                        <fieldset key={group} className="mb-3">
                            <legend className="mb-1 text-ts-text-muted">
                                {group}
                            </legend>
                            <div className="grid grid-cols-1 gap-x-4 gap-y-1 sm:grid-cols-2">
                                {COLOR_FIELDS.filter(
                                    (field) => field.group === group,
                                ).map((field) => (
                                    <label
                                        key={field.key}
                                        className="flex items-center justify-between gap-2"
                                    >
                                        <span>{field.label}</span>
                                        <input
                                            type="color"
                                            value={colors[field.key]}
                                            onChange={(event) =>
                                                setColor(
                                                    field.key,
                                                    event.target.value,
                                                )
                                            }
                                            className="h-6 w-10 shrink-0 cursor-pointer rounded border border-ts-control bg-transparent"
                                        />
                                    </label>
                                ))}
                            </div>
                        </fieldset>
                    ),
                )}
                {faint.length > 0 && (
                    <p role="status" className="text-ts-danger">
                        Low contrast, may be hard to read:{' '}
                        {faint
                            .map(
                                ({ label, ratio }) =>
                                    `${label} (${ratio.toFixed(1)}:1)`,
                            )
                            .join(', ')}
                        .
                    </p>
                )}
            </section>

            <section>
                <h3 className="mb-2 font-semibold">Text and layout</h3>
                <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                    <SelectField
                        label="Interface size"
                        value={String(theme.interfaceSize)}
                        onChange={(value) =>
                            set({ interfaceSize: Number(value) })
                        }
                        options={INTERFACE_SIZES.map(({ value, label }) => [
                            String(value),
                            label,
                        ])}
                    />
                    <SelectField
                        label="Interface font"
                        value={theme.uiFont}
                        onChange={(value) =>
                            set({ uiFont: value as ThemeSettings['uiFont'] })
                        }
                        options={Object.entries(UI_FONTS).map(([key, font]) => [
                            key,
                            font.label,
                        ])}
                    />
                    <SelectField
                        label="Code and table font"
                        value={theme.codeFont}
                        onChange={(value) =>
                            set({
                                codeFont: value as ThemeSettings['codeFont'],
                            })
                        }
                        options={Object.entries(CODE_FONTS).map(
                            ([key, font]) => [key, font.label],
                        )}
                    />
                    <SelectField
                        label="Code and table text size"
                        value={String(theme.codeSize)}
                        onChange={(value) => set({ codeSize: Number(value) })}
                        options={CODE_SIZES.map((size) => [
                            String(size),
                            `${size} px`,
                        ])}
                    />
                    <SelectField
                        label="Table row height"
                        value={String(theme.rowHeight)}
                        onChange={(value) => set({ rowHeight: Number(value) })}
                        options={ROW_HEIGHTS.map(({ value, label }) => [
                            String(value),
                            label,
                        ])}
                    />
                    <CheckField
                        label="Striped table rows"
                        checked={theme.stripedRows}
                        onChange={(stripedRows) => set({ stripedRows })}
                    />
                </div>
            </section>

            <button
                type="button"
                onClick={() => updateTheme(DEFAULT_THEME)}
                className={cn(BUTTON, 'hover:bg-ts-grid-header')}
            >
                <RotateCcw className="size-3" />
                Reset everything to default
            </button>
            <p className="text-ts-text-muted">Saved in this browser only.</p>
        </div>
    );
}
