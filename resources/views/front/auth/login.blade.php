@extends('front.layouts.app')

@section('content')
    <div class="container py-5">
        <div class="row justify-content-center">
            <div class="col-lg-5 col-md-7">
                <div class="card shadow-lg border-0 rounded-4">
                    <div class="card-body p-5">
                        <div class="text-center mb-4">
                            <a href="{{ route('home') }}">
                                <img src="{{ Vite::asset('resources/images/logo.jpg') }}" alt="Logo" width="120"
                                    class="mb-3">
                            </a>
                            <h2 class="fw-bold text-primary">Welcome Back</h2>
                            <p class="text-muted">Sign in to your account</p>
                        </div>

                        @if (session('error'))
                            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                                {{ session('error') }}
                                <button type="button" class="btn-close" data-bs-dismiss="alert"
                                    aria-label="Close"></button>
                            </div>
                        @endif

                        @if (session('message'))
                            <div class="alert alert-success alert-dismissible fade show" role="alert">
                                {{ session('message') }}
                                <button type="button" class="btn-close" data-bs-dismiss="alert"
                                    aria-label="Close"></button>
                            </div>
                        @endif

                        <form method="POST" action="{{ route('front.post-login') }}">
                            @csrf

                            <div class="mb-3">
                                <label for="email" class="form-label fw-semibold">Email Address</label>
                                <div class="input-group">
                                    <span class="input-group-text bg-light border-end-0">
                                        <i class="fa-solid fa-envelope text-muted"></i>
                                    </span>
                                    <input type="email"
                                        class="form-control border-start-0 ps-0 @error('email') is-invalid @enderror"
                                        id="email" name="email" value="{{ old('email', session('login_otp_email')) }}"
                                        placeholder="Enter your email" required>
                                </div>
                                @error('email')
                                    <div class="text-danger small mt-1">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="d-grid">
                                <button type="submit" class="btn btn-primary btn-lg fw-bold">
                                    <i class="fa-solid fa-paper-plane me-2"></i>Send sign-in code
                                </button>
                            </div>
                        </form>

                        @if (session('otp_sent') || session('login_otp_email'))
                            <form method="POST" action="{{ route('front.verify-login-code') }}" class="mt-3">
                                @csrf
                                <input type="hidden" name="email" value="{{ old('email', session('login_otp_email')) }}">
                                <div class="mb-3">
                                    <label for="code" class="form-label fw-semibold">Email code</label>
                                    <input type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6"
                                        class="form-control @error('code') is-invalid @enderror" id="code" name="code"
                                        placeholder="Enter 6-digit code" required>
                                    @error('code')
                                        <div class="text-danger small mt-1">{{ $message }}</div>
                                    @enderror
                                </div>
                                <div class="d-grid">
                                    <button type="submit" class="btn btn-primary btn-lg fw-bold">
                                        <i class="fa-solid fa-right-to-bracket me-2"></i>Verify &amp; Sign In
                                    </button>
                                </div>
                            </form>
                        @endif

                        <hr class="my-4">

                        <div class="d-grid mb-4">
                            <a href="{{ route('front.google.redirect') }}" class="btn btn-outline-dark fw-semibold">
                                <i class="fa-brands fa-google me-2"></i>Continue with Google
                            </a>
                        </div>

                        <div class="text-center">
                            <p class="text-muted mb-0">Don't have an account?</p>
                            <a href="{{ route('front.register') }}" class="btn btn-outline-primary mt-2 fw-semibold">
                                <i class="fa-solid fa-user-plus me-2"></i>Create Account
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
