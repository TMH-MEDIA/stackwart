<?php

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Auth\Auth;
use App\Auth\AuthException;
use App\Auth\Csrf;
use App\Config\Config;
use App\Config\Secrets;
use App\Storage\Database;
use App\Storage\SettingsRepository;
use PHPUnit\Framework\TestCase;

final class AuthTest extends TestCase
{
    private SettingsRepository $settings;
    private Auth $auth;

    protected function setUp(): void
    {
        $defaults = new Config(
            checkIntervalSeconds: 86400,
            notifyChannels: [],
            backupEnabled: false,
            backupPath: null,
            backupVolumeName: 'stackwart-backups',
            backupRetentionDays: 14,
            backupDbHooks: [],
            containerPolicies: [],
            ollamaEnabled: false,
            ollamaHost: 'http://localhost:11434',
            ollamaModels: [],
            ollamaCheckIntervalSeconds: 604800,
        );
        $this->settings = new SettingsRepository(new Database(':memory:'), $defaults);
        $this->auth = new Auth($this->settings, new Secrets('/nonexistent/secrets.env'));
    }

    public function testNothingIsConfiguredUntilAPasswordWasSet(): void
    {
        self::assertFalse($this->auth->isConfigured());
        self::assertFalse($this->auth->attempt('anything at all'), 'with no password set nobody gets in');
    }

    public function testPasswordIsStoredAsAHashAndChecks(): void
    {
        $this->auth->setPassword('correct horse battery', 'correct horse battery');

        self::assertTrue($this->auth->isConfigured());
        self::assertNotSame('correct horse battery', $this->settings->dashboardPasswordHash());
        self::assertTrue(password_verify('correct horse battery', (string) $this->settings->dashboardPasswordHash()));
        self::assertTrue($this->auth->attempt('correct horse battery'));
        self::assertFalse($this->auth->attempt('wrong password!'));
    }

    public function testTooShortOrMismatchedPasswordsAreRefused(): void
    {
        try {
            $this->auth->setPassword('short', 'short');
            self::fail('too short');
        } catch (AuthException $e) {
            self::assertStringContainsString('mindestens', $e->getMessage());
        }

        try {
            $this->auth->setPassword('long enough password', 'another long one!!');
            self::fail('mismatch');
        } catch (AuthException $e) {
            self::assertStringContainsString('nicht gleich', $e->getMessage());
        }

        self::assertFalse($this->auth->isConfigured());
    }

    public function testFiveWrongPasswordsInARowBlockLoginEvenForTheRightPassword(): void
    {
        $this->auth->setPassword('correct horse battery', 'correct horse battery');

        for ($i = 0; $i < 5; $i++) {
            self::assertFalse($this->auth->attempt('guess ' . $i, 1000));
        }

        $this->expectException(AuthException::class);
        $this->expectExceptionMessage('Zu viele falsche Versuche');
        $this->auth->attempt('correct horse battery', 1001);
    }

    public function testTheBlockEndsAfterAWhileAndASuccessResetsTheCounter(): void
    {
        $this->auth->setPassword('correct horse battery', 'correct horse battery');
        for ($i = 0; $i < 5; $i++) {
            $this->auth->attempt('guess', 1000);
        }

        self::assertTrue($this->auth->attempt('correct horse battery', 1000 + 301));
        self::assertSame(['failures' => 0, 'lockedUntil' => 0], $this->settings->loginThrottle());
    }

    public function testAHashFromTheEnvironmentWinsAndCannotBeChangedHere(): void
    {
        $file = sys_get_temp_dir() . '/auth-secrets-' . bin2hex(random_bytes(4)) . '.env';
        file_put_contents($file, 'DASHBOARD_PASSWORD_HASH=' . password_hash('from the file!!', PASSWORD_DEFAULT) . "\n");

        try {
            $auth = new Auth($this->settings, new Secrets($file));

            self::assertTrue($auth->isConfigured());
            self::assertTrue($auth->isFixedByEnvironment());
            self::assertTrue($auth->attempt('from the file!!'));
            $this->expectException(AuthException::class);
            $auth->setPassword('a different password', 'a different password');
        } finally {
            unlink($file);
        }
    }

    public function testCsrfTokenIsCheckedAndInjectedIntoEveryPostFormOnly(): void
    {
        $session = [];
        $token = Csrf::token($session);

        self::assertSame($token, Csrf::token($session), 'one token per session');
        self::assertTrue(Csrf::isValid($session, $token));
        self::assertFalse(Csrf::isValid($session, 'forged'));
        self::assertFalse(Csrf::isValid($session, null));
        self::assertFalse(Csrf::isValid([], $token), 'no session, no valid token');

        $html = '<form method="post" class="x"><button>a</button></form><form method="get"></form><FORM METHOD="post"></FORM>';
        $out = Csrf::inject($html, $token);

        self::assertSame(2, substr_count($out, 'name="csrf"'));
        self::assertStringContainsString('<form method="get"></form>', $out);
    }
}
