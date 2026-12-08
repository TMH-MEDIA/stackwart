<?php

declare(strict_types=1);

namespace App\Tests\Storage;

use App\Config\Config;
use App\Storage\Database;
use App\Storage\SettingsRepository;
use PHPUnit\Framework\TestCase;

final class DesktopDownloadNoteTest extends TestCase
{
    private SettingsRepository $settings;

    protected function setUp(): void
    {
        $this->settings = new SettingsRepository(new Database(':memory:'), new Config(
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
    }

    public function testNothingIsRecordedAtFirst(): void
    {
        self::assertNull($this->settings->desktopDownload());
    }

    public function testTheStartedDownloadIsRememberedWithVersionAndTime(): void
    {
        $this->settings->setDesktopDownload('4.94.0', 1_700_000_000);

        self::assertSame(['version' => '4.94.0', 'at' => 1_700_000_000], $this->settings->desktopDownload());
    }

    public function testTheNoteCanBeCleared(): void
    {
        $this->settings->setDesktopDownload('4.94.0', 1_700_000_000);
        $this->settings->clearDesktopDownload();

        self::assertNull($this->settings->desktopDownload());
    }
}
