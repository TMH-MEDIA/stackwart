<?php

declare(strict_types=1);

namespace App\Plan\Activity;

/**
 * Lists the executions n8n is running (or has waiting) right now, with the
 * workflow names - so the person about to restart n8n sees what would be cut
 * off. Uses n8n's public REST API, which needs an API key (n8n: Settings ->
 * n8n API); the key is read from an environment variable, never stored.
 */
final class N8nActivityProvider implements ActivityProvider
{
    /**
     * @param \Closure(string): string $get returns the body for an API path (injectable for tests)
     */
    public function __construct(private readonly \Closure $get)
    {
    }

    public static function overHttp(string $baseUrl, string $apiKey, int $timeoutSeconds = 5): self
    {
        $base = rtrim($baseUrl, '/');

        return new self(static function (string $path) use ($base, $apiKey, $timeoutSeconds): string {
            $ch = curl_init($base . $path);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $timeoutSeconds,
                CURLOPT_HTTPHEADER => ['X-N8N-API-KEY: ' . $apiKey, 'Accept: application/json'],
            ]);
            $body = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $error = $body === false ? curl_error($ch) : '';
            curl_close($ch);

            if ($body === false) {
                throw new \RuntimeException("n8n nicht erreichbar ({$error})");
            }
            if ($status === 401 || $status === 403) {
                throw new \RuntimeException('n8n hat den API-Key abgelehnt');
            }
            if ($status !== 200) {
                throw new \RuntimeException("n8n antwortete mit HTTP {$status}");
            }

            return $body;
        });
    }

    /**
     * A connection test for the setup assistant: asks n8n for its workflows
     * (this proves the address AND the API key) and counts them.
     *
     * @throws \RuntimeException with a message for the user (n8n not reachable, key refused, ...)
     */
    public function workflowCount(): int
    {
        $data = json_decode(($this->get)('/api/v1/workflows?limit=250'), true);
        if (!is_array($data) || !isset($data['data']) || !is_array($data['data'])) {
            throw new \RuntimeException('unerwartete Antwort von n8n - ist das wirklich die Adresse von n8n?');
        }

        return count($data['data']);
    }

    public function describe(): ActivityReport
    {
        try {
            $executions = array_merge(
                self::parseExecutions(($this->get)('/api/v1/executions?status=running&limit=100')),
                self::parseExecutions(($this->get)('/api/v1/executions?status=waiting&limit=100')),
            );

            $lines = [];
            $names = [];
            foreach ($executions as $e) {
                $names[$e['workflowId']] ??= $this->workflowName($e['workflowId']);
                $lines[] = $names[$e['workflowId']] . ($e['startedAt'] !== null ? ' (seit ' . self::minutesSince($e['startedAt']) . ')' : '');
            }
        } catch (\Throwable $e) {
            return ActivityReport::unknown('laufende Workflows nicht abfragbar: ' . $e->getMessage());
        }

        return new ActivityReport(true, $lines !== [], $lines);
    }

    /**
     * @return array<int, array{id: string, workflowId: string, startedAt: ?int}>
     */
    public static function parseExecutions(string $json): array
    {
        $data = json_decode($json, true);
        if (!is_array($data) || !isset($data['data']) || !is_array($data['data'])) {
            throw new \RuntimeException('unerwartete Antwort von n8n');
        }

        $result = [];
        foreach ($data['data'] as $row) {
            $started = isset($row['startedAt']) ? strtotime((string) $row['startedAt']) : false;
            $result[] = [
                'id' => (string) ($row['id'] ?? '?'),
                'workflowId' => (string) ($row['workflowId'] ?? '?'),
                'startedAt' => $started === false ? null : $started,
            ];
        }

        return $result;
    }

    private function workflowName(string $workflowId): string
    {
        try {
            $data = json_decode(($this->get)('/api/v1/workflows/' . rawurlencode($workflowId)), true);

            return is_array($data) && isset($data['name']) ? (string) $data['name'] : "Workflow {$workflowId}";
        } catch (\Throwable) {
            return "Workflow {$workflowId}";
        }
    }

    private static function minutesSince(int $timestamp): string
    {
        $minutes = max(0, intdiv(time() - $timestamp, 60));

        return $minutes < 1 ? 'unter 1 Min.' : $minutes . ' Min.';
    }
}
