{{-- 4CESO emblem + active colour palette. Include at the end of <head> so it overrides the layout's base colours. --}}
@php($t = $theme ?? (['key' => config('themes.default')] + config('themes.palettes.' . config('themes.default'))))
<link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
<link rel="icon" type="image/png" sizes="192x192" href="{{ asset('images/4ceso-icon-192.png') }}">
<link rel="apple-touch-icon" href="{{ asset('images/apple-touch-icon.png') }}">
<meta name="theme-color" content="{{ $t['dark'] }}">
<style>
    :root {
        --t-dark: {{ $t['dark'] }};
        --t-dark-2: {{ $t['dark_2'] }};
        --t-accent: {{ $t['accent'] }};
        --t-on-accent: {{ $t['on_accent'] }};
        --t-surface: {{ $t['surface'] }};
        --t-accent-strong: color-mix(in srgb, {{ $t['accent'] }} 82%, #000);
    }
    .brand-logo { width: 34px; height: 34px; border-radius: 50%; background: #fff; padding: 2px; object-fit: contain; vertical-align: middle; flex-shrink: 0; }
    @if($portal ?? true)
    body { background: var(--t-surface) !important; }
    .header-bar { background: var(--t-dark) !important; }
    .header-bar h4 { display: flex; align-items: center; gap: 10px; }
    .header-bar h4 > i { color: var(--t-accent) !important; }
    .sidebar { background: var(--t-dark-2) !important; }
    .sidebar a:hover { background: rgba(255, 255, 255, .08) !important; }
    .sidebar a.active { background: var(--t-accent) !important; color: var(--t-on-accent) !important; border-left-color: var(--t-accent) !important; border-bottom-color: var(--t-accent) !important; }
    .navbar-ceso { background-color: var(--t-dark) !important; }
    footer.bg-primary { background-color: var(--t-dark-2) !important; }
    footer .social-icon { color: var(--t-dark) !important; }
    .btn-primary {
        --bs-btn-bg: var(--t-accent); --bs-btn-border-color: var(--t-accent); --bs-btn-color: var(--t-on-accent);
        --bs-btn-hover-bg: var(--t-accent-strong); --bs-btn-hover-border-color: var(--t-accent-strong); --bs-btn-hover-color: var(--t-on-accent);
        --bs-btn-active-bg: var(--t-accent-strong); --bs-btn-active-border-color: var(--t-accent-strong); --bs-btn-active-color: var(--t-on-accent);
        --bs-btn-disabled-bg: var(--t-accent); --bs-btn-disabled-border-color: var(--t-accent); --bs-btn-disabled-color: var(--t-on-accent);
    }
    .nav-tabs .nav-link.active { border-top: 3px solid var(--t-accent); }
    .page-item.active .page-link { background-color: var(--t-dark); border-color: var(--t-dark); }
    @endif
</style>
