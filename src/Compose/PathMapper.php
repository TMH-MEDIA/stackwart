<?php

declare(strict_types=1);

namespace App\Compose;

/**
 * Compose labels name the project folder as the HOST sees it
 * ("C:\stack\compose" on Windows). Inside the tool's container that
 * folder only exists if the user mounted it. This finds out where, from the
 * tool's own bind mounts - nothing has to be configured twice.
 */
final class PathMapper
{
    /**
     * @param array<int, array{source: string, destination: string}> $binds the tool container's own bind mounts (host side as Docker reports it)
     */
    public function __construct(private readonly array $binds)
    {
    }

    /**
     * @param array<int, array<string, mixed>> $mounts `Mounts` of `docker inspect` of the tool's own container
     */
    public static function fromMounts(array $mounts): self
    {
        $binds = [];
        foreach ($mounts as $mount) {
            if (($mount['Type'] ?? '') === 'bind' && !str_ends_with((string) $mount['Destination'], '.sock')) {
                $binds[] = ['source' => (string) $mount['Source'], 'destination' => (string) $mount['Destination']];
            }
        }

        return new self($binds);
    }

    /**
     * @return array<int, array{source: string, destination: string}>
     */
    public function binds(): array
    {
        return $this->binds;
    }

    /**
     * The same mapper plus more folders (a copy of a host folder made by StackBridge).
     *
     * @param array<int, array{source: string, destination: string}> $more
     */
    public function withBinds(array $more): self
    {
        return new self([...$this->binds, ...$more]);
    }

    /**
     * @return string|null the path inside this container, null if that folder is not mounted
     */
    public function toLocal(string $hostPath): ?string
    {
        $wanted = self::normalise($hostPath);

        $best = null;
        foreach ($this->binds as $bind) {
            $source = self::normalise($bind['source']);
            if ($wanted === $source || str_starts_with($wanted, $source . '/')) {
                // the most specific mount wins
                if ($best === null || strlen($source) > strlen($best['source'])) {
                    $best = ['source' => $source, 'destination' => rtrim($bind['destination'], '/')];
                }
            }
        }

        return $best === null ? null : $best['destination'] . substr($wanted, strlen($best['source']));
    }

    /**
     * One spelling for the same folder: "C:\stack" (label), "/run/desktop/mnt/host/c/stack"
     * (Docker Desktop's name for a mounted Windows folder) and "/c/stack" all become "/host/c/stack".
     */
    public static function normalise(string $path): string
    {
        $path = str_replace('\\', '/', trim($path));

        if (preg_match('#^([A-Za-z]):/(.*)$#', $path, $m) === 1) {
            $path = '/host/' . $m[1] . '/' . $m[2];
        } elseif (preg_match('#^/run/desktop/mnt/host/([A-Za-z])(/.*)?$#', $path, $m) === 1) {
            $path = '/host/' . $m[1] . ($m[2] ?? '');
        }

        // Windows paths do not care about case
        if (str_starts_with($path, '/host/')) {
            $path = strtolower($path);
        }

        return rtrim($path, '/');
    }
}
