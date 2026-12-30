import { useSyncExternalStore } from 'react';
import {
    applyVariables,
    DEFAULT_THEME,
    loadTheme,
    saveTheme,
} from '@/lib/theme';
import type { ThemeSettings } from '@/lib/theme';

export type ResolvedAppearance = 'light' | 'dark';
export type Appearance = ResolvedAppearance | 'system';

export type UseAppearanceReturn = {
    readonly appearance: Appearance;
    readonly resolvedAppearance: ResolvedAppearance;
    readonly updateAppearance: (mode: Appearance) => void;
    readonly theme: ThemeSettings;
    readonly updateTheme: (theme: ThemeSettings) => void;
};

const DEFAULT_APPEARANCE: Appearance = 'dark';

const listeners = new Set<() => void>();
let currentAppearance: Appearance = DEFAULT_APPEARANCE;
let currentTheme: ThemeSettings = DEFAULT_THEME;

const prefersDark = (): boolean => {
    if (typeof window === 'undefined') {
        return false;
    }

    return window.matchMedia('(prefers-color-scheme: dark)').matches;
};

const setCookie = (name: string, value: string, days = 365): void => {
    if (typeof document === 'undefined') {
        return;
    }

    const maxAge = days * 24 * 60 * 60;
    document.cookie = `${name}=${value};path=/;max-age=${maxAge};SameSite=Lax`;
};

const getStoredAppearance = (): Appearance => {
    if (typeof window === 'undefined') {
        return DEFAULT_APPEARANCE;
    }

    return (
        (localStorage.getItem('appearance') as Appearance) || DEFAULT_APPEARANCE
    );
};

const isDarkMode = (appearance: Appearance): boolean => {
    return appearance === 'dark' || (appearance === 'system' && prefersDark());
};

const applyTheme = (): void => {
    if (typeof document === 'undefined') {
        return;
    }

    const isDark = isDarkMode(currentAppearance);

    document.documentElement.classList.toggle('dark', isDark);
    document.documentElement.style.colorScheme = isDark ? 'dark' : 'light';
    applyVariables(currentTheme, isDark ? 'dark' : 'light');
};

const subscribe = (callback: () => void) => {
    listeners.add(callback);

    return () => listeners.delete(callback);
};

const notify = (): void => listeners.forEach((listener) => listener());

const mediaQuery = (): MediaQueryList | null => {
    if (typeof window === 'undefined') {
        return null;
    }

    return window.matchMedia('(prefers-color-scheme: dark)');
};

const handleSystemThemeChange = (): void => {
    applyTheme();
    notify();
};

export function initializeTheme(): void {
    if (typeof window === 'undefined') {
        return;
    }

    if (!localStorage.getItem('appearance')) {
        localStorage.setItem('appearance', DEFAULT_APPEARANCE);
        setCookie('appearance', DEFAULT_APPEARANCE);
    }

    currentAppearance = getStoredAppearance();
    currentTheme = loadTheme();
    // Rewrites the variables the next page load starts from.
    saveTheme(currentTheme);
    applyTheme();

    // Set up system theme change listener
    mediaQuery()?.addEventListener('change', handleSystemThemeChange);

    // Keep other open tabs of the app in step.
    window.addEventListener('storage', (event) => {
        if (event.key === 'appearance' || event.key === 'tabstack-theme') {
            currentAppearance = getStoredAppearance();
            currentTheme = loadTheme();
            applyTheme();
            notify();
        }
    });
}

export function useAppearance(): UseAppearanceReturn {
    const appearance: Appearance = useSyncExternalStore(
        subscribe,
        () => currentAppearance,
        () => DEFAULT_APPEARANCE,
    );
    const theme = useSyncExternalStore(
        subscribe,
        () => currentTheme,
        () => DEFAULT_THEME,
    );

    const resolvedAppearance: ResolvedAppearance = isDarkMode(appearance)
        ? 'dark'
        : 'light';

    const updateAppearance = (mode: Appearance): void => {
        currentAppearance = mode;

        // Store in localStorage for client-side persistence...
        localStorage.setItem('appearance', mode);

        // Store in cookie for SSR...
        setCookie('appearance', mode);

        applyTheme();
        notify();
    };

    const updateTheme = (next: ThemeSettings): void => {
        currentTheme = next;
        saveTheme(next);
        applyTheme();
        notify();
    };

    return {
        appearance,
        resolvedAppearance,
        updateAppearance,
        theme,
        updateTheme,
    } as const;
}
