@extends('layouts.app', ['hideSidebar' => true])

@section('title')
    <h1 class="page-title">Verify Your Email</h1>
    <p class="page-subtitle">Confirm your email address to create your account</p>
@endsection

@section('content')
    <div class="max-w-md mx-auto animate-in">
        <div class="card">
            <div class="card-header text-center">
                <h2 class="text-2xl font-bold text-secondary-900">Check your inbox</h2>
                <p class="text-secondary-500 mt-1">
                    We sent a verification link to <strong>{{ $email }}</strong>.
                </p>
            </div>

            <div class="card-body">
                @if (config('mail.default') === 'log')
                    <p class="alert alert-warning mb-6" role="status">
                        Email is currently written to the application log instead of being delivered to your inbox. Configure SMTP to receive this link by email.
                    </p>
                @endif

                <p class="text-secondary-600 mb-6">
                    Your account will be created after you open the verification link. The link expires in {{ config('auth.verification.expire', 60) }} minutes.
                </p>

                <a href="{{ route('register') }}" class="btn btn-outline w-full py-3">
                    Back to registration
                </a>
            </div>
        </div>
    </div>
@endsection
