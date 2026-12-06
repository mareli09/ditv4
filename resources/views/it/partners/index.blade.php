@extends('layouts.it')

@section('title', 'Partner Institutions')

@section('content')
<h3 class="fw-bold mb-1"><i class="fas fa-building-columns me-2"></i>Partner Institutions</h3>
<p class="text-muted small mb-3">
    Pilot partner institutions and their coordinator / rater accounts. Partner accounts see only their own institution's
    activities, feedback and ratings — never ML results, other institutions or synthetic data.
    <strong>Real names are shown on this page only</strong>; everywhere else the study code (PHEI-1…3) is used.
    Every change is audit-logged.
</p>

@if(session('success'))
    <div class="alert alert-success">{{ session('success') }}</div>
@endif
@if($errors->any())
    <div class="alert alert-danger">@foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>
@endif

<div class="card shadow-sm mb-4">
    <div class="card-header bg-light"><strong><i class="fas fa-plus me-1"></i> Add a partner institution</strong></div>
    <div class="card-body">
        <form method="POST" action="{{ route('it.partners.store') }}" class="row g-2 align-items-end">
            @csrf
            <div class="col-md-3">
                <label class="form-label small" for="code">Study code</label>
                <input id="code" name="code" class="form-control" placeholder="PHEI-1" value="{{ old('code') }}" required maxlength="10">
            </div>
            <div class="col-md-6">
                <label class="form-label small" for="name">Institution name (admin only)</label>
                <input id="name" name="name" class="form-control" value="{{ old('name') }}" required maxlength="255">
            </div>
            <div class="col-md-3">
                <button class="btn btn-primary w-100">Create</button>
            </div>
        </form>
    </div>
</div>

@forelse($institutions as $inst)
    <div class="card shadow-sm mb-4">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <span class="badge bg-dark fs-6 me-2">{{ $inst->code }}</span>
                <strong>{{ $inst->name }}</strong>
                @if($inst->is_active)
                    <span class="badge bg-success ms-1">active</span>
                @else
                    <span class="badge bg-secondary ms-1">inactive — accounts cannot sign in</span>
                @endif
            </div>
            <form method="POST" action="{{ route('it.partners.update', $inst) }}" class="d-flex gap-2">
                @csrf @method('PUT')
                <input name="name" value="{{ $inst->name }}" class="form-control form-control-sm" aria-label="Name of {{ $inst->code }}" required>
                <input type="hidden" name="is_active" value="{{ $inst->is_active ? 0 : 1 }}">
                <button class="btn btn-sm {{ $inst->is_active ? 'btn-outline-danger' : 'btn-outline-success' }} text-nowrap">
                    Save &amp; {{ $inst->is_active ? 'deactivate' : 'activate' }}
                </button>
            </form>
        </div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-sm align-middle">
                    <thead><tr><th>Name</th><th>E-mail</th><th>Status</th><th class="text-end">Action</th></tr></thead>
                    <tbody>
                    @forelse($inst->users as $u)
                        <tr>
                            <td>{{ $u->name }}</td>
                            <td>{{ $u->email }}</td>
                            <td>{!! $u->is_active ? '<span class="badge bg-success">active</span>' : '<span class="badge bg-secondary">deactivated</span>' !!}</td>
                            <td class="text-end">
                                <form method="POST" action="{{ route($u->is_active ? 'it.partners.accounts.deactivate' : 'it.partners.accounts.activate', $u) }}">
                                    @csrf
                                    <button class="btn btn-sm {{ $u->is_active ? 'btn-outline-danger' : 'btn-outline-success' }}">
                                        {{ $u->is_active ? 'Deactivate' : 'Activate' }}
                                    </button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="text-muted">No accounts yet.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>

            @if($inst->is_active)
                <details>
                    <summary class="small fw-bold">Add a coordinator or rater account for {{ $inst->code }}</summary>
                    <form method="POST" action="{{ route('it.partners.accounts.store', $inst) }}" class="row g-2 mt-2">
                        @csrf
                        <div class="col-md-3"><input name="name" class="form-control form-control-sm" placeholder="Full name" required></div>
                        <div class="col-md-3"><input name="email" type="email" class="form-control form-control-sm" placeholder="E-mail" required></div>
                        <div class="col-md-2">
                            <select name="account_type" class="form-select form-select-sm" aria-label="Account type">
                                <option value="coordinator">Coordinator</option>
                                <option value="rater">Rater</option>
                            </select>
                        </div>
                        <div class="col-md-2"><input name="password" type="password" class="form-control form-control-sm" placeholder="Password (min 10, letters + numbers)" required autocomplete="new-password"></div>
                        <div class="col-md-2"><input name="password_confirmation" type="password" class="form-control form-control-sm" placeholder="Confirm" required autocomplete="new-password"></div>
                        <div class="col-12"><button class="btn btn-sm btn-primary">Create account</button>
                            <span class="small text-muted ms-2">Both types are CESO-role accounts limited to {{ $inst->code }}. A rater can also register activities; give coordinator duties by agreement.</span></div>
                    </form>
                </details>
            @endif
        </div>
    </div>
@empty
    <div class="alert alert-info">No partner institutions yet. Run <code>php artisan db:seed --class=PartnerInstitutionSeeder</code> or add one above.</div>
@endforelse
@endsection
