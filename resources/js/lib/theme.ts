/**
 * Colour themes and display preferences, kept in this browser's localStorage.
 */

export type ThemeMode = 'light' | 'dark';

export const COLOR_FIELDS = [
    { key: 'text', label: 'Text', group: 'Text' },
    { key: 'muted', label: 'Secondary text', group: 'Text' },
    { key: 'dataText', label: 'Table data text', group: 'Text' },
    { key: 'codeText', label: 'SQL editor text', group: 'Text' },
    { key: 'nullText', label: 'NULL / EMPTY text', group: 'Text' },
    { key: 'app', label: 'Editor and inputs', group: 'Backgrounds' },
    { key: 'workspace', label: 'Window', group: 'Backgrounds' },
    { key: 'sidebar', label: 'Sidebar', group: 'Backgrounds' },
    { key: 'toolbar', label: 'Toolbars and dialogs', group: 'Backgrounds' },
    { key: 'gridHeader', label: 'Table header', group: 'Backgrounds' },
    { key: 'accent', label: 'Accent and buttons', group: 'Highlights' },
    { key: 'selection', label: 'Selected row', group: 'Highlights' },
    { key: 'border', label: 'Borders', group: 'Highlights' },
] as const;

export type ColorKey = (typeof COLOR_FIELDS)[number]['key'];
export type Palette = Record<ColorKey, string>;

type BaseKey =
    | 'app'
    | 'workspace'
    | 'sidebar'
    | 'toolbar'
    | 'gridHeader'
    | 'border'
    | 'text'
    | 'muted'
    | 'accent'
    | 'selection';

type Base = Record<BaseKey, string>;

const base = (values: string): Base => {
    const [
        app,
        workspace,
        sidebar,
        toolbar,
        gridHeader,
        border,
        text,
        muted,
        accent,
        selection,
    ] = values.split(' ').map((value) => `#${value}`);

    return {
        app,
        workspace,
        sidebar,
        toolbar,
        gridHeader,
        border,
        text,
        muted,
        accent,
        selection,
    };
};

// app workspace sidebar toolbar gridHeader border text muted accent selection
export const PRESETS = {
    graphite: {
        label: 'Graphite',
        dark: base(
            '1e1e1e 222222 252525 262626 2a2a2a 363636 e5e5e5 999999 1f6fa8 0c5377',
        ),
        light: base(
            'ffffff f4f4f5 ececee e9e9eb e4e4e7 d4d4d8 1f1f23 5c5c66 1f6fa8 1d6fb8',
        ),
    },
    midnight: {
        label: 'Midnight',
        dark: base(
            '0f1629 131b30 172039 1a2440 202b4a 2c3960 dbe4ff 8f9cc4 4263eb 2b46a8',
        ),
        light: base(
            'fbfcff eef2fc e4eafa dfe6f9 d5def5 c3cfee 16213f 53618c 3b5bdb 3b5bdb',
        ),
    },
    forest: {
        label: 'Forest',
        dark: base(
            '111a15 15201a 19261f 1c2a22 223329 2f4437 dcebe0 8fa897 2b8a5b 1f6344',
        ),
        light: base(
            'fbfdfb eef5f0 e3eee6 dde9e1 d3e3d8 bfd4c6 17271d 4f6a58 237a4f 237a4f',
        ),
    },
    plum: {
        label: 'Plum',
        dark: base(
            '1b1422 201828 261c30 2a1f35 322541 46335a ecdff5 a893b8 8b46c2 623089',
        ),
        light: base(
            'fdfbff f5eefb ede2f7 e8dbf5 e0cef1 d1b9e8 2a1838 6a5378 7b36b0 7b36b0',
        ),
    },
    sand: {
        label: 'Sand',
        dark: base(
            '211d16 26221a 2c271e 302a20 383125 4a4132 ede3cf a89c84 a8650f 7a4a0e',
        ),
        light: base(
            'fdf8ec f6eeda efe5cc ebe0c4 e5d8b8 d3c39c 3b3222 6f6247 915a0a 915a0a',
        ),
    },
    contrast: {
        label: 'High contrast',
        dark: base(
            '000000 000000 0a0a0a 0f0f0f 171717 6b6b6b ffffff d4d4d4 0b5cd5 0b5cd5',
        ),
        light: base(
            'ffffff ffffff ffffff f5f5f5 ebebeb 595959 000000 262626 0047b3 0047b3',
        ),
    },
} satisfies Record<string, { label: string; dark: Base; light: Base }>;

