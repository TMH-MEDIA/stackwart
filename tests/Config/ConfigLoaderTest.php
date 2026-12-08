<?php

declare(strict_types=1);

namespace App\Tests\Config;

use App\Config\ConfigException;
use App\Config\ConfigLoader;
use App\Config\ContainerPolicy;
use PHPUnit\Framework\TestCase;

final class ConfigLoaderTest extends TestCase
{
    private string $tmpFile;

    protected function setUp(): void
    {
        $this->tmpFile = tempnam(sys_get_temp_dir(), 'config-test-') . '.yaml';
    }

    protected function tearDown(): void
    {
        if (is_file($this->tmpFile)) {
            unlink($this->tmpFile);
        }
    }

    public function testLoadsExampleConfig(): void
    {
        putenv('NTFY_TOKEN=secret-token-value');

        $config = ConfigLoader::loadFromFile(dirname(__DIR__, 2) . '/config.example.yaml');

        self::assertSame(86400, $config->checkIntervalSeconds);
        self::assertCount(1, $config->notifyChannels);
        self::assertSame('secret-token-value', $config->notifyChannels[0]['token']);
        self::assertTrue($config->backupEnabled);
        self::assertSame('/backups', $config->backupPath);
        self::assertSame('stackwart-backups', $config->backupVolumeName);
        self::assertSame(14, $config->backupRetentionDays);
        self::assertTrue($config->backupDbHooks['postgres']);
        self::assertSame(ContainerPolicy::PullOnly, $config->policyFor('nightly-batch-job'));
        self::assertSame(ContainerPolicy::Monitor, $config->policyFor('monitoring-only-service'));
        self::assertSame(ContainerPolicy::Monitor, $config->policyFor('unlisted-container'), 'the example must be cautious: report only');
        self::assertTrue($config->ollamaEnabled);
        self::assertSame('http://host.docker.internal:11434', $config->ollamaHost);
        self::assertFalse($config->ollamaPullMissing, 'pull_missing must default to off');
        self::assertSame(['llama3.1', 'mistral'], $config->ollamaModels);
        self::assertSame(604800, $config->ollamaCheckIntervalSeconds);

        putenv('NTFY_TOKEN');
    }

    public function testOllamaHostDefaultsToTheDockerHostNotToLocalhost(): void
    {
        // localhost inside the container is the tool itself, never where Ollama runs
        file_put_contents($this->tmpFile, "ollama_models:
  enabled: true
");

        $config = ConfigLoader::loadFromFile($this->tmpFile);

        self::assertSame('http://host.docker.internal:11434', $config->ollamaHost);
        self::assertSame(ConfigLoader::DEFAULT_OLLAMA_HOST, $config->ollamaHost);
    }

    public function testOllamaMayBeEnabledWithoutAModelListYet(): void
    {
        // the dashboard offers to take over the installed models, so an empty list is a normal state
        file_put_contents($this->tmpFile, "ollama_models:
  enabled: true
  models: []
");

        $config = ConfigLoader::loadFromFile($this->tmpFile);

        self::assertTrue($config->ollamaEnabled);
        self::assertSame([], $config->ollamaModels);
    }

    public function testDefaultPolicyIsRestartUnlessConfigured(): void
    {
        file_put_contents($this->tmpFile, "global:\n  check_interval: \"24h\"\n");

        $config = ConfigLoader::loadFromFile($this->tmpFile);

        self::assertSame(ContainerPolicy::Restart, $config->defaultPolicy);
        self::assertSame(ContainerPolicy::Restart, $config->policyFor('anything'));
    }

    public function testGlobalDefaultPolicyAppliesToEveryContainerWithoutItsOwnEntry(): void
    {
        file_put_contents($this->tmpFile, <<<YAML
        global:
          default_update_policy: monitor
        containers:
          special:
            update_policy: pull-only
        YAML);

        $config = ConfigLoader::loadFromFile($this->tmpFile);

        self::assertSame(ContainerPolicy::Monitor, $config->policyFor('unlisted-container'));
        self::assertSame(ContainerPolicy::PullOnly, $config->policyFor('special'), 'an explicit entry beats the default');
    }

    public function testInvalidDefaultPolicyThrows(): void
    {
        file_put_contents($this->tmpFile, "global:\n  default_update_policy: sometimes\n");

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('global.default_update_policy must be one of');

        ConfigLoader::loadFromFile($this->tmpFile);
    }

    public function testMissingFileThrows(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('config file not found');

        ConfigLoader::loadFromFile('/nonexistent/config.yaml');
    }

    public function testInvalidUpdatePolicyThrows(): void
    {
        file_put_contents($this->tmpFile, <<<YAML
        containers:
          my-app:
            update_policy: not-a-real-policy
        YAML);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('update_policy must be one of');

        ConfigLoader::loadFromFile($this->tmpFile);
    }

    public function testBackupEnabledWithoutPathThrows(): void
    {
        file_put_contents($this->tmpFile, <<<YAML
        backup:
          enabled: true
        YAML);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('backup.path is required');

        ConfigLoader::loadFromFile($this->tmpFile);
    }

    public function testMissingEnvVarThrows(): void
    {
        file_put_contents($this->tmpFile, <<<YAML
        global:
          notify:
            - type: ntfy
              token: "\${DEFINITELY_UNSET_VAR}"
        YAML);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('DEFINITELY_UNSET_VAR');

        ConfigLoader::loadFromFile($this->tmpFile);
    }

    public function testInvalidDurationThrows(): void
    {
        file_put_contents($this->tmpFile, <<<YAML
        global:
          check_interval: "notaduration"
        YAML);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('invalid duration');

        ConfigLoader::loadFromFile($this->tmpFile);
    }
}
