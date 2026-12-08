<?php

declare(strict_types=1);

namespace App\Check;

/**
 * What the system check needs to know about this installation: where the folders are and which
 * services have been set up.
 */
final class CheckContext
{
    /**
     * @param string[] $ntfyUrls addresses of the notification channels
     */
    public function __construct(
        public readonly string $dataDir = '/data',
        public readonly string $backupDir = '/backups',
        public readonly string $configFile = '/config/config.yaml',
        public readonly string $secretsFile = '/config/secrets.env',
        /** null = Ollama monitoring is off */
        public readonly ?string $ollamaHost = null,
        /** null = n8n is not set up */
        public readonly ?string $n8nUrl = null,
        public readonly bool $n8nKeySet = false,
        public readonly array $ntfyUrls = [],
    ) {
    }

    public function configDir(): string
    {
        return dirname($this->configFile);
    }
}
