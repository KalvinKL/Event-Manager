<?php

namespace App\Http\Controllers;

use App\Models\PendingRegistration;
use App\Models\User;
use App\Notifications\VerifyPendingRegistration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class AuthController extends Controller
{
    private const VERIFICATION_RESEND_DELAY_SECONDS = 60;

    public function showLoginForm()
    {
        return view('auth.login');
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        if (Auth::attempt($credentials, $request->boolean('remember'))) {
            $request->session()->regenerate();

            return redirect()->intended(route('dashboard'))
                ->with('success', 'Welcome back!');
        }

        return back()->withErrors([
            'email' => 'The provided credentials do not match our records.',
        ])->onlyInput('email');
    }

    public function showRegisterForm()
    {
        return view('auth.register');
    }

    public function register(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users',
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        PendingRegistration::query()
            ->where('expires_at', '<=', now())
            ->delete();

        $token = Str::random(64);
        $expiresInMinutes = (int) config('auth.verification.expire', 60);
        $expiresAt = now()->addMinutes($expiresInMinutes);
        $pendingRegistration = PendingRegistration::updateOrCreate(
            ['email' => $validated['email']],
            [
                'name' => $validated['name'],
                'password' => Hash::make($validated['password']),
                'token_hash' => hash('sha256', $token),
                'expires_at' => $expiresAt,
            ]
        );
        $verificationUrl = URL::temporarySignedRoute(
            'registration.verify',
            $expiresAt,
            [
                'pendingRegistration' => $pendingRegistration->getKey(),
                'token' => $token,
            ]
        );

        Notification::route('mail', $pendingRegistration->email)->notify(
            new VerifyPendingRegistration(
                $pendingRegistration->name,
                $verificationUrl,
                $expiresInMinutes,
            )
        );

        return redirect()->route('registration.pending')
            ->with('registration_pending_email', $pendingRegistration->email);
    }

    public function verifyRegistration(Request $request, PendingRegistration $pendingRegistration, string $token)
    {
        $user = DB::transaction(function () use ($pendingRegistration, $token): ?User {
            $pending = PendingRegistration::query()
                ->lockForUpdate()
                ->find($pendingRegistration->getKey());

            if (
                ! $pending
                || $pending->expires_at->isPast()
                || ! hash_equals($pending->token_hash, hash('sha256', $token))
            ) {
                return null;
            }

            if (User::query()->where('email', $pending->email)->exists()) {
                $pending->delete();

                return null;
            }

            $user = User::create([
                'name' => $pending->name,
                'email' => $pending->email,
                'password' => $pending->password,
                'role' => 'attendee',
            ]);
            $user->markEmailAsVerified();
            $pending->delete();

            return $user;
        });

        if (! $user) {
            return redirect()->route('register')
                ->withErrors(['email' => 'This verification link is invalid or expired. Please register again.']);
        }

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->intended(route('dashboard'))
            ->with('success', 'Your account has been created and your email verified.');
    }

    public function resendVerificationEmail(Request $request)
    {
        $user = $request->user();
        $rateLimitKey = 'verification-resend:'.$user->getAuthIdentifier();

        if (RateLimiter::tooManyAttempts($rateLimitKey, 1)) {
            $request->session()->put(
                'verification_resend_available_at',
                now()->addSeconds(RateLimiter::availableIn($rateLimitKey))->timestamp
            );

            return back()->with('status', 'verification-link-cooldown');
        }

        $user->sendEmailVerificationNotification();
        RateLimiter::hit($rateLimitKey, self::VERIFICATION_RESEND_DELAY_SECONDS);
        $request->session()->put(
            'verification_resend_available_at',
            now()->addSeconds(self::VERIFICATION_RESEND_DELAY_SECONDS)->timestamp
        );

        return back()->with('status', 'verification-link-sent');
    }

    public function logout(Request $request)
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home')
            ->with('success', 'You have been logged out.');
    }
}
