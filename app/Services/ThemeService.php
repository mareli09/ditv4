<?php

namespace App\Services;

use App\Models\User;

/**
 * Resolves the colour palette for a page: the user's own choice, else the site palette set in the CMS,
 * else the configured default.
 */
class ThemeService
{
    public static function palettes(): array
    {
        return config('themes.palettes');
    }

    public static function isValid(?string $key): bool
    {
        return $key !== null && array_key_exists($key, self::palettes());
    }

    public static function siteKey(array $contents): string
    {
        $key = $contents['site_theme'] ?? null;

        return self::isValid($key) ? $key : config('themes.default');
    }

    public static function resolve(?User $user, array $contents): array
    {
        $key = self::isValid($user?->theme) ? $user->theme : self::siteKey($contents);

        return ['key' => $key] + self::palettes()[$key];
    }
}
