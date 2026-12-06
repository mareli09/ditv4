<?php

namespace App\Services;

use App\Mail\EmergencyAccessMail;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Break-glass access for when no IT/CESO account can log in.
 *
 * A one-time link goes only to the maintainer address in .env (RECOVERY_EMAIL), never to the requester,
 * so anyone may ask for it. The link sets the password of a dedicated IT recovery account.
 */
class EmergencyAccessService
{
    private const CACHE_KEY = 'emergency_access_token';

    public function recoveryEmail(): ?string
    {
        $email = trim((string) config('auth.recovery.email'));

        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    public function isConfigured(): bool
    {
        return $this->recoveryEmail() !== null;
    }

    /** "m•••••t@gmail.com" — first and last character of the name, fixed-length mask so the length is hidden. */
    public static function mask(?string $email): string
    {
        if (!$email || !str_contains($email, '@')) {
            return 'not configured';
        }
        [$name, $domain] = explode('@', $email, 2);

        return mb_substr($name, 0, 1) . '•••••' . (mb_strlen($name) > 1 ? mb_substr($name, -1) : '') . '@' . $domain;
    }

    public function maskedEmail(): string
    {
        return self::mask($this->recoveryEmail());
    }

    /** Issue a new one-time token (replacing any earlier one) and email the link to the maintainer. */
    public function sendLink(): void
    {
        $token = Str::random(64);
        $minutes = (int) config('auth.recovery.link_minutes');
        Cache::put(self::CACHE_KEY, hash('sha256', $token), now()->addMinutes($minutes));

        Mail::to($this->recoveryEmail())->send(new EmergencyAccessMail(
            route('emergency-access.reset', $token),
            config('auth.recovery.account'),
            $minutes
        ));
        AuditLog::record('emergency_access.link_sent', null, ['to' => $this->maskedEmail()]);
    }

    public function tokenIsValid(string $token): bool
    {
        $hash = Cache::get(self::CACHE_KEY);

        return is_string($hash) && hash_equals($hash, hash('sha256', $token));
    }

    /** Use the token once: set the recovery account's password. */
    public function redeem(string $token, string $password): ?User
    {
        if (!$this->tokenIsValid($token)) {
            return null;
        }
        Cache::forget(self::CACHE_KEY);

        return $this->restoreAccount($password, 'link');
    }

    /** Create or re-enable the IT recovery account with the given password. */
    public function restoreAccount(string $password, string $via): User
    {
        $user = User::firstOrNew(['email' => config('auth.recovery.account')]);
        $user->fill([
            'name' => 'Emergency Recovery (IT)',
            'password' => Hash::make($password),
            'role' => 'IT',
            'is_active' => 1,
            'archived_at' => null,
        ]);
        $user->forceFill(['email_verified_at' => $user->email_verified_at ?? now()])->save();

        AuditLog::record('emergency_access.restored', $user, ['via' => $via]);

        return $user;
    }
}
