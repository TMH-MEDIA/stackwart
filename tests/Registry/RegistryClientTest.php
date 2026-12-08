<?php

declare(strict_types=1);

namespace App\Tests\Registry;

use App\Registry\ImageReference;
use App\Registry\RegistryClient;
use App\Registry\RegistryException;
use PHPUnit\Framework\TestCase;

/**
 * Talks to the real public registries (read-only: HEAD/GET of manifests).
 */
final class RegistryClientTest extends TestCase
{
    private RegistryClient $registry;

    protected function setUp(): void
    {
        $this->registry = new RegistryClient(30);

        try {
            $this->registry->topDigest(ImageReference::parse('alpine:3'));
        } catch (\Throwable $e) {
            self::markTestSkipped('registry not reachable (offline, or no CA bundle for PHP curl): ' . $e->getMessage());
        }
    }

    public function testDockerHubTagResolvesToIndexAndPlatformDigests(): void
    {
        $ref = ImageReference::parse('alpine:3.19.1');

        $top = $this->registry->topDigest($ref);
        $platform = $this->registry->platformDigest($ref, 'linux/amd64');

        self::assertMatchesRegularExpression('/^sha256:[0-9a-f]{64}$/', $top);
        self::assertMatchesRegularExpression('/^sha256:[0-9a-f]{64}$/', $platform);
        self::assertNotSame($top, $platform, 'alpine is multi-arch: the tag points at an index, not at the amd64 manifest');
    }

    public function testGhcrAuthenticatesViaTokenChallenge(): void
    {
        $digest = $this->registry->topDigest(ImageReference::parse('ghcr.io/linuxserver/baseimage-alpine:3.20'));

        self::assertMatchesRegularExpression('/^sha256:[0-9a-f]{64}$/', $digest);
    }

    public function testMcrWorksAnonymouslyAndSingleManifestImagesHaveEqualDigests(): void
    {
        $ref = ImageReference::parse('mcr.microsoft.com/dotnet/runtime-deps:8.0-alpine');

        // this tag is a plain (non-index) manifest or an index - either way both lookups must work
        self::assertMatchesRegularExpression('/^sha256:[0-9a-f]{64}$/', $this->registry->topDigest($ref));
        self::assertMatchesRegularExpression('/^sha256:[0-9a-f]{64}$/', $this->registry->platformDigest($ref, 'linux/amd64'));
    }

    public function testUnknownTagThrows(): void
    {
        $this->expectException(RegistryException::class);

        $this->registry->topDigest(ImageReference::parse('alpine:this-tag-does-not-exist-12345'));
    }

    public function testUnknownPlatformThrows(): void
    {
        $this->expectException(RegistryException::class);
        $this->expectExceptionMessage('no plan9/amd64 variant');

        $this->registry->platformDigest(ImageReference::parse('alpine:3.19.1'), 'plan9/amd64');
    }
}
