<?php

declare(strict_types=1);

namespace App\Ollama;

/**
 * Asks Ollama's public model registry which version of a model is the newest -
 * without downloading the model. The digest Ollama shows for an installed model
 * (GET /api/tags) is the SHA-256 of the manifest's body, so hashing the manifest
 * of the same name:tag from the registry tells whether the local copy is current.
 */
final class OllamaRegistry
{
    public const DEFAULT_URL = 'https://registry.ollama.ai';

    public function __construct(
        /** injectable so tests (and mirrors) do not depend on registry.ollama.ai */
        private readonly string $baseUrl = self::DEFAULT_URL,
        private readonly int $connectTimeoutSeconds = 3,
        private readonly int $timeoutSeconds = 8,
    ) {
    }

    /**
     * The digest ("sha256:...") the newest version of $model has in the registry.
     *
     * @param string $model "mistral", "llama3:8b", "someone/model:tag"
     * @throws OllamaRegistryException with a short reason (German) if it cannot be told
     */
    public function digestOf(string $model): string
    {
        [$repository, $tag] = self::split($model);

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => rtrim($this->baseUrl, '/') . "/v2/{$repository}/manifests/{$tag}",
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeoutSeconds,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_HTTPHEADER => ['Accept: application/vnd.docker.distribution.manifest.v2+json'],
        ]);
        $body = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($body === false) {
            throw new OllamaRegistryException('Ollama-Registry nicht erreichbar (' . ($error !== '' ? $error : 'keine Antwort') . ')');
        }
        if ($status === 404) {
            throw new OllamaRegistryException('in der Ollama-Registry nicht gefunden (selbst erstelltes oder privates Modell?)');
        }
        if ($status !== 200 || $body === '') {
            throw new OllamaRegistryException("Ollama-Registry antwortet mit HTTP {$status}");
        }

        return 'sha256:' . hash('sha256', $body);
    }

    /**
     * @return array{0: string, 1: string} repository path and tag as the registry wants them
     */
    public static function split(string $model): array
    {
        $tag = 'latest';
        $name = $model;
        $colon = strrpos($model, ':');
        if ($colon !== false && !str_contains(substr($model, $colon + 1), '/')) {
            $name = substr($model, 0, $colon);
            $tag = substr($model, $colon + 1);
        }

        // official models live under "library/"
        return [str_contains($name, '/') ? $name : 'library/' . $name, $tag === '' ? 'latest' : $tag];
    }

    /** Models from another registry ("hf.co/user/model") are not in Ollama's registry. */
    public static function isOllamaRegistryModel(string $model): bool
    {
        $first = explode('/', $model)[0];

        return !(str_contains($model, '/') && (str_contains($first, '.') || str_contains($first, ':')));
    }
}
