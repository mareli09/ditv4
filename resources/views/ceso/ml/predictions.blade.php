@extends('layouts.ceso')

@section('title', 'ML Predictions')

@section('content')
<div class="container-fluid">
    <h3 class="fw-bold mb-3"><i class="fas fa-bullseye me-2"></i>Predictions</h3>

    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger">@foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>@endif

    <x-synthetic-banner :show="$showsSynthetic" />
    <x-ml-disclaimer />

    <div class="card shadow-sm mb-3">
        <div class="card-body d-flex flex-wrap gap-3 align-items-center justify-content-between">
            <div class="small">
                @if($activeModel)
                    Active model: <strong>{{ $activeModel->algorithmName() }}</strong> (run {{ substr($activeModel->ml_run_id, 0, 8) }}).
                    {{ $pending }} completed activities have no final label.
                @else
                    <span class="text-muted">No trained model yet — ask IT to train and activate one.</span>
                @endif
                @if($lastPredict)
                    <div class="mt-1 {{ $lastPredict['ok'] ? 'text-success' : 'text-danger' }}">
                        Last run {{ $lastPredict['at'] }}: {{ $lastPredict['ok'] ? $lastPredict['predicted'] . ' activities classified.' : $lastPredict['error'] }}
                    </div>
                @endif
            </div>
            @if($activeModel)
            <form method="POST" action="{{ route('ceso.ml.predict') }}" class="d-flex gap-2 align-items-center">
                @csrf
                <div class="form-check small">
                    <input class="form-check-input" type="checkbox" name="include_labeled" value="1" id="incl">
                    <label class="form-check-label" for="incl">Also classify labeled activities (actual vs predicted)</label>
                </div>
                <button class="btn btn-primary btn-sm"><i class="fas fa-play me-1"></i>Classify activities</button>
            </form>
            @endif
        </div>
    </div>

    <form method="GET" class="row g-2 mb-3">
        <div class="col-auto">
            <select name="class" class="form-select form-select-sm">
                <option value="">All predicted classes</option>
                @foreach(config('ml.classes') as $c)<option value="{{ $c }}" @selected(request('class') === $c)>{{ $c }}</option>@endforeach
            </select>
        </div>
        <div class="col-auto">
            <select name="program_type" class="form-select form-select-sm">
                <option value="">All program types</option>
                @foreach(config('ml.program_types') as $t)<option value="{{ $t }}" @selected(request('program_type') === $t)>{{ $t }}</option>@endforeach
            </select>
        </div>
        <div class="col-auto">
            <select name="labeled" class="form-select form-select-sm">
                <option value="">Labeled and unlabeled</option>
                <option value="no" @selected(request('labeled') === 'no')>Unlabeled only</option>
                <option value="yes" @selected(request('labeled') === 'yes')>Labeled only (compare)</option>
            </select>
        </div>
        <div class="col-auto"><button class="btn btn-sm btn-outline-secondary">Filter</button></div>
    </form>

    <div class="card shadow-sm">
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0 align-middle small">
                <thead class="table-light"><tr>
                    <th>Activity</th><th>Program type</th><th>Date</th><th>Predicted</th><th style="min-width: 200px;">Probabilities</th><th>Final label</th><th>Match</th>
                </tr></thead>
                <tbody>
                @forelse($predictions as $p)
                    @php($final = $p->activity?->label?->final_class)
                    <tr>
                        <td><a href="{{ route('ceso.activities.show', $p->activity_id) }}">{{ $p->activity?->title }}</a></td>
                        <td>{{ $p->activity?->program_type ?? '—' }}</td>
                        <td>{{ $p->activity?->start_date?->format('M Y') }}</td>
                        <td><x-class-badge :value="$p->predicted_class" /></td>
                        <td>
                            <div class="progress" style="height: 14px;">
                                @foreach(config('ml.classes') as $c)
                                    @php($v = (float) ($p->probabilities[$c] ?? 0))
                                    <div class="progress-bar bg-{{ ['HIGH' => 'success', 'MODERATE' => 'warning', 'LOW' => 'danger'][$c] }}"
                                         style="width: {{ round(100 * $v) }}%" title="{{ $c }} {{ round(100 * $v) }}%"></div>
                                @endforeach
                            </div>
                            <span class="text-muted">H {{ round(100 * ($p->probabilities['HIGH'] ?? 0)) }}% · M {{ round(100 * ($p->probabilities['MODERATE'] ?? 0)) }}% · L {{ round(100 * ($p->probabilities['LOW'] ?? 0)) }}%</span>
                        </td>
                        <td><x-class-badge :value="$final" /></td>
                        <td>
                            @if($final)
                                {!! $final === $p->predicted_class ? '<span class="text-success">✓</span>' : '<span class="text-danger">✗</span>' !!}
                            @else
                                <span class="text-muted">—</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-center text-muted py-4">
                        {{ $activeModel ? 'No predictions yet — click "Classify activities".' : 'No trained model yet — ask IT to train one.' }}
                    </td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-footer small text-muted">
            Labeled activities were part of the model's training data, so their match rate is in-sample and optimistic; use the holdout results on the ML Results page for evaluation.
        </div>
    </div>
    <div class="mt-3">{{ $predictions->links('pagination::bootstrap-5') }}</div>
</div>
@endsection
