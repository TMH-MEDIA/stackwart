<?php

declare(strict_types=1);

namespace App\Tests\Compose;

use App\Compose\ChangeWriter;
use App\Compose\ComposePlanner;
use App\Compose\PathMapper;
use App\Compose\StackBridge;
use App\Compose\StackFolder;
use App\Version\VersionUpdate;
use PHPUnit\Framework\TestCase;

/** A "host" folder on disk that is read and written the way the helper container would. */
final class DiskStackFolder implements StackFolder
{
    public int $writes = 0;

    public function read(string $hostDir): array
    {
        return ['project' => $this->collect($hostDir, 3, false), 'parent' => $this->collect(dirname($hostDir), 1, true)];
    }

    public function write(string $hostDir, array $files): void
    {
        ++$this->writes;
        foreach ($files as $relative => $file) {
            file_put_contents($hostDir . '/' . $relative, $file['content']);
            chmod($hostDir . '/' . $relative, $file['mode']);
        }
    }

    /**
     * @return array<string, array{content: string, mode: int, uid: int, gid: int, mtime: int}>
     */
    private function collect(string $dir, int $depth, bool $envOnly): array
    {
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));
            $name = basename($relative);
            $isEnv = $name === '.env' || str_ends_with($name, '.env');
            $isCompose = str_ends_with($name, '.yml') || str_ends_with($name, '.yaml');
            if (substr_count($relative, '/') >= $depth || !($isEnv || (!$envOnly && $isCompose))) {
                continue;
            }
            $found[$relative] = ['content' => (string) file_get_contents($file->getPathname()), 'mode' => fileperms($file->getPathname()) & 0777, 'uid' => 0, 'gid' => 0, 'mtime' => (int) filemtime($file->getPathname())];
        }

        return $found;
    }
}

final class StackBridgeTest extends TestCase
{
    private string $host;
    private string $work;

    protected function setUp(): void
    {
        $base = sys_get_temp_dir() . '/stackbridge-' . bin2hex(random_bytes(4));
        $this->host = $base . '/host/stack';
        $this->work = $base . '/work';
        mkdir($this->host . '/compose/services', 0777, true);
        mkdir($this->host . '/compose/data/db/x', 0777, true);

        file_put_contents($this->host . '/compose/docker-compose.yml', "include:\n  - services/n8n.yml\n");
        file_put_contents($this->host . '/compose/services/n8n.yml', "services:\n  n8n:\n    image: n8nio/n8n:\${N8N_VERSION:?must be set}\n");
        file_put_contents($this->host . '/compose/data/db/x/ignored.yml', "deeper: than three levels\n");
        file_put_contents($this->host . '/versions.env', "# pinned\nN8N_VERSION=\"2.37.11\"\n");
        chmod($this->host . '/versions.env', 0640);
        file_put_contents($this->host . '/.env', "DB_PASSWORD=super-secret\n");
    }

    protected function tearDown(): void
    {
        $this->removeTree(dirname($this->host, 2));
    }

    public function testPlanningAndTheEditHappenOnACopyAndGoBackToTheHostFolder(): void
    {
        $folder = new DiskStackFolder();
        $bridge = new StackBridge($folder, $this->work);
        $labels = $this->labels();

        $bind = $bridge->open($labels['com.docker.compose.project.config_files']);
        self::assertNotNull($bind);
        $plan = (new ComposePlanner((new PathMapper([]))->withBinds([$bind])))->plan(
            $labels,
            new VersionUpdate('2.37.11', '2.46.0', 'minor', null, 'n8nio/n8n'),
            static fn (string $r): string => 'sha256:x',
        );

        self::assertTrue($plan->canApply(), implode(' ', $plan->blockers));
        self::assertCount(1, $plan->changes);
        $file = $plan->changes[0]->file;
        self::assertTrue($bridge->owns($file));
        self::assertStringStartsWith($this->work, $file, 'the edit happens on the copy, not on the host folder');
        self::assertStringContainsString('2.37.11', (string) file_get_contents($this->host . '/versions.env'), 'nothing is written before push()');

        ChangeWriter::apply($plan->changes[0]);
        $bridge->push([$file]);

        self::assertSame("# pinned\nN8N_VERSION=\"2.46.0\"\n", file_get_contents($this->host . '/versions.env'));
        self::assertSame(0640, fileperms($this->host . '/versions.env') & 0777, 'permissions are kept');
        self::assertSame("DB_PASSWORD=super-secret\n", file_get_contents($this->host . '/.env'), 'files that were not changed are not touched');
        self::assertSame(1, $folder->writes);
    }

    public function testNothingIsReadOrWrittenWithoutConsent(): void
    {
        $bridge = new StackBridge(new DiskStackFolder(), $this->work, fn (): bool => false);

        self::assertFalse($bridge->isAllowed());
        self::assertNull($bridge->open($this->labels()['com.docker.compose.project.config_files']));
        self::assertDirectoryDoesNotExist($this->work);
    }

    public function testTheCopyIsDeletedWhenTheBridgeIsClosed(): void
    {
        $bridge = new StackBridge(new DiskStackFolder(), $this->work);
        $bind = $bridge->open($this->labels()['com.docker.compose.project.config_files']);
        self::assertDirectoryExists($bind['destination']);

        $bridge->close();

        self::assertDirectoryDoesNotExist($bind['destination']);
        self::assertFalse($bridge->owns($bind['destination'] . '/docker-compose.yml'));
    }

    public function testFilesDeeperThanThreeLevelsAreNotCopied(): void
    {
        $bridge = new StackBridge(new DiskStackFolder(), $this->work);
        $bind = $bridge->open($this->labels()['com.docker.compose.project.config_files']);

        self::assertFileExists($bind['destination'] . '/services/n8n.yml');
        self::assertFileDoesNotExist($bind['destination'] . '/data/db/x/ignored.yml');
    }

    /**
     * @dataProvider folders
     */
    public function testOnlyReasonableFoldersAreOpened(string $folder, bool $expected): void
    {
        self::assertSame($expected, StackBridge::isReasonableFolder($folder));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function folders(): array
    {
        return [
            'windows project folder' => ['C:/srv/stack/compose', true],
            'windows with backslashes' => ['C:\\srv\\stack', true],
            'linux folder' => ['/srv/stack', true],
            'drive root' => ['C:' . '/', false],
            'one level only' => ['C:/stack', false],
            'filesystem root' => ['/', false],
            'top folder' => ['/etc', false],
            'dot dot' => ['/srv/stack/../../etc', false],
            'relative' => ['stack/compose', false],
            'empty' => ['', false],
        ];
    }

    public function testOnlyTheFolderOfAComposeFileIsOpened(): void
    {
        $bridge = new StackBridge(new DiskStackFolder(), $this->work);

        self::assertNull($bridge->open($this->host . '/versions.env'));
    }

    /**
     * @return array<string, string>
     */
    private function labels(): array
    {
        return [
            'com.docker.compose.project' => 'stack',
            'com.docker.compose.service' => 'n8n',
            'com.docker.compose.project.working_dir' => $this->host . '/compose',
            'com.docker.compose.project.config_files' => $this->host . '/compose/docker-compose.yml',
        ];
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}
