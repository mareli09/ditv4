@extends('layouts.ceso')

@section('title', 'Feedback Analysis')

@section('content')
<div class="container-fluid">
    <h3 class="fw-bold mb-1"><i class="fas fa-comments me-2"></i>Feedback Analysis (NLP)</h3>
    <p class="text-muted small mb-3">Preprocessing → lexicon-based sentiment (VADER + Filipino lexicon) → keyword/topic extraction (TF-IDF + NMF) → activity features for the ML model.
        Only comments given with research consent (or from approved imports) are analysed. Comments are shown without author names or ids.</p>

    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    <x-synthetic-banner :show="$showsSynthetic" />

    <div class="alert alert-info small">
        <strong>Known limitation:</strong> VADER is English-based and the Filipino lexicon is a starter list.
        @if($generatorAgreement['n'])
            On the synthetic data the lexicon labels agree with the generator's intended polarity <strong>{{ $generatorAgreement['pct'] }}%</strong> of the time ({{ number_format($generatorAgreement['n']) }} comments).
        @endif
        With real data, hand-label a sample of about 200 comments below and report the lexicon accuracy.
        For the pilot, the two-annotator study (Cohen's κ, lexicon accuracy on real comments) is on
        @if(\Illuminate\Support\Facades\Gate::allows('research.view'))
            <a href="{{ route('research.annotation') }}">Sentiment annotation</a>.
        @else
            the researcher's Sentiment annotation page.
        @endif
    </div>

    @if($totalAnalysed === 0)
        <div class="card shadow-sm"><div class="card-body text-center text-muted py-5">No comments analysed yet — ask IT to run "Analyze feedback".</div></div>
    @else
    <div class="row g-3 mb-4">
        <div class="col-md-3"><div class="card shadow-sm text-center h-100"><div class="card-body">
            <div class="fs-3 fw-bold">{{ number_format($totalAnalysed) }}</div><div class="small text-muted">analysed comments</div></div></div></div>
        <div class="col-md-3"><div class="card shadow-sm text-center h-100"><div class="card-body">
            <div class="fs-3 fw-bold">{{ sprintf('%+.2f', $meanCompound) }}</div><div class="small text-muted">average compound score (−1 … +1)</div></div></div></div>
        <div class="col-md-6"><div class="card shadow-sm h-100"><div class="card-body">
            @php($t = max(1, $distribution->sum()))
            <div class="small text-muted mb-1">Sentiment distribution</div>
            <div class="progress" style="height: 22px;">
                <div class="progress-bar bg-success" style="width: {{ 100 * ($distribution['positive'] ?? 0) / $t }}%">positive {{ round(100 * ($distribution['positive'] ?? 0) / $t) }}%</div>
                <div class="progress-bar bg-secondary" style="width: {{ 100 * ($distribution['neutral'] ?? 0) / $t }}%">neutral {{ round(100 * ($distribution['neutral'] ?? 0) / $t) }}%</div>
                <div class="progress-bar bg-danger" style="width: {{ 100 * ($distribution['negative'] ?? 0) / $t }}%">negative {{ round(100 * ($distribution['negative'] ?? 0) / $t) }}%</div>
            </div>
        </div></div></div>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-lg-7">
            <div class="card shadow-sm h-100">
                <div class="card-header bg-light d-flex justify-content-between"><strong>Sentiment by program type</strong>
                    <button class="btn btn-sm btn-outline-secondary" data-chart-download="typeChart" data-filename="sentiment_by_program_type"><i class="fas fa-image"></i> PNG</button></div>
                <div class="card-body"><div style="position: relative; height: 280px;"><canvas id="typeChart"></canvas></div></div>
            </div>
        </div>
        <div class="col-lg-5">
            <div class="card shadow-sm h-100">
                <div class="card-header bg-light"><strong>Lowest-sentiment activities</strong> <span class="small text-muted">(≥ 3 comments)</span></div>
                <table class="table table-sm mb-0 small">
                    <thead class="table-light"><tr><th>Activity</th><th>Comments</th><th>Mean</th></tr></thead>
                    <tbody>@foreach($byActivity as $a)
                        <tr><td><a href="{{ route('ceso.activities.show', $a->id) }}">{{ \Illuminate\Support\Str::limit($a->title, 40) }}</a></td><td>{{ $a->n }}</td>
                            <td class="{{ $a->mean < 0 ? 'text-danger' : '' }}">{{ sprintf('%+.2f', $a->mean) }}</td></tr>
                    @endforeach</tbody>
                </table>
            </div>
        </div>
    </div>

    {{-- Topic browser --}}
    <div class="card shadow-sm mb-4">
        <div class="card-header bg-light"><strong>Topic browser</strong> <span class="small text-muted">Name each topic and assign a concern category — recommendations on the dashboard use these categories.</span></div>
        <div class="table-responsive">
            <table class="table table-sm mb-0 align-middle small">
                <thead class="table-light"><tr><th>#</th><th>Top terms</th><th>Comments</th><th>% negative</th><th>Name</th><th>Concern category</th><th></th></tr></thead>
                <tbody>
                @forelse($topics as $topic)
                    <tr>
                        <td><a href="{{ route('ceso.feedback-analysis', ['topic' => $topic->id]) }}#comments">topic_{{ $topic->topic_index }}</a></td>
                        <td>{{ implode(', ', $topic->top_terms) }}</td>
                        <td>{{ $topic->n_comments }}</td>
                        <td>{{ round(100 * ($topicNegative[$topic->id] ?? 0)) }}%</td>
                        <td><input name="label" form="topic-{{ $topic->id }}" class="form-control form-control-sm" value="{{ $topic->label }}" maxlength="100" placeholder="e.g. Venue comfort"></td>
                        <td><select name="concern_category" form="topic-{{ $topic->id }}" class="form-select form-select-sm">
                            <option value="">—</option>
                            @foreach(config('ml.concern_categories') as $cat)<option value="{{ $cat }}" @selected($topic->concern_category === $cat)>{{ $cat }}</option>@endforeach
                        </select></td>
                        <td><form method="POST" action="{{ route('ceso.nlp-topics.update', $topic) }}" id="topic-{{ $topic->id }}">@csrf @method('PUT')
                            <button class="btn btn-sm btn-outline-primary">Save</button></form></td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-center text-muted py-3">No topics yet (needs enough comments).</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    {{-- Anonymized comment list --}}
    <div class="card shadow-sm mb-4" id="comments">
        <div class="card-header bg-light d-flex justify-content-between flex-wrap gap-2">
            <strong>Comments (anonymized)</strong>
            <form method="GET" class="d-flex gap-2" action="{{ route('ceso.feedback-analysis') }}#comments">
                <select name="label" class="form-select form-select-sm" onchange="this.form.submit()">
                    <option value="">All sentiments</option>
                    @foreach(['positive', 'neutral', 'negative'] as $l)<option value="{{ $l }}" @selected(request('label') === $l)>{{ $l }}</option>@endforeach
                </select>
                @if(request('topic'))<input type="hidden" name="topic" value="{{ request('topic') }}">
                    <a class="btn btn-sm btn-outline-secondary text-nowrap" href="{{ route('ceso.feedback-analysis', ['label' => request('label')]) }}#comments">Clear topic</a>@endif
            </form>
        </div>
        <ul class="list-group list-group-flush small">
            @foreach($comments as $c)
                <li class="list-group-item d-flex justify-content-between gap-3">
                    <div>
                        <div>{{ $c->comment }}</div>
                        <div class="text-muted">{{ \Illuminate\Support\Str::limit($c->activity_title, 50) }} · {{ $c->program_type ?? '—' }}
                            @if($c->nlp_topic_id && ($tp = $topics->firstWhere('id', $c->nlp_topic_id))) · {{ $tp->displayName() }}@endif</div>
                    </div>
                    <span class="badge align-self-start bg-{{ ['positive' => 'success', 'neutral' => 'secondary', 'negative' => 'danger'][$c->label] }}">{{ $c->label }} {{ sprintf('%+.2f', $c->compound) }}</span>
                </li>
            @endforeach
        </ul>
        <div class="card-footer">{{ $comments->fragment('comments')->links('pagination::bootstrap-5') }}</div>
    </div>

    {{-- Sentiment validation --}}
    <div class="card shadow-sm mb-4" id="validation">
        <div class="card-header bg-light d-flex justify-content-between flex-wrap">
            <strong>Sentiment validation</strong>
            <span class="small">Manual tags: {{ $manualAgreement['n'] }} ·
                lexicon agreement: <strong>{{ $manualAgreement['pct'] !== null ? $manualAgreement['pct'] . '%' : '—' }}</strong>
                <span class="text-muted">(target sample ≈ 200)</span></span>
        </div>
        <div class="card-body small">
            <p class="text-muted">Read each comment and choose the sentiment <em>you</em> think it expresses. The lexicon label is hidden so it does not influence your choice.</p>
            @forelse($sample as $s)
                <form method="POST" action="{{ route('ceso.sentiment-validation.store') }}" class="d-flex justify-content-between align-items-center border-bottom py-2 gap-2">
                    @csrf
                    <input type="hidden" name="activity_feedback_id" value="{{ $s->id }}">
                    <span>{{ $s->comment }}</span>
                    <span class="btn-group btn-group-sm flex-shrink-0">
                        <button name="label" value="positive" class="btn btn-outline-success">Positive</button>
                        <button name="label" value="neutral" class="btn btn-outline-secondary">Neutral</button>
                        <button name="label" value="negative" class="btn btn-outline-danger">Negative</button>
                    </span>
                </form>
            @empty
                <p class="mb-0 text-muted">Every analysed comment has been tagged.</p>
            @endforelse
        </div>
    </div>
    @endif
</div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const rows = @json($byProgramType);
    if (!rows.length || !window.MlCharts) return;
    const { makeChart, SENTIMENT_COLORS } = window.MlCharts;
    makeChart('typeChart', {
        type: 'bar',
        data: { labels: rows.map(r => r.program_type), datasets: ['positive', 'neutral', 'negative'].map(k => ({
            label: k, backgroundColor: SENTIMENT_COLORS[k], data: rows.map(r => Number(r[k])) })) },
        options: { scales: { x: { stacked: true }, y: { stacked: true, title: { display: true, text: 'comments' } } } },
    });
});
</script>
@endpush
