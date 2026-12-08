<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * For integration tests: a disposable container whose local image looks
 * outdated against the real registry (a real alpine release retagged onto
 * another real tag - tagging is local metadata), so update checks find a
 * genuine "update available" without anything having to change upstream.
 *
 * Needs $this->docker (DockerClient) and $this->containerIdsToCleanup (string[]).
 */
trait CreatesStaleContainers
{
    /**
     * @param array<string, string> $labels
     * @param array<string, mixed> $hostConfig
     */
    private function createStaleContainer(array $labels = [], array $hostConfig = []): string
    {
        $this->docker->pullImage('alpine:3.18.6');
        $this->docker->pullImage('alpine:3.19.1');
        $this->docker->tagImage('alpine:3.18.6', 'alpine', '3.19.1');

        $name = 'stale-test-' . bin2hex(random_bytes(4));
        $payload = ['Image' => 'alpine:3.19.1', 'Cmd' => ['sh', '-c', 'sleep 300']];
        if ($labels !== []) {
            $payload['Labels'] = $labels;
        }
        if ($hostConfig !== []) {
            $payload['HostConfig'] = $hostConfig;
        }

        $id = $this->docker->createContainer($payload, $name);
        $this->containerIdsToCleanup[] = $id;
        $this->docker->startContainer($id);

        return $name;
    }
}
