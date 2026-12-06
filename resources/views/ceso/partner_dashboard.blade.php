@extends('layouts.ceso')

@section('title', 'Pilot Dashboard')

@section('content')
<div class="container-fluid">
    <h3 class="fw-bold mb-1">Pilot dashboard · {{ $institution?->code }}</h3>
    <p class="text-muted small mb-3">You see only your institution's activities, feedback and ratings.</p>

    @if(session('success'))
        <div class="alert alert-success">{{ session('success') }}</div>
    @endif

    @if($attendanceDue->isNotEmpty())
        @php($overdue = $attendanceDue->filter->attendanceOverdue())
        <div class="alert {{ $overdue->isNotEmpty() ? 'alert-danger' : 'alert-warning' }}" id="attendance-reminder">
            <strong><i class="fas fa-users me-1"></i> Attendance to enter:</strong>
            {{ $attendanceDue->count() }} {{ str('activity')->plural($attendanceDue->count()) }}
            @if($overdue->isNotEmpty()) ({{ $overdue->count() }} overdue — more than {{ config('ml.attendance_due_days') }} days after the activity)@endif.
            <ul class="mb-0 mt-1">
                @foreach($attendanceDue as $a)
                    <li><a href="{{ route('ceso.activities.show', $a) }}#pilot-attendance">{{ $a->title }}</a>
                        — ended {{ $a->lastDay()?->format('M d, Y') }}{{ $a->attendanceOverdue() ? ' · overdue' : ' · due ' . $a->attendanceDueAt()?->format('M d') }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if($ratingDue->isNotEmpty())
        @php($lateRatings = $ratingDue->filter(fn ($a) => now()->gt($a->ratingDueAt())))
        <div class="alert {{ $lateRatings->isNotEmpty() ? 'alert-danger' : 'alert-warning' }}" id="rating-reminder">
            <strong><i class="fas fa-clipboard-check me-1"></i> Rubric ratings to do:</strong>
            {{ $ratingDue->count() }} {{ str('activity')->plural($ratingDue->count()) }}
            @if($lateRatings->isNotEmpty()) ({{ $lateRatings->count() }} overdue — more than {{ config('ml.rating_due_days') }} days after the activity)@endif.
            <ul class="mb-0 mt-1">
                @foreach($ratingDue as $a)
                    <li><a href="{{ route('ceso.labeling.show', $a) }}">{{ $a->title }}</a>
                        — ended {{ $a->lastDay()?->format('M d, Y') }}{{ now()->gt($a->ratingDueAt()) ? ' · overdue' : ' · due ' . $a->ratingDueAt()?->format('M d') }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="row g-3 mb-4">
        @foreach(['total' => 'Activities registered', 'upcoming' => 'Upcoming', 'completed' => 'Completed', 'feedback' => 'Feedback received'] as $key => $label)
            <div class="col-6 col-lg-3">
                <div class="card shadow-sm h-100"><div class="card-body">
                    <div class="text-muted small">{{ $label }}</div>
                    <div class="fs-3 fw-bold">{{ number_format($counts[$key]) }}</div>
                </div></div>
            </div>
        @endforeach
    </div>

    <div class="card shadow-sm">
        <div class="card-header d-flex justify-content-between align-items-center">
            <strong>Recent activities</strong>
            <a href="{{ route('ceso.activities.create') }}" class="btn btn-sm btn-primary"><i class="fas fa-plus me-1"></i> Register activity</a>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-sm mb-0 align-middle">
                    <thead><tr><th>Title</th><th>Start</th><th>Program type</th><th></th></tr></thead>
                    <tbody>
                    @forelse($activities as $a)
                        <tr>
                            <td>{{ $a->title }}</td>
                            <td>{{ $a->start_date?->format('M d, Y') }}</td>
                            <td>{{ $a->program_type }}</td>
                            <td class="text-end"><a href="{{ route('ceso.activities.show', $a) }}" class="btn btn-sm btn-outline-primary">Open</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="text-muted p-3">No activities yet. Register an upcoming activity to start.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection
