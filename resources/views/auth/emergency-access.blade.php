@extends('layouts.app')

@section('title', config('app.name') . ' | Emergency Access')

@section('content')

<section style="background-color:#f4f6f8; min-height:calc(100vh - 72px); display:flex; align-items:center;" class="py-5">
    <div class="container">
        <div class="row g-4">

            <!-- LEFT BOX -->
            <div class="col-md-6">
                <div class="bg-white p-5 rounded shadow h-100">
                    <h2 class="mb-3">Locked out of the system?</h2>
                    <p>
                        Use this only when <strong>no IT or CESO account can log in</strong>. If you simply forgot your own
                        password, use <a href="{{ route('password.request') }}">Forgot password</a> or ask an IT administrator.
                    </p>
                    <p class="text-muted small mt-3">
                        <i class="fas fa-shield-alt me-1"></i>
                        The one-time link is sent to the system maintainer, not to you. It expires after
                        {{ config('auth.recovery.link_minutes') }} minutes and works once.
                    </p>
                </div>
            </div>

            <!-- RIGHT BOX -->
            <div class="col-md-6">
                <div class="bg-white p-5 rounded shadow h-100">
                    <h3 class="mb-4 text-center">Emergency Access</h3>

                    @if(session('success'))
                        <div class="alert alert-success">
                            <i class="fas fa-check-circle me-2"></i>
                            {{ session('success') }}
                        </div>
                    @endif

                    @if($errors->any())
                        <div class="alert alert-danger">
                            {{ $errors->first() }}
                        </div>
                    @endif

                    @if($configured)
                        <p class="mb-3">System maintainer: <strong>{{ $masked }}</strong></p>
                        <form method="POST" action="{{ route('emergency-access.send') }}">
                            @csrf
                            <button type="submit" class="btn btn-primary w-100 mb-3">
                                <i class="fas fa-paper-plane me-2"></i> Send one-time access link to the maintainer
                            </button>
                        </form>
                    @else
                        <div class="alert alert-warning">
                            Emergency access by email is not configured on this server. The maintainer can restore access
                            on the server with <code>php artisan access:recover</code>.
                        </div>
                    @endif

                    <div class="text-center">
                        <a href="{{ route('login') }}" class="text-muted small">
                            <i class="fas fa-arrow-left me-1"></i> Back to Login
                        </a>
                    </div>

                </div>
            </div>

        </div>
    </div>
</section>

@endsection
