{{-- 18. Sensitivity analysis (CLAUDE.md §23 B4): null-signal and label-noise controls on the synthetic generator. --}}
<div class="card shadow-sm mb-4" id="sensitivity">
    <div class="card-header bg-light d-flex justify-content-between align-items-center flex-wrap gap-2">
        <strong><i class="fas fa-flask me-1"></i> Sensitivity analysis: does the pipeline find only what is there?</strong>
        @if($sensitivity)
            <button class="btn btn-sm btn-outline-secondary" data-chart-download="sensitivityChart" data-filename="sensitivity"><i class="fas fa-image"></i> PNG</button>
        @endif
    </div>
    <div class="card-body small">
        @if(!$sensitivity)
            <p class="text-muted mb-0">Not run yet. IT runs <code>php artisan ml:sensitivity</code> on the server after a synthetic training run
                (it takes 10–30 minutes); the results then appear here.</p>
        @else
            @php
                $sNames = config('ml.algorithms');
                $sRef = $sensitivity['reference_algorithm'] ?? 'random_forest';
                $fsLabels = ['structured_only' => 'Structured only', 'nlp_only' => 'NLP only', 'combined' => 'Combined',
                    'nlp_text_only' => 'NLP text only*'];
                $sets = array_merge($sensitivity['feature_sets'], $sensitivity['diagnostic_feature_sets'] ?? []);
                $f = fn ($pair) => is_array($pair) ? number_format($pair[0], 3) . ' ± ' . number_format($pair[1], 3) : '—';
            @endphp
            <x-synthetic-banner :show="true" />
            @foreach($sensitivity['warnings'] ?? [] as $w)
                <div class="alert alert-warning py-2"><i class="fas fa-triangle-exclamation me-1"></i>{{ $w }}</div>
            @endforeach
            <p class="mb-2">The synthetic data are regenerated under controlled changes and the same feature builder and models
                are rerun. <strong>Null signal</strong>: comments are made unrelated to activity quality, so NLP features should
                fall to chance and add nothing. <strong>Label noise</strong>: the simulated raters disagree more, so all scores
                should fall. This shows the results come from signal in the data, not from the pipeline itself.</p>
            @if(!empty($sensitivity['readings']))
                <ul class="mb-3" id="sensitivity-readings">@foreach($sensitivity['readings'] as $r)<li>{{ $r }}</li>@endforeach</ul>
            @endif
            <div class="chart-box mb-3" style="height: 300px;"><canvas id="sensitivityChart"></canvas></div>
            <p class="text-muted mb-2">Chart: {{ $sNames[$sRef] ?? $sRef }} (the main run's selected model when it is RF or SVM);
                bars = mean macro-F1 over seeds with SD whiskers, dashed line = chance (stratified random).</p>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-2" id="sensitivity-table">
                    <thead class="table-light"><tr>
                        <th>Condition</th><th>Model</th>
                        @foreach($sets as $fs)<th>{{ $fsLabels[$fs] ?? $fs }}</th>@endforeach
                        <th>Chance</th><th>Rater κ</th><th>Sentiment gap HIGH−LOW</th>
                    </tr></thead>
                    <tbody>
                    @foreach($sensitivity['conditions'] as $c)
                        @foreach($sensitivity['algorithms'] as $i => $algo)
                            <tr>
                                @if($i === 0)
                                    <td rowspan="{{ count($sensitivity['algorithms']) }}"><strong>{{ $c['label'] }}</strong></td>
                                @endif
                                <td>{{ $sNames[$algo] ?? $algo }}</td>
                                @foreach($sets as $fs)
                                    <td>{{ $f($sensitivity['results'][$c['key']][$algo][$fs] ?? null) }}</td>
                                @endforeach
                                @if($i === 0)
                                    @php $d = $sensitivity['diagnostics'][$c['key']] ?? []; @endphp
                                    <td rowspan="{{ count($sensitivity['algorithms']) }}">{{ $f($sensitivity['chance'][$c['key']] ?? null) }}</td>
                                    <td rowspan="{{ count($sensitivity['algorithms']) }}">{{ $f($d['rater_kappa'] ?? null) }}</td>
                                    <td rowspan="{{ count($sensitivity['algorithms']) }}">{{ $f($d['sentiment_gap_high_low'] ?? null) }}</td>
                                @endif
                            </tr>
                        @endforeach
                    @endforeach
                    </tbody>
                </table>
            </div>
            @if(in_array('nlp_text_only', $sets, true))
                <p class="text-muted mb-2">* Diagnostic, not part of the main ablation: the NLP features without the comment count
                    (<code>n_comments</code>). The number of comments follows attendance and response rate, so it can carry
                    activity quality even when the comment text carries none; this column separates what comments <em>say</em>
                    from <em>how many</em> there are.</p>
            @endif
            <div class="d-flex gap-2 flex-wrap align-items-center">
                <a class="btn btn-sm btn-outline-primary" href="{{ route('ceso.ml.sensitivity.download', ['type' => 'json']) }}"><i class="fas fa-file-code"></i> sensitivity.json</a>
                <a class="btn btn-sm btn-outline-primary" href="{{ route('ceso.ml.sensitivity.download', ['type' => 'csv']) }}"><i class="fas fa-file-csv"></i> Table (CSV)</a>
            </div>
        @endif
    </div>
    @if($sensitivity)
        <div class="card-footer small text-muted">
            Seeds {{ implode(', ', $sensitivity['seeds'] ?? []) }} · n = {{ $sensitivity['n'] ?? '—' }} per dataset ·
            {{ $sensitivity['protocol']['cv'] ?? '' }} · hyperparameters:
            {{ ($sensitivity['params_source']['run_id'] ?? null) ? 'main run ' . substr($sensitivity['params_source']['run_id'], 0, 8) : 'defaults' }}
            · {{ \Illuminate\Support\Carbon::parse($sensitivity['generated_at'])->format('M d, Y H:i') }} · {{ $sensitivity['elapsed_seconds'] ?? '—' }} s.
        </div>
    @endif
</div>

@if($sensitivity)
@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    if (!window.MlCharts) return;
    const { makeChart } = window.MlCharts;
    const s = @json($sensitivity);
    const ref = s.reference_algorithm || 'random_forest';
    const colors = { structured_only: '#94a3b8', nlp_only: '#0ea5e9', combined: '#198754', nlp_text_only: '#bae6fd' };
    const labels = { structured_only: 'Structured only', nlp_only: 'NLP only', combined: 'Combined',
                     nlp_text_only: 'NLP text only (diagnostic)' };
    const conds = s.conditions;
    const sets = s.feature_sets.concat(s.diagnostic_feature_sets || []);
    const datasets = sets.map(fs => ({
        label: labels[fs] || fs, backgroundColor: colors[fs] || '#64748b',
        data: conds.map(c => s.results[c.key][ref][fs][0]),
        errors: conds.map(c => s.results[c.key][ref][fs][1]),
    }));
    datasets.push({ type: 'line', label: 'Chance', data: conds.map(c => s.chance[c.key][0]),
        borderColor: '#dc3545', borderDash: [6, 4], pointRadius: 3, fill: false });
    makeChart('sensitivityChart', {
        type: 'bar',
        data: { labels: conds.map(c => c.label), datasets },
        options: { scales: { y: { min: 0, max: 1, title: { display: true, text: 'macro-F1' } } } },
    });
});
</script>
@endpush
@endif
