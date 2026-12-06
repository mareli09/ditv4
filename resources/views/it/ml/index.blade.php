@extends('layouts.it')

@section('title', 'ML Management')

@section('content')
<h3 class="fw-bold mb-3"><i class="fas fa-brain me-2"></i>ML Management</h3>

@if(session('success'))
    <div class="alert alert-success">{{ session('success') }}</div>
@endif
@if($errors->any())
    <div class="alert alert-danger">@foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>
@endif

<x-synthetic-banner :show="$stats['synthetic'] > 0" />

<div class="row g-3 mb-4">
    {{-- Python health --}}
    <div class="col-lg-4">
        <div class="card shadow-sm h-100">
            <div class="card-header bg-light d-flex justify-content-between align-items-center">
                <strong><i class="fab fa-python me-1"></i> Python health</strong>
                <button class="btn btn-sm btn-outline-secondary" id="healthRefresh">Re-check</button>
            </div>
            <div class="card-body small" id="healthBody">
                @if($health['ok'] ?? false)
                    <div class="text-success fw-bold mb-2"><i class="fas fa-circle-check"></i> Python {{ $health['python'] }} ready</div>
                    <table class="table table-sm mb-0">
                        @foreach($health['libraries'] ?? [] as $lib => $ver)
                            <tr><td>{{ $lib }}</td><td class="{{ $ver ? '' : 'text-danger' }}">{{ $ver ?? 'MISSING' }}</td></tr>
                        @endforeach
                    </table>
                @else
                    <div class="text-danger fw-bold mb-2"><i class="fas fa-circle-xmark"></i> Python not ready</div>
                    <p class="mb-1">{{ $health['error'] ?? implode('; ', $health['errors'] ?? []) }}</p>
                    <code class="d-block">python -m venv ml/.venv<br>ml/.venv/Scripts/pip install -r ml/requirements.txt</code>
                    <p class="mt-2 mb-0 text-muted">Dashboards keep working from stored results while Python is down.</p>
                @endif
            </div>
        </div>
    </div>

    {{-- Data status --}}
    <div class="col-lg-4">
        <div class="card shadow-sm h-100">
            <div class="card-header bg-light"><strong><i class="fas fa-database me-1"></i> Data</strong></div>
            <div class="card-body small">
                <table class="table table-sm mb-3">
                    <tr><td>Activities</td><td class="text-end">{{ number_format($stats['activities']) }}</td></tr>
                    <tr><td>… synthetic</td><td class="text-end">{{ number_format($stats['synthetic']) }}</td></tr>
                    <tr><td>Final labels (all / real)</td><td class="text-end">{{ number_format($stats['labeled']) }} / {{ number_format($stats['labeledReal']) }}</td></tr>
                    <tr><td>Consented comments</td><td class="text-end">{{ number_format($stats['comments']) }}</td></tr>
                    <tr><td>Analysed comments</td><td class="text-end">{{ number_format($stats['analysed']) }}</td></tr>
                </table>
                <form method="POST" action="{{ route('it.ml.analyze') }}">
                    @csrf
                    <button class="btn btn-sm btn-outline-primary w-100"><i class="fas fa-comments me-1"></i> Analyze feedback (sentiment + topics)</button>
                </form>
            </div>
        </div>
    </div>

    {{-- Synthetic demo --}}
    <div class="col-lg-4">
        <div class="card shadow-sm h-100">
            <div class="card-header bg-light"><strong><i class="fas fa-flask me-1"></i> Synthetic demonstration data</strong></div>
            <div class="card-body small">
                <p>520 coded activities from 4 schools with ~6,300 comments and two simulated rater labels each.
                    For demonstrations only — never mixed with real records in a training run.</p>
                @if(!$allowSynthetic)
                    <div class="alert alert-secondary py-2 mb-0">Disabled (ML_ALLOW_SYNTHETIC=false).</div>
                @elseif($stats['synthetic'] === 0)
                    <form method="POST" action="{{ route('it.ml.synthetic.load') }}">
                        @csrf
                        <button class="btn btn-sm btn-warning w-100">Load synthetic demo</button>
                    </form>
                @endif
                @if($stats['synthetic'] > 0)
                    <form method="POST" action="{{ route('it.ml.synthetic.purge') }}" onsubmit="return confirm('Delete every synthetic record and every synthetic training run?')">
                        @csrf @method('DELETE')
                        <button class="btn btn-sm btn-outline-danger w-100 mt-2">Purge synthetic data</button>
                    </form>
                @endif
            </div>
        </div>
    </div>
</div>

