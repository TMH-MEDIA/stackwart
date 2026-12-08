<?php

declare(strict_types=1);

namespace App\Tests\Setup;

use App\Config\Config;
use App\Config\ContainerPolicy;
use App\Setup\SetupFlow;
use App\Setup\SetupState;
use App\Storage\Database;
use App\Storage\SettingsRepository;
use PHPUnit\Framework\TestCase;

final class SetupFlowAndStateTest extends TestCase
{
    private SettingsRepository $settings;

    protected function setUp(): void
    {
        $this->settings = $this->freshSettings();
    }

    private function freshSettings(): SettingsRepository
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

        return new SettingsRepository(new Database(':memory:'), $yaml);
    }

    public function testTheStepsWithoutDockerDesktopSkipThatPage(): void
    {
        self::assertSame(['welcome', 'ollama', 'n8n', 'notify', 'finish'], SetupFlow::steps(false));
        self::assertSame(['welcome', 'ollama', 'n8n', 'notify', 'desktop', 'finish'], SetupFlow::steps(true));
    }

    public function testNextAndPreviousFollowTheOrder(): void
    {
        self::assertSame('ollama', SetupFlow::next('welcome', false));
        self::assertSame('finish', SetupFlow::next('notify', false), 'no Docker Desktop page on a plain Docker Engine');
        self::assertSame('desktop', SetupFlow::next('notify', true));
        self::assertSame('finish', SetupFlow::next('desktop', true));
        self::assertNull(SetupFlow::next('finish', true));
        self::assertNull(SetupFlow::previous('welcome', true));
        self::assertSame('notify', SetupFlow::previous('finish', false));
        self::assertSame('desktop', SetupFlow::previous('finish', true));
    }

    public function testPositionIsStepNOfM(): void
    {
        self::assertSame([1, 5], SetupFlow::position('welcome', false));
        self::assertSame([2, 5], SetupFlow::position('ollama', false));
        self::assertSame([5, 5], SetupFlow::position('finish', false));
        self::assertSame([6, 6], SetupFlow::position('finish', true));
    }

    public function testAnUnknownOrHiddenPageLeadsToTheFirstOne(): void
    {
        self::assertSame('welcome', SetupFlow::normalize('nonsense', false));
        self::assertSame('welcome', SetupFlow::normalize('desktop', false), 'the Docker Desktop page does not exist without Docker Desktop');
        self::assertSame('desktop', SetupFlow::normalize('desktop', true));
        self::assertSame('welcome', SetupFlow::normalize('', true));
    }

    public function testAFreshInstallationStartsTheAssistant(): void
    {
        self::assertTrue(SetupState::shouldAutoStart($this->settings));
    }

    /**
     * @return array<string, array{string, \Closure(SettingsRepository): void}>
     */
    public static function signsOfAnExistingInstallation(): array
    {
        return [
            'models listed' => ['ollama_models', static fn (SettingsRepository $s) => $s->setOllamaModels(['llama3'])],
            'notification channel' => ['notify_channels', static fn (SettingsRepository $s) => $s->setNotifyChannels([['type' => 'ntfy', 'url' => 'http://x/y']])],
            'n8n address' => ['activity_n8n_url', static fn (SettingsRepository $s) => $s->setActivityN8n('http://n8n:5678', 'N8N_API_KEY', 'n8n')],
            'default policy' => ['default_update_policy', static fn (SettingsRepository $s) => $s->setDefaultPolicy(ContainerPolicy::Monitor)],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('signsOfAnExistingInstallation')]
    public function testAnInstallationSetUpByHandIsLeftAlone(string $key, \Closure $configure): void
    {
        $configure($this->settings);

        self::assertTrue($this->settings->isStored($key));
        self::assertFalse(SetupState::shouldAutoStart($this->settings), 'one of the four settings is enough');
    }

    public function testOtherSettingsAreNoSignOfASetup(): void
    {
        $this->settings->setDashboardPasswordHash('x');
        $this->settings->setCheckIntervalSeconds(3600);
        $this->settings->setOllamaHost('http://elsewhere:1');

        self::assertTrue(SetupState::shouldAutoStart($this->settings), 'the password and a few intervals are what a fresh installation has too');
    }

    public function testFinishedOrDismissedNeverComesBack(): void
    {
        $this->settings->setSetupDone('1');
        self::assertFalse(SetupState::shouldAutoStart($this->settings));
        self::assertTrue(SetupState::isDone($this->settings));

        $other = $this->freshSettings();
        $other->setSetupDone('skipped');
        self::assertFalse(SetupState::shouldAutoStart($other));
    }

    public function testAnAssistantThatWasLeftInTheMiddleComesBackEvenThoughItSavedASetting(): void
    {
        $this->settings->setSetupStarted();
        $this->settings->setDefaultPolicy(ContainerPolicy::Monitor); // saved on the first page

        self::assertTrue(SetupState::shouldAutoStart($this->settings));

        $this->settings->setSetupDone('1');
        self::assertFalse(SetupState::shouldAutoStart($this->settings));
    }
}