export type PresetKey = keyof typeof PRESETS;

export const UI_FONTS = {
    default: { label: 'Instrument Sans', stack: null },
    system: { label: 'System', stack: 'system-ui, sans-serif' },
    serif: { label: 'Serif', stack: 'Georgia, Cambria, serif' },
} as const;

export const CODE_FONTS = {
    default: { label: 'System monospace', stack: null },
    consolas: { label: 'Consolas', stack: 'Consolas, monospace' },
    cascadia: {
        label: 'Cascadia Code',
        stack: "'Cascadia Code', Consolas, monospace",
    },
    jetbrains: {
        label: 'JetBrains Mono',
        stack: "'JetBrains Mono', Consolas, monospace",
    },
    courier: { label: 'Courier New', stack: "'Courier New', monospace" },
} as const;

export const INTERFACE_SIZES = [
    { value: 14, label: 'Small' },
    { value: 16, label: 'Default' },
    { value: 18, label: 'Large' },
    { value: 20, label: 'Extra large' },
];

export const CODE_SIZES = [11, 12, 13, 14, 16, 18];

export const ROW_HEIGHTS = [
    { value: 20, label: 'Compact' },
    { value: 24, label: 'Default' },
    { value: 32, label: 'Comfortable' },
];

export type ThemeSettings = {
    preset: PresetKey;
    /** Per mode, so that a text colour chosen for dark never lands on light. */
    colors: Record<ThemeMode, Partial<Palette>>;
    uiFont: keyof typeof UI_FONTS;
    codeFont: keyof typeof CODE_FONTS;
    interfaceSize: number;
    codeSize: number;
    rowHeight: number;
    stripedRows: boolean;
};

export const DEFAULT_THEME: ThemeSettings = {
    preset: 'graphite',
    colors: { light: {}, dark: {} },
    uiFont: 'default',
    codeFont: 'default',
    interfaceSize: 16,
    codeSize: 12,
    rowHeight: 24,
    stripedRows: true,
};

const STORAGE_KEY = 'tabstack-theme';
/** Ready-made CSS variables, read by the inline script in app.blade.php. */
const VARIABLES_KEY = 'tabstack-theme-vars';

const HEX = /^#[0-9a-f]{6}$/i;

function channels(hex: string): number[] {
    return [1, 3, 5].map((start) => parseInt(hex.slice(start, start + 2), 16));
}

function mix(from: string, to: string, amount: number): string {
    const target = channels(to);

    return `#${channels(from)
        .map((value, i) =>
            Math.round(value + (target[i] - value) * amount)
                .toString(16)
                .padStart(2, '0'),
        )
        .join('')}`;
}

