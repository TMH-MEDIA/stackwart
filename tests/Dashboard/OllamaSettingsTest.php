<?php

declare(strict_types=1);

namespace App\Tests\Dashboard;

use App\Config\Config;
use App\Dashboard\OllamaSettings;
use App\Ollama\OllamaInventoryResult;
use App\Storage\Database;
use App\Storage\SettingsRepository;
use PHPUnit\Framework\TestCase;

final class OllamaSettingsTest extends TestCase
{
    private SettingsRepository $settings;
    private OllamaSettings $ollama;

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
        $this->ollama = new OllamaSettings($this->settings);
    }

    /**
     * @param string[] $names
     */
    private static function installed(array $names, bool $reachable = true, ?string $error = null): OllamaInventoryResult
    {
        return new OllamaInventoryResult(
            'http://host.docker.internal:11434',
            $reachable,
            array_map(static fn (string $n): array => ['name' => $n, 'size' => 1, 'digest' => 'd'], $names),
            $error,
            time(),
        );
    }

    public function testSavesSwitchHostAndModelList(): void
    {
        $message = $this->ollama->save(true, ' http://ollama:11434/ ', "llama3\r\n\r\n qwen3-embedding:0.6b \nllama3\n", true);

        self::assertTrue($this->settings->ollamaEnabled());
        self::assertSame('http://ollama:11434', $this->settings->ollamaHost());
        self::assertSame(['llama3', 'qwen3-embedding:0.6b'], $this->settings->ollamaModels(), 'trimmed, no duplicates');
        self::assertTrue($this->settings->ollamaPullMissing());
        self::assertStringContainsString('2 Modelle', $message);
    }

    public function testEmptyHostMeansTheDockerHostDefault(): void
    {
        $this->ollama->save(true, '   ', '', false);

        self::assertSame('http://host.docker.internal:11434', $this->settings->ollamaHost());
    }

    public function testRejectsAnInvalidAddressOrModelNameWithoutSavingAnything(): void
    {
        foreach ([['ftp://x', 'a'], ['localhost:11434', 'a'], ['http://ok:1', 'bad name!']] as [$host, $models]) {
            try {
                $this->ollama->save(true, $host, $models, false);
                self::fail("expected an error for {$host} / {$models}");
            } catch (\RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }

        self::assertFalse($this->settings->isOverridden('ollama'));
    }

    public function testAdoptingAddsTheInstalledModelsToTheList(): void
    {
        $message = $this->ollama->adoptInstalled(self::installed(['llama3:latest', 'mistral:latest']));

        self::assertSame(['llama3:latest', 'mistral:latest'], $this->settings->ollamaModels());
        self::assertStringContainsString('2 Modell(e)', $message);
        self::assertStringContainsString('speichere', $message);
    }

    public function testAdoptingKeepsWhatIsListedAndDoesNotDuplicateLatestTags(): void
    {
        $this->settings->setOllamaModels(['llama3', 'special:7b']);

        $this->ollama->adoptInstalled(self::installed(['llama3:latest', 'mistral:latest']));

        self::assertSame(['llama3', 'special:7b', 'mistral:latest'], $this->settings->ollamaModels());
    }

    public function testAdoptingWithNothingNewSaysSo(): void
    {
        $this->settings->setOllamaModels(['llama3']);

        $message = $this->ollama->adoptInstalled(self::installed(['llama3:latest']));

        self::assertSame('Alle installierten Modelle stehen schon in der Liste.', $message);
        self::assertSame(['llama3'], $this->settings->ollamaModels());
    }

    public function testAdoptingFromAnUnreachableOllamaShowsTheExplanation(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Ollama unter x nicht erreichbar');

        $this->ollama->adoptInstalled(self::installed([], false, 'Ollama unter x nicht erreichbar'));
    }

    public function testAdoptingFromAnEmptyOllamaSaysSo(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('keine Modelle installiert');

        $this->ollama->adoptInstalled(self::installed([]));
    }
}
