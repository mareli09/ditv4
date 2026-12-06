@extends('layouts.ceso')

@section('title', 'Encode paper feedback')

@section('content')
<div class="container-fluid">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <h3 class="fw-bold mb-0">Encode paper feedback forms</h3>
            <div class="text-muted small">{{ $activity->title }} · {{ $activity->institution_code }} · {{ $activity->start_date?->format('M d, Y') }}</div>
        </div>
        <a href="{{ route('ceso.activities.show', $activity) }}" class="btn btn-sm btn-outline-secondary">&larr; Back to activity</a>
    </div>

    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @if($errors->any())
        <div class="alert alert-danger small"><ul class="mb-0">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>
    @endif

    <div class="alert alert-light border small">
        Copy each paper form exactly as written. Tick a box only if the participant ticked it on paper:
        <em>“{{ __('pilot.consent.age') }}”</em> and <em>“{{ __('pilot.consent.research') }}”</em>.
        Leave out names, phone numbers and other personal details. Keep the paper copies at your institution.
        Only forms with both boxes ticked are used for research.
    </div>

    @if(!$started)
        <div class="alert alert-info">Paper forms can be encoded once the activity has started.</div>
    @else
    <form method="POST" action="{{ route('ceso.activities.paper-feedback.store', $activity) }}" class="card shadow-sm mb-4">
        @csrf
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead class="table-light"><tr><th>#</th><th style="width:130px">Rating (1–5)</th><th>Comment</th><th class="text-center">18+</th><th class="text-center">Consent</th></tr></thead>
                <tbody>
                @for($i = 0; $i < $rows; $i++)
                    <tr>
                        <td class="text-muted">{{ $i + 1 }}</td>
                        <td>
                            <select name="rows[{{ $i }}][rating]" class="form-select form-select-sm" aria-label="Rating, form {{ $i + 1 }}">
                                <option value="">—</option>
                                @for($v = 1; $v <= 5; $v++)<option value="{{ $v }}" @selected((string) old("rows.$i.rating") === (string) $v)>{{ $v }}</option>@endfor
                            </select>
                        </td>
                        <td><textarea name="rows[{{ $i }}][comment]" rows="1" maxlength="2000" class="form-control form-control-sm" aria-label="Comment, form {{ $i + 1 }}">{{ old("rows.$i.comment") }}</textarea></td>
                        <td class="text-center"><input type="checkbox" class="form-check-input" name="rows[{{ $i }}][age_confirmed_18]" value="1" aria-label="18 or older, form {{ $i + 1 }}" @checked(old("rows.$i.age_confirmed_18"))></td>
                        <td class="text-center"><input type="checkbox" class="form-check-input" name="rows[{{ $i }}][consent_research]" value="1" aria-label="Research consent, form {{ $i + 1 }}" @checked(old("rows.$i.consent_research"))></td>
                    </tr>
                @endfor
                </tbody>
            </table>
        </div>
        <div class="card-footer d-flex justify-content-between align-items-center">
            <span class="small text-muted">Empty rows are skipped. Save, then continue with the next {{ $rows }} forms.</span>
            <button class="btn btn-primary btn-sm"><i class="fas fa-save me-1"></i> Save forms</button>
        </div>
    </form>
    @endif

    <div class="card shadow-sm">
        <div class="card-header"><strong>Encoded paper forms ({{ $encoded->count() }})</strong></div>
        <div class="table-responsive">
            <table class="table table-sm mb-0 small">
                <thead class="table-light"><tr><th>Encoded</th><th>By</th><th>Rating</th><th>Comment</th><th>Research-eligible</th></tr></thead>
                <tbody>
                @forelse($encoded as $f)
                    <tr>
                        <td>{{ $f->created_at?->format('M d, Y H:i') }}</td>
                        <td>{{ $f->encoder?->name ?? '—' }}</td>
                        <td>{{ $f->rating ?? '—' }}</td>
                        <td>{{ \Illuminate\Support\Str::limit($f->comment ?? '', 120) }}</td>
                        <td>{!! $f->isResearchEligible() ? '<span class="badge bg-success">yes</span>' : '<span class="badge bg-secondary">no</span>' !!}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-muted p-3">No paper forms encoded yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
