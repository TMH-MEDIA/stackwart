<?php

declare(strict_types=1);

namespace App\SelfUpdate;

use App\Docker\DockerClient;
use App\Docker\HelperContainers;
use App\Docker\ImagePuller;

/**
 * "Stackwart aktualisieren": downloads the release and hands the work to a helper container that
 * outlives the dashboard (self-update.sh) - a container cannot replace itself. The helper writes
 * where it stands into the data folder; that is what the page shows.
 */
final class SelfUpdater
{
    public const HELPER_IMAGE = 'docker:29-cli';
    private const GIVE_UP_AFTER_SECONDS = 1800;

    private readonly string $workDir;
    private readonly string $ownContainer;

    public function __construct(
        private readonly DockerClient $docker,
        private readonly ImagePuller $puller,
        private readonly ReleaseSource $releases,
        string $dataDir,
        ?string $ownContainer = null,
    ) {
        $this->workDir = rtrim($dataDir, '/') . '/self-update';
        $this->ownContainer = $ownContainer ?? (string) gethostname();
    }

    public function start(string $version): void
    {
        if (!ToolVersion::isNewer($version)) {
            throw new SelfUpdateException('Es gibt keine neuere Version zum Einspielen.');
        }
        if ($this->isRunning()) {
            throw new SelfUpdateException('Das Update von Stackwart läuft bereits.');
        }

        $installation = Installation::fromInspect($this->docker->inspectContainer($this->ownContainer));
        $this->ensureHelperImage();
        $this->refuseWorkingCopy($installation);

        if (!is_dir($this->workDir) && !mkdir($this->workDir, 0o700, true) && !is_dir($this->workDir)) {
            throw new SelfUpdateException('Der Arbeitsordner für das Update konnte nicht angelegt werden.');
        }
        $this->releases->download($version, $this->workDir . '/source.tar.gz');
        copy(__DIR__ . '/self-update.sh', $this->workDir . '/self-update.sh');

        $name = $installation->project . '-self-update';
        try {
            $this->docker->removeContainer($name); // the helper of an earlier update (kept for its log)
        } catch (\Throwable) {
            // there was none
        }

        $this->save(['state' => 'running', 'version' => $version, 'message' => 'Der Helfer wird gestartet.', 'at' => time(), 'helper' => $name]);
        try {
            $id = $this->docker->createContainer([
                'Image' => self::HELPER_IMAGE,
                'Cmd' => ['sh', '/data/self-update/self-update.sh'],
                'Env' => [
                    'VERSION=' . $version,
                    'DIR=' . $installation->helperDir,
                    'FILES=' . implode('|', $installation->composeFiles),
                    'PROJECT=' . $installation->project,
                    'IMAGE=' . $installation->image,
                    'DASHBOARD=' . $installation->dashboard,
                    'SCHEDULER=' . $installation->scheduler,
                ],
                'Labels' => HelperContainers::labels(),
                // it keeps the default network: `docker build` signs in to the image registry from here
                'HostConfig' => [
                    'Binds' => [
                        '/var/run/docker.sock:/var/run/docker.sock',
                        $installation->hostDir . ':' . $installation->helperDir,
                        $installation->dataSource . ':/data',
                    ],
                ],
            ], $name);
            $this->docker->startContainer($id);
        } catch (\Throwable $e) {
            $this->save(['state' => 'failed', 'version' => $version, 'message' => 'Der Helfer konnte nicht gestartet werden: ' . $e->getMessage(), 'at' => time()]);
            throw new SelfUpdateException('Der Helfer konnte nicht gestartet werden: ' . $e->getMessage(), previous: $e);
        }
    }

    /**
     * @return array{state: string, version: string, message: string, at: int}|null null = nothing to show
     */
    public function status(): ?array
    {
        $status = $this->read();
        if ($status === null || $status['state'] !== 'running') {
            return $status;
        }

        // a helper that died (Docker restarted, ...) cannot report that itself
        if (time() - $status['at'] > 15 && !$this->helperIsRunning()) {
            $again = $this->read();
            if ($again !== null && $again['state'] === 'running') {
                return ['state' => 'failed', 'message' => 'Das Update wurde unterbrochen. Läuft etwas nicht, bitte start-windows.bat ausführen.'] + $again;
            }

            return $again;
        }
        if (time() - $status['at'] > self::GIVE_UP_AFTER_SECONDS) {
            return ['state' => 'failed', 'message' => 'Das Update meldet sich seit einer halben Stunde nicht mehr.'] + $status;
        }

        return $status;
    }

    public function isRunning(): bool
    {
        return ($this->status()['state'] ?? null) === 'running';
    }

    public function dismiss(): void
    {
        if (!$this->isRunning() && is_file($this->workDir . '/status.json')) {
            unlink($this->workDir . '/status.json');
        }
    }

    private function helperIsRunning(): bool
    {
        try {
            $filters = ['label' => [HelperContainers::LABEL . '=1']];
            foreach ($this->docker->listContainers(all: false, filters: $filters) as $container) {
                if (str_ends_with(ltrim((string) ($container['Names'][0] ?? ''), '/'), '-self-update')) {
                    return true;
                }
            }

            return false;
        } catch (\Throwable) {
            return true; // Docker not answering: do not call the update dead on that account
        }
    }

    private function ensureHelperImage(): void
    {
        try {
            $this->docker->inspectImage(self::HELPER_IMAGE);
        } catch (\Throwable) {
            $this->puller->pull(self::HELPER_IMAGE);
        }
    }

    /**
     * A folder under Git belongs to somebody who works on the files: never overwrite those.
     */
    private function refuseWorkingCopy(Installation $installation): void
    {
        // only created, never started: enough to look into the folder
        $id = $this->docker->createContainer([
            'Image' => self::HELPER_IMAGE,
            'Cmd' => ['true'],
            'Labels' => HelperContainers::labels(),
            'HostConfig' => ['Binds' => [$installation->hostDir . ':/program:ro'], 'NetworkMode' => 'none'],
        ]);
        try {
            try {
                $this->docker->containerArchive($id, '/program/.git/HEAD');
                $isWorkingCopy = true;
            } catch (\Throwable) {
                $isWorkingCopy = false;
            }
        } finally {
            $this->docker->removeContainer($id);
        }

        if ($isWorkingCopy) {
            throw new SelfUpdateException('Der Programmordner ist ein Git-Arbeitsverzeichnis. Damit keine eigenen Änderungen verloren gehen, bitte mit "git pull" aktualisieren und start-windows.bat ausführen.');
        }
    }

    /**
     * @return array{state: string, version: string, message: string, at: int}|null
     */
    private function read(): ?array
    {
        $json = is_file($this->workDir . '/status.json') ? file_get_contents($this->workDir . '/status.json') : false;
        $status = $json === false ? null : json_decode($json, true);
        if (!is_array($status) || !isset($status['state'], $status['version'], $status['message'])) {
            return null;
        }

        return ['state' => (string) $status['state'], 'version' => (string) $status['version'], 'message' => (string) $status['message'], 'at' => (int) ($status['at'] ?? 0)];
    }

    /**
     * @param array<string, mixed> $status
     */
    private function save(array $status): void
    {
        file_put_contents($this->workDir . '/status.json', json_encode($status, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
