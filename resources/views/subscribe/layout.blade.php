@php
    use App\Support\Organisation;
    use App\Support\UserLocale;

    $organisation = Organisation::name();
    $languages = ['it' => 'Italiano', 'en' => 'English', 'fr' => 'Français', 'de' => 'Deutsch', 'es' => 'Español', 'pt' => 'Português'];
    $icons = [
        'mail' => '<path d="M4 6h16v12H4z"/><path d="m4 7 8 6 8-6"/>',
        'check' => '<path d="m5 12.5 4.5 4.5L19 7.5"/>',
        'alert' => '<path d="M12 8v5"/><path d="M12 16.5v.5"/><circle cx="12" cy="12" r="9"/>',
        'sliders' => '<path d="M4 7h10"/><path d="M18 7h2"/><circle cx="16" cy="7" r="2"/><path d="M4 17h2"/><path d="M10 17h10"/><circle cx="8" cy="17" r="2"/>',
        'leave' => '<path d="M14 5H6v14h8"/><path d="M11 12h9"/><path d="m17 9 3 3-3 3"/>',
    ];
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>@yield('title') · {{ $organisation }}</title>
    <style>
        :root { color-scheme: light dark; --bg: #f6f6f7; --card: #ffffff; --line: #e4e4e7; --text: #18181b; --muted: #6b6b76; --accent: #18181b; --accent-text: #ffffff; --danger: #b42318; --ok: #0f7b4b; }
        @media (prefers-color-scheme: dark) { :root { --bg: #0c0c0e; --card: #17171a; --line: #2a2a30; --text: #f4f4f5; --muted: #a1a1aa; --accent: #f4f4f5; --accent-text: #18181b; --danger: #f97066; --ok: #47cd89; } }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 20px; padding: 32px 16px; background: var(--bg); color: var(--text); font: 16px/1.55 ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; }
        .brand { font-weight: 600; letter-spacing: -0.01em; }
        main { width: 100%; max-width: 440px; background: var(--card); border: 1px solid var(--line); border-radius: 16px; padding: 32px; box-shadow: 0 1px 2px rgba(0, 0, 0, .04), 0 12px 32px -16px rgba(0, 0, 0, .18); }
        main.wide { max-width: 520px; }
        .icon { width: 48px; height: 48px; border-radius: 999px; display: grid; place-items: center; margin: 0 auto 20px; background: var(--bg); border: 1px solid var(--line); }
        .icon svg { width: 24px; height: 24px; fill: none; stroke: currentColor; stroke-width: 1.6; stroke-linecap: round; stroke-linejoin: round; }
        .icon.ok { color: var(--ok); } .icon.bad { color: var(--danger); }
        h1 { margin: 0 0 8px; font-size: 22px; line-height: 1.25; letter-spacing: -0.02em; text-align: center; text-wrap: balance; }
        p { margin: 0 0 16px; } .lead { color: var(--muted); text-align: center; text-wrap: pretty; } .lead:last-child, p:last-child { margin-bottom: 0; }
        form, .actions { margin-top: 24px; display: grid; gap: 16px; }
        label { display: block; font-size: 14px; font-weight: 500; margin-bottom: 6px; }
        input[type=text], input[type=email], select, textarea { width: 100%; padding: 10px 12px; border: 1px solid var(--line); border-radius: 10px; background: var(--card); color: var(--text); font: inherit; }
        input:focus-visible, select:focus-visible, textarea:focus-visible, button:focus-visible, a:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
        textarea { min-height: 84px; resize: vertical; }
        fieldset { border: 0; padding: 0; margin: 0; display: grid; gap: 10px; } legend { font-size: 14px; font-weight: 500; margin-bottom: 8px; padding: 0; }
        .choice { display: flex; gap: 10px; align-items: flex-start; font-weight: 400; margin: 0; font-size: 15px; } .choice input { margin-top: 4px; accent-color: var(--accent); }
        button, .button { display: inline-flex; justify-content: center; align-items: center; width: 100%; padding: 11px 16px; border: 1px solid var(--accent); border-radius: 10px; background: var(--accent); color: var(--accent-text); font: inherit; font-weight: 500; cursor: pointer; text-decoration: none; }
        button.quiet, .button.quiet { background: transparent; color: var(--text); border-color: var(--line); }
        .error { color: var(--danger); font-size: 14px; margin: 6px 0 0; } .hint { color: var(--muted); font-size: 13px; margin: 6px 0 0; }
        .notice { border: 1px solid var(--line); border-radius: 10px; padding: 10px 12px; font-size: 14px; margin-top: 20px; } .notice.ok { color: var(--ok); }
        .trap { position: absolute; left: -9999px; width: 1px; height: 1px; overflow: hidden; }
        hr { border: 0; border-top: 1px solid var(--line); margin: 24px 0; }
        footer { max-width: 520px; text-align: center; color: var(--muted); font-size: 13px; display: grid; gap: 8px; }
        footer a { color: inherit; } footer nav { display: flex; flex-wrap: wrap; gap: 4px 12px; justify-content: center; } footer nav a[aria-current] { color: var(--text); font-weight: 500; text-decoration: none; }
    </style>
</head>
<body>
    <div class="brand">{{ $organisation }}</div>

    <main class="@yield('width')">
        @hasSection('icon')
            <div class="icon @yield('tone')" aria-hidden="true"><svg viewBox="0 0 24 24">{!! $icons[trim($__env->yieldContent('icon'))] ?? $icons['mail'] !!}</svg></div>
        @endif

        @yield('content')
    </main>

    <footer>
        @if (Organisation::address() !== '')
            <div>{{ $organisation }} · {{ Organisation::address() }}</div>
        @endif
        @if (Organisation::privacyUrl() !== null)
            <div><a href="{{ Organisation::privacyUrl() }}" rel="noopener">{{ __('Privacy policy') }}</a></div>
        @endif
        <nav aria-label="{{ __('Language') }}">
            @foreach ($languages as $code => $label)
                <a href="{{ request()->fullUrlWithQuery(['lang' => $code]) }}" hreflang="{{ $code }}" lang="{{ $code }}" @if (app()->getLocale() === $code) aria-current="true" @endif>{{ $label }}</a>
            @endforeach
        </nav>
    </footer>
</body>
</html>
