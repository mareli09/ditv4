@extends(auth()->user()->role === 'IT' ? 'layouts.it' : 'layouts.ceso')

@section('title', 'ML Results')

@push('styles')
<style>
    .crisp { display: flex; gap: 6px; flex-wrap: wrap; }
    .crisp .step { flex: 1 1 140px; background: #fff; border: 1px solid #dbe2ea; border-top: 4px solid #2563eb; border-radius: 6px; padding: 8px 10px; }
    .crisp .step .n { font-size: .7rem; color: #64748b; text-transform: uppercase; letter-spacing: .04em; }
    .crisp .step .t { font-weight: 600; font-size: .9rem; }
    .crisp .step .d { font-size: .78rem; color: #475569; }
    .chart-box { position: relative; height: 300px; }
    .cm td { width: 33%; text-align: center; font-weight: 600; }
    .best-row { background: #eef6ff !important; }
    .metric-best { font-weight: 700; }
</style>
@endpush

@section('content')
<div class="container-fluid">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <h3 class="fw-bold mb-0"><i class="fas fa-brain me-2"></i>ML Results — which models are best and why</h3>
        @if($runs->isNotEmpty())
        <form method="GET" class="d-flex gap-2 align-items-center">
            <label class="small text-muted">Run</label>
            <select name="run" class="form-select form-select-sm" onchange="this.form.submit()">
                @foreach($runs as $r)
                    <option value="{{ $r->id }}" @selected($run && $run->id === $r->id)>
                        {{ $r->finished_at?->format('M d, Y H:i') }} · {{ substr($r->id, 0, 8) }} · n={{ $r->n_samples }}{{ $r->uses_synthetic ? ' · synthetic' : '' }}
                    </option>
                @endforeach
            </select>
        </form>
        @endif
    </div>

    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif

    {{-- 1. Banner + disclaimer --}}
    <x-synthetic-banner :show="$run?->uses_synthetic ?? false" />
    <x-ml-disclaimer />

    @if(!$run)
        <div class="card shadow-sm"><div class="card-body text-center text-muted py-5">
            <i class="fas fa-circle-info fa-2x mb-3"></i>
            <p class="mb-0">No trained model yet — ask IT to train one.</p>
        </div></div>
    @else
    @php
        $data = $results['data'] ?? [];
        $sel = $results['selection'] ?? [];
        $names = config('ml.algorithms');
        $classes = config('ml.classes');
        $metrics = ['accuracy' => 'Accuracy', 'precision_macro' => 'Precision (macro)', 'recall_macro' => 'Recall (macro)', 'f1_macro' => 'F1 (macro)'];
        $nFolds = $results['cv_protocol']['n_folds'] ?? count($best?->fold_f1 ?? []);
        $colBest = [];
        foreach (array_keys($metrics) as $k) { $colBest[$k] = $modelResults->max(fn ($m) => $m->cv_metrics[$k][0]); }
        $colBest['low'] = $modelResults->max(fn ($m) => $m->cv_metrics['recall_per_class']['LOW'][0]);
        $colBest['holdout'] = $modelResults->max(fn ($m) => $m->holdout_metrics['f1_macro']);
        $colBest['fit'] = $modelResults->min('fit_seconds');
        $fr = $results['stats']['friedman'] ?? [];
        $abl = $results['ablation'] ?? [];
        $curve = $results['learning_curve'] ?? [];
        $canEditTopics = Gate::allows('ml.label');
        $chartModels = $modelResults->map(fn ($m) => ['name' => $m->algorithmName(), 'cv' => $m->cv_metrics, 'folds' => $m->fold_f1, 'best' => $m->is_best])->values();
        $phases = [
            ['Business understanding', 'Target: effectiveness class (HIGH / MODERATE / LOW) for decision support.'],
            ['Data understanding', ($data['n'] ?? 0) . ' labeled activities, ' . number_format($data['n_comments'] ?? 0) . ' comments, κ = ' . (isset($data['rater_kappa']) ? number_format($data['rater_kappa'], 2) : 'n/a') . '.'],
            ['Data preparation', 'Anonymized export, rating-scale harmonization, NLP features, one-hot + scaling.'],
            ['Modeling', '4 algorithms, nested CV (' . $nFolds . ' outer folds) with grid search.'],
            ['Evaluation', 'CV comparison, Friedman/Wilcoxon, holdout test, ablation, LOIO, learning curve.'],
            ['Deployment', ($runModel?->is_active ? 'Active model: ' : 'Saved model: ') . ($runModel ? $runModel->algorithmName() : '—') . ($runModel?->is_active ? '' : ' (IT activates it)') . '.'],
        ];
    @endphp

    @foreach($results['warnings'] ?? [] as $w)
        <div class="alert {{ str_contains($w, 'leakage') ? 'alert-danger' : 'alert-warning' }} py-2 small"><i class="fas fa-triangle-exclamation me-1"></i>{{ $w }}</div>
    @endforeach

    {{-- 2. CRISP-DM stepper --}}
    <div class="crisp mb-4">
        @foreach($phases as $i => [$t, $d])
            <div class="step"><div class="n">Phase {{ $i + 1 }}</div><div class="t">{{ $t }}</div><div class="d">{{ $d }}</div></div>
        @endforeach
    </div>

    {{-- 3. Data summary --}}
    <div class="row g-3 mb-4">
        <div class="col-6 col-lg-2"><div class="card shadow-sm h-100 text-center"><div class="card-body p-2">
            <div class="fs-3 fw-bold text-primary">{{ $data['n'] ?? '—' }}</div><div class="small text-muted">labeled activities</div></div></div></div>
        <div class="col-6 col-lg-2"><div class="card shadow-sm h-100 text-center"><div class="card-body p-2">
            <div class="fs-3 fw-bold">{{ $data['n_train'] ?? '—' }} / {{ $data['n_holdout'] ?? '—' }}</div><div class="small text-muted">train / holdout (80/20 stratified)</div></div></div></div>
        <div class="col-6 col-lg-2"><div class="card shadow-sm h-100 text-center"><div class="card-body p-2">
            <div class="fs-3 fw-bold">{{ isset($data['rater_kappa']) ? number_format($data['rater_kappa'], 2) : '—' }}</div>
            <div class="small text-muted">rater κ ({{ \App\Services\LabelingService::kappaBand($data['rater_kappa'] ?? null) }})</div></div></div></div>
        <div class="col-6 col-lg-2"><div class="card shadow-sm h-100 text-center"><div class="card-body p-2">
            <div class="fs-3 fw-bold">{{ count($data['feature_list'] ?? []) }}</div><div class="small text-muted">features used</div></div></div></div>
        <div class="col-12 col-lg-4"><div class="card shadow-sm h-100"><div class="card-body p-2">
            <div class="small text-muted mb-1">Class distribution</div>
            @php($total = max(1, array_sum($data['class_distribution'] ?? [])))
            <div class="progress" style="height: 22px;">
                @foreach($classes as $c)
                    @php($n = $data['class_distribution'][$c] ?? 0)
                    <div class="progress-bar bg-{{ ['HIGH' => 'success', 'MODERATE' => 'warning', 'LOW' => 'danger'][$c] }} {{ $c === 'MODERATE' ? 'text-dark' : '' }}"
                         style="width: {{ 100 * $n / $total }}%">{{ $c }} {{ $n }}</div>
                @endforeach
            </div>
            <details class="small mt-2"><summary>Features</summary><code>{{ implode(', ', $data['feature_list'] ?? []) }}</code></details>
        </div></div></div>
    </div>

    {{-- 4. Best model --}}
    @if($best)
    <div class="card shadow-sm mb-4" style="border-left: 5px solid #198754;">
        <div class="card-body">
            <div class="d-flex justify-content-between flex-wrap gap-2">
                <div>
                    <div class="text-muted small">Best model for this run (rule: {{ str_replace('_', ' ', $sel['rule_applied'] ?? '') }})</div>
                    <h4 class="fw-bold mb-1">{{ $best->algorithmName() }}</h4>
                </div>
                <div class="text-end">
                    <div class="text-muted small">Holdout macro-F1</div>
                    <div class="fs-2 fw-bold text-success">{{ number_format($best->holdout_metrics['f1_macro'], 2) }}</div>
                </div>
            </div>
            <h6 class="mt-2">Why</h6>
            <ul class="mb-2">@foreach($sel['reasons'] ?? [] as $reason)<li>{{ $reason }}</li>@endforeach</ul>
            @if(!empty($sel['others']))
                <h6 class="mt-3">Why the others ranked lower</h6>
                <ul class="mb-0 small">@foreach($sel['ranking'] as $algo) @if(isset($sel['others'][$algo]))<li>{{ $sel['others'][$algo] }}</li>@endif @endforeach</ul>
            @endif
        </div>
    </div>
    @endif

    {{-- 5. Comparison table --}}
    <div class="card shadow-sm mb-4">
        <div class="card-header bg-light d-flex justify-content-between">
            <strong>Model comparison ({{ $nFolds }}-fold nested CV mean ± SD; holdout on {{ $data['n_holdout'] ?? '?' }} activities)</strong>
            <a class="btn btn-sm btn-outline-secondary" href="{{ route('ceso.ml.download', [$run, 'type' => 'csv']) }}"><i class="fas fa-file-csv"></i> CSV</a>
        </div>
        <div class="table-responsive">
            <table class="table table-sm mb-0 align-middle small">
                <thead class="table-light"><tr>
                    <th>Rank</th><th>Algorithm</th>@foreach($metrics as $label)<th>{{ $label }}</th>@endforeach
                    <th>LOW recall</th><th>Holdout F1</th><th>Fit time (s)</th>
                </tr></thead>
                <tbody>
                @foreach($modelResults as $m)
                    <tr class="{{ $m->is_best ? 'best-row' : '' }}">
                        <td>{{ $m->rank }}</td>
                        <td>{{ $m->algorithmName() }} @if($m->is_best)<span class="badge bg-success">best</span>@endif</td>
                        @foreach(array_keys($metrics) as $k)
                            <td class="{{ $m->cv_metrics[$k][0] == $colBest[$k] ? 'metric-best' : '' }}">{{ number_format($m->cv_metrics[$k][0], 3) }} ± {{ number_format($m->cv_metrics[$k][1], 3) }}</td>
                        @endforeach
                        <td class="{{ $m->cv_metrics['recall_per_class']['LOW'][0] == $colBest['low'] ? 'metric-best' : '' }}">{{ number_format($m->cv_metrics['recall_per_class']['LOW'][0], 3) }}</td>
                        <td class="{{ $m->holdout_metrics['f1_macro'] == $colBest['holdout'] ? 'metric-best' : '' }}">{{ number_format($m->holdout_metrics['f1_macro'], 3) }}</td>
                        <td class="{{ $m->fit_seconds == $colBest['fit'] ? 'metric-best' : '' }}">{{ number_format($m->fit_seconds, 2) }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <div class="card-footer small text-muted">Selection uses mean CV macro-F1 (classes are imbalanced and each matters equally), not accuracy. Holdout numbers are the final reported results.</div>
    </div>

    <div class="row g-3 mb-4">
        {{-- 6. Grouped bar chart --}}
        <div class="col-lg-7">
            <div class="card shadow-sm h-100">
                <div class="card-header bg-light d-flex justify-content-between"><strong>CV metrics by model (mean ± SD)</strong>
                    <button class="btn btn-sm btn-outline-secondary" data-chart-download="metricsChart" data-filename="model_metrics"><i class="fas fa-image"></i> PNG</button></div>
                <div class="card-body"><div class="chart-box"><canvas id="metricsChart"></canvas></div></div>
            </div>
        </div>
        {{-- 7. Strip chart --}}
        <div class="col-lg-5">
            <div class="card shadow-sm h-100">
                <div class="card-header bg-light d-flex justify-content-between"><strong>Macro-F1 of each CV fold</strong>
                    <button class="btn btn-sm btn-outline-secondary" data-chart-download="foldChart" data-filename="fold_f1"><i class="fas fa-image"></i> PNG</button></div>
                <div class="card-body"><div class="chart-box"><canvas id="foldChart"></canvas></div>
                    <p class="small text-muted mb-0 mt-2">Each dot is one of the {{ $nFolds }} outer folds; a tighter cloud means a more stable model.</p></div>
            </div>
        </div>
    </div>

    {{-- 8. Statistical tests --}}
    <div class="card shadow-sm mb-4">
        <div class="card-header bg-light"><strong>Statistical comparison</strong></div>
        <div class="card-body small">
            @if(($fr['p'] ?? null) !== null)
                <p class="mb-2">Friedman χ² = <strong>{{ number_format($fr['statistic'], 2) }}</strong>, p = <strong>{{ sprintf('%.3g', $fr['p']) }}</strong>.
                    {{ $fr['p'] < 0.05
                        ? 'The four models do not perform equally across the CV folds; pairwise tests below show which differences matter.'
                        : 'There is no significant difference among the four models across the CV folds.' }}</p>
            @else
                <p class="mb-2">The Friedman test could not be computed for this run.</p>
            @endif
            @if(!empty($results['stats']['pairwise']))
                <table class="table table-sm w-auto mb-2">
                    <thead><tr><th>Comparison (Wilcoxon signed-rank)</th><th>p</th><th>Holm-adjusted p</th><th>Reading</th></tr></thead>
                    <tbody>@foreach($results['stats']['pairwise'] as $p)
                        <tr><td>{{ $names[$p['a']] ?? $p['a'] }} vs {{ $names[$p['b']] ?? $p['b'] }}</td><td>{{ sprintf('%.3g', $p['p'] ?? $p['p_holm']) }}</td>
                            <td>{{ sprintf('%.3g', $p['p_holm']) }}</td><td>{{ $p['p_holm'] < 0.05 ? 'significantly different' : 'not significantly different' }}</td></tr>
                    @endforeach</tbody>
                </table>
            @endif
            <p class="text-muted mb-0">Note: CV folds are not fully independent (they share training data), so these p-values are indicative.</p>
        </div>
    </div>

    {{-- 9. Confusion matrices --}}
    <div class="card shadow-sm mb-4">
        <div class="card-header bg-light"><strong>Confusion matrices (holdout; rows = actual, columns = predicted)</strong></div>
        <div class="card-body">
            <div class="row g-3">
                @foreach($modelResults as $m)
                    @php($cm = $m->confusion_matrix ?? [[0,0,0],[0,0,0],[0,0,0]])
                    @php($max = max(1, max(array_map('max', $cm))))
                    <div class="col-md-6 col-xl-3">
                        <div class="fw-semibold small mb-1">{{ $m->algorithmName() }} @if($m->is_best)<span class="badge bg-success">best</span>@endif</div>
                        <table class="table table-bordered table-sm cm small mb-1">
                            <thead><tr><th></th>@foreach($classes as $c)<th class="text-center">{{ $c }}</th>@endforeach</tr></thead>
                            <tbody>
                            @foreach($cm as $i => $row)
                                @php($rowSum = max(1, array_sum($row)))
                                <tr><th>{{ $classes[$i] }}</th>
                                    @foreach($row as $j => $v)
                                        <td title="{{ round(100 * $v / $rowSum) }}% of actual {{ $classes[$i] }}"
                                            style="background: rgba({{ $i === $j ? '25,135,84' : '220,53,69' }}, {{ round(0.08 + 0.75 * $v / $max, 2) }}); color: {{ $v / $max > 0.55 ? '#fff' : '#111' }}">{{ $v }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                        <div class="small text-muted">Total {{ array_sum(array_map('array_sum', $cm)) }} · accuracy {{ number_format($m->holdout_metrics['accuracy'], 2) }}</div>
                    </div>
                @endforeach
            </div>
        </div>
    </div>

    <div class="row g-3 mb-4">
        {{-- 10. Per-class report for the best model --}}
        <div class="col-lg-5">
            <div class="card shadow-sm h-100">
                <div class="card-header bg-light"><strong>Per-class results — {{ $best?->algorithmName() }} (holdout)</strong></div>
                <table class="table table-sm mb-0 small">
                    <thead class="table-light"><tr><th>Class</th><th>Precision</th><th>Recall</th><th>F1</th><th>Support</th></tr></thead>
                    <tbody>@foreach($classes as $c) @php($pc = $best?->holdout_metrics['per_class'][$c] ?? [])
                        <tr><td><x-class-badge :value="$c" /> <span class="text-muted">{{ config('ml.class_names.' . $c) }}</span></td>
                            <td>{{ number_format($pc['precision'] ?? 0, 2) }}</td><td>{{ number_format($pc['recall'] ?? 0, 2) }}</td>
                            <td>{{ number_format($pc['f1'] ?? 0, 2) }}</td><td>{{ $pc['support'] ?? 0 }}</td></tr>
                    @endforeach</tbody>
                </table>
            </div>
        </div>
        {{-- 11. Ablation --}}
        <div class="col-lg-7">
            <div class="card shadow-sm h-100">
                <div class="card-header bg-light d-flex justify-content-between"><strong>Ablation: does NLP help? ({{ $best?->algorithmName() }})</strong>
                    <button class="btn btn-sm btn-outline-secondary" data-chart-download="ablationChart" data-filename="ablation"><i class="fas fa-image"></i> PNG</button></div>
                <div class="card-body">
                    <div class="chart-box" style="height: 220px;"><canvas id="ablationChart"></canvas></div>
                    @if(isset($abl['combined'], $abl['structured_only']))
                        <p class="small mb-0 mt-2">Adding NLP features changed macro-F1 by <strong>{{ sprintf('%+.2f', $abl['combined'][0] - $abl['structured_only'][0]) }}</strong>
                            ({{ number_format($abl['structured_only'][0], 2) }} structured-only → {{ number_format($abl['combined'][0], 2) }} combined).</p>
                    @endif
                </div>
            </div>
        </div>
    </div>

    <div class="row g-3 mb-4">
        {{-- 12. Leave-one-institution-out --}}
        @if(!empty($results['loio']))
        <div class="col-lg-6">
            <div class="card shadow-sm h-100">
                <div class="card-header bg-light d-flex justify-content-between"><strong>Leave-one-institution-out (macro-F1)</strong>
                    <button class="btn btn-sm btn-outline-secondary" data-chart-download="loioChart" data-filename="loio"><i class="fas fa-image"></i> PNG</button></div>
                <div class="card-body"><div class="chart-box" style="height: 240px;"><canvas id="loioChart"></canvas></div>
                    <p class="small text-muted mb-0 mt-2">Trained on all other schools and tested on the held-out school: how well the model transfers to an institution it has not seen.</p></div>
            </div>
        </div>
        @endif
        {{-- 13. Learning curve --}}
        <div class="col-lg-{{ empty($results['loio']) ? 12 : 6 }}">
            <div class="card shadow-sm h-100">
                <div class="card-header bg-light d-flex justify-content-between"><strong>Learning curve ({{ $best?->algorithmName() }})</strong>
                    <button class="btn btn-sm btn-outline-secondary" data-chart-download="curveChart" data-filename="learning_curve"><i class="fas fa-image"></i> PNG</button></div>
                <div class="card-body"><div class="chart-box" style="height: 240px;"><canvas id="curveChart"></canvas></div>
                    <p class="small mb-0 mt-2">
                        @if(($results['learning_curve_reading'] ?? '') === 'still_rising')
                            <strong>Still rising</strong> → more labeled data is likely to help; state the dataset size as a limitation.
                        @else
                            <strong>Flattening</strong> → the current dataset size appears adequate for this model.
                        @endif
                    </p></div>
            </div>
        </div>
    </div>

    {{-- 14. Feature contribution --}}
    @if(!empty($results['importance']))
    <div class="card shadow-sm mb-4">
        <div class="card-header bg-light d-flex justify-content-between"><strong>Feature contribution <span class="badge bg-light text-dark border">Explainability (optional)</span></strong>
            <button class="btn btn-sm btn-outline-secondary" data-chart-download="importanceChart" data-filename="feature_importance"><i class="fas fa-image"></i> PNG</button></div>
        <div class="card-body"><div class="chart-box" style="height: 380px;"><canvas id="importanceChart"></canvas></div>
            <p class="small text-muted mb-0 mt-2">Permutation importance on the holdout set: the drop in macro-F1 when a feature's values are shuffled (top 15).</p></div>
    </div>
    @endif

    {{-- 15. Algorithm notes --}}
    <div class="row g-3 mb-4">
        @foreach(config('ml.algorithm_notes') as $algo => $note)
            <div class="col-md-6 col-xl-3">
                <div class="card shadow-sm h-100 {{ $best?->algorithm === $algo ? 'border-success' : '' }}">
                    <div class="card-body small"><h6 class="fw-bold">{{ $names[$algo] }}</h6><p class="mb-0">{{ $note }}</p></div>
                </div>
            </div>
        @endforeach
    </div>

    {{-- 16. NLP topics --}}
    <div class="card shadow-sm mb-4">
        <div class="card-header bg-light"><strong>NLP topics (TF-IDF + NMF{{ $topicSet?->ml_run_id ? ', fitted on the training comments of this run' : '' }})</strong></div>
        <div class="table-responsive">
            <table class="table table-sm mb-0 align-middle small">
                <thead class="table-light"><tr><th>#</th><th>Top terms</th><th>Name (CESO)</th><th>Concern category</th>@if($canEditTopics)<th></th>@endif</tr></thead>
                <tbody>
                @forelse($topicSet?->topics ?? [] as $t)
                    <tr>
                        <td>topic_{{ $t->topic_index }}</td>
                        <td>{{ implode(', ', $t->top_terms) }}</td>
                        @if($canEditTopics)
                            <td><input name="label" form="topic-{{ $t->id }}" class="form-control form-control-sm" value="{{ $t->label }}" maxlength="100" placeholder="Name this topic"></td>
                            <td><select name="concern_category" form="topic-{{ $t->id }}" class="form-select form-select-sm">
                                <option value="">—</option>
                                @foreach(config('ml.concern_categories') as $cat)<option value="{{ $cat }}" @selected($t->concern_category === $cat)>{{ $cat }}</option>@endforeach
                            </select></td>
                            <td><form method="POST" action="{{ route('ceso.nlp-topics.update', $t) }}" id="topic-{{ $t->id }}">
                                @csrf @method('PUT')
                                <button class="btn btn-sm btn-outline-primary">Save</button>
                            </form></td>
                        @else
                            <td>{{ $t->label ?? '—' }}</td><td>{{ $t->concern_category ?? '—' }}</td>
                        @endif
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-center text-muted py-3">No topics for this run.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    {{-- 17. Downloads --}}
    <div class="card shadow-sm mb-4">
        <div class="card-body d-flex gap-2 flex-wrap align-items-center">
            <strong class="me-2">Downloads for the manuscript:</strong>
            <a class="btn btn-sm btn-outline-primary" href="{{ route('ceso.ml.download', [$run, 'type' => 'json']) }}"><i class="fas fa-file-code"></i> results.json</a>
            <a class="btn btn-sm btn-outline-primary" href="{{ route('ceso.ml.download', [$run, 'type' => 'csv']) }}"><i class="fas fa-file-csv"></i> Comparison table (CSV)</a>
            <a class="btn btn-sm btn-outline-primary" href="{{ route('ceso.ml.download', [$run, 'type' => 'dataset']) }}"><i class="fas fa-table"></i> Anonymized dataset (CSV)</a>
            <span class="small text-muted">Each chart has its own PNG button.</span>
        </div>
        <div class="card-footer small text-muted">
            Run {{ $run->id }} · seed {{ $results['seed'] ?? '—' }} · scikit-learn {{ $results['sklearn_version'] ?? '—' }} ·
            dataset SHA-256 {{ substr($run->dataset_sha256 ?? '', 0, 16) }}… · {{ $results['elapsed_seconds'] ?? '—' }} s.
            ML validation shown here is separate from the ISO/IEC 25010 and TAM questionnaires.
        </div>
    </div>
    @endif

    @include('ceso.ml.partials.sensitivity')

    @include('ceso.ml.partials.forecast')
</div>
@endsection

@if($run)
@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const { makeChart, jitter, MODEL_COLORS } = window.MlCharts;
    const models = @json($chartModels);
    const metricKeys = ['accuracy', 'precision_macro', 'recall_macro', 'f1_macro'];
    const metricLabels = ['Accuracy', 'Precision (macro)', 'Recall (macro)', 'F1 (macro)'];

    makeChart('metricsChart', {
        type: 'bar',
        data: { labels: metricLabels, datasets: models.map((m, i) => ({
            label: m.name, backgroundColor: MODEL_COLORS[i % 4],
            data: metricKeys.map(k => m.cv[k][0]), errors: metricKeys.map(k => m.cv[k][1]) })) },
        options: { scales: { y: { min: 0, max: 1, title: { display: true, text: 'score' } } },
                   plugins: { tooltip: { callbacks: { label: c => `${c.dataset.label}: ${c.raw.toFixed(3)} ± ${c.dataset.errors[c.dataIndex].toFixed(3)}` } } } },
    });

    makeChart('foldChart', {
        type: 'scatter',
        data: { datasets: models.map((m, i) => ({
            label: m.name, backgroundColor: MODEL_COLORS[i % 4] + 'b0', pointRadius: 4,
            data: (m.folds || []).map((v, j) => ({ x: i + jitter(i, j), y: v })) })) },
        options: { scales: {
            x: { min: -0.5, max: models.length - 0.5, ticks: { stepSize: 1, callback: v => models[v] ? models[v].name : '' } },
            y: { title: { display: true, text: 'macro-F1' } } },
            plugins: { legend: { display: false }, tooltip: { callbacks: { label: c => `${c.dataset.label}: ${c.raw.y.toFixed(3)}` } } } },
    });

    const abl = @json($results['ablation'] ?? null);
    if (abl) {
        const keys = ['structured_only', 'nlp_only', 'combined'];
        makeChart('ablationChart', {
            type: 'bar',
            data: { labels: ['Structured only', 'NLP only', 'Combined'], datasets: [{ label: 'macro-F1',
                data: keys.map(k => abl[k] ? abl[k][0] : null), errors: keys.map(k => abl[k] ? abl[k][1] : null),
                backgroundColor: ['#94a3b8', '#0ea5e9', '#198754'] }] },
            options: { indexAxis: 'x', plugins: { legend: { display: false } }, scales: { y: { min: 0, max: 1 } } },
        });
    }

    const loio = @json($results['loio'] ?? []);
    if (loio.length) {
        makeChart('loioChart', {
            type: 'bar',
            data: { labels: loio.map(r => `${r.institution} (n=${r.n_test})`), datasets: [{ label: 'macro-F1 on held-out school', data: loio.map(r => r.f1_macro), backgroundColor: '#8b5cf6' }] },
            options: { plugins: { legend: { display: false } }, scales: { y: { min: 0, max: 1 } } },
        });
    }

    const curve = @json($curve);
    if (curve.length) {
        makeChart('curveChart', {
            type: 'line',
            data: { labels: curve.map(r => r.train_size), datasets: [
                { label: '+1 SD', data: curve.map(r => r.f1_mean + r.f1_sd), borderWidth: 0, pointRadius: 0, fill: false },
                { label: '−1 SD', data: curve.map(r => r.f1_mean - r.f1_sd), borderWidth: 0, pointRadius: 0, fill: '-1', backgroundColor: 'rgba(37,99,235,0.15)' },
                { label: 'mean macro-F1', data: curve.map(r => r.f1_mean), borderColor: '#2563eb', backgroundColor: '#2563eb', tension: 0.2 } ] },
            options: { plugins: { legend: { labels: { filter: i => i.text === 'mean macro-F1' } } },
                       scales: { x: { title: { display: true, text: 'training examples' } }, y: { min: 0, max: 1, title: { display: true, text: 'macro-F1 (5-fold CV)' } } } },
        });
    }

    const imp = @json($results['importance'] ?? []);
    if (imp.length) {
        makeChart('importanceChart', {
            type: 'bar',
            data: { labels: imp.map(r => r.feature), datasets: [{ label: 'drop in macro-F1', data: imp.map(r => r.mean), backgroundColor: '#f97316' }] },
            options: { indexAxis: 'y', plugins: { legend: { display: false } } },
        });
    }
});
</script>
@endpush
@endif
