<?php

declare(strict_types=1);

namespace App\Tests\Compose;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * docker-compose.example.yml takes its names and the port from variables (UT_NAME, UT_PORT,
 * UT_CONFIG) so a second instance can run next to the first. The project name follows UT_NAME,
 * not the folder: otherwise a second copy in a folder of the same name replaces the containers of
 * the first. An installation from the earlier name keeps everything with UT_NAME=update-tool.
 */
final class ComposeExampleDefaultsTest extends TestCase
{
    private const FILE = __DIR__ . '/../../docker-compose.example.yml';

    /**
     * @param array<string, string> $env
     * @return array<string, mixed>
     */
    private function resolved(array $env): array
    {
        $text = (string) file_get_contents(self::FILE);
        // ${NAME:-default} like Compose does it
        $text = (string) preg_replace_callback('/\$\{(\w+):-([^}]*)\}/', static fn (array $m): string => ($env[$m[1]] ?? '') !== '' ? $env[$m[1]] : $m[2], $text);

        return Yaml::parse($text);
    }

    public function testWithoutVariablesEverythingCarriesTheNameOfTheTool(): void
    {
        $c = $this->resolved([]);

        self::assertSame('stackwart', $c['name']);
        self::assertSame('stackwart-dashboard', $c['services']['dashboard']['container_name']);
        self::assertSame('stackwart-scheduler', $c['services']['scheduler']['container_name']);
        self::assertSame('stackwart:local', $c['x-stackwart']['image']);
        self::assertSame('stackwart-data', $c['volumes']['data']['name']);
        self::assertSame('stackwart-backups', $c['volumes']['backups']['name']);
        self::assertSame(['127.0.0.1:8099:8080'], $c['services']['dashboard']['ports']);
        self::assertContains('./config:/config', $c['x-stackwart']['volumes']);
        self::assertContains('UT_BACKUP_VOLUME=stackwart-backups', $c['x-stackwart']['environment']);
    }

    public function testASecondInstanceGetsEverythingItsOwn(): void
    {
        $c = $this->resolved(['UT_NAME' => 'ut-test', 'UT_PORT' => '8100', 'UT_CONFIG' => './config-test']);

        self::assertSame('ut-test', $c['name'], 'its own Compose project, whatever the folder is called');
        self::assertSame('ut-test-dashboard', $c['services']['dashboard']['container_name']);
        self::assertSame('ut-test-scheduler', $c['services']['scheduler']['container_name']);
        self::assertSame('ut-test:local', $c['x-stackwart']['image']);
        self::assertSame('ut-test-data', $c['volumes']['data']['name']);
        self::assertSame('ut-test-backups', $c['volumes']['backups']['name']);
        self::assertSame(['127.0.0.1:8100:8080'], $c['services']['dashboard']['ports'], 'still this computer only');
        self::assertContains('./config-test:/config', $c['x-stackwart']['volumes']);
        self::assertContains('UT_BACKUP_VOLUME=ut-test-backups', $c['x-stackwart']['environment'], 'the backup helpers mount the volume of this instance');
    }

    public function testAnInstallationFromTheEarlierNameKeepsItsContainersAndVolumes(): void
    {
        $c = $this->resolved(['UT_NAME' => 'update-tool']);

        self::assertSame('update-tool-dashboard', $c['services']['dashboard']['container_name']);
        self::assertSame('update-tool-scheduler', $c['services']['scheduler']['container_name']);
        self::assertSame('update-tool-data', $c['volumes']['data']['name']);
        self::assertSame('update-tool-backups', $c['volumes']['backups']['name']);
    }
}
