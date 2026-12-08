<?php

declare(strict_types=1);

namespace App\Tests\Compose;

use App\Compose\Change;
use App\Compose\ComposePlan;
use App\Compose\ComposePlanner;
use App\Compose\EnvLocator;
use App\Compose\ImageTemplate;
use App\Compose\PathMapper;
use App\Version\VersionUpdate;
use PHPUnit\Framework\TestCase;

final class ComposeTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        // a stack shaped like the real one: compose/ with included service files, env files one level up
        $this->root = sys_get_temp_dir() . '/compose-test-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/compose/services', 0777, true);

        file_put_contents($this->root . '/compose/docker-compose.yml', "include:\n  - services/n8n.yml\n  - services/app-b.yml\n  - services/qdrant.yml\n  - services/bridge-d.yml\n  - services/plain.yml\n");
        file_put_contents($this->root . '/compose/services/n8n.yml', "services:\n  n8n:\n    image: n8nio/n8n:\${N8N_VERSION:?N8N_VERSION must be set in .env}\n    environment:\n      DB_PASSWORD: \${DB_PASSWORD}\n");
        file_put_contents($this->root . '/compose/services/app-b.yml', "services:\n  app-b:\n    image: ghcr.io/example/app-b@\${APP_B_DIGEST:?must be set}\n");
        file_put_contents($this->root . '/compose/services/qdrant.yml', "services:\n  qdrant:\n    image: \${QDRANT_IMAGE:?QDRANT_IMAGE must be set in versions.env}\n");
        file_put_contents($this->root . '/compose/services/bridge-d.yml', "services:\n  bridge-d:\n    image: mcr.microsoft.com/playwright:v1.62.1-noble@\${BRIDGE_D_DIGEST}\n");
        file_put_contents($this->root . '/compose/services/plain.yml', "services:\n  plain:\n    image: example/app:1.0.0\n");

        file_put_contents($this->root . '/versions.env', "# pinned versions\nN8N_VERSION=\"2.37.11\"\nAPP_B_DIGEST=\"sha256:olddigest\"\nQDRANT_IMAGE=\"qdrant/qdrant@sha256:oldqdrant\"  # per digest\nBRIDGE_D_DIGEST=\"sha256:oldbridge\"\n");
        file_put_contents($this->root . '/.env', "DB_PASSWORD=super-secret-password\nOTHER_KEY=also-secret\n");
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function testPathMapperKnowsTheWindowsFolderUnderDockerDesktopsName(): void
    {
        $map = PathMapper::fromMounts([
            ['Type' => 'bind', 'Source' => '/run/desktop/mnt/host/c/srv/stack', 'Destination' => '/stack'],
            ['Type' => 'bind', 'Source' => '/run/host-services/docker.proxy.sock', 'Destination' => '/var/run/docker.sock'],
            ['Type' => 'volume', 'Name' => 'data', 'Source' => '/var/lib/docker/volumes/data/_data', 'Destination' => '/data'],
        ]);

        self::assertSame('/stack/compose/docker-compose.yml', $map->toLocal('C:\\srv\\stack\\compose\\docker-compose.yml'));
        self::assertSame('/stack', $map->toLocal('c:/srv/stack'), 'drive letters and case do not matter');
        self::assertNull($map->toLocal('C:\\srv\\other\\compose.yml'));
        self::assertNull($map->toLocal('C:\\srv\\stack-extra\\x'), 'a folder that merely starts with the same letters is not inside');
    }

    public function testPathMapperPrefersTheMostSpecificMountAndWorksOnLinuxPaths(): void
    {
        $map = new PathMapper([
            ['source' => '/srv', 'destination' => '/all'],
            ['source' => '/srv/stack', 'destination' => '/stack'],
        ]);

        self::assertSame('/stack/compose/x.yml', $map->toLocal('/srv/stack/compose/x.yml'));
        self::assertSame('/all/other/y', $map->toLocal('/srv/other/y'));
    }

    public function testImageTemplatesAreTakenApartAtTheRightPlaces(): void
    {
        $tag = ImageTemplate::parse('n8nio/n8n:${N8N_VERSION:?N8N_VERSION must be set in .env}');
        self::assertSame('n8nio/n8n', $tag->repository);
        self::assertSame('N8N_VERSION', $tag->tag['variable']);
        self::assertNull($tag->digest);

        $digest = ImageTemplate::parse('ghcr.io/example/app-b@${APP_B_DIGEST}');
        self::assertSame('ghcr.io/example/app-b', $digest->repository);
        self::assertNull($digest->tag);
        self::assertSame('APP_B_DIGEST', $digest->digest['variable']);

        $both = ImageTemplate::parse('mcr.microsoft.com/playwright:v1.62.1-noble@${D}');
        self::assertSame('v1.62.1-noble', $both->tag['raw']);
        self::assertNull($both->tag['variable']);
        self::assertSame('D', $both->digest['variable']);

        $whole = ImageTemplate::parse('${QDRANT_IMAGE:?must be set}');
        self::assertSame('QDRANT_IMAGE', $whole->wholeVariable);

        $registryPort = ImageTemplate::parse('localhost:5000/app:${V}');
        self::assertSame('localhost:5000/app', $registryPort->repository, 'a port is not a tag');
        self::assertSame('V', $registryPort->tag['variable']);

        self::assertNull(ImageTemplate::parse('${REGISTRY}/app:1'), 'a variable in the repository cannot be changed safely');
        self::assertSame(['N8N_VERSION'], $tag->variables());
    }

    public function testEnvLocatorReturnsOnlyTheAskedLineNeverTheSecretsAroundIt(): void
    {
        $found = EnvLocator::locate('N8N_VERSION', [$this->root . '/compose', $this->root]);

        self::assertSame('2.37.11', $found['value']);
        self::assertSame(2, $found['line']);
        self::assertSame($this->root . '/versions.env', $found['file']);
        self::assertStringNotContainsString('secret', json_encode($found));
        self::assertNull(EnvLocator::locate('NOT_THERE', [$this->root]));
    }

    public function testReplacingAValueKeepsQuotesAndTrailingComment(): void
    {
        self::assertSame('N8N_VERSION="2.45.3"', EnvLocator::replaceValue('N8N_VERSION="2.37.11"', '2.45.3'));
        self::assertSame("X='b'", EnvLocator::replaceValue("X='a'", 'b'));
        self::assertSame('X=b', EnvLocator::replaceValue('X=a', 'b'));
        self::assertSame('export X=b', EnvLocator::replaceValue('export X=a', 'b'));
        self::assertSame('Q="b"  # per digest', EnvLocator::replaceValue('Q="a"  # per digest', 'b'), 'a comment behind the value survives');
        self::assertSame('Q=b  # note', EnvLocator::replaceValue('Q=a  # note', 'b'));
        self::assertSame('Q=b ', EnvLocator::replaceValue('Q=a ', 'b'));
    }

    public function testTagInAVariablePlansAnEditOfThatVariable(): void
    {
        $plan = $this->planner()->plan($this->labels('n8n'), new VersionUpdate('2.37.11', '2.45.3', 'minor', null, 'n8nio/n8n'), $this->digestOf());

        self::assertTrue($plan->canApply(), implode(' | ', $plan->blockers));
        self::assertCount(1, $plan->changes);
        $c = $plan->changes[0];
        self::assertSame(Change::ENV, $c->kind);
        self::assertSame('N8N_VERSION', $c->variable);
        self::assertSame(['2.37.11', '2.45.3'], [$c->old, $c->new]);
        self::assertSame($this->root . '/versions.env', $c->file);
        self::assertSame(2, $c->line);
        // DB_PASSWORD is used by the service: found in .env, but only reported as a file, not its value
        self::assertContains($this->root . '/.env', $plan->envFiles);
        self::assertStringNotContainsString('secret', json_encode($plan, JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    public function testRunningVersionThatDiffersFromTheFileIsABlockerNotAGuess(): void
    {
        $plan = $this->planner()->plan($this->labels('n8n'), new VersionUpdate('2.30.0', '2.45.3', 'minor', null, 'n8nio/n8n'), $this->digestOf());

        self::assertFalse($plan->canApply());
        self::assertStringContainsString('weichen ab', $plan->blockers[0]);
        self::assertNotNull($plan->fileVersion, 'the version the files name is kept, so the page can explain the mismatch');
        self::assertSame($plan->fileVersion, ComposePlan::fromArray($plan->toArray())->fileVersion, 'and survives being stored');
    }

    public function testDigestInAVariableGetsTheDigestOfTheNewTag(): void
    {
        $asked = [];
        $plan = $this->planner()->plan($this->labels('app-b'), new VersionUpdate('v0.11.4', 'v0.12.4', 'minor', null, 'ghcr.io/example/app-b'), $this->digestOf($asked));

        self::assertTrue($plan->canApply(), implode(' | ', $plan->blockers));
        self::assertSame(['ghcr.io/example/app-b:v0.12.4'], $asked);
        self::assertSame('APP_B_DIGEST', $plan->changes[0]->variable);
        self::assertSame(['sha256:olddigest', 'sha256:digest-of-ghcr.io/example/app-b:v0.12.4'], [$plan->changes[0]->old, $plan->changes[0]->new]);
    }

    public function testAVariableHoldingTheWholeImageKeepsItsShape(): void
    {
        $plan = $this->planner()->plan($this->labels('qdrant'), new VersionUpdate('v1.19.1', 'v1.20.0', 'minor', null, 'qdrant/qdrant'), $this->digestOf());

        self::assertTrue($plan->canApply(), implode(' | ', $plan->blockers));
        self::assertSame('qdrant/qdrant@sha256:oldqdrant', $plan->changes[0]->old);
        self::assertSame('qdrant/qdrant@sha256:digest-of-qdrant/qdrant:v1.20.0', $plan->changes[0]->new);
    }

    public function testLiteralTagWithDigestVariableChangesBothPlaces(): void
    {
        $plan = $this->planner()->plan($this->labels('bridge-d'), new VersionUpdate('v1.62.1-noble', 'v1.63.0-noble', 'minor', null, 'mcr.microsoft.com/playwright'), $this->digestOf());

        self::assertTrue($plan->canApply(), implode(' | ', $plan->blockers));
        $kinds = array_map(static fn (Change $c) => $c->kind, $plan->changes);
        sort($kinds);
        self::assertSame([Change::COMPOSE, Change::ENV], $kinds);
        foreach ($plan->changes as $c) {
            if ($c->kind === Change::COMPOSE) {
                self::assertSame('mcr.microsoft.com/playwright:v1.62.1-noble@${BRIDGE_D_DIGEST}', $c->old);
                self::assertSame('mcr.microsoft.com/playwright:v1.63.0-noble@${BRIDGE_D_DIGEST}', $c->new, 'the digest stays a variable');
                self::assertSame(3, $c->line);
            }
        }
    }

    public function testPlainLiteralImageIsEditedInTheComposeFile(): void
    {
        $plan = $this->planner()->plan($this->labels('plain'), new VersionUpdate('1.0.0', '1.1.0', 'minor', null, 'example/app'), $this->digestOf());

        self::assertTrue($plan->canApply());
        self::assertSame(Change::COMPOSE, $plan->changes[0]->kind);
        self::assertSame('example/app:1.1.0', $plan->changes[0]->new);
    }

    public function testFolderThatIsNotMountedExplainsHowToMountIt(): void
    {
        $planner = new ComposePlanner(new PathMapper([]));
        $plan = $planner->plan($this->labels('n8n'), new VersionUpdate('2.37.11', '2.45.3', 'minor', null, 'n8nio/n8n'), $this->digestOf());

        self::assertFalse($plan->canApply());
        self::assertStringContainsString('nicht eingebunden', $plan->blockers[0]);
        self::assertStringContainsString('-v', $plan->blockers[0]);
    }

    public function testMissingVariableAndUnreachableRegistryAreReportedAsBlockers(): void
    {
        file_put_contents($this->root . '/versions.env', "APP_B_DIGEST=\"sha256:olddigest\"\n");
        $missing = $this->planner()->plan($this->labels('n8n'), new VersionUpdate('2.37.11', '2.45.3', 'minor', null, 'n8nio/n8n'), $this->digestOf());
        self::assertStringContainsString('N8N_VERSION', $missing->blockers[0]);

        $offline = $this->planner()->plan(
            $this->labels('app-b'),
            new VersionUpdate('v0.11.4', 'v0.12.4', 'minor', null, 'ghcr.io/example/app-b'),
            static fn (string $ref): string => throw new \RuntimeException('registry offline'),
        );
        self::assertFalse($offline->canApply());
        self::assertStringContainsString('registry offline', $offline->blockers[0]);
    }

    private function planner(): ComposePlanner
    {
        return new ComposePlanner(new PathMapper([['source' => '/run/desktop/mnt/host/c/srv/stack', 'destination' => $this->root]]));
    }

    /**
     * @return array<string, string>
     */
    private function labels(string $service): array
    {
        return [
            'com.docker.compose.project' => 'compose',
            'com.docker.compose.service' => $service,
            'com.docker.compose.project.working_dir' => 'C:\\srv\\stack\\compose',
            'com.docker.compose.project.config_files' => 'C:\\srv\\stack\\compose\\docker-compose.yml',
        ];
    }

    /**
     * @param string[] $asked
     */
    private function digestOf(array &$asked = []): \Closure
    {
        return static function (string $reference) use (&$asked): string {
            $asked[] = $reference;

            return 'sha256:digest-of-' . $reference;
        };
    }
}
