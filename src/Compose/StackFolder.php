<?php

declare(strict_types=1);

namespace App\Compose;

/**
 * The folder of a compose setup on the HOST, reached without it being mounted into this container.
 * Files are described like Tar does: content plus mode/uid/gid (so a rewrite keeps owner and permissions).
 *
 * @phpstan-type FileInfo array{content: string, mode: int, uid: int, gid: int, mtime: int}
 */
interface StackFolder
{
    /**
     * The files that matter for planning: compose files (`*.yml`, `*.yaml`) and env files below the
     * folder, and the env files of the folder above it (where `compose` also looks for a `.env`).
     *
     * @param string $hostDir the folder as the host spells it ("C:/stack/compose", "/srv/stack")
     * @return array{project: array<string, FileInfo>, parent: array<string, FileInfo>} relative path => file
     */
    public function read(string $hostDir): array;

    /**
     * @param string $hostDir the folder as the host spells it
     * @param array<string, FileInfo> $files relative path (to $hostDir) => file
     * @throws \RuntimeException if the folder cannot be written
     */
    public function write(string $hostDir, array $files): void;
}
