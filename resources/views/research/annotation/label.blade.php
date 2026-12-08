@extends($layout)

@section('title', 'Label comments')

@section('content')
<div class="container" style="max-width: 760px">
    <a href="{{ route('research.annotation.assigned') }}" class="small"><i class="fas fa-arrow-left me-1"></i>My annotation sets</a>
    <h3 class="fw-bold mb-1 mt-2">{{ $set->name }}</h3>
    <div class="progress mb-2" style="height: 8px">
        <div class="progress-bar" style="width: {{ $total ? round(100 * $done / $total) : 0 }}%"></div>
    </div>
    <p class="text-muted small mb-3">{{ $done }} of {{ $total }} labeled. Label each comment by the overall feeling the writer expresses
        about the activity. Work on your own: do not discuss the comments with the other annotator.</p>

    @if($set->closed_at)
        <div class="alert alert-secondary">This set is closed.</div>
    @elseif(!$item)
        <div class="alert alert-success" id="annotation-done"><i class="fas fa-check me-1"></i>All comments in this set are labeled. Thank you.</div>
    @else
        <div class="card shadow-sm">
            <div class="card-body">
                <div class="text-muted small mb-1">Comment {{ $done + 1 }}</div>
                <blockquote class="fs-5 mb-4" id="annotation-comment">“{{ $comment }}”</blockquote>
                <form method="POST" action="{{ route('research.annotation.label.store', [$set, $item]) }}" class="d-flex flex-wrap gap-2">
                    @csrf
                    <button name="label" value="positive" class="btn btn-success flex-fill"><i class="fas fa-face-smile me-1"></i>Positive</button>
                    <button name="label" value="neutral" class="btn btn-secondary flex-fill"><i class="fas fa-face-meh me-1"></i>Neutral / mixed</button>
                    <button name="label" value="negative" class="btn btn-danger flex-fill"><i class="fas fa-face-frown me-1"></i>Negative</button>
                </form>
            </div>
        </div>
        <p class="small text-muted mt-3 mb-0"><strong>Positive</strong>: praise, satisfaction, thanks. <strong>Negative</strong>: complaint,
            dissatisfaction, a problem. <strong>Neutral / mixed</strong>: factual, a suggestion without a clear feeling, or praise and
            complaint balanced.</p>
    @endif
</div>
@endsection
