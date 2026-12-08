<?php

declare(strict_types=1);

namespace App\Update;

use App\Docker\DockerClient;
use App\Docker\DockerClientException;
use App\Registry\ImageReference;
use App\Registry\RegistryClient;
use App\Registry\RegistryException;
use App\Restore\ContainerConfigTranslator;
use App\Version\VersionFinder;
use App\Version\VersionTag;

final class UpdateChecker
{
    private ?string $platform = null;

    public function __construct(
        private readonly DockerClient $docker,
        private readonly RegistryClient $registry,
        /** looks for newer versions in the registry; without it only the same tag is compared */
        private readonly ?VersionFinder $versions = null,
    ) {
    }

    /** @var string[]|null mounts (volumes / host folders, no sockets) of the container this process runs in */
    private ?array $ownMounts = null;

    /**
     * The tool runs as several containers (dashboard, scheduler) over the same
     * code folder and volumes. An update run lives inside one of them, so none
     * of them can be replaced by it - replacing the one it runs in kills the
     * run halfway. Containers sharing this container's storage count as "self".
     *
     * @param array<string, mixed> $inspect the candidate container
     */
    private function sharesToolStorage(array $inspect): bool
    {
        $own = $this->ownMounts();
        if ($own === []) {
            return false;
        }

        return array_intersect(self::mountKeys($inspect), $own) !== [];
    }

    /**
     * @return string[]
     */
    private function ownMounts(): array
    {
        if ($this->ownMounts === null) {
            $this->ownMounts = [];
            $hostname = (string) gethostname();
            if ($hostname !== '') {
                try {
                    $this->ownMounts = self::mountKeys($this->docker->inspectContainer($hostname));
                } catch (\Throwable) {
                    // not running in a container (or no access to ourselves): nothing to compare with
                }
            }
        }

        return $this->ownMounts;
    }

    /**
     * @param array<string, mixed> $inspect
     * @return string[]
     */
    private static function mountKeys(array $inspect): array
    {
        $keys = [];
        foreach ($inspect['Mounts'] ?? [] as $mount) {
            $destination = (string) ($mount['Destination'] ?? '');
            $source = (string) ($mount['Source'] ?? '');
            if (str_ends_with($destination, '.sock') || str_ends_with($source, '.sock')) {
                continue; // the Docker socket is mounted into many unrelated containers
            }
            $keys[] = ($mount['Type'] ?? '') === 'volume' ? 'volume:' . ($mount['Name'] ?? '') : 'bind:' . $source;
        }

        return $keys;
    }

    /**
     * Asks the registry what the container's image tag currently points to
     * and compares that with what the container is actually running. Nothing
     * is downloaded - a HEAD request per container, so this is also what
     * makes the `monitor` policy a genuine "look, don't touch" and doesn't
     * burn Docker Hub's anonymous pull rate limit the way pull-then-compare
     * does.
     *
     * @throws UpdateException if the registry can't be queried
     */
    public function check(string $containerName): UpdateCheckResult
    {
        $result = $this->checkSameTag($containerName);
        if ($this->versions === null || $result->status === UpdateStatus::NotCheckable && $result->detail === 'lokales Image ohne Registry-Bezug') {
            return $result;
        }

        try {
            $imageInfo = $this->docker->inspectImage($result->oldImageId);
        } catch (DockerClientException) {
            return $result;
        }

        $label = $imageInfo['Config']['Labels']['org.opencontainers.image.version'] ?? null;
        if (is_string($label) && VersionTag::isOsBaseVersion($label, ImageReference::parse($result->image)->repository)) {
            $label = null; // the version of the base operating system, not of the application
        }

        return $result->withVersion($this->versions->find($result->image, $imageInfo), is_string($label) && $label !== '' ? $label : null);
    }

