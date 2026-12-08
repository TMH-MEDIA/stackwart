<?php

declare(strict_types=1);

namespace App\Compose;

/**
 * Makes a compose setup's folder usable without mounting it: the files are copied (through a StackFolder,
 * i.e. a helper container) into a private working folder INSIDE this container, planning and the edit of
 * the version line work on that copy exactly as they would on a mounted folder, and the changed files are
 * written back to the host folder afterwards.
 *
 * Safety:
 *  - only with the user's consent (`$allowed`), a button in the dashboard;
 *  - only the folder of a compose file (`*.yml`/`*.yaml`) and only deep enough not to be a drive or system root;
 *  - the copy lives in a folder only this process can read, is replaced on every `open()` after a short
 *    while, and is deleted when the process ends (it may contain `.env` files);
 *  - what gets written back is exactly the lines that ChangeWriter changed - nothing else is touched.
 */
final class StackBridge
{
    /** the dashboard shows the consent button when a blocker mentions this */
    public const CONSENT_MARKER = 'Der Zugriff über einen Hilfs-Container ist noch nicht erlaubt.';

    /** a copy younger than this is reused (several services of one setup are planned in a row) */
    private const FRESH_SECONDS = 20;

    /** @var array<string, array{local: string, name: string, hostDir: string, parentDir: string, at: int, files: array<string, array{content: string, mode: int, uid: int, gid: int, mtime: int}>}> */
    private array $mirrors = [];

    /**
     * @param ?\Closure(): bool $allowed null = always allowed (tests)
     */
    public function __construct(
        private readonly StackFolder $folder,
        private readonly string $workRoot = '/tmp/ut-stack',
        private readonly ?\Closure $allowed = null,
    ) {
    }

    public function isAllowed(): bool
    {
        return $this->allowed === null || ($this->allowed)();
    }

    /**
     * Copies the folder of the given compose file (host spelling) and says where it is now.
     *
     * @return array{source: string, destination: string}|null the bind for PathMapper (host folder -> copy), null if not allowed or not possible
     */
    public function open(string $hostConfigFile): ?array
    {
        if (!$this->isAllowed() || preg_match('/\.ya?ml$/i', $hostConfigFile) !== 1) {
            return null;
        }
        $hostDir = self::dirOf($hostConfigFile);
        if (!self::isReasonableFolder($hostDir)) {
            return null;
        }

        $key = md5(PathMapper::normalise($hostDir));
        $mirror = $this->mirrors[$key] ?? null;
        if ($mirror === null || time() - $mirror['at'] > self::FRESH_SECONDS) {
            $mirror = $this->copy($key, $hostDir);
            $this->mirrors[$key] = $mirror;
        }

        return ['source' => $hostDir, 'destination' => $mirror['local'] . '/' . $mirror['name']];
    }

    /**
     * Is this a file of one of the copies (and so needs to be written back)?
     */
    public function owns(string $localFile): bool
    {
        return $this->locate($localFile) !== null;
    }

    /**
     * Writes the current content of these copied files back to the host folder.
     *
     * @param string[] $localFiles
     * @throws \RuntimeException if the host folder cannot be written
     */
    public function push(array $localFiles): void
    {
        $byTarget = [];
        foreach (array_unique($localFiles) as $file) {
            $where = $this->locate($file);
            if ($where === null) {
                continue;
            }
            [$key, $scope, $relative] = $where;
            $mirror = $this->mirrors[$key];
            $content = @file_get_contents($file);
            if ($content === false) {
                throw new \RuntimeException("{$relative} konnte nicht gelesen werden.");
            }
            $known = $mirror['files'][$scope . '/' . $relative] ?? ['mode' => 0644, 'uid' => 0, 'gid' => 0, 'mtime' => time()];
            $target = $scope === 'project' ? $mirror['hostDir'] : $mirror['parentDir'];
            $byTarget[$target][$relative] = ['content' => $content] + $known;
        }

        foreach ($byTarget as $hostDir => $files) {
            $this->folder->write($hostDir, $files);
        }
    }

