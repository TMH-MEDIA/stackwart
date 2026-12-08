<?php

declare(strict_types=1);

namespace App\Auth;

/**
 * Opens and - importantly - lets go of the PHP session.
 *
 * PHP's file sessions are locked: session_start() waits until the request that
 * holds the session file has ended. A page that takes long (a registry check,
 * a model download) would therefore freeze every other request of the same
 * browser - the dashboard looked "dead" for the whole time. A request that has
 * read what it needs (login state, CSRF token) must call release() right away;
 * $_SESSION stays readable afterwards, it just is not written back any more.
 */
final class SessionStarter
{
    public const NAME = 'stackwart';

    public static function start(bool $secureCookie): void
    {
        session_name(self::NAME);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Strict',
            'secure' => $secureCookie,
        ]);
        session_start();
    }

    /**
     * Writes the session out and drops the lock (a no-op if no session is open).
     */
    public static function release(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }
}
