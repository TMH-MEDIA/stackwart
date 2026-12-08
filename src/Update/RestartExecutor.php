<?php

declare(strict_types=1);

namespace App\Update;

use App\Backup\BackupService;
use App\Docker\DockerClient;
use App\Docker\ImagePuller;
use App\Restore\ContainerConfigTranslator;
use App\Restore\RestoreService;
use App\Restore\TranslatedContainer;

final class RestartExecutor
{
    private ?\Closure $progress = null;

    public function __construct(
        private readonly DockerClient $docker,
        private readonly BackupService $backup,
        private readonly RestoreService $restore,
        private readonly ContainerConfigTranslator $translator,
        private readonly ImagePuller $puller,
        private readonly int $healthTimeoutSeconds = 300,
        private readonly int $stabilitySeconds = 30,
    ) {
    }

    /**
     * The sequence: back up first, get the new image BEFORE touching the running container
     * (a failed download then leaves everything exactly as it was), swap the
     * container, and only call it done once it is healthy (if it has a
     * healthcheck) and has stayed up for a stability window. Anything going
     * wrong after the old container is gone rolls back to the backup just
     * taken - volume data included, since a new version may already have
     * migrated it.
     *
     * Everything else about the container (mounts, env, networks, restart
     * policy) is carried over via ContainerConfigTranslator. Note for
     * Compose-managed containers: this recreates the container outside
     * Compose, so the next `compose up` will want to reconcile it again.
     *
     * @throws UpdateException if the image can't be fetched (container left untouched) or recreate AND rollback both fail
     */
    public function recreateWithNewImage(string $containerName, string $newImage): RestartResult
    {
        $this->announce(UpdateSteps::BACKUP);
        $backup = $this->backup->backupContainer($containerName);

        $this->announce(UpdateSteps::PULL);
        try {
            $this->puller->pull($newImage);
        } catch (\Throwable $e) {
            throw new UpdateException("Image {$newImage} konnte nicht geladen werden - Container \"{$containerName}\" bleibt unverändert: {$e->getMessage()}", previous: $e);
        }

        $inspect = $this->docker->inspectContainer($containerName);
        // the name Docker knows the image by (differs from the pin when only the registry fallback got it here)
        $translated = $this->translator->translate($inspect, imageOverride: $this->puller->effectiveImage($newImage), inheritedLabels: $this->labelsOfImage((string) ($inspect['Image'] ?? '')));

        $this->announce(UpdateSteps::SWAP);
        $this->docker->stopContainer($inspect['Id']);
        $this->docker->removeContainer($inspect['Id']);

        try {
            $containerId = $this->createAndStart($containerName, $translated);

            return new RestartResult($containerName, $containerId, rolledBack: false, backupId: $backup->backupId);
        } catch (\Throwable $e) {
            return $this->rollBack($containerName, $backup->backupId, $e);
        }
    }

    /**
     * Who wants to know which station an update has reached (the update run's progress bar).
     * The listener gets one of the UpdateSteps constants; whatever it does must not break an update.
     */
    public function onProgress(?\Closure $listener): void
    {
        $this->progress = $listener;
    }

    public function announce(string $step): void
    {
        if ($this->progress === null) {
            return;
        }
        try {
            ($this->progress)($step);
        } catch (\Throwable) {
            // a progress display that fails is not a reason to stop (or undo) an update
        }
    }

    /**
     * @return array<string, string> the labels the old image carries (empty if the image cannot be read)
     */
    private function labelsOfImage(string $imageId): array
    {
        if ($imageId === '') {
            return [];
        }
        try {
            return array_map('strval', (array) ($this->docker->inspectImage($imageId)['Config']['Labels'] ?? []));
        } catch (\Throwable) {
            return [];
        }
    }

    private function createAndStart(string $containerName, TranslatedContainer $translated): string
    {
        $containerId = $this->docker->createContainer($translated->createPayload, $containerName);

        foreach ($translated->additionalNetworks as $networkName => $endpointConfig) {
            $this->docker->connectNetwork($networkName, $containerId, $endpointConfig);
        }

        $this->docker->startContainer($containerId);
        $this->announce(UpdateSteps::VERIFY);
        $this->verifyStable($containerName, $containerId);

        return $containerId;
    }

    private function verifyStable(string $containerName, string $containerId): void
    {
        $deadline = time() + $this->healthTimeoutSeconds;
        $restartCount = null;

        while (true) {
            $state = $this->docker->inspectContainer($containerId);
            $running = $state['State']['Running'] ?? false;
            if (!$running) {
                $this->fail($containerName, $containerId, 'is not running');
            }

            $health = $state['State']['Health']['Status'] ?? null;
            if ($health === null || $health === 'healthy') {
                $restartCount = (int) ($state['RestartCount'] ?? 0);
                break;
            }
            if (time() >= $deadline) {
                $this->fail($containerName, $containerId, "did not become healthy within {$this->healthTimeoutSeconds}s (status: {$health})");
            }
            sleep(2);
        }

        $until = time() + $this->stabilitySeconds;
        while (time() < $until) {
            sleep(1);
            $state = $this->docker->inspectContainer($containerId);
            if (!($state['State']['Running'] ?? false) || (int) ($state['RestartCount'] ?? 0) !== $restartCount) {
                $this->fail($containerName, $containerId, "did not stay up for {$this->stabilitySeconds}s");
            }
        }
    }

    private function fail(string $containerName, string $containerId, string $reason): never
    {
        $logs = trim($this->docker->containerLogs($containerId));
        throw new UpdateException("container \"{$containerName}\" {$reason} after recreate: " . substr($logs, -500));
    }

    private function rollBack(string $containerName, int $backupId, \Throwable $cause): RestartResult
    {
        try {
            $rollback = $this->restore->restoreContainer($containerName, $backupId);

            return new RestartResult($containerName, $rollback->containerId, rolledBack: true, error: $cause->getMessage(), backupId: $backupId);
        } catch (\Throwable $rollbackError) {
            throw new UpdateException(
                "recreate of \"{$containerName}\" failed AND automatic rollback failed - manual intervention needed. "
                . "Recreate error: {$cause->getMessage()}. Rollback error: {$rollbackError->getMessage()}",
                previous: $cause,
            );
        }
    }
}
