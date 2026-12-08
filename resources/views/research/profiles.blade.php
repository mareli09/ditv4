@extends($layout)

@section('title', 'Expert validation profiles')

@section('content')
@php
    $pct = fn ($v) => $v === null ? '—' : number_format($v * 100, 1) . '%';
    $num = fn ($v, $d = 2) => $v === null ? '—' : number_format($v, $d);
    $classes = config('ml.classes');
@endphp
<div class="container-fluid">
    <h3 class="fw-bold mb-1"><i class="fas fa-user-check me-2"></i>Expert validation profiles</h3>
    <p class="text-muted small mb-3">
        45 synthetic activities (15 per simulated class) drawn from the <strong>holdout set</strong> of the latest synthetic
        training run, so the model never saw them: model-vs-expert results are out-of-sample. Experts score each profile with
        the rubric; the cards never show the simulated class, the model prediction or rater labels.
        Rubric content validity (I-CVI, S-CVI/Ave) is computed separately in a spreadsheet.
    </p>
    <x-synthetic-banner :show="true" />

    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @if(session('error'))<div class="alert alert-danger">{{ session('error') }}</div>@endif
    @if(session('import_errors'))
        <div class="alert alert-warning small" id="import-errors">
            <ul class="mb-0">
                @foreach(session('import_errors') as $line => $msgs)
                    <li>{{ $line ? "Line {$line}: " : '' }}{{ implode('; ', $msgs) }}</li>
                @endforeach
            </ul>
        </div>
    @endif
    @if($errors->any())<div class="alert alert-danger small">{{ $errors->first() }}</div>@endif

    <div class="row g-3 mb-4">
        <div class="col-lg-6">
            <div class="card shadow-sm h-100">
                <div class="card-header bg-light"><strong>1. Profiles</strong></div>
                <div class="card-body small">
                    @if($profiles->isEmpty())
                        <p class="mb-2">No profiles yet.</p>
                    @else
                        <p class="mb-2"><strong>{{ $profiles->count() }}</strong> profiles from run
                            <code>{{ substr($profiles->first()->ml_run_id, 0, 8) }}</code>
                            ({{ config('ml.algorithms.' . ($profiles->first()->model_prediction['algorithm'] ?? '')) ?? '—' }}).</p>
                    @endif
                    @if(!$sourceRun)
                        <p class="text-danger mb-0">No synthetic training run with holdout predictions yet: IT trains on the synthetic data first (IT → ML → Train).</p>
                    @elseif(!$hasRatings)
                        <form method="POST" action="{{ route('research.profiles.make') }}">
                            @csrf
                            <button class="btn btn-primary btn-sm"><i class="fas fa-wand-magic-sparkles me-1"></i>
                                {{ $profiles->isEmpty() ? 'Create the 45 profiles' : 'Rebuild from the latest run' }}</button>
                            <span class="text-muted ms-2">Source: run {{ substr($sourceRun->id, 0, 8) }}, seed 42.</span>
                        </form>
                    @else
                        <details>
                            <summary class="text-muted">Rebuild (deletes the imported expert ratings)</summary>
                            <form method="POST" action="{{ route('research.profiles.make') }}" class="mt-2 d-flex gap-2">
                                @csrf <input type="hidden" name="force" value="1">
                                <input name="confirm" class="form-control form-control-sm" style="max-width: 160px" placeholder="Type REBUILD">
                                <button class="btn btn-outline-danger btn-sm">Rebuild</button>
                            </form>
                        </details>
                    @endif
                </div>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="card shadow-sm h-100">
                <div class="card-header bg-light"><strong>2. Send to the experts &nbsp;·&nbsp; 3. Import their sheets</strong></div>
                <div class="card-body small">
                    @if($profiles->isEmpty())
                        <p class="text-muted mb-0">Available once the profiles exist.</p>
                    @else
                        <div class="d-flex flex-wrap gap-2 mb-3">
                            <a class="btn btn-outline-primary btn-sm" href="{{ route('research.profiles.cards') }}" target="_blank">
                                <i class="fas fa-print me-1"></i>Printable cards (Print → Save as PDF)</a>
                            @foreach($expertCodes as $code)
                                <a class="btn btn-outline-secondary btn-sm" href="{{ route('research.profiles.sheet', ['expert' => $code]) }}">
                                    <i class="fas fa-file-csv me-1"></i>Rating sheet {{ $code }}</a>
                            @endforeach
                        </div>
                        <form method="POST" action="{{ route('research.profiles.import') }}" enctype="multipart/form-data" class="d-flex gap-2 align-items-center">
                            @csrf
                            <input type="file" name="sheet" accept=".csv,text/csv" class="form-control form-control-sm" required>
                            <button class="btn btn-primary btn-sm text-nowrap"><i class="fas fa-upload me-1"></i>Import sheet</button>
                        </form>
                        <p class="text-muted mt-2 mb-0">Each criterion is scored 1–4 (rubric {{ config('ml.rubric_version') }}). The sheet is checked
                            first: if any row is invalid, nothing is imported. Re-importing a sheet replaces that expert's earlier scores.</p>
                    @endif
                </div>
            </div>
        </div>
    </div>

    @if($report)
    <div class="card shadow-sm mb-4" id="expert-report">
        <div class="card-header bg-light d-flex justify-content-between align-items-center">
            <strong>4. Report</strong>
            <a class="btn btn-sm btn-outline-primary" href="{{ route('research.profiles.report') }}"><i class="fas fa-file-code"></i> JSON</a>
        </div>
        <div class="card-body small">
            @if($report['n_rated'] === 0)
                <p class="text-muted mb-0">No expert ratings imported yet.</p>
            @else
                <p class="mb-2">Rated profiles: <strong>{{ $report['n_rated'] }}</strong> / {{ $report['n_profiles'] }} ·
                    experts: {{ collect($report['ratings_per_expert'])->map(fn ($n, $e) => "{$e} ({$n})")->implode(', ') }} ·
                    rated by all experts: {{ $report['n_complete'] }}.</p>
                <div class="row g-3">
                    <div class="col-md-4">
                        <div class="border rounded p-2 h-100">
                            <div class="text-muted">Fleiss' κ among experts</div>
                            <div class="fs-4 fw-bold" id="fleiss-kappa">{{ $num($report['fleiss_kappa']) }}</div>
                            <div>{{ $report['fleiss_band'] }}</div>
                            @foreach($report['pairwise'] as $pw)
                                <div class="text-muted">Cohen's κ {{ $pw['a'] }}–{{ $pw['b'] }}: {{ $num($pw['kappa']) }} (n={{ $pw['n'] }})</div>
                            @endforeach
                        </div>
                    </div>
                    @foreach(['consensus_vs_simulated' => ['Expert consensus vs simulated label', 'rows = simulated, columns = experts'],
                              'model_vs_consensus' => ['Model vs expert consensus (out-of-sample)', 'rows = experts, columns = model']] as $key => [$title, $axes])
                        @php $m = $report[$key]; @endphp
                        <div class="col-md-4">
                            <div class="border rounded p-2 h-100" id="{{ $key }}">
                                <div class="fw-semibold">{{ $title }}</div>
                                <div>Agreement {{ $pct($m['accuracy']) }} · macro-F1 {{ $num($m['f1_macro']) }} · κ {{ $num($m['kappa']) }}</div>
                                <table class="table table-sm table-bordered text-center mt-2 mb-1">
                                    <thead><tr><th></th>@foreach($classes as $c)<th>{{ $c }}</th>@endforeach</tr></thead>
                                    <tbody>@foreach($classes as $i => $c)
                                        <tr><th>{{ $c }}</th>@foreach($m['confusion_matrix'][$i] as $v)<td>{{ $v }}</td>@endforeach</tr>
                                    @endforeach</tbody>
                                </table>
                                <div class="text-muted">{{ $axes }}</div>
                            </div>
                        </div>
                    @endforeach
                </div>
                <p class="text-muted mt-2 mb-0">Consensus: {{ $report['consensus_rule'] }}. Model vs simulated label on the same profiles:
                    macro-F1 {{ $num($report['model_vs_simulated']['f1_macro']) }}. Mean rubric total by simulated class:
                    {{ collect($report['mean_total_by_simulated_class'])->map(fn ($v, $c) => "{$c} " . ($v ?? '—'))->implode(', ') }}.</p>
            @endif
        </div>
    </div>
    @endif

    @if($profiles->isNotEmpty())
    <div class="card shadow-sm mb-4">
        <div class="card-header bg-light"><strong>Profiles</strong> <span class="small text-muted">(simulated class and prediction are visible to the researcher only)</span></div>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0 small" id="profile-table">
                <thead class="table-light"><tr><th>Code</th><th>Program type</th><th>Community</th><th>Beneficiaries</th>
                    <th>Simulated</th><th>Model</th><th>Expert ratings</th></tr></thead>
                <tbody>
                @foreach($profiles as $p)
                    <tr>
                        <td>{{ $p->profile_code }}</td><td>{{ $p->profile['program_type'] }}</td>
                        <td>{{ $p->profile['partner_community_type'] }}</td><td>{{ $p->profile['beneficiary_group'] }}</td>
                        <td>{{ $p->simulated_class }}</td><td>{{ $p->model_prediction['predicted_class'] ?? '—' }}</td>
                        <td>{{ $p->ratings_count }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </div>
    @endif
</div>
@endsection
