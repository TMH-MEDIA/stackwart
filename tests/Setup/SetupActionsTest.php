<?php

declare(strict_types=1);

namespace App\Tests\Setup;

use App\Config\Config;
use App\Config\ContainerPolicy;
use App\Config\Secrets;
use App\Ollama\OllamaInventoryResult;
use App\Plan\Activity\N8nActivityProvider;
use App\Setup\SetupActions;
use App\Setup\SetupSummary;
use App\Storage\Database;
use App\Storage\SettingsRepository;
use PHPUnit\Framework\TestCase;

final class SetupActionsTest extends TestCase
{
    private const KEY = 'sk-test-DO-NOT-LEAK-0123456789';

    private SettingsRepository $settings;
    private Config $yaml;
    private string $dir;
    private Secrets $secrets;
    /** @var array<int, string> hosts the Ollama closure was asked about */
    private array $asked = [];
    /** @var array<int, array{string, string}> */
    private array $n8nCalls = [];
    private ?\Throwable $n8nFails = null;
    /** @var string[] */
    private array $notifyErrors = [];
    private int $notifySent = 0;
    private OllamaInventoryResult $found;

    protected function setUp(): void
    {
        $this->yaml = new Config(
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
        $this->settings = new SettingsRepository(new Database(':memory:'), $this->yaml);
        $this->dir = sys_get_temp_dir() . '/setup-test-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->secrets = new Secrets($this->dir . '/secrets.env');
        $this->found = self::installed(['llama3:latest', 'mistral:latest', 'nomic-embed-text:latest']);
        putenv('N8N_API_KEY');
        putenv('NTFY_TOKEN');
    }

    protected function tearDown(): void
    {
        foreach (array_diff(scandir($this->dir) ?: [], ['.', '..']) as $f) {
            unlink($this->dir . '/' . $f);
        }
        rmdir($this->dir);
    }

    /**
     * @param string[] $names
     */
    private static function installed(array $names, bool $reachable = true, ?string $error = null): OllamaInventoryResult
    {
        return new OllamaInventoryResult(
            'http://host.docker.internal:11434',
            $reachable,
            array_map(static fn (string $n): array => ['name' => $n, 'size' => 1_000_000_000, 'digest' => 'd', 'modifiedAt' => ''], $names),
            $error,
            time(),
        );
    }

    private function actions(bool $isDesktop = false, ?Secrets $secrets = null): SetupActions
    {
        return new SetupActions(
            $this->settings,
            $secrets ?? $this->secrets,
            function (string $host, bool $fresh): OllamaInventoryResult {
                $this->asked[] = $host;

                return $this->found;
            },
            function (string $url, string $key): int {
                $this->n8nCalls[] = [$url, $key];
                if ($this->n8nFails !== null) {
                    throw $this->n8nFails;
                }

                return 12;
            },
            function (array $channels): array {
                $this->notifySent++;

                return $this->notifyErrors;
            },
            $isDesktop,
        );
    }

    public function testThePolicyOfTheFirstPageIsSavedAndMarksTheAssistantAsStarted(): void
    {
        $result = $this->actions()->handle('welcome', 'save', ['policy' => 'pull-only']);

        self::assertSame('ollama', $result->step);
        self::assertSame(ContainerPolicy::PullOnly, $this->settings->defaultPolicy());
        self::assertTrue($this->settings->setupStarted());
    }

    public function testAnInvalidPolicyStaysOnThePageAndSavesNothing(): void
    {
        $result = $this->actions()->handle('welcome', 'save', ['policy' => 'delete-everything']);

        self::assertFalse($result->ok);
        self::assertSame('welcome', $result->step);
        self::assertFalse($this->settings->isStored('default_update_policy'));
    }

    public function testDismissingEndsTheAssistantForGood(): void
    {
        $result = $this->actions()->handle('ollama', 'dismiss', []);

        self::assertNull($result->step, 'back to the start page');
        self::assertSame('skipped', $this->settings->setupDone());
        self::assertFalse($result->launchRefresh);
    }

    public function testTheConnectionTestSavesTheAddressAndReportsHowManyModelsWereFound(): void
    {
        $result = $this->actions()->handle('ollama', 'test', ['ollama_host' => ' http://ollama:11434/ ']);

        self::assertTrue($result->ok);
        self::assertTrue($result->tested);
        self::assertSame('ollama', $result->step);
        self::assertSame(['http://ollama:11434'], $this->asked);
        self::assertSame('http://ollama:11434', $this->settings->ollamaHost());
        self::assertStringContainsString('3 Modell(e) gefunden', $result->message);
        self::assertFalse($this->settings->ollamaEnabled(), 'testing does not switch anything on');
    }

    public function testAnUnreachableOllamaShowsTheExplanationAndStays(): void
    {
        $this->found = self::installed([], false, 'Ollama unter http://x nicht erreichbar. Läuft Ollama ...');

        $result = $this->actions()->handle('ollama', 'test', ['ollama_host' => 'http://x']);

        self::assertFalse($result->ok);
        self::assertFalse($result->tested);
        self::assertStringContainsString('nicht erreichbar', $result->message);
    }

    public function testAdoptingTakesExactlyTheTickedModelsAndSwitchesMonitoringOnWithoutAutoLoading(): void
    {
        $result = $this->actions()->handle('ollama', 'adopt', [
            'ollama_host' => 'http://host.docker.internal:11434',
            'models' => ['llama3:latest', 'nomic-embed-text:latest'],
        ]);

        self::assertSame('n8n', $result->step);
        self::assertSame(['llama3:latest', 'nomic-embed-text:latest'], $this->settings->ollamaModels());
        self::assertTrue($this->settings->ollamaEnabled());
        self::assertFalse($this->settings->ollamaAutoPull(), 'off unless the switch was ticked');
        self::assertStringContainsString('nichts heruntergeladen', $result->message);
    }

    public function testTheAutoLoadSwitchIsHonouredWhenTicked(): void
    {
        $this->actions()->handle('ollama', 'adopt', ['models' => ['llama3:latest'], 'ollama_auto_pull' => '1']);

        self::assertTrue($this->settings->ollamaAutoPull());
    }

    public function testNamesThatAreNotInstalledCannotBeSmuggledIn(): void
    {
        $this->actions()->handle('ollama', 'adopt', ['models' => ['llama3', 'evil;rm -rf /', 'not-installed:1']]);

        self::assertSame(['llama3:latest'], $this->settings->ollamaModels(), '"llama3" means llama3:latest; the rest is dropped');
    }

    public function testNothingTickedIsAMessageNotASilentEmptyList(): void
    {
        $result = $this->actions()->handle('ollama', 'adopt', ['models' => []]);

        self::assertFalse($result->ok);
        self::assertSame('ollama', $result->step);
        self::assertFalse($this->settings->ollamaEnabled());
        self::assertFalse($this->settings->isStored('ollama_models'));
    }

    public function testContinuingWithoutModelsOnlyKeepsTheAddress(): void
    {
        $result = $this->actions()->handle('ollama', 'save', ['ollama_host' => 'http://a:1']);

        self::assertSame('n8n', $result->step);
        self::assertSame('http://a:1', $this->settings->ollamaHost());
        self::assertFalse($this->settings->ollamaEnabled());
    }

    public function testAWrongOllamaAddressIsRefused(): void
    {
        $result = $this->actions()->handle('ollama', 'test', ['ollama_host' => 'ftp://nope']);

        self::assertFalse($result->ok);
        self::assertSame([], $this->asked);
    }

    public function testTheN8nKeyGoesIntoSecretsEnvAndNeverIntoTheDatabaseOrAMessage(): void
    {
        $result = $this->actions()->handle('n8n', 'test', ['n8n_url' => 'http://host.docker.internal:5678/', 'n8n_key' => self::KEY]);

        self::assertTrue($result->ok);
        self::assertSame('Verbindung steht: 12 Workflows gefunden.', $result->message);
        self::assertSame([['http://host.docker.internal:5678', self::KEY]], $this->n8nCalls, 'the typed key is what the test used');
        self::assertSame("N8N_API_KEY=" . self::KEY . "\n", file_get_contents($this->dir . '/secrets.env'));
        self::assertSame('http://host.docker.internal:5678', $this->settings->activityN8n()['url']);

        $dump = json_encode($this->settings->activityN8n()) . $result->message;
        self::assertStringNotContainsString(self::KEY, $dump);
    }

    public function testWithoutATypedKeyTheStoredOneIsUsedForTheTest(): void
    {
        file_put_contents($this->dir . '/secrets.env', "N8N_API_KEY=stored-key-1\n");

        $result = $this->actions()->handle('n8n', 'test', ['n8n_url' => 'http://n8n:5678', 'n8n_key' => '']);

        self::assertTrue($result->ok);
        self::assertSame([['http://n8n:5678', 'stored-key-1']], $this->n8nCalls);
    }

    public function testAFailedN8nTestSaysWhyAndNeverContainsTheKey(): void
    {
        $this->n8nFails = new \RuntimeException('n8n hat den API-Key abgelehnt');

        $result = $this->actions()->handle('n8n', 'test', ['n8n_url' => 'http://n8n:5678', 'n8n_key' => self::KEY]);

        self::assertFalse($result->ok);
        self::assertStringContainsString('n8n hat den API-Key abgelehnt', $result->message);
        self::assertStringNotContainsString(self::KEY, $result->message);
    }

    public function testWhenSecretsEnvCannotBeWrittenTheUserGetsTheLineToAddWithAPlaceholder(): void
    {
        $unwritable = new Secrets($this->dir . '/no-such-folder/secrets.env');
        self::assertFalse($unwritable->isWritable());

        $result = $this->actions(secrets: $unwritable)->handle('n8n', 'save', ['n8n_url' => 'http://n8n:5678', 'n8n_key' => self::KEY]);

        self::assertSame('notify', $result->step);
        self::assertStringContainsString('nicht beschreibbar', $result->message);
        self::assertStringContainsString('N8N_API_KEY=<dein Wert>', $result->message);
        self::assertStringContainsString($this->dir . '/no-such-folder/secrets.env', $result->message);
        self::assertStringNotContainsString(self::KEY, $result->message, 'the key itself is never echoed');
        self::assertFileDoesNotExist($this->dir . '/no-such-folder/secrets.env');
    }

    public function testN8nCanBeSkippedAndAnAddressNeedsHttp(): void
    {
        $skipped = $this->actions()->handle('n8n', 'save', ['n8n_url' => '', 'n8n_key' => '']);
        self::assertSame('notify', $skipped->step);
        self::assertFalse($this->settings->isStored('activity_n8n_url'));

        $bad = $this->actions()->handle('n8n', 'test', ['n8n_url' => 'n8n:5678', 'n8n_key' => 'k']);
        self::assertFalse($bad->ok);
        self::assertSame([], $this->n8nCalls);
        self::assertFileDoesNotExist($this->dir . '/secrets.env');
    }

    public function testSkippingNotificationsLeavesEverythingAsItWas(): void
    {
        $result = $this->actions()->handle('notify', 'save', ['notify_url' => '', 'notify_token' => '']);

        self::assertSame('finish', $result->step);
        self::assertSame([], $this->settings->notifyChannels());
        self::assertSame(0, $this->notifySent);
    }

    public function testANotificationChannelWithATokenKeepsTheTokenOutOfTheDatabase(): void
    {
        $result = $this->actions()->handle('notify', 'test', ['notify_url' => 'http://192.168.1.20:2586/stackwart', 'notify_token' => 'tk_secret123']);

        self::assertTrue($result->ok);
        self::assertSame(1, $this->notifySent);
        self::assertSame([['type' => 'ntfy', 'url' => 'http://192.168.1.20:2586/stackwart', 'token_env' => 'NTFY_TOKEN']], $this->settings->notifyChannels());
        self::assertStringContainsString('NTFY_TOKEN=tk_secret123', (string) file_get_contents($this->dir . '/secrets.env'));
        self::assertStringNotContainsString('tk_secret123', json_encode($this->settings->notifyChannels()) . $result->message);
    }

    public function testAFailedTestMessageIsShownButTheChannelStaysSaved(): void
    {
        $this->notifyErrors = ['ntfy (http://x): Connection refused'];

        $result = $this->actions()->handle('notify', 'test', ['notify_url' => 'http://x/y']);

        self::assertFalse($result->ok);
        self::assertStringContainsString('Connection refused', $result->message);
        self::assertCount(1, $this->settings->notifyChannels());
    }

    public function testTheSameChannelAddressIsNotAddedTwice(): void
    {
        $this->actions()->handle('notify', 'save', ['notify_url' => 'http://x/y']);
        $this->actions()->handle('notify', 'save', ['notify_url' => 'http://x/y']);

        self::assertCount(1, $this->settings->notifyChannels());
    }

    public function testTheNotificationStepLeadsToDockerDesktopOnlyOnDockerDesktop(): void
    {
        self::assertSame('finish', $this->actions(false)->handle('notify', 'save', [])->step);
        self::assertSame('desktop', $this->actions(true)->handle('notify', 'save', [])->step);
    }

    public function testFinishingMarksTheSetupDoneAndCanStartTheFirstCheck(): void
    {
        $checked = $this->actions()->handle('finish', 'check', []);
        self::assertTrue($checked->launchRefresh);
        self::assertNull($checked->step);
        self::assertSame('1', $this->settings->setupDone());

    }

    public function testFinishingWithoutTheCheckJustMarksItDone(): void
    {
        $plain = $this->actions()->handle('finish', 'finish', []);

        self::assertFalse($plain->launchRefresh);
        self::assertSame('1', $this->settings->setupDone());
    }

    public function testTheSummaryTellsWhatWasSetUp(): void
    {
        $actions = $this->actions();
        $actions->handle('welcome', 'save', ['policy' => 'monitor']);
        $actions->handle('ollama', 'adopt', ['models' => ['llama3:latest', 'mistral:latest']]);
        $actions->handle('n8n', 'save', ['n8n_url' => 'http://n8n:5678', 'n8n_key' => self::KEY]);

        $lines = SetupSummary::lines($this->settings, $this->secrets, $this->settings->effectiveConfig());

        self::assertSame('nur beobachten und melden', $lines[0]['text']);
        self::assertTrue($lines[1]['done']);
        self::assertStringContainsString('2 Modell(e)', $lines[1]['text']);
        self::assertStringContainsString('nur gemeldet', $lines[1]['text']);
        self::assertTrue($lines[2]['done']);
        self::assertFalse($lines[3]['done']);
        self::assertStringNotContainsString(self::KEY, json_encode($lines));
    }

    public function testTheWorkflowCountOfTheRealProviderCountsWhatN8nSends(): void
    {
        $seen = [];
        $provider = new N8nActivityProvider(static function (string $path) use (&$seen): string {
            $seen[] = $path;

            return '{"data":[{"id":"1","name":"a"},{"id":"2","name":"b"},{"id":"3","name":"c"}],"nextCursor":null}';
        });

        self::assertSame(3, $provider->workflowCount());
        self::assertStringStartsWith('/api/v1/workflows', $seen[0]);

        $this->expectException(\RuntimeException::class);
        (new N8nActivityProvider(static fn (string $p): string => '<html>login</html>'))->workflowCount();
    }
}
