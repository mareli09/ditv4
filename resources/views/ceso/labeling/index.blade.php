@extends('layouts.ceso')

@section('title', 'Effectiveness Labeling')

@section('content')
<div class="container-fluid">
    <h3 class="fw-bold mb-1"><i class="fas fa-tags me-2"></i>Effectiveness Labeling</h3>
    <p class="text-muted small mb-3">Rubric {{ config('ml.rubric_version') }}: two CESO raters score each completed activity independently;
        agreeing classes become the final label, disagreements need a consensus decision. Labels are the ground truth the models learn from.</p>

    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger">@foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>@endif

    <div class="row g-3 mb-3">
        @foreach(['Real records' => $kappaReal, 'Synthetic demo' => $kappaSynthetic] as $title => $k)
            @if($k['n'] > 0 || $title === 'Real records')
            <div class="col-md-6">
                <div class="card shadow-sm h-100 {{ $title === 'Synthetic demo' ? 'border-warning' : '' }}">
                    <div class="card-body">
                        <div class="d-flex justify-content-between">
                            <div>
                                <div class="text-muted small">Inter-rater agreement — {{ $title }}</div>
                                <div class="fs-3 fw-bold">κ = {{ $k['kappa'] !== null ? number_format($k['kappa'], 2) : '—' }}</div>
                                <div class="small">Cohen's kappa over {{ $k['n'] }} double-rated activities · <strong>{{ $k['band'] }}</strong></div>
                            </div>
                            <i class="fas fa-user-group fa-2x text-muted"></i>
                        </div>
                        <div class="small text-muted mt-2">Landis &amp; Koch: 0.41–0.60 moderate, 0.61–0.80 substantial, &gt; 0.80 almost perfect.</div>
                        @if($title === 'Synthetic demo')<div class="small mt-1" style="color:#664d03;">{{ config('ml.synthetic_banner') }}</div>@endif
                    </div>
                </div>
            </div>
            @endif
        @endforeach
    </div>

    <ul class="nav nav-tabs mb-3">
        @foreach(['queue' => 'Queue', 'mine' => 'My ratings', 'disagreements' => 'Disagreements'] as $key => $label)
            <li class="nav-item">
                <a class="nav-link {{ $tab === $key ? 'active' : '' }}" href="{{ route('ceso.labeling.index', ['tab' => $key]) }}">
                    {{ $label }} <span class="badge bg-{{ $key === 'disagreements' && $counts[$key] ? 'danger' : 'secondary' }}">{{ $counts[$key] }}</span>
                </a>
            </li>
        @endforeach
    </ul>

    <div class="card shadow-sm">
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0 align-middle small">
            @if($tab === 'queue')
                <thead class="table-light"><tr><th>Activity</th><th>Program type</th><th>Date</th><th>Ratings so far</th><th></th></tr></thead>
                <tbody>
                @forelse($items as $a)
                    <tr>
                        <td>{{ $a->title }} @if($a->is_synthetic)<span class="badge bg-warning text-dark">synthetic</span>@endif</td>
                        <td>{{ $a->program_type ?? '—' }}</td>
                        <td>{{ $a->start_date?->format('M d, Y') }}</td>
                        <td>{{ $a->label_ratings_count }} / 2</td>
                        <td class="text-end"><a class="btn btn-sm btn-primary" href="{{ route('ceso.labeling.show', $a) }}">Rate</a></td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-center text-muted py-4">Nothing to label right now — completed activities appear here.</td></tr>
                @endforelse
                </tbody>
            @elseif($tab === 'mine')
                <thead class="table-light"><tr><th>Activity</th><th>Scores (O/B/I/S)</th><th>Total</th><th>My class</th><th>Final label</th><th></th></tr></thead>
                <tbody>
                @forelse($items as $r)
                    <tr>
                        <td>{{ $r->activity?->title }}</td>
                        <td>{{ $r->criteria ? implode(' / ', $r->criteria) : 'class only' }}</td>
                        <td>{{ $r->total_score ?? '—' }}</td>
                        <td><x-class-badge :value="$r->class" /></td>
                        <td>@if($r->activity?->label)<x-class-badge :value="$r->activity->label->final_class" /> <span class="text-muted">{{ $r->activity->label->method }}</span>@else<span class="text-muted">pending</span>@endif</td>
                        <td class="text-end"><a class="btn btn-sm btn-outline-secondary" href="{{ route('ceso.labeling.show', $r->activity_id) }}">Open</a></td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-center text-muted py-4">You have not rated any activity yet.</td></tr>
                @endforelse
                </tbody>
            @else
                <thead class="table-light"><tr><th>Activity</th><th>Rater 1</th><th>Rater 2</th><th>Consensus decision</th></tr></thead>
                <tbody>
                @forelse($items as $a)
                    @php($r = $a->labelRatings->sortBy('id')->values())
                    <tr>
                        <td><a href="{{ route('ceso.labeling.show', $a) }}">{{ $a->title }}</a></td>
                        <td><x-class-badge :value="$r[0]->class ?? null" /> <span class="text-muted">{{ $r[0]->total_score ?? '' }}</span></td>
                        <td><x-class-badge :value="$r[1]->class ?? null" /> <span class="text-muted">{{ $r[1]->total_score ?? '' }}</span></td>
                        <td>
                            <form method="POST" action="{{ route('ceso.labeling.consensus', $a) }}" class="d-flex gap-1">
                                @csrf
                                <select name="final_class" class="form-select form-select-sm" style="max-width: 140px;" required>
                                    <option value="">Choose…</option>
                                    @foreach(config('ml.classes') as $c)<option value="{{ $c }}">{{ $c }}</option>@endforeach
                                </select>
                                <button class="btn btn-sm btn-success">Record</button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="text-center text-muted py-4">No disagreements.</td></tr>
                @endforelse
                </tbody>
            @endif
            </table>
        </div>
    </div>
    <div class="mt-3">{{ $items->links('pagination::bootstrap-5') }}</div>
</div>
@endsection
