<?php

declare(strict_types=1);

namespace App\Tests\Storage;

use App\Config\Config;
use App\Storage\Database;
use App\Storage\SettingsRepository;
use PHPUnit\Framework\TestCase;

final class StackAccessSettingTest extends TestCase
{
    public function testTheAccessIsOffUntilTheUserAllowsItAndCanBeSwitchedOffAgain(): void
    {
        $settings = new SettingsRepository(new Database(':memory:'), new Config(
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
        ));

        self::assertFalse($settings->stackAccess(), 'nothing is read or written without a click');

        $settings->setStackAccess(true);
        self::assertTrue($settings->stackAccess());

        $settings->setStackAccess(false);
        self::assertFalse($settings->stackAccess());
    }
}
