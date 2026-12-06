<?php

/*
|--------------------------------------------------------------------------
| Deployment hardening for the hosted pilot (CLAUDE.md §23 A9)
|--------------------------------------------------------------------------
| force_https: redirect http → https, send HSTS, generate https URLs. On by default when APP_ENV=production.
| Behind a reverse proxy / load balancer, also set TRUSTED_PROXIES so Laravel sees the original scheme.
*/

return [
    'force_https' => filter_var(env('APP_FORCE_HTTPS', env('APP_ENV') === 'production'), FILTER_VALIDATE_BOOLEAN),
    'hsts_max_age' => (int) env('HSTS_MAX_AGE', 31536000),

    // login throttling: failed attempts per e-mail + client before a lockout of login_decay_seconds
    'login_max_attempts' => (int) env('LOGIN_MAX_ATTEMPTS', 5),
    'login_decay_seconds' => (int) env('LOGIN_DECAY_SECONDS', 300),

    // password policy for every password set in the app (registration, reset, profile, IT, partner accounts)
    'password_min_length' => (int) env('PASSWORD_MIN_LENGTH', 10),
];
