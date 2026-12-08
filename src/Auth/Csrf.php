<?php

declare(strict_types=1);

namespace App\Auth;

/**
 * Cross-site request forgery protection: every POST form carries a secret of
 * the logged-in session. Without it, any web page open in the same browser
 * could post "update everything" to the dashboard.
 */
final class Csrf
{
    public static function token(array &$session): string
    {
        return $session['csrf'] ??= bin2hex(random_bytes(32));
    }

    public static function isValid(array $session, mixed $submitted): bool
    {
        return isset($session['csrf']) && is_string($submitted) && hash_equals($session['csrf'], $submitted);
    }

    /**
     * Adds the hidden token field to every POST form of a rendered page, so
     * the page's many forms do not each have to remember it.
     */
    public static function inject(string $html, string $token): string
    {
        $field = '<input type="hidden" name="csrf" value="' . htmlspecialchars($token, ENT_QUOTES) . '">';

        return (string) preg_replace('/(<form\b[^>]*\bmethod="post"[^>]*>)/i', '$1' . $field, $html);
    }
}
