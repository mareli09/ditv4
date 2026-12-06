<?php

namespace App\Http\Controllers;

use App\Services\EmergencyAccessService;
use Illuminate\Http\Request;

class EmergencyAccessController extends Controller
{
    public function __construct(private EmergencyAccessService $access) {}

    public function show()
    {
        return view('auth.emergency-access', [
            'configured' => $this->access->isConfigured(),
            'masked' => $this->access->maskedEmail(),
        ]);
    }

    public function send()
    {
        if (!$this->access->isConfigured()) {
            return back()->withErrors(['recovery' => 'Emergency access is not configured on this server.']);
        }

        try {
            $this->access->sendLink();
        } catch (\Throwable $e) {
            report($e);

            return back()->withErrors(['recovery' => 'The email could not be sent. Ask the maintainer to run "php artisan access:recover" on the server.']);
        }

        return back()->with('success', 'A one-time access link was sent to the system maintainer (' . $this->access->maskedEmail() . ').');
    }

    public function showReset(string $token)
    {
        abort_unless($this->access->tokenIsValid($token), 403, 'This emergency access link is invalid, already used, or expired.');

        return view('auth.emergency-access-reset', [
            'token' => $token,
            'account' => config('auth.recovery.account'),
        ]);
    }

    public function reset(Request $request, string $token)
    {
        $request->validate(['password' => ['required', 'confirmed', 'min:12', \Illuminate\Validation\Rules\Password::defaults()]]);

        abort_unless($this->access->redeem($token, $request->password), 403, 'This emergency access link is invalid, already used, or expired.');

        return redirect()->route('login')->with('success', 'Recovery account restored. Log in as ' . config('auth.recovery.account') . ', fix the locked accounts, then deactivate the recovery account.');
    }
}
