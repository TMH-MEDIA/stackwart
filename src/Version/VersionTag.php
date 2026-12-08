<?php

declare(strict_types=1);

namespace App\Version;

/**
 * An image tag that is a version number: "2.37.11", "v0.11.4", "3.11-slim",
 * "v1.62.1-noble". Two tags can only be compared when they have the same
 * "shape" (prefix, number of parts, suffix) - "3.12-slim" is a newer
 * "3.11-slim", but "3.12-alpine" is not.
 */
final class VersionTag
{
    /** a first number this large is a date or build stamp (20260805), never a version */
    private const FIRST_NUMBER_LIMIT = 10_000_000;

    /**
     * @param int[] $numbers
     */
    private function __construct(
        public readonly string $raw,
        public readonly string $prefix,
        public readonly array $numbers,
        public readonly string $suffix,
    ) {
    }

    /**
     * Null for tags that are not versions (latest, main, stable, dated snapshots with words, plain build
     * dates like 20260805...).
     */
    public static function parse(string $tag): ?self
    {
        if (preg_match('/^(v?)(\d+(?:\.\d+){0,3})(-[A-Za-z][A-Za-z0-9._-]*)?$/', $tag, $m) !== 1) {
            return null;
        }

        $numbers = array_map('intval', explode('.', $m[2]));
        if ($numbers[0] >= self::FIRST_NUMBER_LIMIT) {
            return null; // 20260805: a build date, not a version
        }

        return new self($tag, $m[1], $numbers, $m[3] ?? '');
    }

    /**
     * A label like "24.04" is often the version of the operating system the image is built on (the
     * "org.opencontainers.image.version" label is inherited from the Ubuntu base image), not of the
     * application. Conservative: only the Ubuntu scheme (YY.04 / YY.10, from 2018 on) is recognised, and never
     * for the operating system's own images.
     */
    public static function isOsBaseVersion(string $label, ?string $repository = null): bool
    {
        if ($repository !== null && preg_match('#(^|/)(ubuntu|debian|alpine|centos|fedora|rockylinux|almalinux)$#', $repository) === 1) {
            return false;
        }

        return preg_match('/^(\d{2})\.(04|10)$/', $label, $m) === 1 && (int) $m[1] >= 18;
    }

    public function sameShapeAs(self $other): bool
    {
        return $this->prefix === $other->prefix
            && count($this->numbers) === count($other->numbers)
            && $this->suffix === $other->suffix;
    }

    public function compareTo(self $other): int
    {
        return $this->numbers <=> $other->numbers;
    }

    /**
     * How many leading numbers make up the "major" part. Three or four part
     * versions (2.37.11) are semantic: only the first number is the major.
     * Shorter ones (v2, 3.11-slim, 16.2) have no reliable meaning for the
     * second number - python 3.11 -> 3.12 is a breaking change - so every
     * number counts and any change is treated as a major one.
     */
    public function majorLength(): int
    {
        return count($this->numbers) >= 3 ? 1 : count($this->numbers);
    }

    public function sameMajorAs(self $other): bool
    {
        $length = $this->majorLength();

        return array_slice($this->numbers, 0, $length) === array_slice($other->numbers, 0, $length);
    }

    /**
     * Same version, no prefix/suffix: "v0.11.4" and "0.11.4" are the same.
     *
     * @return string like "0.11.4"
     */
    public function dotted(): string
    {
        return implode('.', $this->numbers);
    }
}
