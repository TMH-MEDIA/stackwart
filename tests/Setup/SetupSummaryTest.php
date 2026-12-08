<?php

declare(strict_types=1);

namespace App\Tests\Setup;

use App\Config\Config;
use App\Config\Secrets;
use App\Setup\SetupSummary;
use App\Storage\Database;
use App\Storage\SettingsRepository;
use PHPUnit\Framework\TestCase;

/**
 * The last page of the assistant must not say "aus" about Ollama after a working connection test
 * just because no model was taken over.
 */
final class SetupSummaryTest extends TestCase
{
    private SettingsRepository $settings;
    private Secrets $secrets;

    protected function setUp(): void
    {
        $yaml = new Config(
            checkIntervalSeconds: 86400,
            notifyChannels: [],
            backupEnabled: false,
            backupPath: null,
            backupVolumeName: 'v',
            backupRetentionDays: 14,
            backupDbHooks: [],
            containerPolicies: [],
            ollamaEnabled: false,
            ollamaHost: 'http://host.docker.internal:11434',
            ollamaModels: [],
            ollamaCheckIntervalSeconds: 604800,
        );
        $this->settings = new SettingsRepository(new Database(':memory:'), $yaml);
        $this->secrets = new Secrets(sys_get_temp_dir() . '/summary-secrets-' . bin2hex(random_bytes(4)) . '.env');
    }

    /**
     * @return array{label: string, text: string, done: bool}
     */
    private function ollama(): array
    {
        return SetupSummary::lines($this->settings, $this->secrets, $this->settings->effectiveConfig())[1];
    }

    public function testNothingDoneIsSimplyOff(): void
    {
        self::assertSame('aus', $this->ollama()['text']);
        self::assertFalse($this->ollama()['done']);
    }

    public function testAnAddressWithoutModelsSaysWhatHappenedAndWhatIsLeftToDo(): void
    {
        $this->settings->setOllamaHost('http://host.docker.internal:11434'); // "Weiter ohne Modelle" after a connection test

        $line = $this->ollama();

        self::assertStringContainsString('Adresse gespeichert (http://host.docker.internal:11434)', $line['text']);
        self::assertStringContainsString('Beobachtung aus', $line['text']);
        self::assertStringContainsString('später übernehmen', $line['text']);
        self::assertFalse($line['done']);
    }

    public function testMonitoringOnWithoutModelsIsNotCalledDone(): void
    {
        $this->settings->setOllamaEnabled(true);

        $line = $this->ollama();

        self::assertStringContainsString('noch keine Modelle', $line['text']);
        self::assertFalse($line['done']);
    }

    public function testWithModelsItIsDone(): void
    {
        $this->settings->setOllamaEnabled(true);
        $this->settings->setOllamaModels(['llama3:latest']);

        self::assertTrue($this->ollama()['done']);
        self::assertStringContainsString('1 Modell(e) unter Beobachtung', $this->ollama()['text']);
    }
}
