<?php

declare(strict_types=1);

namespace App\Status;

use App\Registry\ImageReference;
use App\Version\VersionTag;

/**
 * The version of a service as a person wants to read it: "2.46.0" - no
 * registry, no digest.
 */
final class DisplayVersion
{
    /**
     * @param string|null $fileVersion the version the compose setup's files name for this service (from the compose plan), if known;
     *        used when the image itself does not say
     */
    public static function of(ContainerStatus $status, ?string $fileVersion = null): string
    {
        $isId = ImageReference::isImageId($status->image);
        $reference = $isId ? null : ImageReference::parse($status->image);
        $repository = $reference?->repository;

        if ($status->version !== null && !VersionTag::isOsBaseVersion($status->version->current, $repository)) {
            return self::pretty($status->version->current);
        }

        // a service on a fixed digest has no tag to read - the image's own label says which version it is,
        // unless that label is the version of the operating system the image is built on ("24.04")
        if ($status->runningVersion !== null
            && !VersionTag::isOsBaseVersion($status->runningVersion, $repository)
            && ($isId || $reference->isDigestPinned())) {
            return self::pretty($status->runningVersion);
        }

        if ($reference?->tag !== null) {
            return self::pretty($reference->tag);
        }

        return $fileVersion !== null && $fileVersion !== '' ? self::pretty($fileVersion) : '-';
    }

    private static function pretty(string $tag): string
    {
        // "v0.11.4" and "0.11.4" are the same version; "3.11-slim" keeps its suffix, it says something
        return VersionTag::parse($tag) !== null && str_starts_with($tag, 'v') ? substr($tag, 1) : $tag;
    }
}
