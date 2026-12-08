@extends($layout)

@section('title', 'Pilot tracker')

@section('content')
<div class="container-fluid">
    <h3 class="fw-bold mb-1"><i class="fas fa-route me-2"></i>Pilot tracker</h3>
    <p class="text-muted small mb-3">
        {{ $full ? 'Progress of the three-institution pilot (codes only).' : 'Progress of your institution in the pilot.' }}
        Pilot records are validation data only and are never used for training.
    </p>
    @if(session('error'))<div class="alert alert-danger">{{ session('error') }}</div>@endif

    @if($full)
    <div class="card shadow-sm mb-4" id="validation-bundle">
        <div class="card-body small d-flex flex-wrap gap-2 align-items-center justify-content-between">
            <div><strong>Validation exports for the manuscript.</strong> One dated ZIP with the classifier and forecast results,
                sensitivity analysis, external validation, annotation and expert reports and the test-run record, plus a
                manifest of SHA-256 hashes.
                <a href="{{ route('research.pilot.validation') }}">External validation report</a></div>
            <form method="POST" action="{{ route('research.pilot.bundle') }}">
                @csrf
                <button class="btn btn-primary btn-sm"><i class="fas fa-file-zipper me-1"></i>Download validation bundle</button>
            </form>
        </div>
    </div>
    @endif

    <div class="card shadow-sm mb-4" id="pilot-progress">
        <div class="card-body">
            <div class="d-flex justify-content-between small mb-1">
                <strong>Completed and rated activities: {{ $totals['labelled'] }} / {{ $totals['target'] }}</strong>
                <span>{{ $totals['progress_pct'] }}%</span>
            </div>
            <div class="progress" style="height: 14px" role="progressbar" aria-label="Progress toward the pilot target"
                 aria-valuenow="{{ $totals['progress_pct'] }}" aria-valuemin="0" aria-valuemax="100">
                <div class="progress-bar {{ $totals['labelled'] >= $totals['target'] ? 'bg-success' : '' }}" style="width: {{ $totals['progress_pct'] }}%"></div>
            </div>
            <div class="small text-muted mt-1">Target ML_PILOT_MIN_ACTIVITIES = {{ $totals['target'] }}{{ $full ? ' across all institutions' : '' }}.
                Below the target, results are reported descriptively only (Pilot Protocol).</div>
        </div>
    </div>

    <div class="card shadow-sm mb-4">
        <div class="card-header bg-light"><strong>Per institution</strong></div>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0 small" id="tracker-table">
                <thead class="table-light">
                    <tr>
                        <th>Institution</th><th class="text-end">Registered</th><th class="text-end">Completed</th>
                        <th class="text-end">Forecasts locked / missed</th><th class="text-end">Attendance entered (missing)</th>
                        <th class="text-end">Feedback total / eligible</th><th class="text-end">Ratings complete (1 of 2)</th>
                        <th class="text-end">Agreement / consensus (pending)</th><th class="text-end">Rater κ</th>
                    </tr>
                </thead>
                <tbody>
                @forelse($rows as $r)
                    <tr data-code="{{ $r['code'] }}">
                        <td><strong>{{ $r['code'] }}</strong>@unless($r['is_active']) <span class="badge bg-secondary">inactive</span>@endunless</td>
                        <td class="text-end" data-k="registered">{{ $r['registered'] }}</td>
                        <td class="text-end" data-k="completed">{{ $r['completed'] }}</td>
                        <td class="text-end" data-k="forecasts">{{ $r['forecasts_locked'] }} / {{ $r['forecasts_missed'] }}</td>
                        <td class="text-end" data-k="attendance">{{ $r['attendance_entered'] }} ({{ $r['attendance_missing'] }})</td>
                        <td class="text-end" data-k="feedback">{{ $r['feedback_total'] }} / {{ $r['feedback_eligible'] }}</td>
                        <td class="text-end" data-k="ratings">{{ $r['ratings_complete'] }} ({{ $r['ratings_partial'] }})</td>
                        <td class="text-end" data-k="labels">{{ $r['labels_agreement'] }} / {{ $r['consensus_done'] }} ({{ $r['consensus_pending'] }})</td>
                        <td class="text-end">{{ $r['kappa']['kappa'] !== null ? number_format($r['kappa']['kappa'], 2) . ' · ' . $r['kappa']['band'] : '—' }}
                            <span class="text-muted">(n={{ $r['kappa']['n'] }})</span></td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="text-center text-muted py-3">No partner institutions yet — IT creates them on Partner Institutions.</td></tr>
                @endforelse
                </tbody>
                @if($full && $rows->count() > 1)
                <tfoot class="table-light fw-semibold">
                    <tr data-code="total">
                        <td>Total</td>
                        <td class="text-end">{{ $totals['registered'] }}</td>
                        <td class="text-end">{{ $totals['completed'] }}</td>
                        <td class="text-end">{{ $totals['forecasts_locked'] }} / {{ $totals['forecasts_missed'] }}</td>
                        <td class="text-end">{{ $totals['attendance_entered'] }} ({{ $totals['attendance_missing'] }})</td>
                        <td class="text-end">{{ $totals['feedback_total'] }} / {{ $totals['feedback_eligible'] }}</td>
                        <td class="text-end">{{ $totals['ratings_complete'] }} ({{ $totals['ratings_partial'] }})</td>
                        <td class="text-end">{{ $totals['labels_agreement'] }} / {{ $totals['consensus_done'] }} ({{ $totals['consensus_pending'] }})</td>
                        <td></td>
                    </tr>
                </tfoot>
                @endif
            </table>
        </div>
        <div class="card-footer small text-muted">
            Eligible feedback = research consent and age 18+ both ticked. Ratings complete = two independent rubric ratings.
            κ = Cohen's kappa between the two raters (Landis &amp; Koch bands).
        </div>
    </div>

    <div class="card shadow-sm mb-4">
        <div class="card-header bg-light"><strong>Program types of pilot activities</strong>
            <span class="small text-muted">— a concentration in one type (for example during one season) limits what the pilot can show.</span></div>
        <div class="table-responsive">
            <table class="table table-sm mb-0 small" id="program-type-table">
                <thead class="table-light"><tr><th>Program type</th>@foreach($codes as $c)<th class="text-end">{{ $c }}</th>@endforeach<th class="text-end">Total</th></tr></thead>
                <tbody>
                @forelse($programTypes as $type => $byCode)
                    <tr>
                        <td>{{ $type }}</td>
                        @foreach($codes as $c)<td class="text-end">{{ $byCode[$c] ?? 0 }}</td>@endforeach
                        <td class="text-end fw-semibold">{{ array_sum($byCode) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="{{ count($codes) + 2 }}" class="text-center text-muted py-3">No pilot activities registered yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
