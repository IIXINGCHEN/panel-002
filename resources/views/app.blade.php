<!DOCTYPE html>
@php($themeAppearance = preg_match('/--theme-appearance\s*:\s*(dark|light)\b/i', (string) ($page['props']['workspaceTheme']['css'] ?? ''), $themeMode) ? strtolower($themeMode[1]) : null)
@php($dashNew = str_starts_with($page['component'] ?? '', 'workspace/') && data_get($page, 'props.auth.user.dashboard_design') === 'new')
@php($mobileLayout = $dashNew && data_get($page, 'props.mobileLayout') === true)
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['dark' => $themeAppearance !== null ? $themeAppearance === 'dark' : ($appearance ?? 'system') == 'dark', 'dash-new' => $dashNew || ($page['component'] ?? '') === 'install/Install', 'mobile-ui' => $mobileLayout]) @if ($themeAppearance) data-theme-appearance="{{ $themeAppearance }}" @endif>
    <head>
        <meta charset="utf-8">
        {{-- The phone layout draws under the notch and the home indicator and pads itself with the
             safe-area insets, which iOS only reports with viewport-fit=cover. --}}
        <meta name="viewport" content="width=device-width, initial-scale=1{{ $mobileLayout ? ', viewport-fit=cover' : '' }}">
        @if ($mobileLayout)
            {{-- Added to the Home Screen, it opens full screen like an app, under the system status bar. --}}
            <meta name="mobile-web-app-capable" content="yes">
            <meta name="apple-mobile-web-app-capable" content="yes">
            <meta name="apple-mobile-web-app-title" content="{{ config('app.name') }}">
            @php($groundMode = $themeAppearance ?? (in_array($appearance ?? 'system', ['light', 'dark'], true) ? $appearance : null))
            @if ($groundMode !== null)
                <meta name="theme-color" content="{{ $groundMode === 'dark' ? '#0b0b18' : '#f7f8fe' }}">
            @else
                <meta name="theme-color" content="#f7f8fe" media="(prefers-color-scheme: light)">
                <meta name="theme-color" content="#0b0b18" media="(prefers-color-scheme: dark)">
            @endif
        @endif
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <script>
            (function() {
                const appearance = '{{ $appearance ?? "system" }}';

                @if ($appearanceSaved ?? false)
                    // The mode saved on the account: the app starts from it, not from an older choice this browser made.
                    try {
                        localStorage.setItem('appearance', appearance);
                    } catch (e) {}
                    document.cookie = 'appearance=' + appearance + ';path=/;max-age=31536000;SameSite=Lax';
                @endif

                if (appearance === 'system' && ! document.documentElement.dataset.themeAppearance) {
                    const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;

                    if (prefersDark) {
                        document.documentElement.classList.add('dark');
                    }
                }
            })();
        </script>

        @include('partials.gpu-check')

        @if ($dashNew)
            {{-- The new dashboard's boot screen: painted before any script runs, shown only if
                 loading takes a moment, and faded out by app.ts once the page has mounted. --}}
            <style>
                #boot { position: fixed; inset: 0; z-index: 2147483000; display: flex; align-items: center; justify-content: center; background: #f7f8fe; color: #14131e; opacity: 0; animation: boot-in 240ms ease-out 300ms forwards; transition: opacity 260ms ease; }
                html.dark #boot { background: #0b0b18; color: #f7f8fe; }
                #boot.boot-done { opacity: 0 !important; animation: none; pointer-events: none; }
                #boot svg { height: 32px; }
                #boot p { position: absolute; width: 1px; height: 1px; margin: -1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
                @keyframes boot-in { to { opacity: 1; } }
            </style>
        @endif

        <style>
            html {
                background-color: oklch(1 0 0);
            }

            html.dark {
                background-color: #181818;
            }
        </style>
        @if ($page['component'] === 'status/Embed')
            @php($embedTheme = $page['props']['theme'] ?? 'light')
            <style>
                html, html.dark, body { background: #ffffff !important; color-scheme: light; }
                @if ($embedTheme === 'dark')
                    html, html.dark, body { background: #161618 !important; color-scheme: dark; }
                @elseif ($embedTheme === 'auto')
                    @media (prefers-color-scheme: dark) { html, html.dark, body { background: #161618 !important; color-scheme: dark; } }
                @endif
            </style>
        @endif

        @if ($page['component'] === 'status/Show' && ! empty($page['props']['meta']))
            @php($meta = $page['props']['meta'])
            <meta name="description" content="{{ $meta['description'] }}">
            <link rel="canonical" href="{{ url()->current() }}">
            <meta property="og:type" content="website">
            <meta property="og:site_name" content="ServerOS">
            <meta name="theme-color" content="{{ $meta['color'] }}">
            <meta property="og:url" content="{{ url()->current() }}">
            <meta property="og:title" content="{{ $meta['title'] }}">
            <meta property="og:description" content="{{ $meta['description'] }}">
            <meta property="og:image" content="{{ $meta['image'] }}">
            <meta property="og:image:width" content="1200">
            <meta property="og:image:height" content="630">
            <meta property="og:image:alt" content="{{ $meta['image_alt'] }}">
            <meta name="twitter:card" content="summary_large_image">
            <meta name="twitter:title" content="{{ $meta['title'] }}">
            <meta name="twitter:description" content="{{ $meta['description'] }}">
            <meta name="twitter:image" content="{{ $meta['image'] }}">
            @if (! empty($meta['discord']))
                {{-- Raw output is safe only because it's encoded with < > & escaped. --}}
                <script id="discord:component-embed" type="application/json">{!! $meta['discord'] !!}</script>
            @endif
        @endif

        @if ($page['component'] === 'status/Show' && ! empty($page['props']['favicon']))
            <link rel="icon" href="{{ $page['props']['favicon'] }}">
            <link rel="apple-touch-icon" href="{{ $page['props']['favicon'] }}">
        @else
            @include('partials.favicons')
        @endif

        @fonts(['instrument-sans', 'mona-sans', 'geist', 'geist-mono', 'spline-sans', 'spline-sans-mono', 'cabin', 'inter', 'schibsted-grotesk'])

        @if (($headTags = app(\App\Support\Extensions\Extensions::class)->headTags($page)) !== [])
            @foreach ($headTags as $headTag)
                {{ $headTag }}
            @endforeach
        @endif

        @vite(['resources/css/app.css', 'resources/js/app.ts', \App\Support\Extensions\Extensions::pageEntry($page['component'], 'pages', 'vue')])
        @if (! empty($page['props']['workspaceTheme']['css']))
            {{-- Safe raw output: ThemeCss refuses any "<", so the CSS can't close this tag. --}}
            @php($themeBridge = \App\Support\Theme\ThemeBridge::css($page['props']['workspaceTheme']['css']))
            @if ($themeBridge !== '')
                <style id="workspace-theme-bridge">{!! $themeBridge !!}</style>
            @endif
            <style id="workspace-theme">{!! str_replace('<', '\\3c ', $page['props']['workspaceTheme']['css']) !!}</style>
        @endif
        @php($panelLines = app()->getLocale() !== 'en' && ! Vite::isRunningHot() && is_file(lang_path(app()->getLocale().'.json')) ? rescue(fn () => Vite::asset('lang/'.app()->getLocale().'.json'), null, false) : null)
        @if ($panelLines)
            <link rel="modulepreload" href="{{ $panelLines }}">
        @endif
        @php($indexable = $page['component'] === 'status/Show')
        @php($entry = in_array($page['component'], ['auth/Login', 'auth/Register'], true)
            && request()->getHost() === parse_url((string) config('app.url'), PHP_URL_HOST))
        @if ($entry)
            <link rel="canonical" href="{{ url()->current() }}">
        @elseif (! $indexable)
            <meta name="robots" content="noindex">
        @endif
        @php($authTitle = ['auth/Login' => 'Sign in', 'auth/Register' => 'Create account', 'auth/ForgotPassword' => 'Forgot password', 'auth/ResetPassword' => 'Reset password'][$page['component']] ?? null)
        @if ($authTitle)
            <meta name="description" content="{{ $page['component'] === 'auth/Register' ? 'Create a ServerOS account: connect the servers you already own and manage everything on them from one panel.' : 'Sign in to ServerOS, the panel for the servers you already own.' }}">
        @endif
        <x-inertia::head>
            <title>{{ $indexable && ! empty($page['props']['meta']['title']) ? $page['props']['meta']['title'] : ($authTitle ? $authTitle.' - '.config('app.name') : config('app.name', 'Laravel')) }}</title>
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        <!--email_off-->
        @if ($indexable && ! empty($page['props']['meta']['title']))
            <header id="page-outline" class="sr-only">
                <h1>{{ $page['props']['meta']['title'] }}</h1>
                <p>{{ $page['props']['meta']['description'] ?? '' }}</p>
            </header>
        @endif
        @if ($dashNew)
            <div id="boot" role="status" aria-live="polite">
                {!! file_get_contents(resource_path('js/components/dash/assets/serveros-loader.svg')) !!}
                <p>{{ __('Loading your workspace…') }}</p>
            </div>
            <script>setTimeout(function () { var boot = document.getElementById('boot'); if (boot) boot.remove(); }, 15000);</script>
        @endif
        <x-inertia::app />
        <!--/email_off-->
    </body>
</html>