    /** Deletes every copy. */
    public function close(): void
    {
        foreach ($this->mirrors as $mirror) {
            self::removeTree($mirror['local']);
        }
        $this->mirrors = [];
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * @return array{local: string, name: string, hostDir: string, parentDir: string, at: int, files: array<string, array{content: string, mode: int, uid: int, gid: int, mtime: int}>}
     */
    private function copy(string $key, string $hostDir): array
    {
        $read = $this->folder->read($hostDir);
        $local = rtrim($this->workRoot, '/') . '/' . $key;
        self::removeTree($local);
        $name = self::baseName($hostDir);
        if (!is_dir($local . '/' . $name) && !@mkdir($local . '/' . $name, 0700, true) && !is_dir($local . '/' . $name)) {
            throw new \RuntimeException('Arbeitsordner für den Compose-Ordner konnte nicht angelegt werden.');
        }
        @chmod(rtrim($this->workRoot, '/'), 0700);

        $files = [];
        foreach (['project' => $local . '/' . $name, 'parent' => $local] as $scope => $base) {
            foreach ($read[$scope] as $relative => $file) {
                if (!self::isSafeRelative($relative)) {
                    continue;
                }
                $path = $base . '/' . $relative;
                if (!is_dir(dirname($path))) {
                    @mkdir(dirname($path), 0700, true);
                }
                file_put_contents($path, $file['content']);
                @chmod($path, 0600);
                $files[$scope . '/' . $relative] = $file;
            }
        }

        return ['local' => $local, 'name' => $name, 'hostDir' => $hostDir, 'parentDir' => DockerStackFolder::parentOf($hostDir), 'at' => time(), 'files' => $files];
    }

    /**
     * @return array{0: string, 1: string, 2: string}|null key, scope ("project"|"parent"), path relative to its host folder
     */
    private function locate(string $localFile): ?array
    {
        foreach ($this->mirrors as $key => $mirror) {
            $projectBase = $mirror['local'] . '/' . $mirror['name'] . '/';
            if (str_starts_with($localFile, $projectBase)) {
                return [$key, 'project', substr($localFile, strlen($projectBase))];
            }
            $parentBase = $mirror['local'] . '/';
            if (str_starts_with($localFile, $parentBase) && !str_contains(substr($localFile, strlen($parentBase)), '/')) {
                return [$key, 'parent', substr($localFile, strlen($parentBase))];
            }
        }

        return null;
    }

    private static function dirOf(string $hostFile): string
    {
        $cut = max((int) strrpos($hostFile, '/'), (int) strrpos($hostFile, '\\'));

        return $cut > 0 ? substr($hostFile, 0, $cut) : '';
    }

    private static function baseName(string $hostDir): string
    {
        $trimmed = rtrim($hostDir, '/\\');
        $cut = max((int) strrpos($trimmed, '/'), (int) strrpos($trimmed, '\\'));
        $name = preg_replace('/[^A-Za-z0-9_.-]/', '_', substr($trimmed, $cut + 1)) ?? 'stack';

        return $name === '' || $name === '.' || $name === '..' ? 'stack' : $name;
    }

    /**
     * An absolute folder at least two levels deep ("C:/stack", "/srv/stack") - never a drive root, "/" or "/etc"-like top folders.
     */
    public static function isReasonableFolder(string $hostDir): bool
    {
        if ($hostDir === '' || str_contains($hostDir, '..') || str_contains($hostDir, "\0") || str_contains($hostDir, ':/..')) {
            return false;
        }
        $path = str_replace('\\', '/', $hostDir);
        if (preg_match('#^[A-Za-z]:/#', $path) !== 1 && !str_starts_with($path, '/')) {
            return false;
        }
        $parts = array_values(array_filter(explode('/', preg_replace('#^[A-Za-z]:#', '', $path) ?? ''), static fn (string $p) => $p !== ''));

        return count($parts) >= 2;
    }

    private static function isSafeRelative(string $relative): bool
    {
        return $relative !== '' && !str_starts_with($relative, '/') && !str_contains($relative, '..') && !str_contains($relative, "\0");
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
