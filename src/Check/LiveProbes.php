<?php

declare(strict_types=1);

namespace App\Check;

use App\Diagnostics\DiagnosticReport;
use App\Docker\DockerClient;
use App\Ollama\OllamaClient;
use App\Plan\Activity\N8nActivityProvider;
use App\Registry\RegistryClient;
use App\Schedule\SchedulerHeartbeat;
use App\Storage\Database;

/**
 * The real measurements of the system check. Reads only; the write test creates one temporary file and
 * deletes it again.
 */
final class LiveProbes implements Probes
{
    /** small standard images whose layers are of a useful size for the download test */
    private const TLS_CANDIDATES = ['python:3-alpine', 'nginx:alpine', 'alpine:3'];
    private const TLS_MIN_BYTES = 5_000_000;
    private const TLS_MAX_BYTES = 20_000_000;

    private const REQUIRED_TABLES = ['backups', 'settings', 'status_cache', 'update_timings', 'planned_run', 'schedule_state'];

    public function __construct(
        private readonly DockerClient $docker,
        private readonly Database $db,
        private readonly ?string $n8nKey = null,
    ) {
    }

    public function docker(): array
    {
        try {
            $version = $this->docker->version();
            $containers = count($this->docker->listContainers(true));
        } catch (\Throwable $e) {
            throw new \RuntimeException($e->getMessage(), 0, $e);
        }

        return ['version' => $version, 'containers' => $containers];
    }

    public function writeTest(string $dir): array
    {
        if (!is_dir($dir)) {
            return ['exists' => false, 'writable' => false, 'error' => null];
        }
        $file = @tempnam($dir, 'check-');
        if ($file === false) {
            return ['exists' => true, 'writable' => false, 'error' => 'Datei konnte nicht angelegt werden'];
        }
        $written = @file_put_contents($file, 'check');
        @unlink($file);

        return ['exists' => true, 'writable' => $written !== false, 'error' => $written === false ? 'Schreiben schlug fehl' : null];
    }

    public function disk(string $dir): array
    {
        $free = is_dir($dir) ? @disk_free_space($dir) : false;
        $total = is_dir($dir) ? @disk_total_space($dir) : false;

        // unknown (no folder) counts as "plenty", the missing folder is reported by the write test
        return ['free' => $free === false ? PHP_INT_MAX : (int) $free, 'total' => $total === false ? 0 : (int) $total];
    }

    public function file(string $path): array
    {
        return ['exists' => is_file($path), 'readable' => is_readable($path), 'writable' => is_writable($path)];
    }

    public function dns(string $host): bool
    {
        return gethostbyname($host) !== $host;
    }

    public function head(string $url, int $timeoutSeconds): array
    {
        $date = null;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_NOBODY => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => $timeoutSeconds,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$date): int {
                if (stripos($line, 'date:') === 0) {
                    $parsed = strtotime(trim(substr($line, 5)));
                    $date = $parsed === false ? null : $parsed;
                }

                return strlen($line);
            },
        ]);
        $started = microtime(true);
        $ok = curl_exec($ch);
        $ms = (int) round((microtime(true) - $started) * 1000);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = $ok === false ? curl_error($ch) : null;
        curl_close($ch);

        return ['status' => $status > 0 ? $status : null, 'ms' => $ms, 'date' => $date, 'error' => $error];
    }

    public function tlsDownload(): array
    {
        try {
            $version = $this->docker->version();
            $platform = ($version['Os'] ?? 'linux') . '/' . ($version['Arch'] ?? 'amd64');
        } catch (\Throwable) {
            // without Docker the test still runs - for the processor this container runs on
            $platform = 'linux/' . (in_array(php_uname('m'), ['aarch64', 'arm64'], true) ? 'arm64' : 'amd64');
        }

        return (new RegistryClient(45))->probeBlob(self::TLS_CANDIDATES, $platform, self::TLS_MIN_BYTES, self::TLS_MAX_BYTES);
    }

    public function ollamaVersion(string $host): string
    {
        try {
            return (string) ((new OllamaClient($host, 5, 3))->version()['version'] ?? '?');
        } catch (\Throwable $e) {
            // "Ollama API request failed (http://.../api/version): Failed to connect ..." -> only the reason
            throw new \RuntimeException((string) preg_replace('/^.*?\):\s*/', '', $e->getMessage()), 0, $e);
        }
    }

    public function n8nWorkflows(string $url): int
    {
        return N8nActivityProvider::overHttp($url, (string) $this->n8nKey, 5)->workflowCount();
    }

    public function tool(): array
    {
        $missingExtensions = array_values(array_filter(CheckEvaluator::REQUIRED_EXTENSIONS, static fn (string $e): bool => !extension_loaded($e)));

        $missingTables = self::REQUIRED_TABLES;
        $databaseOk = false;
        $heartbeat = null;
        try {
            $pdo = $this->db->pdo;
            $present = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(\PDO::FETCH_COLUMN);
            $missingTables = array_values(array_diff(self::REQUIRED_TABLES, $present));
            $databaseOk = $pdo->query('PRAGMA quick_check')->fetchColumn() === 'ok';
            $heartbeat = SchedulerHeartbeat::lastAt($this->db);
        } catch (\Throwable) {
            // stays "not ok"
        }

        $commit = getenv('STACKWART_COMMIT');

        return [
            'version' => DiagnosticReport::TOOL_VERSION,
            'commit' => $commit !== false && $commit !== '' ? $commit : null,
            'php' => PHP_VERSION,
            'missing_extensions' => $missingExtensions,
            'missing_tables' => $missingTables,
            'database_ok' => $databaseOk,
            'heartbeat' => $heartbeat,
        ];
    }

    /** true if an HTTP(S) proxy is set in the environment (its value is never shown) */
    public static function proxySet(): bool
    {
        foreach (['HTTPS_PROXY', 'https_proxy', 'HTTP_PROXY', 'http_proxy'] as $name) {
            $value = getenv($name);
            if ($value !== false && $value !== '') {
                return true;
            }
        }

        return false;
    }
}
