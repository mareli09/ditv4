@extends('layouts.ceso')

@section('title', 'Rate: ' . $activity->title)

@section('content')
<div class="container-fluid">
    <a href="{{ route('ceso.labeling.index') }}" class="small">&larr; Labeling queue</a>
    <h3 class="fw-bold mb-3 mt-1">{{ $activity->title }}</h3>

    @if($errors->any())<div class="alert alert-danger">@foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>@endif
    <x-synthetic-banner :show="$activity->is_synthetic" />
    @if($activity->isPilot())
        <div class="alert alert-info small" id="pilot-rating-notice">
            <strong>Pilot activity · {{ $activity->institution_code }}.</strong> Rate it independently from the activity
            report and documents. The other rater's scores, the early forecast and the system's prediction stay hidden.
            @if($ratingDue) Ratings are due by {{ $ratingDue->format('M d, Y') }}.@endif
        </div>
    @endif

    <div class="row g-3">
        {{-- Evidence: documents, objectives, narrative — no ML prediction (avoids anchoring) --}}
        <div class="col-lg-6">
            <div class="card shadow-sm mb-3">
                <div class="card-header bg-light"><strong>Activity record</strong></div>
                <div class="card-body small">
                    <dl class="row mb-0">
                        <dt class="col-sm-5">Program</dt><dd class="col-sm-7">{{ $activity->project?->title ?? '—' }}</dd>
                        <dt class="col-sm-5">Program type</dt><dd class="col-sm-7">{{ $activity->program_type ?? '—' }}</dd>
                        <dt class="col-sm-5">Partner / beneficiaries</dt><dd class="col-sm-7">{{ $activity->partner_community_type ?? '—' }} / {{ $activity->beneficiary_group ?? '—' }}</dd>
                        <dt class="col-sm-5">Date · venue</dt><dd class="col-sm-7">{{ $activity->start_date?->format('M d, Y') }} · {{ $activity->venue ?? $activity->city ?? '—' }}</dd>
                        <dt class="col-sm-5">Conducted by</dt><dd class="col-sm-7">{{ $activity->conducted_by ?? '—' }}</dd>
                        <dt class="col-sm-5">Objectives achieved</dt><dd class="col-sm-7">{{ $activity->objectives_achieved ?? 'Not recorded' }}</dd>
                        <dt class="col-sm-5">Participants (actual / target)</dt>
                        <dd class="col-sm-7">{{ $activity->evaluationSummary?->actual_participants ?? $activity->attendance_count ?? $activity->participants()->count() }} / {{ $activity->target_participants ?? '—' }}</dd>
                        <dt class="col-sm-5">Evaluations</dt>
                        <dd class="col-sm-7">
                            @if($activity->evaluationSummary)
                                {{ $activity->evaluationSummary->evaluation_responses }} responses, mean rating {{ $activity->evaluationSummary->mean_rating }} / {{ $activity->evaluationSummary->rating_scale_max }}
                            @else
                                {{ $feedbackCount }} responses{{ $avgRating ? ', mean rating ' . round($avgRating, 2) . ' / 5' : '' }}
                            @endif
                        </dd>
                    </dl>
                    <hr>
                    <div class="fw-semibold mb-1">Narrative / description</div>
                    <p class="mb-2">{{ $activity->description ?: 'No narrative recorded.' }}</p>
                    <div class="fw-semibold mb-1">Documents</div>
                    @if($activity->attachments)
                        <ul class="mb-0">@foreach($activity->attachments as $att)<li>{{ $att }}</li>@endforeach</ul>
                    @else
                        <p class="text-muted mb-0">No attached documents.</p>
                    @endif
                </div>
            </div>
            @if($bothSubmitted)
                <div class="card shadow-sm mb-3">
                    <div class="card-header bg-light"><strong>Other rater</strong> <span class="small text-muted">(visible because both ratings are in)</span></div>
                    <div class="card-body small">
                        @foreach($others as $o)
                            <div>{{ $o->rater?->name }}: <x-class-badge :value="$o->class" /> {{ $o->total_score ? "({$o->total_score}/16)" : '' }}
                                @if($o->notes)<div class="text-muted">{{ $o->notes }}</div>@endif</div>
                        @endforeach
                        @if($activity->label)<div class="mt-2">Final label: <x-class-badge :value="$activity->label->final_class" /> ({{ $activity->label->method }})</div>@endif
                    </div>
                </div>
            @endif
        </div>

        {{-- Rubric --}}
        <div class="col-lg-6">
            <div class="card shadow-sm">
                <div class="card-header bg-light"><strong>Rubric {{ config('ml.rubric_version') }}</strong>
                    <span class="small text-muted">(proposed — must be content-validated by experts before real use)</span></div>
                <div class="card-body">
                    @if(!$canRate)
                        <p class="text-muted mb-0">This activity already has two independent ratings.</p>
                    @else
                    <form method="POST" action="{{ route('ceso.labeling.store', $activity) }}" id="rubricForm">
                        @csrf
                        @foreach(config('ml.rubric') as $key => $c)
                            <div class="mb-3">
                                <label class="form-label fw-semibold mb-1">{{ $c['label'] }}</label>
                                <div class="d-flex gap-2 flex-wrap">
                                    @for($i = 1; $i <= 4; $i++)
                                        <input type="radio" class="btn-check score" name="criteria[{{ $key }}]" id="{{ $key }}{{ $i }}" value="{{ $i }}"
                                               @checked(old("criteria.$key", $mine?->criteria[$key] ?? null) == $i) required>
                                        <label class="btn btn-outline-primary btn-sm" for="{{ $key }}{{ $i }}" style="width: 44px;">{{ $i }}</label>
                                    @endfor
                                </div>
                                <div class="small text-muted mt-1">1 = {{ $c['low'] }} · 4 = {{ $c['high'] }}</div>
                            </div>
                        @endforeach
                        <div class="mb-3">
                            <label class="form-label">Notes (optional)</label>
                            <textarea name="notes" class="form-control" rows="2" maxlength="2000">{{ old('notes', $mine?->notes) }}</textarea>
                        </div>
                        <div class="alert alert-light border small" id="scorePreview">Total: — / 16</div>
                        <p class="small text-muted">HIGH 13–16 · MODERATE 9–12 · LOW 4–8</p>
                        <button class="btn btn-primary">{{ $mine ? 'Update my rating' : 'Submit my rating' }}</button>
                    </form>
                    @endif
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
(function () {
    const form = document.getElementById('rubricForm');
    if (!form) return;
    const update = () => {
        const checked = [...form.querySelectorAll('.score:checked')];
        const total = checked.reduce((s, el) => s + Number(el.value), 0);
        const cls = checked.length < 4 ? '—' : (total >= 13 ? 'HIGH' : total >= 9 ? 'MODERATE' : 'LOW');
        document.getElementById('scorePreview').textContent = `Total: ${checked.length < 4 ? '—' : total} / 16 → ${cls}`;
    };
    form.addEventListener('change', update);
    update();
})();
</script>
@endpush
