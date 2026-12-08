<?php

declare(strict_types=1);

namespace App\Tests\Config;

use App\Config\ConfigException;
use App\Config\ConfigLoader;
use App\Diagnostics\DiagnosticUploadException;
use App\Storage\Database;
use App\Storage\SettingsRepository;
use PHPUnit\Framework\TestCase;

/**
 * diagnostics.upload_url: where "Direkt senden" posts the report. Empty by default, and then the button
 * does not exist. A saved dashboard value beats config.yaml like every other setting.
 */
final class DiagnosticsUploadUrlTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'cfg-') . '.yaml';
    }

    protected function tearDown(): void
    {
        unlink($this->file);
    }

    private function load(string $yaml): \App\Config\Config
    {
        file_put_contents($this->file, $yaml);

        return ConfigLoader::loadFromFile($this->file);
    }

    public function testEmptyByDefault(): void
    {
        self::assertSame('', $this->load("global:\n  check_interval: 24h\n")->diagnosticsUploadUrl);
    }

    public function testAnHttpsAddressIsTaken(): void
    {
        $config = $this->load("diagnostics:\n  upload_url: \"https://hooks.example.org/webhook/abc\"\n");

        self::assertSame('https://hooks.example.org/webhook/abc', $config->diagnosticsUploadUrl);
    }

    public function testAWrongAddressIsAConfigurationErrorWithTheKeyName(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('diagnostics.upload_url');

        $this->load("diagnostics:\n  upload_url: \"http://example.org/hook\"\n");
    }

    public function testTheDashboardValueWinsAndResetGoesBackToTheYaml(): void
    {
        $config = $this->load("diagnostics:\n  upload_url: \"https://yaml.example.org/a\"\n");
        $settings = new SettingsRepository(new Database(':memory:'), $config);
        self::assertSame('https://yaml.example.org/a', $settings->effectiveConfig()->diagnosticsUploadUrl);

        $settings->setDiagnosticsUploadUrl('https://dashboard.example.org/b');
        self::assertSame('https://dashboard.example.org/b', $settings->effectiveConfig()->diagnosticsUploadUrl);
        self::assertTrue($settings->isOverridden('diagnostics'));

        $settings->setDiagnosticsUploadUrl('');
        self::assertSame('', $settings->effectiveConfig()->diagnosticsUploadUrl, 'switched off in the dashboard beats an address in config.yaml');

        $settings->reset('diagnostics');
        self::assertSame('https://yaml.example.org/a', $settings->effectiveConfig()->diagnosticsUploadUrl);
    }

    public function testASavedAddressMustBeValidToo(): void
    {
        $settings = new SettingsRepository(new Database(':memory:'), $this->load("global:\n  check_interval: 24h\n"));

        $this->expectException(DiagnosticUploadException::class);

        $settings->setDiagnosticsUploadUrl('http://example.org/hook');
    }
}
