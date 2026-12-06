@extends('layouts.app')

@section('title', config('app.name') . ' | Restore Access')

@section('content')

<section style="background-color:#f4f6f8; min-height:calc(100vh - 72px); display:flex; align-items:center;" class="py-5">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-md-6">
                <div class="bg-white p-5 rounded shadow">
                    <h3 class="mb-3 text-center">Restore Access</h3>
                    <p class="text-muted small">
                        This sets the password of the IT recovery account <strong>{{ $account }}</strong>.
                        After logging in, fix the locked accounts and then deactivate the recovery account in User Management.
                    </p>

                    @if($errors->any())
                        <div class="alert alert-danger">
                            {{ $errors->first() }}
                        </div>
                    @endif

                    <form method="POST" action="{{ route('emergency-access.update', $token) }}">
                        @csrf

                        <div class="mb-3">
                            <label class="form-label">New password (at least 12 characters)</label>
                            <input type="password" name="password" class="form-control" required minlength="12" autofocus>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Confirm password</label>
                            <input type="password" name="password_confirmation" class="form-control" required minlength="12">
                        </div>

                        <button type="submit" class="btn btn-primary w-100">
                            <i class="fas fa-key me-2"></i> Restore recovery account
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</section>

@endsection
