<?php

declare(strict_types=1);

namespace App\Tests\Docker;

use App\Docker\DockerClient;
use App\Docker\ImagePuller;
use App\Docker\ImagePullException;
use App\Registry\ImageReference;
use App\Registry\RegistryClient;
use PHPUnit\Framework\TestCase;

final class ImagePullerTest extends TestCase
{
    private DockerClient $docker;
    private RegistryClient $registry;
    private string $workDir;

    protected function setUp(): void
    {
        if (!file_exists('/var/run/docker.sock')) {
            self::markTestSkipped('requires a live Docker socket');
        }

        $this->registry = new RegistryClient();
        try {
            $this->registry->topDigest(ImageReference::parse('alpine:3'));
        } catch (\Throwable $e) {
            self::markTestSkipped('registry not reachable: ' . $e->getMessage());
        }

        $this->docker = new DockerClient();
        $this->workDir = sys_get_temp_dir() . '/image-puller-test-' . bin2hex(random_bytes(4));
    }

    public function testRegistryFallbackLoadsTheImageWithTheRegistrysOwnDigest(): void
    {
        // the path that gets large images through where `docker pull` dies
        // with "tls: bad record MAC" - forced here, since a healthy daemon
        // never needs it. Use an image nothing else in the suite relies on.
        $image = 'alpine:3.20.0';
        $this->docker->removeImage($image, force: true);

        $puller = new ImagePuller($this->docker, $this->registry, $this->workDir, forceFallback: true);
        $method = $puller->pull($image);

        self::assertSame(ImagePuller::METHOD_REGISTRY_FALLBACK, $method);

        $ref = ImageReference::parse($image);
        $local = array_map(static fn (string $d) => substr((string) strrchr($d, '@'), 1), $this->docker->inspectImage($image)['RepoDigests'] ?? []);
        $remote = [$this->registry->topDigest($ref), $this->registry->platformDigest($ref, 'linux/amd64')];
        self::assertNotEmpty(array_intersect($local, $remote), 'loaded image must carry the registry\'s digest unchanged');

        self::assertDirectoryDoesNotExist($this->workDir . '/' . substr(hash('sha256', $ref->canonicalName()), 0, 16), 'downloaded blobs must be cleaned up');

        $this->docker->removeImage($image, force: true);
    }

    public function testAnImagePinnedByDigestIsFoundAfterTheFallbackAndCreatedFromTheNameDockerKnows(): void
    {
        // Regression (found live: a service pinned by digest could not be updated while `docker pull` failed):
        // the pin names the registry's index, the fallback loads one platform image with ANOTHER digest.
        $ref = ImageReference::parse('busybox:1.36');
        $image = 'busybox@' . $this->registry->topDigest($ref);
        try {
            $this->docker->removeImage($image, force: true);
        } catch (\Throwable) {
        }

        $puller = new ImagePuller($this->docker, $this->registry, $this->workDir, forceFallback: true);
        self::assertSame(ImagePuller::METHOD_REGISTRY_FALLBACK, $puller->pull($image));

        $effective = $puller->effectiveImage($image);
        self::assertNotEmpty($this->docker->inspectImage($effective)['Id'] ?? '', 'the container is created from a name Docker resolves');
        self::assertSame(ImagePuller::METHOD_REGISTRY_FALLBACK, $puller->pull($image), 'asked again, it does not download the image a second time');
        self::assertDirectoryDoesNotExist($this->workDir . '/' . substr(hash('sha256', ImageReference::parse($image)->canonicalName()), 0, 16));
    }

    public function testAnImageThatIsNotPinnedKeepsItsName(): void
    {
        $puller = new ImagePuller($this->docker, $this->registry, $this->workDir);

        self::assertSame('alpine:3', $puller->effectiveImage('alpine:3'));
    }

    public function testNormalPullIsUsedWhenItWorks(): void
    {
        $puller = new ImagePuller($this->docker, $this->registry, $this->workDir);

        self::assertSame(ImagePuller::METHOD_DOCKER_PULL, $puller->pull('alpine:3'));
    }

    public function testBothPathsFailingGivesOneClearException(): void
    {
        $puller = new ImagePuller($this->docker, $this->registry, $this->workDir);

        try {
            $puller->pull('alpine:this-tag-does-not-exist-12345');
            self::fail('expected an ImagePullException');
        } catch (ImagePullException $e) {
            self::assertStringContainsString('docker pull failed', $e->getMessage());
            self::assertStringContainsString('registry fallback failed', $e->getMessage());
        }
    }

    public function testBareImageIdIsRejectedUpFront(): void
    {
        $puller = new ImagePuller($this->docker, $this->registry, $this->workDir);

        $this->expectException(ImagePullException::class);
        $this->expectExceptionMessage('bare image ID');

        $puller->pull('12364fe851b9');
    }
}
