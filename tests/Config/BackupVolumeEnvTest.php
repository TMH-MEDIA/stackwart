<?php

declare(strict_types=1);

namespace App\Tests\Config;

use App\Config\ConfigLoader;
use PHPUnit\Framework\TestCase;

/**
 * The backup helpers mount the backup volume BY NAME. In a second instance (or with a
 * config.yaml copied from the first) a name taken from the file would be somebody elses volume.
 */
final class BackupVolumeEnvTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'cfg-') . '.yaml';
        putenv('UT_BACKUP_VOLUME');
    }

    protected function tearDown(): void
    {
        unlink($this->file);
        putenv('UT_BACKUP_VOLUME');
    }

    public function testTheContainersOwnVolumeNameWinsOverTheFile(): void
    {
        file_put_contents($this->file, "backup:\n  enabled: true\n  path: /backups\n  volume_name: stackwart-backups\n");
        putenv('UT_BACKUP_VOLUME=ut-test-backups');

        self::assertSame('ut-test-backups', ConfigLoader::loadFromFile($this->file)->backupVolumeName);
    }

    public function testWithoutTheVariableTheFileCountsAsBefore(): void
    {
        file_put_contents($this->file, "backup:\n  enabled: true\n  path: /backups\n  volume_name: my-own-volume\n");

        self::assertSame('my-own-volume', ConfigLoader::loadFromFile($this->file)->backupVolumeName);
    }

    public function testNeitherVariableNorFileGivesTheClassicName(): void
    {
        file_put_contents($this->file, "global:\n  check_interval: 24h\n");

        self::assertSame('stackwart-backups', ConfigLoader::loadFromFile($this->file)->backupVolumeName);
    }

    public function testAnEmptyVariableIsIgnored(): void
    {
        file_put_contents($this->file, "backup:\n  volume_name: from-file\n");
        putenv('UT_BACKUP_VOLUME=');

        self::assertSame('from-file', ConfigLoader::loadFromFile($this->file)->backupVolumeName);
    }
}
