@props([
    'action',                 // form URL
    'selected' => null,       // currently selected palette key (null = site default)
    'allowDefault' => true,   // personal settings may fall back to the site palette
    'title' => 'Color palette',
    'help' => null,
])
{{-- Palette selector shared by Profile Settings (every role) and the CMS site settings --}}
<form method="POST" action="{{ $action }}" {{ $attributes->merge(['class' => 'theme-picker']) }}>
    @csrf
    @method('PUT')
    <h5 class="fw-bold mb-1"><i class="fas fa-palette me-2"></i>{{ $title }}</h5>
    @if($help)<p class="text-muted small mb-3">{{ $help }}</p>@endif
    <style>
        .theme-option { cursor: pointer; display: block; border: 2px solid #e5e7eb; border-radius: 10px; padding: 10px; height: 100%; transition: border-color .15s, box-shadow .15s; background: #fff; }
        .theme-option:hover { border-color: #9ca3af; }
        .theme-radio:checked + .theme-option { border-color: var(--t-accent, #2563eb); box-shadow: 0 0 0 3px color-mix(in srgb, var(--t-accent, #2563eb) 35%, transparent); }
        .theme-swatch { display: flex; height: 38px; border-radius: 6px; overflow: hidden; margin-bottom: 8px; }
        .theme-swatch span { flex: 1; }
        .theme-swatch span.accent { flex: 1.4; }
        .theme-name { font-size: .82rem; font-weight: 600; }
    </style>
    <div class="row g-2 mb-3">
        @if($allowDefault)
            <div class="col-6 col-md-4 col-xl-3">
                <input class="theme-radio visually-hidden" type="radio" name="theme" value="" id="theme-default-{{ md5($action) }}" @checked(!$selected)>
                <label class="theme-option" for="theme-default-{{ md5($action) }}">
                    @php($site = config('themes.palettes.' . \App\Services\ThemeService::siteKey($contents ?? [])))
                    <div class="theme-swatch" style="opacity:.75;">
                        <span style="background: {{ $site['dark'] }}"></span><span style="background: {{ $site['dark_2'] }}"></span>
                        <span class="accent" style="background: {{ $site['accent'] }}"></span><span style="background: {{ $site['surface'] }}"></span>
                    </div>
                    <div class="theme-name">Site default</div>
                    <div class="text-muted" style="font-size: .72rem;">{{ $site['name'] }} (set in the CMS)</div>
                </label>
            </div>
        @endif
        @foreach(config('themes.palettes') as $key => $p)
            <div class="col-6 col-md-4 col-xl-3">
                <input class="theme-radio visually-hidden" type="radio" name="theme" value="{{ $key }}" id="theme-{{ $key }}-{{ md5($action) }}" @checked($selected === $key)>
                <label class="theme-option" for="theme-{{ $key }}-{{ md5($action) }}">
                    <div class="theme-swatch">
                        <span style="background: {{ $p['dark'] }}"></span><span style="background: {{ $p['dark_2'] }}"></span>
                        <span class="accent" style="background: {{ $p['accent'] }}"></span><span style="background: {{ $p['surface'] }}"></span>
                    </div>
                    <div class="theme-name">{{ $p['name'] }}</div>
                </label>
            </div>
        @endforeach
    </div>
    <button type="submit" class="btn btn-primary"><i class="fas fa-check me-1"></i> Save palette</button>
</form>
