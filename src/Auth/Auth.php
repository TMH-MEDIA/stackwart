<?php

declare(strict_types=1);

namespace App\Auth;

use App\Config\Secrets;
use App\Storage\SettingsRepository;

/**
 * The dashboard's only login: one password. The dashboard can replace
 * containers and talks to the Docker socket, which is as good as root on the
 * machine - it must never be open to whoever can reach the port.
 *
 * The password is stored as a hash (SQLite settings) or given as a hash in
 * secrets.env / the environment (DASHBOARD_PASSWORD_HASH, e.g. for
 * unattended installs). Before one exists, the first visit asks for it.
 */
final class Auth
{
    public const MIN_LENGTH = 10;
    private const MAX_FAILURES = 5;
    private const LOCK_SECONDS = 300;

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly Secrets $secrets,
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->hash() !== null;
    }

    /** True if the password comes from the environment and so cannot be changed here. */
    public function isFixedByEnvironment(): bool
    {
        return $this->secrets->get('DASHBOARD_PASSWORD_HASH') !== '';
    }

    /**
     * @throws AuthException
     */
    public function setPassword(string $password, string $confirm): void
    {
        if ($this->isFixedByEnvironment()) {
            throw new AuthException('Das Passwort ist über DASHBOARD_PASSWORD_HASH festgelegt und kann hier nicht geändert werden.');
        }
        if (mb_strlen($password) < self::MIN_LENGTH) {
            throw new AuthException('Das Passwort muss mindestens ' . self::MIN_LENGTH . ' Zeichen lang sein.');
        }
        if (!hash_equals($password, $confirm)) {
            throw new AuthException('Die beiden Passwörter sind nicht gleich.');
        }

        $this->settings->setDashboardPasswordHash(password_hash($password, PASSWORD_DEFAULT));
    }

    /**
     * Checks a login attempt. After a few wrong passwords in a row the login
     * is blocked for a while - a script guessing passwords gets nowhere.
     *
     * @throws AuthException if blocked
     */
    public function attempt(string $password, ?int $now = null): bool
    {
        $now ??= time();
        $hash = $this->hash();
        if ($hash === null) {
            return false;
        }

        $throttle = $this->settings->loginThrottle();
        if ($throttle['lockedUntil'] > $now) {
            throw new AuthException('Zu viele falsche Versuche - bitte in ' . ($throttle['lockedUntil'] - $now) . ' Sekunden erneut versuchen.');
        }

        if (password_verify($password, $hash)) {
            $this->settings->setLoginThrottle(0, 0);

            return true;
        }

        $failures = $throttle['failures'] + 1;
        $lockedUntil = $failures >= self::MAX_FAILURES ? $now + self::LOCK_SECONDS : 0;
        $this->settings->setLoginThrottle($lockedUntil > 0 ? 0 : $failures, $lockedUntil);

        return false;
    }

    private function hash(): ?string
    {
        $fromEnv = $this->secrets->get('DASHBOARD_PASSWORD_HASH');

        return $fromEnv !== '' ? $fromEnv : $this->settings->dashboardPasswordHash();
    }
}
