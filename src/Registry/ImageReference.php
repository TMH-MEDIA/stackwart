<?php

declare(strict_types=1);

namespace App\Registry;

final class ImageReference
{
    public function __construct(
        public readonly string $registry,
        public readonly string $apiHost,
        public readonly string $repository,
        public readonly ?string $tag,
        public readonly ?string $digest,
    ) {
    }

    /**
     * True for a bare image ID (as Docker shows a container's image once the
     * original tag was removed), which carries no registry information.
     */
    public static function isImageId(string $ref): bool
    {
        return preg_match('/^(sha256:)?[0-9a-f]{12,64}$/', $ref) === 1;
    }

    public static function parse(string $ref): self
    {
        $ref = trim($ref);
        $digest = null;
        if (str_contains($ref, '@')) {
            [$ref, $digest] = explode('@', $ref, 2);
        }

        $tag = null;
        $lastSlash = strrpos($ref, '/');
        $lastColon = strrpos($ref, ':');
        if ($lastColon !== false && ($lastSlash === false || $lastColon > $lastSlash)) {
            $tag = substr($ref, $lastColon + 1);
            $ref = substr($ref, 0, $lastColon);
        }

        $parts = explode('/', $ref);
        $first = $parts[0];
        if (count($parts) > 1 && (str_contains($first, '.') || str_contains($first, ':') || $first === 'localhost')) {
            $registry = array_shift($parts);
        } else {
            $registry = 'docker.io';
        }
        $repository = implode('/', $parts);

        $apiHost = $registry;
        if ($registry === 'docker.io' || $registry === 'index.docker.io') {
            $registry = 'docker.io';
            $apiHost = 'registry-1.docker.io';
            if (!str_contains($repository, '/')) {
                $repository = 'library/' . $repository;
            }
        }

        if ($tag === null && $digest === null) {
            $tag = 'latest';
        }

        return new self($registry, $apiHost, $repository, $tag, $digest);
    }

    /**
     * What to ask the registry for: a digest always wins over a tag.
     */
    public function manifestReference(): string
    {
        return $this->digest ?? $this->tag ?? 'latest';
    }

    public function isDigestPinned(): bool
    {
        return $this->digest !== null;
    }

    /**
     * Fully-qualified name Docker will resolve (and display) for this image.
     */
    public function canonicalName(): string
    {
        $name = $this->registry . '/' . $this->repository;

        return $this->tag !== null ? $name . ':' . $this->tag : $name . '@' . $this->digest;
    }
}
