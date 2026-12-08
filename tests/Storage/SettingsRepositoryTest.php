<?php

declare(strict_types=1);

namespace App\Tests\Storage;

use App\Config\Config;
use App\Config\ContainerPolicy;
use App\Storage\Database;
use App\Storage\SettingsRepository;
use PHPUnit\Framework\TestCase;

final class SettingsRepositoryTest extends TestCase
{
    private SettingsRepository $settings;
    private Config $yaml;

    protected function setUp(): void
    {
        $db = new Database(':memory:');
        $this->yaml = $defaults = new Config(
            checkIntervalSeconds: 86400,
            notifyChannels: [['type' => 'ntfy', 'url' => 'https://ntfy.sh/default-topic']],
            backupEnabled: false,
            backupPath: null,
            backupVolumeName: 'stackwart-backups',
            backupRetentionDays: 14,
            backupDbHooks: [],
            containerPolicies: ['from-yaml' => ContainerPolicy::Monitor],
            ollamaEnabled: true,
            ollamaHost: 'http://localhost:11434',
            ollamaModels: ['llama3'],
            ollamaCheckIntervalSeconds: 604800,
        );

        $this->settings = new SettingsRepository($db, $defaults);
    }

    public function testFallsBackToConfigDefaultsWhenNoOverrideSaved(): void
    {
        self::assertSame(86400, $this->settings->checkIntervalSeconds());
        self::assertSame(604800, $this->settings->ollamaCheckIntervalSeconds());
        self::assertFalse($this->settings->autoApplyRestart());
        self::assertSame([['type' => 'ntfy', 'url' => 'https://ntfy.sh/default-topic']], $this->settings->notifyChannels());
    }

    public function testOverridesPersistAndTakePrecedenceOverDefaults(): void
    {
        $this->settings->setCheckIntervalSeconds(3600);
        $this->settings->setOllamaCheckIntervalSeconds(86400);
        $this->settings->setAutoApplyRestart(true);
        $this->settings->setNotifyChannels([['type' => 'ntfy', 'url' => 'https://ntfy.sh/override-topic', 'token_env' => 'NTFY_TOKEN']]);

        self::assertSame(3600, $this->settings->checkIntervalSeconds());
        self::assertSame(86400, $this->settings->ollamaCheckIntervalSeconds());
        self::assertTrue($this->settings->autoApplyRestart());
        self::assertSame(
            [['type' => 'ntfy', 'url' => 'https://ntfy.sh/override-topic', 'token_env' => 'NTFY_TOKEN']],
            $this->settings->notifyChannels(),
        );
    }

    public function testEffectiveConfigIsTheYamlWhenNothingWasChanged(): void
    {
        $effective = $this->settings->effectiveConfig();

        self::assertEquals($this->yaml, $effective);
        self::assertSame(ContainerPolicy::Monitor, $effective->policyFor('from-yaml'));
        self::assertSame(ContainerPolicy::Restart, $effective->policyFor('anything-else'));
    }

    public function testEffectiveConfigLayersDashboardChangesOnTopAndKeepsInfrastructureFromYaml(): void
    {
        $this->settings->setDefaultPolicy(ContainerPolicy::Monitor);
        $this->settings->setOllamaModels(['mistral', 'gemma']);
        $this->settings->setOllamaPullMissing(true);
        $this->settings->setBackupRetentionDays(3);
        $this->settings->setCheckIntervalSeconds(3600);

        $effective = $this->settings->effectiveConfig();

        self::assertSame(ContainerPolicy::Monitor, $effective->defaultPolicy);
        self::assertSame(ContainerPolicy::Monitor, $effective->policyFor('unlisted'));
        self::assertSame(['mistral', 'gemma'], $effective->ollamaModels);
        self::assertTrue($effective->ollamaPullMissing);
        self::assertSame(3, $effective->backupRetentionDays);
        self::assertSame(3600, $effective->checkIntervalSeconds);
        // infrastructure the dashboard must not be able to change
        self::assertSame('stackwart-backups', $effective->backupVolumeName);
        self::assertSame('http://localhost:11434', $effective->ollamaHost);
    }

    public function testContainerPolicyListFromTheDashboardReplacesTheYamlList(): void
    {
        $this->settings->setContainerPolicies(['other' => ContainerPolicy::PullOnly]);

        $effective = $this->settings->effectiveConfig();

        self::assertSame(ContainerPolicy::PullOnly, $effective->policyFor('other'));
        self::assertSame(ContainerPolicy::Restart, $effective->policyFor('from-yaml'), 'the YAML entry no longer applies once the dashboard saved its own list');
    }

    public function testAnEmptyDashboardPolicyListIsValidAndClearsTheYamlEntries(): void
    {
        $this->settings->setContainerPolicies([]);

        self::assertSame([], $this->settings->containerPolicies());
        self::assertTrue($this->settings->isOverridden('policies'));
    }

    public function testResetGoesBackToYamlForThatGroupOnly(): void
    {
        $this->settings->setDefaultPolicy(ContainerPolicy::Monitor);
        $this->settings->setContainerPolicies([]);
        $this->settings->setBackupRetentionDays(3);

        self::assertTrue($this->settings->isOverridden('policies'));
        $this->settings->reset('policies');

        self::assertFalse($this->settings->isOverridden('policies'));
        self::assertSame(ContainerPolicy::Restart, $this->settings->defaultPolicy());
        self::assertSame(['from-yaml' => ContainerPolicy::Monitor], $this->settings->containerPolicies());
        self::assertSame(3, $this->settings->backupRetentionDays(), 'other groups must keep their values');
    }

    public function testUnknownGroupIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->settings->reset('nonsense');
    }

    public function testSettingTwiceOverwritesRatherThanErroring(): void
    {
        $this->settings->setCheckIntervalSeconds(3600);
        $this->settings->setCheckIntervalSeconds(7200);

        self::assertSame(7200, $this->settings->checkIntervalSeconds());
    }
}
