<?php

declare(strict_types=1);

namespace App\Check;

/**
 * Everything the system check measures on the outside: Docker, the file system, the network. A seam,
 * so that the verdicts (CheckEvaluator) and the run (SystemCheck) are testable without any of it.
 * Nothing here changes anything: tests write a temporary file and delete it again, everything else reads.
 */
interface Probes
{
    /**
     * @return array{version: array<string, mixed>, containers: int} Docker's /version and how many containers there are
     * @throws \RuntimeException if Docker cannot be reached
     */
    public function docker(): array;

    /**
     * Writes a small temporary file into the folder and removes it again.
     *
     * @return array{exists: bool, writable: bool, error: ?string}
     */
    public function writeTest(string $dir): array;

    /**
     * @return array{free: int, total: int} bytes
     */
    public function disk(string $dir): array;

    /**
     * @return array{exists: bool, readable: bool, writable: bool}
     */
    public function file(string $path): array;

    public function dns(string $host): bool;

    /**
     * A HEAD request. Any answer (also 401, 404) means "reachable".
     *
     * @return array{status: ?int, ms: int, date: ?int, error: ?string} date = the server's clock from the Date header (unix time)
     */
    public function head(string $url, int $timeoutSeconds): array;

    /**
     * Downloads one medium-sized layer from a public registry (read only, nothing is stored in Docker)
     * and checks its SHA-256.
     *
     * @return array{bytes: int, seconds: float, image: string}
     * @throws \RuntimeException with the reason
     */
    public function tlsDownload(): array;

    /**
     * @throws \RuntimeException
     */
    public function ollamaVersion(string $host): string;

    /**
     * Asks n8n for its workflows (proves the address and the API key).
     *
     * @throws \RuntimeException
     */
    public function n8nWorkflows(string $url): int;

    /**
     * @return array{version: string, commit: ?string, php: string, missing_extensions: string[], missing_tables: string[], database_ok: bool, heartbeat: ?int}
     */
    public function tool(): array;
}
