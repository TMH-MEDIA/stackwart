<?php

declare(strict_types=1);

namespace App\Check;

/**
 * The system check: looks at everything a first start on a foreign computer can trip over - Docker access,
 * file permissions, free space, the network and the registries, the known TLS download problem, the
 * services that were set up, the clock, the tool itself - and says for each point in plain words what it
 * found and what to do. Changes nothing (the write tests create a temporary file and delete it again).
 *
 * Every step is separate: one that fails or hangs is reported and does not hide the others.
 */
final class SystemCheck
{
    /** @var array<string, string> the registries asked (host => name shown) */
    public const REGISTRIES = [
        'registry-1.docker.io' => 'Docker Hub',
        'ghcr.io' => 'GitHub (ghcr.io)',
        'mcr.microsoft.com' => 'Microsoft (mcr)',
        'registry.ollama.ai' => 'Ollama',
    ];

    /** @var array<string, string> the steps, in order, as shown while the check runs (id => title) */
    public const STEPS = [
        'docker' => 'Zugriff auf Docker',
        'files' => 'Speicherorte und Schreibrechte',
        'network' => 'Netz und Registries',
        'tls' => 'Download-Test (TLS)',
        'services' => 'Erreichbarkeit der eingerichteten Dienste',
        'tool' => 'Das Tool selbst',
    ];

    /** @var array<string, string> which step an item belongs to (item id => step id), for grouping on the page */
    public const STEP_OF = [
        'docker' => 'docker',
        'write_data' => 'files', 'write_backups' => 'files', 'write_config' => 'files', 'disk' => 'files',
        'dns' => 'network', 'registries' => 'network', 'clock' => 'network',
        'tls_download' => 'tls',
        'host_gateway' => 'services', 'ollama' => 'services', 'n8n' => 'services', 'ntfy' => 'services',
        'tool_version' => 'tool', 'tool_php' => 'tool', 'tool_database' => 'tool', 'tool_scheduler' => 'tool',
    ];

    public function __construct(
        private readonly Probes $probes,
        private readonly CheckContext $context,
        /** @var \Closure(): int the current time (unix) */
        private readonly ?\Closure $clock = null,
        private readonly bool $proxySet = false,
    ) {
    }

    /**
     * @param (\Closure(string, string, ?CheckItem[]): void)|null $progress called before a step (items null) and after it
     */
    public function run(?\Closure $progress = null): CheckReport
    {
        $items = [];
        foreach (self::STEPS as $id => $title) {
            if ($progress !== null) {
                $progress($id, $title, null);
            }

            try {
                $result = match ($id) {
                    'docker' => $this->docker(),
                    'files' => $this->files(),
                    'network' => $this->network(),
                    'tls' => $this->tls(),
                    'services' => $this->services(),
                    'tool' => $this->tool(),
                };
            } catch (\Throwable $e) {
                $result = [new CheckItem($id, $title, CheckItem::ERROR, 'Die Prüfung ist abgebrochen: ' . $e->getMessage(), 'Dieser Punkt konnte nicht geprüft werden.', 'Wiederhole die Prüfung; hilft das nicht, schicke den Diagnosebericht.')];
            }

            array_push($items, ...$result);
            if ($progress !== null) {
                $progress($id, $title, $result);
            }
        }

        return new CheckReport($items, $this->now());
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }

    /** @return CheckItem[] */
    private function docker(): array
    {
        try {
            return [CheckEvaluator::docker($this->probes->docker(), null)];
        } catch (\RuntimeException $e) {
            return [CheckEvaluator::docker(null, $e->getMessage())];
        }
    }

    /** @return CheckItem[] */
    private function files(): array
    {
        $c = $this->context;
        $disks = [$this->probes->disk($c->dataDir), $this->probes->disk($c->backupDir)];
        $free = min(array_column($disks, 'free'));
        $total = max(array_column($disks, 'total'));

        return [
            CheckEvaluator::writable('write_data', 'Datenordner (Datenbank)', 'Der Datenordner', $this->probes->writeTest($c->dataDir)),
            CheckEvaluator::writable('write_backups', 'Backup-Ordner', 'Der Backup-Ordner', $this->probes->writeTest($c->backupDir)),
            CheckEvaluator::configFiles($this->probes->file($c->configFile), $this->probes->file($c->secretsFile)),
            CheckEvaluator::disk($free, $total),
        ];
    }

    /** @return CheckItem[] */
    private function network(): array
    {
        $resolved = [];
        $heads = [];
        foreach (array_keys(self::REGISTRIES) as $host) {
            $resolved[$host] = $this->probes->dns($host);
            $heads[$host] = $this->probes->head("https://{$host}/v2/", 6);
        }

        $skews = [];
        foreach ($heads as $head) {
            if ($head['date'] !== null) {
                $skews[] = $head['date'] - $this->now();
            }
        }
        sort($skews);
        $median = $skews === [] ? null : $skews[intdiv(count($skews), 2)];

        return [CheckEvaluator::dns($resolved), CheckEvaluator::registries($heads, $this->proxySet), CheckEvaluator::clock($median)];
    }

    /** @return CheckItem[] */
    private function tls(): array
    {
        try {
            return [CheckEvaluator::tlsDownload($this->probes->tlsDownload(), null)];
        } catch (\RuntimeException $e) {
            return [CheckEvaluator::tlsDownload(null, $e->getMessage())];
        }
    }

    /** @return CheckItem[] */
    private function services(): array
    {
        $c = $this->context;
        $items = [CheckEvaluator::hostGateway($this->probes->dns('host.docker.internal'))];

        if ($c->ollamaHost === null) {
            $items[] = CheckEvaluator::ollama(null, null, false);
        } else {
            try {
                $items[] = CheckEvaluator::ollama($this->probes->ollamaVersion($c->ollamaHost), null, true);
            } catch (\RuntimeException $e) {
                $items[] = CheckEvaluator::ollama(null, $e->getMessage(), true);
            }
        }

        if ($c->n8nUrl === null || !$c->n8nKeySet) {
            $items[] = CheckEvaluator::n8n(null, null, $c->n8nUrl !== null, $c->n8nKeySet);
        } else {
            try {
                $items[] = CheckEvaluator::n8n($this->probes->n8nWorkflows($c->n8nUrl), null, true, true);
            } catch (\RuntimeException $e) {
                $items[] = CheckEvaluator::n8n(null, $e->getMessage(), true, true);
            }
        }

        $heads = [];
        foreach (array_values($c->ntfyUrls) as $i => $url) {
            $heads['Kanal ' . ($i + 1)] = $this->probes->head($url, 5);
        }
        $items[] = CheckEvaluator::ntfy($heads);

        return $items;
    }

    /** @return CheckItem[] */
    private function tool(): array
    {
        return CheckEvaluator::tool($this->probes->tool(), $this->now());
    }
}
