<?php

declare(strict_types=1);

namespace App\Restore;

final class TranslatedContainer
{
    /**
     * @param array<string, mixed> $createPayload ready for DockerClient::createContainer()
     * @param array<string, array<string, mixed>> $additionalNetworks network name => endpoint config,
     *   to be attached after creation via DockerClient::connectNetwork()
     */
    public function __construct(
        public readonly array $createPayload,
        public readonly array $additionalNetworks,
    ) {
    }
}