<div class="row g-3 mb-4">
    {{-- Historical import --}}
    <div class="col-lg-6">
        <div class="card shadow-sm h-100">
            <div class="card-header bg-light"><strong><i class="fas fa-file-import me-1"></i> Import historical records (CSV)</strong></div>
            <div class="card-body small">
                <form method="POST" action="{{ route('it.ml.import') }}" enctype="multipart/form-data">
                    @csrf
                    <div class="mb-2">
                        <label class="form-label">activities.csv</label>
                        <input type="file" name="activities_csv" accept=".csv" class="form-control form-control-sm" required>
                    </div>
                    <div class="mb-2">
                        <label class="form-label">comments.csv <span class="text-muted">(optional: activity_code, comment)</span></label>
                        <input type="file" name="comments_csv" accept=".csv" class="form-control form-control-sm">
                    </div>
                    <p class="text-muted mb-2">Headers: <code>{{ implode(', ', \App\Services\OutreachImportService::ACTIVITY_HEADERS) }}</code>.
                        Labels are not imported — they are produced by two CESO raters. You will see a validation preview before anything is saved.</p>
                    <button class="btn btn-sm btn-primary">Upload and preview</button>
                </form>
            </div>
        </div>
    </div>

    {{-- Train --}}
    <div class="col-lg-6">
        <div class="card shadow-sm h-100">
            <div class="card-header bg-light"><strong><i class="fas fa-gears me-1"></i> Train and compare models</strong></div>
            <div class="card-body small">
                <p>Random Forest, SVM, Naïve Bayes and KNN with nested repeated stratified CV (25 folds), a 20% holdout test,
                    Friedman/Wilcoxon tests, ablation, leave-one-institution-out and a learning curve. Requires at least
                    {{ $minPerClass }} labeled activities per class.</p>
                <form method="POST" action="{{ route('it.ml.train') }}" class="d-flex gap-2 flex-wrap align-items-end">
                    @csrf
                    <div>
                        <label class="form-label">Model</label>
                        <select name="task" class="form-select form-select-sm">
                            <option value="classify">Effectiveness classifier</option>
                            <option value="forecast">Early forecast (pre-activity, exploratory)</option>
                        </select>
                    </div>
                    <div>
                        <label class="form-label">Records</label>
                        <select name="data" class="form-select form-select-sm">
                            <option value="real">Real records only</option>
                            @if($allowSynthetic)<option value="synthetic" @selected($stats['synthetic'] > 0 && $stats['labeledReal'] === 0)>Synthetic demo only</option>@endif
                            <option value="mixed">Mixed (allow-mixed, recorded in the run)</option>
                        </select>
                    </div>
                    <button class="btn btn-sm btn-success"><i class="fas fa-play me-1"></i> Train</button>
                </form>
                <p class="text-muted mt-2 mb-0">Runs in the queue (<code>php artisan queue:work</code> must be running).
                    The early forecast uses only information available before an activity (§23 A3) and is compared with
                    majority-class and stratified-random baselines. Pilot records are never used for training.</p>
            </div>
        </div>
    </div>
</div>

