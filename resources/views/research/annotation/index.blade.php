@extends($layout)

@section('title', 'Sentiment annotation')

@section('content')
@php
    $pct = fn ($v) => $v === null ? '—' : number_format($v * 100, 1) . '%';
    $num = fn ($v, $d = 2) => $v === null ? '—' : number_format($v, $d);
@endphp
<div class="container-fluid">
    <h3 class="fw-bold mb-1"><i class="fas fa-tags me-2"></i>Sentiment annotation</h3>
    <p class="text-muted small mb-3">
        Two annotators label a stratified random sample of research-eligible pilot comments (consent and age 18+) as positive,
        neutral or negative, blind to each other and to the lexicon. Disagreements get a consensus label. The report compares the
        lexicon (VADER + Filipino lexicon) with the human labels, separately for real and synthetic comments.
    </p>

    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @if(session('error'))<div class="alert alert-danger">{{ session('error') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger small">{{ $errors->first() }}</div>@endif

    <div class="row g-3 mb-4">
        <div class="col-lg-5">
            <div class="card shadow-sm h-100">
                <div class="card-header bg-light"><strong>New annotation set</strong></div>
                <div class="card-body small">
                    <p class="mb-2">Available: <strong id="real-pool">{{ $realPool }}</strong> research-eligible pilot comments ·
                        {{ $syntheticPool }} synthetic comments for top-up.</p>
                    <form method="POST" action="{{ route('research.annotation.store') }}">
                        @csrf
                        <div class="mb-2"><label class="form-label mb-0">Name</label>
                            <input name="name" class="form-control form-control-sm" value="{{ old('name', 'Pilot comments ' . now()->format('Y-m-d')) }}" required></div>
                        <div class="mb-2"><label class="form-label mb-0">Sample size (seed 42, stratified by institution)</label>
                            <input type="number" name="sample_size" min="10" max="2000" class="form-control form-control-sm" value="{{ old('sample_size', $defaultSample) }}" required></div>
                        <div class="row g-2 mb-2">
                            @foreach(['annotator_1_id' => 'Annotator 1', 'annotator_2_id' => 'Annotator 2'] as $field => $lbl)
                                <div class="col"><label class="form-label mb-0">{{ $lbl }}</label>
                                    <select name="{{ $field }}" class="form-select form-select-sm" required>
                                        <option value="">—</option>
                                        @foreach($annotators as $u)
                                            <option value="{{ $u->id }}" @selected(old($field) == $u->id)>{{ $u->name }} ({{ $u->role }})</option>
                                        @endforeach
                                    </select></div>
                            @endforeach
                        </div>
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" name="topup" value="1" id="topup" @checked(old('topup'))>
                            <label class="form-check-label" for="topup">Top up with synthetic comments if there are fewer real comments
                                (flagged and reported separately)</label>
                        </div>
                        <button class="btn btn-primary btn-sm"><i class="fas fa-plus me-1"></i>Create set</button>
                    </form>
                </div>
            </div>
        </div>
        <div class="col-lg-7">
            <div class="card shadow-sm h-100">
                <div class="card-header bg-light"><strong>Sets</strong></div>
                <div class="table-responsive">
                    <table class="table table-sm small mb-0 align-middle" id="annotation-sets">
                        <thead class="table-light"><tr><th>Set</th><th>Real</th><th>Synthetic</th><th>Annotators</th><th>Status</th></tr></thead>
                        <tbody>
                        @forelse($sets as $s)
                            <tr @class(['table-primary' => $set && $set->id === $s->id])>
                                <td><a href="{{ route('research.annotation', ['set' => $s->id]) }}">{{ $s->name }}</a></td>
                                <td>{{ $s->n_real }}</td><td>{{ $s->n_synthetic }}</td>
                                <td>{{ $s->annotator1?->name }}, {{ $s->annotator2?->name }}</td>
                                <td>{{ $s->closed_at ? 'Closed' : 'Open' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-muted">No annotation sets yet.</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    @if($set && $report)
        @if($set->n_synthetic > 0)
            <x-synthetic-banner :show="true" />
        @endif
        <div class="card shadow-sm mb-4" id="annotation-report">
            <div class="card-header bg-light d-flex flex-wrap gap-2 justify-content-between align-items-center">
                <strong>{{ $set->name }}</strong>
                <div class="d-flex gap-2">
                    <a class="btn btn-sm btn-outline-secondary" href="{{ route('research.annotation.consensus', $set) }}">
                        <i class="fas fa-handshake me-1"></i>Disagreements ({{ $report['groups']['real']['n_disagreements'] + $report['groups']['synthetic']['n_disagreements'] }})</a>
                    <a class="btn btn-sm btn-outline-primary" href="{{ route('research.annotation.download', [$set, 'format' => 'json']) }}"><i class="fas fa-file-code"></i> JSON</a>
                    <a class="btn btn-sm btn-outline-primary" href="{{ route('research.annotation.download', [$set, 'format' => 'csv']) }}"><i class="fas fa-file-csv"></i> CSV</a>
                    <form method="POST" action="{{ route('research.annotation.close', $set) }}">@csrf
                        <button class="btn btn-sm btn-outline-dark">{{ $set->closed_at ? 'Reopen' : 'Close set' }}</button></form>
                </div>
            </div>
            <div class="card-body small">
                <p class="mb-2">Progress: {{ $set->annotator1?->name }} {{ $report['progress']['annotator_1'] }}/{{ $report['progress']['total'] }} ·
                    {{ $set->annotator2?->name }} {{ $report['progress']['annotator_2'] }}/{{ $report['progress']['total'] }} ·
                    seed {{ $set->seed }} · strata: {{ collect($report['strata'])->map(fn ($n, $c) => "{$c} ({$n})")->implode(', ') ?: '—' }}</p>
                @foreach($report['warnings'] as $w)<div class="alert alert-warning py-1 px-2 mb-2">{{ $w }}</div>@endforeach
                <div class="row g-3">
                    @foreach(['real' => 'Real pilot comments', 'synthetic' => 'Synthetic comments (top-up)'] as $g => $title)
                        @php $r = $report['groups'][$g]; $m = $r['lexicon_vs_final']; @endphp
                        @continue($g === 'synthetic' && $r['n_items'] === 0)
                        <div class="col-lg-6">
                            <div class="border rounded p-2 h-100" id="group-{{ $g }}">
                                <div class="fw-semibold mb-1">{{ $title }} <span class="text-muted">(n = {{ $r['n_items'] }})</span></div>
                                <div>Annotator agreement: {{ $pct($r['annotator_agreement']) }} · Cohen's κ
                                    <strong class="annotator-kappa">{{ $num($r['annotator_kappa']) }}</strong> ({{ $r['annotator_kappa_band'] }}),
                                    n = {{ $r['n_double_labeled'] }}</div>
                                <div>Disagreements {{ $r['n_disagreements'] }} · consensus pending {{ $r['n_consensus_pending'] }} ·
                                    final labels {{ $r['n_final'] }}
                                    ({{ collect($r['final_distribution'])->map(fn ($n, $l) => "{$l} {$n}")->implode(', ') }})</div>
                                @if($m)
                                    <div class="mt-2"><strong>Lexicon vs human label:</strong> accuracy <span class="lexicon-accuracy">{{ $pct($m['accuracy']) }}</span> ·
                                        macro-F1 {{ $num($m['f1_macro']) }} · κ {{ $num($m['kappa']) }} (n = {{ $m['n'] }}@if($r['n_without_lexicon']), {{ $r['n_without_lexicon'] }} not yet analyzed by the lexicon @endif)</div>
                                    <table class="table table-sm table-bordered text-center mt-2 mb-1">
                                        <thead><tr><th class="text-start">human ↓ / lexicon →</th>@foreach($m['labels'] as $l)<th>{{ $l }}</th>@endforeach<th>recall</th></tr></thead>
                                        <tbody>@foreach($m['labels'] as $i => $l)
                                            <tr><th class="text-start">{{ $l }}</th>@foreach($m['confusion_matrix'][$i] as $v)<td>{{ $v }}</td>@endforeach
                                                <td>{{ $num($m['per_label'][$l]['recall']) }}</td></tr>
                                        @endforeach</tbody>
                                    </table>
                                @else
                                    <div class="text-muted mt-2">Lexicon comparison appears once both annotators have labeled comments
                                        (and disagreements have a consensus label).</div>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
                <p class="text-muted mt-2 mb-0">Final label = the shared label when both annotators agree, otherwise the consensus label.
                    Lexicon thresholds: positive ≥ 0.05, negative ≤ −0.05 (compound score).</p>
            </div>
        </div>
    @endif
</div>
@endsection
