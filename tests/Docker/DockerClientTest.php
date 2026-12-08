<?php

declare(strict_types=1);

namespace App\Tests\Docker;

use App\Docker\DockerClient;
use App\Docker\DockerClientException;
use PHPUnit\Framework\TestCase;

final class DockerClientTest extends TestCase
{
    private DockerClient $client;

    protected function setUp(): void
    {
        if (!file_exists('/var/run/docker.sock')) {
            self::markTestSkipped('requires a live Docker socket at /var/run/docker.sock (run inside a container with it mounted)');
        }

        $this->client = new DockerClient();
    }

    public function testPing(): void
    {
        self::assertTrue($this->client->ping());
    }

    public function testVersion(): void
    {
        $version = $this->client->version();

        self::assertArrayHasKey('ApiVersion', $version);
    }

    public function testListContainersReturnsRunningContainer(): void
    {
        $containers = $this->client->listContainers(all: true);

        self::assertNotEmpty($containers, 'expected at least one container on this host');
        self::assertArrayHasKey('Id', $containers[0]);
        self::assertArrayHasKey('Names', $containers[0]);
    }

    public function testInspectContainerByName(): void
    {
        $containers = $this->client->listContainers(all: false);
        self::assertNotEmpty($containers, 'expected at least one running container to inspect');

        $inspected = $this->client->inspectContainer($containers[0]['Id']);

        self::assertSame($containers[0]['Id'], $inspected['Id']);
        self::assertArrayHasKey('Config', $inspected);
        self::assertArrayHasKey('Image', $inspected['Config']);
    }

    public function testInspectUnknownContainerThrows(): void
    {
        $this->expectException(DockerClientException::class);
        $this->expectExceptionMessage('404');

        $this->client->inspectContainer('definitely-not-a-real-container-name');
    }

    public function testLoadImageRejectsAnInvalidTar(): void
    {
        $tar = tempnam(sys_get_temp_dir(), 'bad-image-') . '.tar';
        file_put_contents($tar, str_repeat('not a tar archive', 100));

        try {
            $this->expectException(DockerClientException::class);
            $this->client->loadImage($tar);
        } finally {
            unlink($tar);
        }
    }

    public function testPullImageAcceptsDigestPinnedReference(): void
    {
        $this->client->ensureImage('alpine:3');
        $repoDigests = $this->client->inspectImage('alpine:3')['RepoDigests'];
        self::assertNotEmpty($repoDigests, 'expected alpine:3 to have at least one RepoDigest');

        // must not throw - regression test for the naive explode(':', $image)
        // split that broke on "repo@sha256:..." references (mangled into
        // "repo@sha256" + garbage tag) and 500'd against real digest-pinned
        // digest-pinned containers.
        $this->client->pullImage($repoDigests[0]);

        self::assertTrue(true);
    }
}