{{-- Runs history --}}
<div class="card shadow-sm mb-4">
    <div class="card-header bg-light d-flex justify-content-between align-items-center">
        <strong><i class="fas fa-clock-rotate-left me-1"></i> Training runs</strong>
        <span class="small">
            @if($activeModel)
                Active classifier: <strong>{{ $activeModel->algorithmName() }}</strong> (run {{ substr($activeModel->ml_run_id, 0, 8) }}, activated {{ $activeModel->activated_at?->format('M d, Y H:i') }})
            @else
                <span class="text-muted">No active classifier</span>
            @endif
            ·
            @if($activeForecastModel)
                Active early forecast: <strong>{{ $activeForecastModel->algorithmName() }}</strong> (run {{ substr($activeForecastModel->ml_run_id, 0, 8) }})
            @else
                <span class="text-danger">No active early-forecast model — pilot registrations cannot be forecast</span>
            @endif
        </span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover mb-0 align-middle small">
            <thead class="table-light">
                <tr><th>Run</th><th>Model</th><th>Status</th><th>Data</th><th>n</th><th>Best model</th><th>Started</th><th>Finished</th><th class="text-end">Actions</th></tr>
            </thead>
            <tbody>
            @forelse($runs as $run)
                @php($model = $run->models->first())
                <tr>
                    <td><code>{{ substr($run->id, 0, 8) }}</code></td>
                    <td>{!! $run->isForecast() ? '<span class="badge bg-warning text-dark">early forecast</span>' : '<span class="badge bg-light text-dark border">classifier</span>' !!}</td>
                    <td>
                        <span class="badge run-status bg-{{ ['queued' => 'secondary', 'running' => 'info', 'succeeded' => 'success', 'failed' => 'danger'][$run->status] }}"
                              data-run="{{ $run->id }}" data-status="{{ $run->status }}">{{ $run->status }}</span>
                    </td>
                    <td>{{ $run->params['data'] ?? ($run->uses_synthetic ? 'synthetic' : 'real') }}</td>
                    <td>{{ $run->n_samples ?? '—' }}</td>
                    <td>{{ $model ? $model->algorithmName() : '—' }}</td>
                    <td>{{ $run->started_at?->format('M d H:i') ?? '—' }}</td>
                    <td>{{ $run->finished_at?->format('M d H:i') ?? '—' }}</td>
                    <td class="text-end text-nowrap">
                        <button class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#log-{{ $run->id }}">Log</button>
                        @if($run->status === 'succeeded')
                            <a class="btn btn-sm btn-outline-primary" href="{{ $run->isForecast() ? route('ceso.ml.index') . '#early-forecast' : route('ceso.ml.index', ['run' => $run->id]) }}">Results</a>
                        @endif
                        @if($model && !$model->is_active)
                            <form method="POST" action="{{ route('it.ml.models.activate', $model) }}" class="d-inline">
                                @csrf
                                <button class="btn btn-sm btn-success">Activate</button>
                            </form>
                        @elseif($model?->is_active)
                            <span class="badge bg-success">active</span>
                        @endif
                        @if(!in_array($run->status, ['queued', 'running']) && !$model?->is_active)
                            <form method="POST" action="{{ route('it.ml.runs.destroy', $run) }}" class="d-inline" onsubmit="return confirm('Delete this run and its files?')">
                                @csrf @method('DELETE')
                                <button class="btn btn-sm btn-outline-danger"><i class="fas fa-trash"></i></button>
                            </form>
                        @endif
                    </td>
                </tr>
                <tr class="collapse" id="log-{{ $run->id }}">
                    <td colspan="9">
                        @if($run->error)<div class="alert alert-danger py-2 mb-2" style="white-space: pre-wrap;">{{ $run->error }}</div>@endif
                        <pre class="bg-dark text-light p-2 mb-0 small run-log" data-run="{{ $run->id }}" style="max-height: 300px; overflow:auto;">{{ $run->log ?: 'No log yet.' }}</pre>
                    </td>
                </tr>
            @empty
                <tr><td colspan="9" class="text-center text-muted py-3">No training runs yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="p-2">{{ $runs->links('pagination::bootstrap-5') }}</div>
</div>
@endsection

@push('scripts')
<script>
document.getElementById('healthRefresh')?.addEventListener('click', async (e) => {
    e.target.disabled = true;
    const r = await fetch('{{ route('it.ml.health') }}', { headers: { 'Accept': 'application/json' } });
    const h = await r.json();
    const body = document.getElementById('healthBody');
    body.innerHTML = h.ok
        ? `<div class="text-success fw-bold mb-2"><i class="fas fa-circle-check"></i> Python ${h.python} ready</div>` +
          Object.entries(h.libraries || {}).map(([k, v]) => `<div>${k}: ${v ?? '<span class="text-danger">MISSING</span>'}</div>`).join('')
        : `<div class="text-danger fw-bold"><i class="fas fa-circle-xmark"></i> ${h.error || (h.errors || []).join('; ')}</div>`;
    e.target.disabled = false;
});

// Poll queued/running runs every 5 seconds
(function poll() {
    const pending = [...document.querySelectorAll('.run-status')].filter(b => ['queued', 'running'].includes(b.dataset.status));
    if (!pending.length) return;
    setTimeout(async () => {
        for (const badge of pending) {
            const r = await fetch(`{{ url('it/ml/runs') }}/${badge.dataset.run}/status`, { headers: { 'Accept': 'application/json' } });
            if (!r.ok) continue;
            const s = await r.json();
            const log = document.querySelector(`.run-log[data-run="${s.id}"]`);
            if (log && s.log) { log.textContent = s.log; log.scrollTop = log.scrollHeight; }
            if (s.status !== badge.dataset.status) {
                if (['succeeded', 'failed'].includes(s.status)) { window.location.reload(); return; }
                badge.dataset.status = s.status; badge.textContent = s.status;
                badge.className = 'badge run-status bg-' + ({ queued: 'secondary', running: 'info' }[s.status] || 'secondary');
            }
        }
        poll();
    }, 5000);
})();
</script>
@endpush
