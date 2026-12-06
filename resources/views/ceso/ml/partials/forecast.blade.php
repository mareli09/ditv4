{{-- Early forecast — pre-activity model (CLAUDE.md §23 A3). Exploratory: compared with majority and stratified-random baselines. --}}
<div class="card shadow-sm mb-4 border-warning" id="early-forecast">
    <div class="card-header bg-warning-subtle d-flex justify-content-between align-items-center flex-wrap gap-2">
        <strong><i class="fas fa-hourglass-start me-1"></i> {{ config('ml.forecast_label') }}</strong>
        @if($forecastRun)
            <span class="small text-muted">Run {{ substr($forecastRun->id, 0, 8) }} · {{ $forecastRun->finished_at?->format('M d, Y H:i') }} · n={{ $forecastRun->n_samples }}</span>
        @endif
    </div>
    <div class="card-body small">
        @if(!$forecastRun)
            <p class="text-muted mb-0">No early-forecast model trained yet — ask IT to train one (IT → ML → "Early forecast").</p>
        @else
            @php
                $fr = $forecastRun->results ?? [];
                $fc = $fr['forecast'] ?? [];
                $fsel = $fc['selection'] ?? [];
                $fnames = config('ml.algorithms');
                $bnames = ['majority' => 'Baseline: majority class', 'stratified_random' => 'Baseline: stratified random'];
            @endphp
            <x-synthetic-banner :show="$forecastRun->uses_synthetic" />
            <p class="mb-2">Uses only information available <em>before</em> an activity (program type, partner community,
                beneficiary group, target size, month, and outcomes of <em>earlier</em> runs of the same program).
                Forecasts are locked at pilot registration and never edited. Expect weak accuracy: compare every model with the baselines.</p>
            @foreach($fr['warnings'] ?? [] as $w)
                <div class="alert alert-warning py-2"><i class="fas fa-triangle-exclamation me-1"></i>{{ $w }}</div>
            @endforeach
            @if(!empty($fsel['reasons']))
                <div class="mb-2"><strong>Selected: {{ $fnames[$fsel['best']] ?? $fsel['best'] }}</strong>
                    <span class="text-muted">(rule: {{ $fsel['rule_applied'] ?? '—' }})</span>
                    <ul class="mb-0">@foreach($fsel['reasons'] as $r)<li>{{ $r }}</li>@endforeach</ul>
                </div>
            @endif
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-2" id="forecast-table">
                    <thead class="table-light"><tr>
                        <th>Model</th><th>CV macro-F1 (mean ± SD)</th><th>CV accuracy</th><th>CV LOW recall</th>
                        <th>Holdout macro-F1</th><th>Holdout accuracy</th>
                    </tr></thead>
                    <tbody>
                    @foreach($fc['models'] ?? [] as $m)
                        <tr class="{{ ($fsel['best'] ?? null) === $m['algorithm'] ? 'best-row' : '' }}">
                            <td>{{ $fnames[$m['algorithm']] ?? $m['algorithm'] }}</td>
                            <td>{{ number_format($m['cv']['f1_macro'][0], 3) }} ± {{ number_format($m['cv']['f1_macro'][1], 3) }}</td>
                            <td>{{ number_format($m['cv']['accuracy'][0], 3) }}</td>
                            <td>{{ number_format($m['cv']['recall_per_class']['LOW'][0] ?? 0, 3) }}</td>
                            <td>{{ number_format($m['holdout']['f1_macro'], 3) }}</td>
                            <td>{{ number_format($m['holdout']['accuracy'], 3) }}</td>
                        </tr>
                    @endforeach
                    @foreach($fc['baselines'] ?? [] as $b)
                        <tr class="text-muted fst-italic">
                            <td>{{ $bnames[$b['name']] ?? $b['name'] }} <span class="small">({{ $b['description'] ?? '' }})</span></td>
                            <td>{{ number_format($b['cv']['f1_macro'][0], 3) }} ± {{ number_format($b['cv']['f1_macro'][1], 3) }}</td>
                            <td>{{ number_format($b['cv']['accuracy'][0], 3) }}</td>
                            <td>{{ number_format($b['cv']['recall_per_class']['LOW'][0] ?? 0, 3) }}</td>
                            <td>{{ number_format($b['holdout']['f1_macro'], 3) }}</td>
                            <td>{{ number_format($b['holdout']['accuracy'], 3) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            @if(isset($fc['stats']['friedman']['p']))
                <p class="text-muted mb-2">Friedman test over the CV folds: χ² = {{ number_format($fc['stats']['friedman']['statistic'] ?? 0, 2) }},
                    p = {{ sprintf('%.3g', $fc['stats']['friedman']['p']) }} (indicative; CV folds are not fully independent).</p>
            @endif
            <p class="text-muted mb-2">Features: {{ implode(', ', $fc['feature_list'] ?? []) }}.</p>
            <a class="btn btn-sm btn-outline-primary" href="{{ route('ceso.ml.download', [$forecastRun, 'type' => 'json']) }}"><i class="fas fa-file-code"></i> results.json</a>
            <a class="btn btn-sm btn-outline-primary" href="{{ route('ceso.ml.download', [$forecastRun, 'type' => 'csv']) }}"><i class="fas fa-file-csv"></i> Forecast comparison (CSV)</a>
        @endif
    </div>
</div>
