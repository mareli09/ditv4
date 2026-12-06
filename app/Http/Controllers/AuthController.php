<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthController extends Controller
{
    public function showLogin()
    {
        return view('auth.login');
    }

    public function login(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required'
        ]);

        // §23 A9 login throttling: per e-mail + client; failed attempts lock the pair for a while
        $throttleKey = 'login|' . \Illuminate\Support\Str::lower((string) $request->input('email')) . '|' . $request->ip();
        if (\Illuminate\Support\Facades\RateLimiter::tooManyAttempts($throttleKey, max(1, (int) config('security.login_max_attempts')))) {
            $seconds = \Illuminate\Support\Facades\RateLimiter::availableIn($throttleKey);
            \App\Models\AuditLog::record('auth.lockout', null, ['email_sha256' => hash('sha256', \Illuminate\Support\Str::lower((string) $request->input('email')))]);

            return back()->withInput($request->only('email'))
                ->with('error', 'Too many login attempts. Try again in ' . max(1, (int) ceil($seconds / 60)) . ' minute(s).');
        }

        if (
            Auth::attempt([
                'email' => $request->email,
                'password' => $request->password
            ])
        ) {
            $user = Auth::user();
            \Illuminate\Support\Facades\RateLimiter::clear($throttleKey);

            // Check if user is archived or inactive
            if ($user->archived_at !== null || !$user->is_active) {
                Auth::logout();
                return back()->with('error', 'This user account is inactive or archived. Contact administrator.');
            }

            // Partner accounts of a deactivated partner institution cannot sign in (§23 A1)
            if ($user->isPartner() && !$user->partnerInstitution?->is_active) {
                Auth::logout();
                return back()->with('error', "Your institution's pilot access is inactive. Contact the 4CESO administrator.");
            }

            $request->session()->regenerate();

            // Check email verification
            if (config('auth.email_verification') && !$user->email_verified_at) {
                try {
                    VerifyEmailController::sendVerificationEmail($user);
                } catch (\Exception $e) {
                    // Mail failure should not block login flow
                }
                return redirect()->route('verification.notice')
                    ->with('info', 'Please check your email and verify your account before continuing.');
            }

            // Role-based redirect
            if ($user->role === 'IT') {
                return redirect()->route('it.dashboard');
            }

            if ($user->role === 'CESO') {
                return redirect()->route('ceso.dashboard');
            }

            if ($user->role === 'Researcher') {
                return redirect()->route('research.pilot');
            }

            if ($user->role === 'Community') {
                return redirect()->route('community.dashboard');
            }

            if ($user->role === 'Student') {
                return redirect()->route('student.dashboard');
            }

            if ($user->role === 'Faculty') {
                return redirect()->route('faculty.dashboard');
            }

            if ($user->role === 'Staff') {
                return redirect()->route('staff.dashboard');
            }

            return redirect('/');
        }

        \Illuminate\Support\Facades\RateLimiter::hit($throttleKey, max(1, (int) config('security.login_decay_seconds')));

        return back()->withInput($request->only('email'))->with('error', 'Invalid credentials.');
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
