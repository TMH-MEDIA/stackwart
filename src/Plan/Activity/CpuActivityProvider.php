<?php

declare(strict_types=1);

namespace App\Plan\Activity;

use App\Docker\DockerClient;

/**
 * Fallback for everything that cannot be asked what it is doing: a busy
 * container uses CPU. Only an estimate - a service waiting on the network
 * looks idle - and it is labelled as one.
 */
final class CpuActivityProvider implements ActivityProvider
{
    /** share of one CPU core (in percent) above which a container counts as busy */
    public const BUSY_PERCENT = 30.0;

    public function __construct(
        private readonly DockerClient $docker,
        private readonly string $container,
    ) {
    }

    public function describe(): ActivityReport
    {
        try {
            $percent = self::cpuPercent($this->docker->containerStats($this->container));
        } catch (\Throwable $e) {
            return ActivityReport::unknown('Auslastung nicht lesbar: ' . $e->getMessage());
        }

        if ($percent === null) {
            return ActivityReport::unknown('Auslastung nicht lesbar');
        }

        $busy = $percent >= self::BUSY_PERCENT;

        return new ActivityReport(true, $busy, $busy ? [sprintf('CPU-Auslastung %d %% - vermutlich beschäftigt', $percent)] : [], 'Schätzung über die CPU-Auslastung');
    }

    /**
     * Docker reports totals; the load is the change since the previous sample.
     *
     * @param array<string, mixed> $stats
     */
    public static function cpuPercent(array $stats): ?float
    {
        $cpu = $stats['cpu_stats'] ?? [];
        $pre = $stats['precpu_stats'] ?? [];

        $now = $cpu['cpu_usage']['total_usage'] ?? null;
        $before = $pre['cpu_usage']['total_usage'] ?? null;
        $systemNow = $cpu['system_cpu_usage'] ?? null;
        $systemBefore = $pre['system_cpu_usage'] ?? null;

        if ($now === null || $before === null || $systemNow === null || $systemBefore === null) {
            return null;
        }

        $systemDelta = $systemNow - $systemBefore;
        if ($systemDelta <= 0) {
            return null;
        }

        $cpus = (int) ($cpu['online_cpus'] ?? 0);
        if ($cpus < 1) {
            $cpus = max(1, count($cpu['cpu_usage']['percpu_usage'] ?? []));
        }

        return max(0.0, (($now - $before) / $systemDelta) * $cpus * 100.0);
    }
}