    private function checkSameTag(string $containerName): UpdateCheckResult
    {
        $inspect = $this->docker->inspectContainer($containerName);
        $image = $inspect['Config']['Image'];
        $imageId = $inspect['Image'];
        $composeProject = $inspect['Config']['Labels']['com.docker.compose.project'] ?? null;

        // Docker sets a container's hostname to its short ID unless told
        // otherwise, so a process can recognise the container it runs in.
        $hostname = (string) gethostname();
        $isSelf = ($hostname !== '' && str_starts_with((string) $inspect['Id'], $hostname)) || $this->sharesToolStorage($inspect);

        $imageInfo = null;
        if (ImageReference::isImageId($image)) {
            // The original tag is gone; see whether the image itself still knows a registry name.
            $imageInfo = $this->docker->inspectImage($imageId);
            // A container this tool pinned to an exact image ID (rollback) remembers its original reference in a label.
            $recovered = $inspect['Config']['Labels'][ContainerConfigTranslator::ORIGINAL_IMAGE_LABEL]
                ?? $inspect['Config']['Labels'][ContainerConfigTranslator::EARLIER_ORIGINAL_IMAGE_LABEL]
                ?? $imageInfo['RepoTags'][0]
                ?? $imageInfo['RepoDigests'][0]
                ?? null;
            if ($recovered === null) {
                return new UpdateCheckResult($containerName, $image, $imageId, UpdateStatus::NotCheckable, detail: 'lokales Image ohne Registry-Bezug', composeProject: $composeProject, isSelf: $isSelf);
            }
            $image = $recovered;
        }

        $ref = ImageReference::parse($image);
        if ($ref->isDigestPinned()) {
            return new UpdateCheckResult($containerName, $image, $imageId, UpdateStatus::Pinned, detail: 'per Digest gepinnt', composeProject: $composeProject, isSelf: $isSelf);
        }

        $imageInfo ??= $this->docker->inspectImage($imageId);
        $local = $this->localDigests($imageInfo);
        if ($local === []) {
            // The image this container runs carries no registry digest. The
            // usual reason: a later pull (this tool's pull-only policy, or
            // anyone's `docker pull`) moved the tag to a newer image and the
            // old one went untagged. If the tag now points at a different
            // local image, the container is behind it - which must not
            // silently turn into "can't check" and hide the pending update.
            try {
                $tagged = $this->docker->inspectImage($image);
            } catch (DockerClientException) {
                $tagged = null;
            }
            if ($tagged !== null && ($tagged['Id'] ?? null) !== $imageId) {
                return new UpdateCheckResult($containerName, $image, $imageId, UpdateStatus::UpdateAvailable, detail: 'das Image-Tag zeigt lokal bereits auf einen neueren Stand, der Container läuft noch auf dem alten', composeProject: $composeProject, isSelf: $isSelf);
            }

            return new UpdateCheckResult($containerName, $image, $imageId, UpdateStatus::NotCheckable, detail: 'keine Digest-Information zum laufenden Image', composeProject: $composeProject, isSelf: $isSelf);
        }

        try {
            $top = $this->registry->topDigest($ref);
            if (in_array($top, $local, true)) {
                return new UpdateCheckResult($containerName, $image, $imageId, UpdateStatus::UpToDate, $top, composeProject: $composeProject, isSelf: $isSelf);
            }

            // The tag may point at a multi-arch index while the local image
            // remembers the platform manifest it actually pulled.
            if (in_array($this->registry->platformDigest($ref, $this->platform()), $local, true)) {
                return new UpdateCheckResult($containerName, $image, $imageId, UpdateStatus::UpToDate, $top, composeProject: $composeProject, isSelf: $isSelf);
            }
        } catch (RegistryException $e) {
            // The registry doesn't know the image (or wants a login): typical
            // for locally built or private images. Not an error worth a red
            // row - there is simply nothing to compare against.
            if (in_array($e->httpStatus, [401, 403, 404], true)) {
                return new UpdateCheckResult($containerName, $image, $imageId, UpdateStatus::NotCheckable, detail: 'Registry kennt das Image nicht oder verlangt Login (lokal gebaut/privat?)', composeProject: $composeProject, isSelf: $isSelf);
            }

            throw new UpdateException("Registry-Abfrage für {$image} fehlgeschlagen: {$e->getMessage()}", previous: $e);
        }

        return new UpdateCheckResult($containerName, $image, $imageId, UpdateStatus::UpdateAvailable, $top, composeProject: $composeProject, isSelf: $isSelf);
    }

    /**
     * @param array<string, mixed> $imageInfo
     * @return string[]
     */
    private function localDigests(array $imageInfo): array
    {
        $digests = [];
        foreach ($imageInfo['RepoDigests'] ?? [] as $repoDigest) {
            $at = strrpos($repoDigest, '@');
            if ($at !== false) {
                $digests[] = substr($repoDigest, $at + 1);
            }
        }
        if (isset($imageInfo['Descriptor']['digest'])) {
            $digests[] = $imageInfo['Descriptor']['digest'];
        }

        return $digests;
    }

    private function platform(): string
    {
        if ($this->platform === null) {
            $version = $this->docker->version();
            $this->platform = ($version['Os'] ?? 'linux') . '/' . ($version['Arch'] ?? 'amd64');
        }

        return $this->platform;
    }
}
