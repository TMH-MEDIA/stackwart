<?php

declare(strict_types=1);

namespace App\SelfUpdate;

/**
 * Where this Stackwart comes from, read from what Compose wrote onto its own container: the folder
 * and compose files it was started with, its image, and what is mounted as /data.
 */
final class Installation
{
    /**
     * @param string   $hostDir      the program folder as the host knows it (source of the helper's mount)
     * @param string   $helperDir    the same folder inside the helper container
     * @param string[] $composeFiles the compose files, as paths inside the helper container
     */
    public function __construct(
        public readonly string $hostDir,
        public readonly string $helperDir,
        public readonly string $project,
        public readonly array $composeFiles,
        public readonly string $image,
        public readonly string $dataSource,
        public readonly string $dashboard,
        public readonly string $scheduler,
    ) {
    }

    /**
     * @param array<string, mixed> $inspect docker inspect of the dashboard's own container
     */
    public static function fromInspect(array $inspect): self
    {
        $labels = (array) ($inspect['Config']['Labels'] ?? []);
        $project = (string) ($labels['com.docker.compose.project'] ?? '');
        $hostDir = (string) ($labels['com.docker.compose.project.working_dir'] ?? '');
        $files = array_values(array_filter(explode(',', (string) ($labels['com.docker.compose.project.config_files'] ?? ''))));
        if ($project === '' || $hostDir === '' || $files === []) {
            throw new SelfUpdateException('Stackwart wurde nicht mit Docker Compose gestartet - bitte die neue Version von Hand einspielen (README).');
        }

        $helperDir = self::helperPath($hostDir);
        $composeFiles = array_map(static function (string $file) use ($helperDir): string {
            $path = self::helperPath($file);
            if (!str_starts_with($path, $helperDir . '/')) {
                throw new SelfUpdateException('Eine Compose-Datei liegt außerhalb des Programmordners (' . $file . ') - bitte von Hand aktualisieren.');
            }

            return $path;
        }, $files);

        $image = (string) ($inspect['Config']['Image'] ?? '');
        if (!str_ends_with($image, ':local')) {
            throw new SelfUpdateException('Stackwart läuft nicht aus einem selbst gebauten Image - bitte von Hand aktualisieren.');
        }

        $data = '';
        foreach ((array) ($inspect['Mounts'] ?? []) as $mount) {
            if (($mount['Destination'] ?? '') === '/data') {
                $data = (string) (($mount['Type'] ?? '') === 'volume' ? ($mount['Name'] ?? '') : ($mount['Source'] ?? ''));
            }
        }
        if ($data === '') {
            throw new SelfUpdateException('Der Datenspeicher (/data) ist nicht eingebunden - bitte von Hand aktualisieren.');
        }

        $dashboard = ltrim((string) ($inspect['Name'] ?? ''), '/');
        $scheduler = str_ends_with($dashboard, '-dashboard') ? substr($dashboard, 0, -strlen('-dashboard')) . '-scheduler' : '';

        return new self($hostDir, $helperDir, $project, $composeFiles, $image, $data, $dashboard, $scheduler);
    }

    /**
     * The path under which the helper sees a host path. It must be one the Docker engine understands as
     * a bind source too, because Compose turns "./config" into "<this path>/config". Linux paths are
     * that already; Docker Desktop offers "C:\srv" as /run/desktop/mnt/host/c/srv.
     */
    public static function helperPath(string $hostPath): string
    {
        if (str_starts_with($hostPath, '/')) {
            return rtrim($hostPath, '/');
        }
        if (preg_match('#^([A-Za-z]):[\\\\/](.*)$#', $hostPath, $m) === 1) {
            return rtrim('/run/desktop/mnt/host/' . strtolower($m[1]) . '/' . str_replace('\\', '/', $m[2]), '/');
        }

        throw new SelfUpdateException('Der Programmordner liegt an einem Ort, den Stackwart nicht erreichen kann (Netzlaufwerk?): ' . $hostPath);
    }
}
