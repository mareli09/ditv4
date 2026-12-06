@extends('layouts.it')

@section('title', 'Import preview')

@section('content')
@php($ok = !$v['header_errors'] && !$v['errors'] && !$v['comment_errors'])
<h3 class="fw-bold mb-3"><i class="fas fa-file-import me-2"></i>Import preview</h3>

<div class="card shadow-sm mb-3">
    <div class="card-body">
        <p class="mb-1"><strong>{{ count($v['activities']) }}</strong> activity rows · <strong>{{ count($v['comments']) }}</strong> comment rows</p>
        @if($ok)
            <div class="alert alert-success mb-3">All rows passed validation (header whitelist, types, enums, ranges). Nothing has been saved yet.</div>
            <form method="POST" action="{{ route('it.ml.import.commit', $token) }}" class="d-inline">
                @csrf
                <button class="btn btn-success">Import {{ count($v['activities']) }} activities</button>
            </form>
        @else
            <div class="alert alert-danger mb-3">The files have validation errors. Fix them and upload again — nothing was imported.</div>
        @endif
        <a href="{{ route('it.ml.index') }}" class="btn btn-outline-secondary">Back</a>
    </div>
</div>

@foreach($v['header_errors'] as $e)
    <div class="alert alert-danger">{{ $e }}</div>
@endforeach

@if($v['errors'] || $v['comment_errors'])
<div class="card shadow-sm mb-3">
    <div class="card-header bg-light"><strong>Row-level errors</strong></div>
    <div class="table-responsive">
        <table class="table table-sm mb-0 small">
            <thead class="table-light"><tr><th>File</th><th>Line</th><th>Errors</th></tr></thead>
            <tbody>
            @foreach(array_slice($v['errors'], 0, 200, true) as $line => $msgs)
                <tr><td>activities.csv</td><td>{{ $line }}</td><td>{{ implode('; ', $msgs) }}</td></tr>
            @endforeach
            @foreach(array_slice($v['comment_errors'], 0, 200, true) as $line => $msgs)
                <tr><td>comments.csv</td><td>{{ $line }}</td><td>{{ implode('; ', $msgs) }}</td></tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>
@endif

@if($v['activities'])
<div class="card shadow-sm">
    <div class="card-header bg-light"><strong>First 20 rows</strong></div>
    <div class="table-responsive">
        <table class="table table-sm mb-0 small">
            <thead class="table-light"><tr>
                <th>Line</th>@foreach(array_keys($v['activities'][0]) as $h)<th>{{ $h }}</th>@endforeach
            </tr></thead>
            <tbody>
            @foreach(array_slice($v['activities'], 0, 20) as $i => $row)
                <tr class="{{ isset($v['errors'][$i + 2]) ? 'table-danger' : '' }}">
                    <td>{{ $i + 2 }}</td>@foreach($row as $cell)<td>{{ $cell }}</td>@endforeach
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>
@endif
@endsection
