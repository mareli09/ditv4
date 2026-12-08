@extends($layout)

@section('title', 'External validation (pilot)')

@section('content')
@php
    $pct = fn ($v) => $v === null ? '—' : number_format($v * 100, 1) . '%';
    $num = fn ($v, $d = 2) => $v === null ? '—' : number_format($v, $d);
    $ci = fn ($c) => $c ? '[' . number_format($c[0], 2) . ', ' . number_format($c[1], 2) . ']' : '';
    $classes = config('ml.classes');
@endphp
<div class="container-fluid">
    <h3 class="fw-bold mb-1"><i class="fas fa-clipboard-check me-2"></i>External validation (pilot)</h3>
    <p class="text-muted small mb-3">
        Completed pilot activities with a final two-rater label, compared with the active classifier's prediction and with the
        early forecast locked at registration. Pilot activities are validation data only: they never train or refit a model.
        Classifier features use research-eligible feedback only (consent and age 18+).
    </p>
    <x-ml-disclaimer />

    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @if(session('error'))<div class="alert alert-danger">{{ session('error') }}</div>@endif

    <div class="card shadow-sm mb-4">
        <div class="card-body small d-flex flex-wrap gap-3 align-items-center">
            <div><strong id="eligible-count">{{ $eligible }}</strong> completed pilot activities with a final label
                (target {{ config('ml.pilot_min_activities') }}).</div>
            <form method="POST" action="{{ route('research.pilot.validation.run') }}">
                @csrf
                <button class="btn btn-primary btn-sm" @disabled($eligible === 0)><i class="fas fa-play me-1"></i>
                    {{ $results ? 'Re-run the evaluation' : 'Run the evaluation' }}</button>
            </form>
            @if($results)
                <span class="text-muted">Last run {{ \Illuminate\Support\Carbon::parse($results['generated_at'])->timezone(config('app.timezone'))->format('Y-m-d H:i') }} ·
                    {{ number_format($results['n_boot']) }} bootstrap resamples, seed {{ $results['seed'] }}</span>
                <a class="btn btn-outline-primary btn-sm" href="{{ route('research.pilot.validation.download', ['format' => 'json']) }}"><i class="fas fa-file-code"></i> JSON</a>
                <a class="btn btn-outline-primary btn-sm" href="{{ route('research.pilot.validation.download', ['format' => 'csv']) }}"><i class="fas fa-file-csv"></i> CSV</a>
            @endif
        </div>
    </div>

    @if(!$results)
        <div class="card shadow-sm"><div class="card-body text-center text-muted py-5">
            No evaluation yet. It becomes meaningful once pilot activities are completed and both raters have labeled them.
        </div></div>
    @else
        @foreach($results['warnings'] as $w)
            <div class="alert alert-warning small py-2 validation-warning">{{ $w }}</div>
        @endforeach
        @if(($results['models']['classifier']['uses_synthetic'] ?? false))
            <div class="alert alert-info small py-2">The active classifier was trained on synthetic data; these figures test how it transfers to real pilot activities.</div>
        @endif

        <div class="row g-3 mb-4">
            @foreach(['classifier' => 'Classifier vs consensus label', 'forecast' => 'Early forecast vs consensus label'] as $key => $title)
                @php $m = $results[$key]; $model = $results['models'][$key] ?? null; @endphp
                <div class="col-lg-6">
                    <div class="card shadow-sm h-100" id="validation-{{ $key }}">
                        <div class="card-header bg-light"><strong>{{ $title }}</strong>
                            @if($model)<span class="small text-muted">· {{ config('ml.algorithms.' . $model['algorithm']) ?? $model['algorithm'] }} {{ $model['version'] }}</span>@endif
                        </div>
                        <div class="card-body small">
                            @if(!$m)
                                <p class="text-muted mb-0">{{ $key === 'forecast' ? 'No locked forecasts among these activities.' : 'No classifier predictions (no active classifier).' }}</p>
                            @else
                                <div class="row text-center g-2 mb-2">
                                    <div class="col"><div class="text-muted">n</div><div class="fs-5 fw-bold">{{ $m['n'] }}</div></div>
                                    <div class="col"><div class="text-muted">Agreement</div><div class="fs-5 fw-bold">{{ $pct($m['accuracy']) }}</div>
                                        <div class="text-muted">{{ $ci($m['ci95']['accuracy'] ?? null) }}</div></div>
                                    <div class="col"><div class="text-muted">Macro-F1</div><div class="fs-5 fw-bold metric-f1">{{ $num($m['f1_macro']) }}</div>
                                        <div class="text-muted">{{ $ci($m['ci95']['f1_macro'] ?? null) }}</div></div>
                                    <div class="col"><div class="text-muted">Baseline ({{ $m['baseline']['class'] }})</div><div class="fs-5 fw-bold">{{ $num($m['baseline']['f1_macro']) }}</div>
                                        <div class="text-muted">gain {{ $m['f1_gain_over_baseline'] >= 0 ? '+' : '' }}{{ $num($m['f1_gain_over_baseline']) }} {{ $ci($m['ci95']['f1_gain_over_baseline'] ?? null) }}</div></div>
                                </div>
                                <table class="table table-sm table-bordered text-center mb-1">
                                    <thead><tr><th class="text-start">actual ↓ / predicted →</th>@foreach($classes as $c)<th>{{ $c }}</th>@endforeach<th>recall [95% CI]</th></tr></thead>
                                    <tbody>@foreach($classes as $i => $c)
                                        <tr><th class="text-start">{{ $c }}</th>@foreach($m['confusion_matrix'][$i] as $v)<td>{{ $v }}</td>@endforeach
                                            <td>{{ $num($m['recall_per_class'][$c]) }} {{ $ci($m['ci95']['recall_per_class'][$c] ?? null) }}</td></tr>
                                    @endforeach</tbody>
                                </table>
                                <div class="text-muted">Baseline = always predicting the majority class of the model's training data ({{ $m['baseline']['source'] }}).</div>
                            @endif
                        </div>
                    </div>
                </div>
            @endforeach
        </div>

        <div class="row g-3 mb-4">
            <div class="col-lg-4">
                <div class="card shadow-sm h-100" id="rater-agreement">
                    <div class="card-header bg-light"><strong>Rater agreement (Cohen's κ)</strong></div>
                    <div class="card-body small">
                        @php $ra = $results['rater_agreement']; @endphp
                        <p class="mb-2">Overall: <strong>{{ $num($ra['overall']['kappa']) }}</strong> ({{ $ra['overall']['band'] }}, n = {{ $ra['overall']['n'] }})</p>
                        <table class="table table-sm mb-0">
                            <thead><tr><th>Institution</th><th>n</th><th>κ</th><th>Band</th></tr></thead>
                            <tbody>@forelse($ra['by_institution'] as $code => $r)
                                <tr><td>{{ $code }}</td><td>{{ $r['n'] }}</td><td>{{ $num($r['kappa']) }}</td><td>{{ $r['band'] }}</td></tr>
                            @empty<tr><td colspan="4" class="text-muted">No double-rated activities.</td></tr>@endforelse</tbody>
                        </table>
                    </div>
                </div>
            </div>
            <div class="col-lg-8">
                <div class="card shadow-sm h-100">
                    <div class="card-header bg-light"><strong>Activities</strong></div>
                    <div class="card-body small">
                        @php $c = $results['counts']; @endphp
                        <p class="mb-2">n = {{ $c['n'] }} · by institution: {{ collect($c['by_institution'])->map(fn ($n, $k) => "{$k} {$n}")->implode(', ') }} ·
                            classes: {{ collect($c['class_distribution'])->map(fn ($n, $k) => "{$k} {$n}")->implode(', ') }} ·
                            labels: {{ collect($c['label_method'])->map(fn ($n, $k) => "{$k} {$n}")->implode(', ') }}.
                            Forecasts: {{ $c['forecast_locked'] }} locked, {{ $c['forecast_missed'] }} missed, {{ $c['forecast_none'] }} none.</p>
                        @php $insts = array_keys($c['by_institution']); @endphp
                        <table class="table table-sm table-bordered mb-0" id="program-types">
                            <thead><tr><th>Program type</th>@foreach($insts as $i)<th>{{ $i }}</th>@endforeach<th>Total</th></tr></thead>
                            <tbody>@foreach($c['program_type_by_institution'] as $pt => $byInst)
                                <tr><td>{{ $pt }}</td>@foreach($insts as $i)<td>{{ $byInst[$i] ?? 0 }}</td>@endforeach<td>{{ array_sum($byInst) }}</td></tr>
                            @endforeach</tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <div class="card shadow-sm mb-4">
            <div class="card-header bg-light"><strong>Per activity</strong> <span class="small text-muted">(Researcher and IT only; codes, never names)</span></div>
            <div class="table-responsive" style="max-height: 420px">
                <table class="table table-sm small mb-0" id="validation-items">
                    <thead class="table-light"><tr><th>Activity</th><th>Institution</th><th>Program type</th><th>Consensus</th><th>Classifier</th><th>Forecast</th></tr></thead>
                    <tbody>@foreach($results['items'] as $it)
                        <tr><td>{{ $it['activity_code'] }}</td><td>{{ $it['institution'] }}</td><td>{{ $it['program_type'] ?? '—' }}</td>
                            <td>{{ $it['consensus_class'] }} <span class="text-muted">({{ $it['label_method'] }})</span></td>
                            <td @class(['text-success' => $it['classifier_class'] === $it['consensus_class'], 'text-danger' => $it['classifier_class'] && $it['classifier_class'] !== $it['consensus_class']])>{{ $it['classifier_class'] ?? '—' }}</td>
                            <td @class(['text-success' => $it['forecast_class'] === $it['consensus_class'], 'text-danger' => $it['forecast_class'] && $it['forecast_class'] !== $it['consensus_class']])>{{ $it['forecast_class'] ?? ($it['forecast_status'] ?? '—') }}</td></tr>
                    @endforeach</tbody>
                </table>
            </div>
        </div>
        <p class="small text-muted">@foreach($results['notes'] as $n){{ $n }} @endforeach</p>
    @endif
</div>
@endsection
