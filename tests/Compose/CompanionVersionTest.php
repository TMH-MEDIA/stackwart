<?php

declare(strict_types=1);

namespace App\Tests\Compose;

use App\Compose\Change;
use App\Compose\ChangeWriter;
use App\Compose\ComposePlanner;
use App\Compose\PathMapper;
use App\Version\VersionUpdate;
use PHPUnit\Framework\TestCase;

final class CompanionVersionTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/companion-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/compose/services', 0777, true);
        file_put_contents($this->root . '/compose/docker-compose.yml', "include:\n  - services/app.yml\n");
        file_put_contents($this->root . '/compose/services/app.yml', "services:\n  app:\n    image: ghcr.io/example/app@\${APP_DIGEST:?must be set}\n");
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function testTheVersionVariableNextToADigestMovesAlongAndKeepsItsShape(): void
    {
        file_put_contents($this->root . '/versions.env', "# pins\nAPP_DIGEST=\"sha256:old\"\nAPP_VERSION=\"v0.12.4\"\n");

        $plan = $this->plan('v0.12.4', 'v0.13.0');

        self::assertTrue($plan->canApply(), implode(' ', $plan->blockers));
        self::assertSame(['APP_DIGEST', 'APP_VERSION'], array_map(static fn (Change $c) => $c->variable, $plan->changes));
        self::assertSame(['v0.12.4', 'v0.13.0'], [$plan->changes[1]->old, $plan->changes[1]->new]);

        foreach ($plan->changes as $change) {
            ChangeWriter::apply($change);
        }
        self::assertSame("# pins\nAPP_DIGEST=\"sha256:new\"\nAPP_VERSION=\"v0.13.0\"\n", file_get_contents($this->root . '/versions.env'));
    }

    public function testTheLetterVIsNotInventedNorDropped(): void
    {
        file_put_contents($this->root . '/versions.env', "APP_DIGEST=\"sha256:old\"\nAPP_VERSION=\"0.12.4\"\n");

        $plan = $this->plan('v0.12.4', 'v0.13.0');

        self::assertSame('0.13.0', $plan->changes[1]->new, 'the file wrote the version without v - so it stays without');
    }

    public function testAVersionVariableThatSaysSomethingElseIsLeftAlone(): void
    {
        file_put_contents($this->root . '/versions.env', "APP_DIGEST=\"sha256:old\"\nAPP_VERSION=\"v0.9.0\"\n");

        $plan = $this->plan('v0.12.4', 'v0.13.0');

        self::assertTrue($plan->canApply());
        self::assertCount(1, $plan->changes, 'it does not name what is running, so it is not ours to change');
    }

    public function testNoVersionVariableMeansNoExtraChange(): void
    {
        file_put_contents($this->root . '/versions.env', "APP_DIGEST=\"sha256:old\"\n");

        self::assertCount(1, $this->plan('v0.12.4', 'v0.13.0')->changes);
    }

    public function testAVersionVariableInAnotherFileIsLeftAlone(): void
    {
        file_put_contents($this->root . '/versions.env', "APP_DIGEST=\"sha256:old\"\n");
        file_put_contents($this->root . '/other.env', "APP_VERSION=\"v0.12.4\"\n");

        self::assertCount(1, $this->plan('v0.12.4', 'v0.13.0')->changes);
    }

    private function plan(string $current, string $new): \App\Compose\ComposePlan
    {
        $planner = new ComposePlanner(new PathMapper([['source' => '/srv/stack', 'destination' => $this->root]]));

        return $planner->plan(
            [
                'com.docker.compose.project' => 'stack',
                'com.docker.compose.service' => 'app',
                'com.docker.compose.project.working_dir' => '/srv/stack/compose',
                'com.docker.compose.project.config_files' => '/srv/stack/compose/docker-compose.yml',
            ],
            new VersionUpdate($current, $new, 'minor', null, 'ghcr.io/example/app'),
            static fn (string $reference): string => 'sha256:new',
        );
    }
}
