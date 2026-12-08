<?php

declare(strict_types=1);

namespace App\Docker;

use App\Registry\ImageReference;
use App\Registry\RegistryClient;

/**
 * Gets an image onto the Docker host: a normal `docker pull` first, and if
 * that fails, the registry-download + `docker load` fallback that got
 * large updates through on machines where Docker Desktop's pull path breaks
 * with "tls: bad record MAC".
 */
final class ImagePuller
{
    public const METHOD_DOCKER_PULL = 'docker-pull';
    public const METHOD_REGISTRY_FALLBACK = 'registry-fallback';

    public function __construct(
        private readonly DockerClient $docker,
        private readonly RegistryClient $registry,
        private readonly string $workDir,
        private readonly bool $forceFallback = false,
        private readonly ?\Closure $log = null,
    ) {
    }

    /** @var array<string, string> requested reference => the reference Docker knows the loaded image by */
    private array $resolved = [];

    /**
     * The reference to create a container from after pull($image): the image itself, except when only the
     * fallback got it there and Docker knows it under a different name (see rememberHowToAddress()).
     */
    public function effectiveImage(string $image): string
    {
        return $this->resolved[$image] ?? $image;
    }

    /**
     * @return string which method got the image there (METHOD_* constants)
     * @throws ImagePullException if neither way works
     */
    public function pull(string $image): string
    {
        if (ImageReference::isImageId($image)) {
            throw new ImagePullException("\"{$image}\" is a bare image ID - there is no registry to pull it from");
        }

        // fetched by the fallback a moment ago (e.g. for the first service of a group): the same big download must not run again
        if (isset($this->resolved[$image]) && $this->isPresent($this->resolved[$image])) {
            return self::METHOD_REGISTRY_FALLBACK;
        }

        $dockerError = null;
        if (!$this->forceFallback) {
            try {
                $this->docker->pullImage($image);
                $this->docker->inspectImage($image);

                return self::METHOD_DOCKER_PULL;
            } catch (DockerClientException $e) {
                $dockerError = $e->getMessage();
                $this->say("docker pull of {$image} failed ({$dockerError}), falling back to direct registry download");
            }
        }

        try {
            $this->pullViaRegistry($image);
        } catch (\Throwable $e) {
            $prefix = $dockerError !== null ? "docker pull failed ({$dockerError}) and " : '';
            throw new ImagePullException("{$prefix}registry fallback failed: {$e->getMessage()}", previous: $e);
        }

        return self::METHOD_REGISTRY_FALLBACK;
    }

    private function pullViaRegistry(string $image): void
    {
        $ref = ImageReference::parse($image);
        $version = $this->docker->version();
        $platform = ($version['Os'] ?? 'linux') . '/' . ($version['Arch'] ?? 'amd64');

        $dir = rtrim($this->workDir, '/') . '/' . substr(hash('sha256', $ref->canonicalName()), 0, 16);
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new ImagePullException("cannot create work directory {$dir}");
        }

        $tar = $dir . '.tar';
        try {
            $platformDigest = $this->registry->download($ref, $platform, $dir);
            $this->registry->buildLayoutTar($dir, $tar);
            $this->docker->loadImage($tar);
            $this->rememberHowToAddress($image, $ref, $platformDigest);
        } finally {
            if (is_file($tar)) {
                unlink($tar);
            }
        }

        $this->removeDirectory($dir);
    }

    /**
     * What a container has to be created from after the fallback: the reference that was asked for, if Docker
     * knows the image under it - otherwise the one it does know.
     *
     * A pin like "repo@sha256:..." names the registry's index (the list of per-platform images). The fallback
     * loads only this machine's platform image, whose digest is a different one, so Docker cannot find the
     * image under the pinned name even though it is there. The container is then created from
     * "repo@<platform digest>" - the same image, addressed the way Docker knows it.
     *
     * @throws ImagePullException if the loaded image cannot be found under either name
     */
    private function rememberHowToAddress(string $image, ImageReference $ref, string $platformDigest): void
    {
        if ($this->isPresent($image)) {
            return;
        }

        $byPlatform = $ref->registry . '/' . $ref->repository . '@' . $platformDigest;
        if (!$ref->isDigestPinned() || !$this->isPresent($byPlatform)) {
            $this->docker->inspectImage($image); // not there under its own name either: the plain error says so

            return;
        }
        $this->resolved[$image] = $byPlatform;
        $this->say("image {$image} is loaded as {$byPlatform}");
    }

    private function isPresent(string $image): bool
    {
        try {
            $this->docker->inspectImage($image);

            return true;
        } catch (DockerClientException) {
            return false;
        }
    }

    private function removeDirectory(string $dir): void
    {
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }

    private function say(string $message): void
    {
        if ($this->log !== null) {
            ($this->log)($message);
        }
    }
}
