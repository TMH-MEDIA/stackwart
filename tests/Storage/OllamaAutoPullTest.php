<?php

declare(strict_types=1);

namespace App\Tests\Storage;

use App\Config\Config;
use App\Config\ConfigLoader;
use App\Dashboard\OllamaSettings;
use App\Storage\Database;
use App\Storage\SettingsRepository;
use PHPUnit\Framework\TestCase;

/**
 * "Neue Staende automatisch laden": OFF unless someone switches it on; a
 * dashboard setting like the others (dashboard wins, config.yaml is the start value).
 */
final class OllamaAutoPullTest extends TestCase
{
    private function config(bool $autoPull = false): Config
    {
        return new Config(
            checkIntervalSeconds: 86400,
            notifyChannels: [],
            backupEnabled: false,
            backupPath: null,
            backupVolumeName: 'v',
            backupRetentionDays: 14,
            backupDbHooks: [],
            containerPolicies: [],
            ollamaEnabled: true,
            ollamaHost: 'http://host.docker.internal:11434',
            ollamaModels: [],
            ollamaCheckIntervalSeconds: 604800,
            ollamaAutoPull: $autoPull,
        );
    }

    public function testItIsOffByDefaultInConfigAndInTheRepository(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'cfg-') . '.yaml';
        file_put_contents($file, "ollama_models:\n  enabled: true\n");
        try {
            self::assertFalse(ConfigLoader::loadFromFile($file)->ollamaAutoPull);
        } finally {
            unlink($file);
        }

        $settings = new SettingsRepository(new Database(':memory:'), $this->config());
        self::assertFalse($settings->ollamaAutoPull());
        self::assertFalse($settings->effectiveConfig()->ollamaAutoPull);
    }

    public function testConfigYamlCanStartItOn(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'cfg-') . '.yaml';
        file_put_contents($file, "ollama_models:\n  enabled: true\n  auto_pull: true\n");
        try {
            self::assertTrue(ConfigLoader::loadFromFile($file)->ollamaAutoPull);
        } finally {
            unlink($file);
        }
    }

    public function testTheDashboardWinsAndResetGoesBackToTheYaml(): void
    {
        $settings = new SettingsRepository(new Database(':memory:'), $this->config(autoPull: true));
        self::assertTrue($settings->effectiveConfig()->ollamaAutoPull);

        $settings->setOllamaAutoPull(false);
        self::assertFalse($settings->effectiveConfig()->ollamaAutoPull, 'switched off in the dashboard beats an "on" in config.yaml');
        self::assertTrue($settings->isOverridden('ollama'));

        $settings->reset('ollama');
        self::assertTrue($settings->effectiveConfig()->ollamaAutoPull);
    }

    public function testTheSettingsFormSavesIt(): void
    {
        $settings = new SettingsRepository(new Database(':memory:'), $this->config());
        $ollama = new OllamaSettings($settings);

        $ollama->save(true, '', '', false, true);
        self::assertTrue($settings->ollamaAutoPull());

        $ollama->save(true, '', '', false, false);
        self::assertFalse($settings->ollamaAutoPull());
    }
}
