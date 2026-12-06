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

        if (
            Auth::attempt([
                'email' => $request->email,
                'password' => $request->password
            ])
        ) {
            $user = Auth::user();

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

        return back()->with('error', 'Invalid credentials.');
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
