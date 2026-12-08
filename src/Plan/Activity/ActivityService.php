<?php

declare(strict_types=1);

namespace App\Plan\Activity;

use App\Docker\DockerClient;
use App\Status\ContainerStatus;

/**
 * Picks the right way to ask a container what it is doing: n8n gets asked
 * through its API (once the user gave an API key), everything else is judged
 * by its CPU load.
 */
final class ActivityService
{
    /**
     * @param \Closure(): ?ActivityProvider $n8nProvider returns null while n8n access is not set up
     */
    public function __construct(
        private readonly DockerClient $docker,
        private readonly string $n8nContainer,
        private readonly \Closure $n8nProvider,
    ) {
    }

    public function report(ContainerStatus $container): ActivityReport
    {
        if (!$container->isRunning()) {
            return new ActivityReport(true, false);
        }

        if ($container->name === $this->n8nContainer) {
            $provider = ($this->n8nProvider)();

            return $provider !== null
                ? $provider->describe()
                : ActivityReport::unknown('n8n-Zugang nicht eingerichtet - laufende Workflows können nicht aufgelistet werden (Einstellungen > Aktivität)');
        }

        return (new CpuActivityProvider($this->docker, $container->name))->describe();
    }
}
