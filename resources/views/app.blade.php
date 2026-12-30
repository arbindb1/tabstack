<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['dark' => ($appearance ?? 'dark') == 'dark'])>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        {{-- Inline script to detect system dark mode preference and apply it immediately --}}
        <script>
            (function() {
                const appearance = @js($appearance ?? 'dark');
                const root = document.documentElement;
                const dark = appearance === 'dark'
                    || (appearance === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);

                root.classList.toggle('dark', dark);

                // Custom colours, before the first paint.
                try {
                    const theme = JSON.parse(localStorage.getItem('tabstack-theme-vars'));

                    if (theme) {
                        root.style.fontSize = theme.fontSize + 'px';
                        Object.entries(theme[dark ? 'dark' : 'light']).forEach(([name, value]) => root.style.setProperty(name, value));
                    }
                } catch {}
            })();
        </script>

        {{-- Inline style to set the HTML background color based on our theme in app.css --}}
        <style>
            html {
                background-color: var(--color-ts-workspace, #f4f4f5);
            }

            html.dark {
                background-color: var(--color-ts-workspace, #222222);
            }
        </style>

        <link rel="icon" href="/favicon.ico" sizes="any">
        <link rel="icon" href="/favicon.svg" type="image/svg+xml">
        <link rel="apple-touch-icon" href="/apple-touch-icon.png">

        @fonts

        @viteReactRefresh
        @vite(['resources/css/app.css', 'resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"])
        <x-inertia::head>
            <title>{{ config('app.name', 'Laravel') }}</title>
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        <x-inertia::app />
    </body>
</html>
