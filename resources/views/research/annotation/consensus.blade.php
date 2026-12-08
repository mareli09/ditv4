@extends($layout)

@section('title', 'Annotation consensus')

@section('content')
<div class="container-fluid">
    <a href="{{ route('research.annotation', ['set' => $set->id]) }}" class="small"><i class="fas fa-arrow-left me-1"></i>Back to the set</a>
    <h3 class="fw-bold mb-1 mt-2">Disagreements — {{ $set->name }}</h3>
    <p class="text-muted small">Comments the two annotators labeled differently. Discuss each one and record the agreed label.
        The lexicon label is not shown, so it cannot influence the decision.</p>
    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger small">{{ $errors->first() }}</div>@endif

    <div class="card shadow-sm">
        <div class="table-responsive">
            <table class="table table-sm small align-middle mb-0" id="consensus-table">
                <thead class="table-light"><tr><th>#</th><th>Comment</th><th>{{ $set->annotator1?->name }}</th><th>{{ $set->annotator2?->name }}</th><th>Consensus</th></tr></thead>
                <tbody>
                @forelse($rows as $r)
                    <tr>
                        <td>{{ $r->item->position }}</td>
                        <td style="max-width: 520px">{{ \App\Services\MlExportService::stripPii($r->item->feedback?->comment) }}</td>
                        <td>{{ $r->annotator_1 }}</td><td>{{ $r->annotator_2 }}</td>
                        <td>
                            <form method="POST" action="{{ route('research.annotation.consensus.store', [$set, $r->item]) }}" class="d-flex gap-1">
                                @csrf
                                @foreach(\App\Services\AnnotationService::LABELS as $l)
                                    <button name="label" value="{{ $l }}" @class(['btn btn-sm', 'btn-primary' => $r->item->consensus_label === $l,
                                        'btn-outline-secondary' => $r->item->consensus_label !== $l])>{{ $l }}</button>
                                @endforeach
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-muted">No disagreements yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
