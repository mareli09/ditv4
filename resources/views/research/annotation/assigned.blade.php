@extends($layout)

@section('title', 'My annotation sets')

@section('content')
<div class="container-fluid">
    <h3 class="fw-bold mb-1"><i class="fas fa-tags me-2"></i>My annotation sets</h3>
    <p class="text-muted small">Sets of feedback comments the researcher asked you to label.</p>
    <div class="card shadow-sm">
        <table class="table table-sm small align-middle mb-0">
            <thead class="table-light"><tr><th>Set</th><th>Your progress</th><th></th></tr></thead>
            <tbody>
            @forelse($sets as $row)
                @php $s = $row['set']; $mine = $s->annotator_1_id === auth()->id() ? $row['progress']['annotator_1'] : $row['progress']['annotator_2']; @endphp
                <tr>
                    <td>{{ $s->name }}</td>
                    <td>{{ $mine }} / {{ $row['progress']['total'] }}</td>
                    <td>@if($s->closed_at)<span class="text-muted">Closed</span>
                        @else<a class="btn btn-sm btn-primary" href="{{ route('research.annotation.label', $s) }}">{{ $mine >= $row['progress']['total'] ? 'Done' : 'Continue' }}</a>@endif</td>
                </tr>
            @empty
                <tr><td colspan="3" class="text-muted">No annotation sets are assigned to you.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
