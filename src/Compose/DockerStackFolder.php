<?php

declare(strict_types=1);

namespace App\Compose;

use App\Docker\DockerClient;
use App\Docker\HelperContainers;

/**
 * Reaches a host folder through a short-lived helper container that has it bind-mounted - the way
 * the backups reach volumes. Nothing has to be mounted into the tool permanently:
 *
 *   read:  the helper runs `find`/`tar` over the folder (read-only) and the result is fetched with the
 *          copy-files API;
 *   write: a helper container is only CREATED (never started) and the files are copied into its
 *          bind mount - the same thing `docker cp` does.
 *
 * Both helpers are removed right away, and carry the helper label so they never show up as services.
 */
final class DockerStackFolder implements StackFolder
{
    private const PICK_ENV = "-name '.env' -o -name '.env.*' -o -name '*.env'";

    public function __construct(
        private readonly DockerClient $docker,
        private readonly string $helperImage = 'alpine:3',
    ) {
    }

    public function read(string $hostDir): array
    {
        $parent = self::parentOf($hostDir);
        $script = "cd /src && find . -maxdepth 3 -type f \( -name '*.yml' -o -name '*.yaml' -o " . self::PICK_ENV . " \) -size -1024k > /tmp/p.l 2>/dev/null; "
            . 'tar -cf /tmp/p.tar -T /tmp/p.l 2>/dev/null; '
            . "cd /parent && find . -maxdepth 1 -type f \( " . self::PICK_ENV . " \) -size -1024k > /tmp/q.l 2>/dev/null; "
            . 'tar -cf /tmp/q.tar -T /tmp/q.l 2>/dev/null; true';

        $id = $this->create(["{$hostDir}:/src:ro", "{$parent}:/parent:ro"], ['sh', '-c', $script]);
        try {
            $this->docker->startContainer($id);
            $this->docker->waitContainer($id, 60);

            return ['project' => $this->fetch($id, '/tmp/p.tar', 'p.tar'), 'parent' => $this->fetch($id, '/tmp/q.tar', 'q.tar')];
        } finally {
            $this->remove($id);
        }
    }

    public function write(string $hostDir, array $files): void
    {
        $id = $this->create(["{$hostDir}:/dst"], ['true']);
        try {
            $this->docker->putContainerArchive($id, '/dst', Tar::pack($files));
        } catch (\Throwable $e) {
            throw new \RuntimeException('Schreiben in den Compose-Ordner fehlgeschlagen: ' . $e->getMessage(), previous: $e);
        } finally {
            $this->remove($id);
        }
    }

    /**
     * "C:/stack/compose" -> "C:/stack", "/srv/stack/compose" -> "/srv/stack" (either slash, trailing slash ignored).
     */
    public static function parentOf(string $hostDir): string
    {
        $trimmed = rtrim($hostDir, '/\\');
        $cut = max((int) strrpos($trimmed, '/'), (int) strrpos($trimmed, '\\'));

        return $cut > 0 ? substr($trimmed, 0, $cut) : $trimmed;
    }

    /**
     * @param string[] $binds
     * @param string[] $cmd
     */
    private function create(array $binds, array $cmd): string
    {
        $this->docker->ensureImage($this->helperImage);

        return $this->docker->createContainer([
            'Image' => $this->helperImage,
            'Cmd' => $cmd,
            'Labels' => HelperContainers::labels(),
            'HostConfig' => ['Binds' => $binds, 'NetworkMode' => 'none'],
        ]);
    }

    /**
     * @return array<string, array{content: string, mode: int, uid: int, gid: int, mtime: int}>
     */
    private function fetch(string $id, string $path, string $name): array
    {
        try {
            $outer = Tar::unpack($this->docker->containerArchive($id, $path));
        } catch (\Throwable) {
            return []; // no such archive: nothing matched
        }

        return isset($outer[$name]) ? Tar::unpack($outer[$name]['content']) : [];
    }

    private function remove(string $id): void
    {
        try {
            $this->docker->removeContainer($id);
        } catch (\Throwable) {
            // a leftover helper is harmless (it is labelled and never started)
        }
    }
}
