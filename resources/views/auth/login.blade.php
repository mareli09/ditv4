@extends('layouts.app')

@section('title', 'CESO | Login')

@section('content')

<section class="login-section py-5" style="background-color:#f4f6f8; min-height:calc(100vh - 72px); display:flex; align-items:center;">
    <div class="container">
        <div class="row g-4">

            <!-- LEFT BOX -->
            <div class="col-md-6">
                <div class="bg-white p-5 rounded shadow h-100">
                    <h2 class="mb-3">Welcome Back to CESO</h2>
                    <p>
                        Access your dashboard to manage and participate
                        in Community Extension Services activities.
                    </p>
                </div>
            </div>

            <!-- RIGHT BOX -->
            <div class="col-md-6">
                <div class="bg-white p-5 rounded shadow h-100">
                    <h3 class="mb-4 text-center">Login</h3>

                    @if(session('error'))
                        <div class="alert alert-danger">
                            {{ session('error') }}
                        </div>
                    @endif

                    <form method="POST" action="{{ route('login.attempt') }}">
                        @csrf

                        <div class="mb-3">
                            <label class="form-label">Email</label>
                            <input type="email" name="email"
                                   class="form-control @error('email') is-invalid @enderror"
                                   value="{{ old('email') }}" required>
                            @error('email')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="mb-3">
                            <label class="form-label">Password</label>
                            <div class="input-group">
                                <input type="password" name="password" id="passwordInput"
                                       class="form-control @error('password') is-invalid @enderror"
                                       required>
                                <button type="button" class="btn btn-outline-secondary" id="togglePassword">
                                    <i class="fas fa-eye"></i>
                                </button>
                            </div>
                            @error('password')
                                <div class="invalid-feedback d-block">{{ $message }}</div>
                            @enderror
                            <div class="text-end mt-1">
                                <a href="{{ route('password.request') }}" class="text-muted small">
                                    Forgot password?
                                </a>
                                <span class="text-muted small mx-1">·</span>
                                <a href="{{ route('emergency-access') }}" class="text-muted small">
                                    Locked out?
                                </a>
                            </div>
                        </div>

                        @if(session('success'))
                            <div class="alert alert-success mb-3">
                                {{ session('success') }}
                            </div>
                        @endif

                        <button type="submit" class="btn btn-primary w-100 mb-3">
                            Login
                        </button>
                    </form>

                    <div class="text-center">
                        <small>
                            Not yet part of the community?
                            <a href="{{ route('community.register') }}" class="text-primary fw-semibold">
                                Register here
                            </a>
                        </small>
                    </div>

                </div>
            </div>

        </div>
    </div>
</section>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const toggleBtn = document.getElementById('togglePassword');
    const passwordInput = document.getElementById('passwordInput');

    toggleBtn.addEventListener('click', function() {
        const type = passwordInput.getAttribute('type') === 'password' ? 'text' : 'password';
        passwordInput.setAttribute('type', type);
        
        // Toggle icon
        const icon = toggleBtn.querySelector('i');
        icon.classList.toggle('fa-eye');
        icon.classList.toggle('fa-eye-slash');
    });
});
</script>

@endsection
