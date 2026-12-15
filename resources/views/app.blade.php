<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex, nofollow">

        {{-- Apply the saved theme before the first paint. --}}
        <script>
            (function () {
                try {
                    var saved = localStorage.getItem('appearance') || 'system';
                    var dark = saved === 'dark' || (saved === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);
                    document.documentElement.classList.toggle('dark', dark);
                } catch (e) {}
            })();
        </script>
        <style>
            html { background-color: oklch(1 0 0); }
            html.dark { background-color: oklch(0.145 0 0); }
        </style>

        <link rel="icon" href="/favicon.ico" sizes="any">

        @viteReactRefresh
        @vite(['resources/css/app.css', 'resources/js/app.tsx'])
        <x-inertia::head>
            <title>{{ config('app.name', 'Newsletter') }}</title>
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        <x-inertia::app />

        {{-- Outside the React app and styled inline: an interface older than the code cannot say it itself. --}}
        @can('updates.manage')
            @php($outdatedInterface = app(\App\Support\AssetBuild::class)->notice())
            @if ($outdatedInterface !== null)
                <div role="alert" data-outdated-interface style="position: fixed; z-index: 2147483647; left: 1rem; right: 1rem; bottom: 1rem; margin: 0 auto; max-width: 42rem; display: flex; gap: 0.75rem; align-items: flex-start; padding: 0.75rem 1rem; border-radius: 0.5rem; background: #7c2d12; color: #fff7ed; font: 14px/1.45 system-ui, sans-serif; box-shadow: 0 10px 30px rgb(0 0 0 / 0.25);">
                    <span style="flex: 1;">{{ $outdatedInterface }}</span>
                    <button type="button" onclick="this.parentNode.remove()" aria-label="{{ __('Close') }}" style="all: unset; cursor: pointer; padding: 0 0.25rem; font-size: 18px; line-height: 1;">&times;</button>
                </div>
            @endif
        @endcan
    </body>
</html>
