<?php

declare(strict_types=1);

namespace App\Tests\Storage;

use App\Config\Config;
use App\Storage\Database;
use App\Storage\SettingsRepository;
use PHPUnit\Framework\TestCase;

/**
 * Ollama on/off and address are dashboard settings like everything else:
 * the dashboard wins, config.yaml is the starting value.
 */
final class OllamaOverridesTest extends TestCase
{
    private SettingsRepository $settings;
    private Config $yaml;

    protected function setUp(): void
    {
        $this->yaml = new Config(
            checkIntervalSeconds: 86400,
            notifyChannels: [],
            backupEnabled: false,
            backupPath: null,
            backupVolumeName: 'stackwart-backups',
            backupRetentionDays: 14,
            backupDbHooks: [],
            containerPolicies: [],
            ollamaEnabled: false,
            ollamaHost: 'http://host.docker.internal:11434',
            ollamaModels: [],
            ollamaCheckIntervalSeconds: 604800,
        );
        $this->settings = new SettingsRepository(new Database(':memory:'), $this->yaml);
    }

    public function testStartsWithWhatConfigYamlSays(): void
    {
        self::assertFalse($this->settings->ollamaEnabled());
        self::assertSame('http://host.docker.internal:11434', $this->settings->ollamaHost());
        self::assertFalse($this->settings->isOverridden('ollama'));
        self::assertEquals($this->yaml, $this->settings->effectiveConfig());
    }

    public function testTheDashboardWinsOverConfigYaml(): void
    {
        $this->settings->setOllamaEnabled(true);
        $this->settings->setOllamaHost('http://ollama:11434/');

        $effective = $this->settings->effectiveConfig();

        self::assertTrue($effective->ollamaEnabled);
        self::assertSame('http://ollama:11434', $effective->ollamaHost, 'no trailing slash');
        self::assertTrue($this->settings->isOverridden('ollama'));
        self::assertFalse($this->yaml->ollamaEnabled, 'config.yaml\'s own values are untouched');
    }

    public function testSwitchingOffInTheDashboardBeatsAnEnabledYaml(): void
    {
        $yamlOn = $this->yaml->withOverrides(ollamaEnabled: true);
        $settings = new SettingsRepository(new Database(':memory:'), $yamlOn);
        self::assertTrue($settings->effectiveConfig()->ollamaEnabled);

        $settings->setOllamaEnabled(false);

        self::assertFalse($settings->effectiveConfig()->ollamaEnabled);
    }

    public function testResettingTheGroupGoesBackToTheStartValues(): void
    {
        $this->settings->setOllamaEnabled(true);
        $this->settings->setOllamaHost('http://elsewhere:1');
        $this->settings->setOllamaModels(['a']);

        $this->settings->reset('ollama');

        $effective = $this->settings->effectiveConfig();
        self::assertFalse($effective->ollamaEnabled);
        self::assertSame('http://host.docker.internal:11434', $effective->ollamaHost);
        self::assertSame([], $effective->ollamaModels);
        self::assertFalse($this->settings->isOverridden('ollama'));
    }

    public function testWithOverridesKeepsEverythingElse(): void
    {
        $copy = $this->yaml->withOverrides(ollamaEnabled: true, ollamaHost: 'http://x:1');

        self::assertTrue($copy->ollamaEnabled);
        self::assertSame('http://x:1', $copy->ollamaHost);
        self::assertSame($this->yaml->backupVolumeName, $copy->backupVolumeName);
        self::assertSame($this->yaml->checkIntervalSeconds, $copy->checkIntervalSeconds);
    }
}
