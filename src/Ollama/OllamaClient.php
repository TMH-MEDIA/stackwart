<?php

declare(strict_types=1);

namespace App\Ollama;

final class OllamaClient
{
    public function __construct(
        private readonly string $baseUrl = 'http://localhost:11434',
        private readonly int $timeoutSeconds = 30,
        /** how long to wait for the connection itself - a dead host should fail fast, not after the full timeout */
        private readonly int $connectTimeoutSeconds = 5,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function version(): array
    {
        return $this->request('GET', '/api/version');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listModels(): array
    {
        $answer = $this->request('GET', '/api/tags');
        if (!array_key_exists('models', $answer) || !is_array($answer['models'])) {
            // Ollama always sends {"models": [...]} (an empty list when nothing is installed)
            throw new OllamaUnreachableException("Ollama API answered without a model list for GET /api/tags ({$this->baseUrl}) - is this really an Ollama address?");
        }

        return $answer['models'];
    }

    /**
     * Pulls (or re-checks/updates) a model. Blocking - "stream": false makes
     * Ollama return a single response once done instead of a progress
     * stream, same trade-off as DockerClient::pullImage() (fine for the
     * relatively small, infrequent checks this tool does).
     */
    public function pullModel(string $name): void
    {
        $this->request('POST', '/api/pull', ['name' => $name, 'stream' => false], timeoutOverride: 1800);
    }

    /**
     * Pulls a model and reports progress while it downloads: Ollama streams
     * one JSON object per line ({"status": "pulling manifest"}, then
     * {"status": "pulling <layer>", "digest": ..., "total": N, "completed": M}
     * ..., finally {"status": "success"}). There is no overall time limit - a
     * model of 20 GB takes as long as it takes - only "no data at all for two
     * minutes" counts as a dead connection.
     *
     * @param \Closure(array<string, mixed>): void $onProgress called with every decoded line
     * @throws OllamaUnreachableException if Ollama cannot be reached or the connection dies
     * @throws OllamaClientException if Ollama reports an error (e.g. the model does not exist)
     */
    public function pullModelWithProgress(string $name, \Closure $onProgress): void
    {
        $buffer = '';
        $error = null;
        $succeeded = false;

        $handleLine = function (string $line) use ($onProgress, &$error, &$succeeded): void {
            $line = trim($line);
            if ($line === '') {
                return;
            }
            $data = json_decode($line, true);
            if (!is_array($data)) {
                return;
            }
            if (isset($data['error'])) {
                $error = (string) $data['error'];

                return;
            }
            if (($data['status'] ?? '') === 'success') {
                $succeeded = true;
            }
            $onProgress($data);
        };

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $this->baseUrl . '/api/pull',
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['name' => $name, 'stream' => true], JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/x-ndjson'],
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeoutSeconds,
            CURLOPT_TIMEOUT => 0,
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => 120,
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$buffer, $handleLine): int {
                $buffer .= $chunk;
                while (($pos = strpos($buffer, "\n")) !== false) {
                    $handleLine(substr($buffer, 0, $pos));
                    $buffer = substr($buffer, $pos + 1);
                }

                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $curlError = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        $handleLine($buffer); // a last line without newline
        if ($error === null && $status >= 400 && !$succeeded) {
            // not a stream at all, e.g. a plain JSON error body
            $decoded = json_decode(trim($buffer), true);
            $error = is_array($decoded) && isset($decoded['error']) ? (string) $decoded['error'] : "HTTP {$status}";
        }

        if ($error !== null) {
            throw new OllamaClientException("Ollama API error for pull {$name}: {$error}");
        }
        if ($ok === false) {
            throw new OllamaUnreachableException("Ollama API request failed ({$this->baseUrl}/api/pull): {$curlError}");
        }
        if (!$succeeded) {
            throw new OllamaClientException("Ollama ended the download of {$name} without confirming it - the model may be incomplete");
        }
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     * @throws OllamaUnreachableException when nothing (usable) answers
     * @throws OllamaClientException when Ollama answers with an error
     */
    private function request(string $method, string $path, ?array $body = null, ?int $timeoutOverride = null): array
    {
        $ch = curl_init();
        $options = [
            CURLOPT_URL => $this->baseUrl . $path,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeoutOverride ?? $this->timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeoutSeconds,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ];

        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_THROW_ON_ERROR);
            $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
        }

        curl_setopt_array($ch, $options);
        $responseBody = curl_exec($ch);

        if ($responseBody === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new OllamaUnreachableException("Ollama API request failed ({$this->baseUrl}{$path}): {$error}");
        }

        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        try {
            $decoded = $responseBody === '' ? [] : json_decode($responseBody, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new OllamaUnreachableException("Ollama API answered with something that is not JSON ({$status}) for {$method} {$path} - is this really an Ollama address?");
        }
        if (!is_array($decoded)) {
            throw new OllamaUnreachableException("Ollama API answered unexpectedly ({$status}) for {$method} {$path}");
        }

        if ($status >= 400 || isset($decoded['error'])) {
            $message = $decoded['error'] ?? $responseBody;
            throw new OllamaClientException("Ollama API error ({$status}) for {$method} {$path}: {$message}");
        }

        return $decoded;
    }
}