function luminance(hex: string): number {
    const [r, g, b] = channels(hex).map((value) => {
        const c = value / 255;

        return c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
    });

    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

/** WCAG contrast ratio, from 1 to 21. */
export function contrast(a: string, b: string): number {
    const [light, dark] = [luminance(a), luminance(b)].sort((x, y) => y - x);

    return (light + 0.05) / (dark + 0.05);
}

/** White or near-black, whichever reads better on the colour. */
function readableOn(background: string): string {
    return contrast(background, '#ffffff') >= contrast(background, '#111111')
        ? '#ffffff'
        : '#111111';
}

export function palette(settings: ThemeSettings, mode: ThemeMode): Palette {
    const preset = PRESETS[settings.preset][mode];
    const custom = settings.colors[mode];
    const text = custom.text ?? preset.text;
    const muted = custom.muted ?? preset.muted;

    return {
        ...preset,
        dataText: text,
        codeText: text,
        nullText: muted,
        ...custom,
    };
}

export function cssVariables(
    settings: ThemeSettings,
    mode: ThemeMode,
): Record<string, string> {
    const colors = palette(settings, mode);
    const dark = mode === 'dark';

    const variables: Record<string, string> = {
        '--color-ts-app': colors.app,
        '--color-ts-workspace': colors.workspace,
        '--color-ts-sidebar': colors.sidebar,
        '--color-ts-toolbar': colors.toolbar,
        '--color-ts-card': dark ? colors.toolbar : colors.app,
        '--color-ts-grid-header': colors.gridHeader,
        '--color-ts-hairline': colors.border,
        '--color-ts-gridline': mix(colors.border, colors.app, 0.2),
        '--color-ts-control': mix(colors.border, colors.text, 0.15),
        '--color-ts-row-selected': colors.selection,
        '--color-ts-on-selected': readableOn(colors.selection),
        '--color-ts-pill-active': colors.accent,
        '--color-ts-on-accent': readableOn(colors.accent),
        '--color-ts-focus': dark
            ? mix(colors.accent, '#ffffff', 0.25)
            : colors.accent,
        '--color-ts-tab-active': dark
            ? mix(colors.toolbar, colors.text, 0.16)
            : colors.app,
        '--color-ts-text': colors.text,
        '--color-ts-text-muted': colors.muted,
        '--color-ts-text-null': colors.nullText,
        '--color-ts-data': colors.dataText,
        '--color-ts-code': colors.codeText,
        '--color-ts-danger': dark ? '#f87171' : '#b91c1c',
        '--color-ts-success': dark ? '#4ade80' : '#15803d',
        '--ts-code-size': `${settings.codeSize}px`,
        '--ts-code-line': `${settings.codeSize + 8}px`,
        '--ts-row-height': `${settings.rowHeight}px`,
        '--ts-stripe': settings.stripedRows
            ? `color-mix(in srgb, ${colors.text} 3%, transparent)`
            : 'transparent',
    };

    const ui = UI_FONTS[settings.uiFont].stack;
    const code = CODE_FONTS[settings.codeFont].stack;

    if (ui) {
        variables['--font-sans'] = ui;
    }

    if (code) {
        variables['--font-mono'] = code;
    }

    return variables;
}

/** Drop anything a hand-edited or outdated storage entry could get wrong. */
function sanitize(value: unknown): ThemeSettings {
    const stored = (value ?? {}) as Partial<ThemeSettings>;
    const colors = (mode: ThemeMode): Partial<Palette> =>
        Object.fromEntries(
            Object.entries(stored.colors?.[mode] ?? {}).filter(
                ([key, hex]) =>
                    COLOR_FIELDS.some((field) => field.key === key) &&
                    typeof hex === 'string' &&
                    HEX.test(hex),
            ),
        );
    const number = (input: unknown, allowed: number[], fallback: number) =>
        allowed.includes(input as number) ? (input as number) : fallback;

    return {
        preset: Object.hasOwn(PRESETS, stored.preset ?? '')
            ? (stored.preset as PresetKey)
            : DEFAULT_THEME.preset,
        colors: { light: colors('light'), dark: colors('dark') },
        uiFont: Object.hasOwn(UI_FONTS, stored.uiFont ?? '')
            ? stored.uiFont!
            : DEFAULT_THEME.uiFont,
        codeFont: Object.hasOwn(CODE_FONTS, stored.codeFont ?? '')
            ? stored.codeFont!
            : DEFAULT_THEME.codeFont,
        interfaceSize: number(
            stored.interfaceSize,
            INTERFACE_SIZES.map((size) => size.value),
            DEFAULT_THEME.interfaceSize,
        ),
        codeSize: number(stored.codeSize, CODE_SIZES, DEFAULT_THEME.codeSize),
        rowHeight: number(
            stored.rowHeight,
            ROW_HEIGHTS.map((height) => height.value),
            DEFAULT_THEME.rowHeight,
        ),
        stripedRows: stored.stripedRows !== false,
    };
}

export function loadTheme(): ThemeSettings {
    try {
        return sanitize(
            JSON.parse(localStorage.getItem(STORAGE_KEY) ?? 'null'),
        );
    } catch {
        return DEFAULT_THEME;
    }
}

export function saveTheme(settings: ThemeSettings): void {
    try {
        localStorage.setItem(STORAGE_KEY, JSON.stringify(settings));
        localStorage.setItem(
            VARIABLES_KEY,
            JSON.stringify({
                fontSize: settings.interfaceSize,
                light: cssVariables(settings, 'light'),
                dark: cssVariables(settings, 'dark'),
            }),
        );
    } catch {
        // Storage can be full or blocked; the theme still applies to this page.
    }
}

export function applyVariables(settings: ThemeSettings, mode: ThemeMode): void {
    const root = document.documentElement;

    // Fonts are only set when chosen, so remove the previous choice first.
    root.style.removeProperty('--font-sans');
    root.style.removeProperty('--font-mono');

    Object.entries(cssVariables(settings, mode)).forEach(([name, value]) =>
        root.style.setProperty(name, value),
    );
    root.style.fontSize = `${settings.interfaceSize}px`;
}
