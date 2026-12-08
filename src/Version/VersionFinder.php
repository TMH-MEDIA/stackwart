<?php

declare(strict_types=1);

namespace App\Version;

use App\Registry\ImageReference;
use App\Registry\RegistryClient;
use App\Registry\RegistryException;

/**
 * Finds newer VERSIONS of an image in its registry. The digest check only
 * notices when the same tag is re-pushed; an image pinned to "2.37.11" or to
 * a digest never changes that way, yet "2.44.6" may well exist.
 */
final class VersionFinder
{
    /** how many of the newest candidates are looked at to find one that has waited long enough */
    private const MAX_CANDIDATES = 8;

    /** @var array<string, array{tags: string[], complete: bool}> tag lists of this process, keyed by "host|repository" */
    private array $tagCache = [];

    /** @var array<string, ?string> latest GitHub release tags of this process */
    private array $releaseCache = [];

    /** @var array<string, ?int> build times of this process, keyed by "repository:tag" */
    private array $createdCache = [];

    /**
     * @param (\Closure(string): ?string)|null $latestRelease "owner/repo" -> tag of its latest GitHub release (injectable for tests)
     * @param (\Closure(): VersionRules)|null $rules the waiting periods in force right now
     * @param (\Closure(): string)|null $platform "linux/amd64" - which build to read the date from
     * @param (\Closure(): int)|null $now current time (tests)
     */
    public function __construct(
        private readonly RegistryClient $registry,
        private readonly ?\Closure $latestRelease = null,
        private readonly ?\Closure $rules = null,
        private readonly ?\Closure $platform = null,
        private readonly ?\Closure $now = null,
    ) {
    }

    /**
     * @param string $image the image reference in use ("n8nio/n8n:2.37.11" or "ghcr.io/x/y@sha256:...")
     * @param array<string, mixed> $imageInfo `docker inspect` of that image (its labels give the version of digest-pinned images)
     */
    public function find(string $image, array $imageInfo): ?VersionUpdate
    {
        $ref = ImageReference::parse($image);

        try {
            $list = $this->tags($ref);
        } catch (RegistryException|\JsonException) {
            return null; // not listable (private, rate limited, offline): nothing to say, the digest check still ran
        }

        if (!$list['complete']) {
            // Too many tags to read them all (ghcr.io lists every build): the
            // project's own latest release says what is newest instead.
            $viaRelease = $this->viaGithubRelease($ref, $image, $imageInfo);
            if ($viaRelease !== null) {
                return $viaRelease->hasAnything() ? $viaRelease : null;
            }
        }

        $current = $this->currentTag($ref, $imageInfo, $list['tags']);
        if ($current === null) {
            return null;
        }

        $update = $this->update($current, $list['tags'], $image);

        return $update->hasAnything() ? $update : null;
    }

    /**
     * @param string[] $tags
     */
    private function update(VersionTag $current, array $tags, string $image): VersionUpdate
    {
        $c = self::chooseWithRules(
            $current,
            $tags,
            $this->rules !== null ? ($this->rules)() : new VersionRules(),
            fn (string $tag): ?int => $this->created($image, $tag),
            $this->now !== null ? ($this->now)() : time(),
        );

        return new VersionUpdate(
            $current->raw,
            $c['newer'],
            $c['kind'],
            $c['major'],
            self::repositoryOf($image),
            $c['waitingTag'],
            $c['waitingUntil'],
            $c['majorPublished'],
            $c['majorEligibleAt'],
        );
    }

    /**
     * @param string[] $tags
     * @return array{newer: ?string, kind: ?string, major: ?string}
     */
    public static function choose(VersionTag $current, array $tags): array
    {
        $newer = null;
        $major = null;

        foreach ($tags as $tag) {
            $candidate = VersionTag::parse($tag);
            if ($candidate === null || !$candidate->sameShapeAs($current) || $candidate->compareTo($current) <= 0) {
                continue;
            }

            if ($candidate->sameMajorAs($current)) {
                if ($newer === null || $candidate->compareTo($newer) > 0) {
                    $newer = $candidate;
                }
            } elseif ($major === null || $candidate->compareTo($major) > 0) {
                $major = $candidate;
            }
        }

        return ['newer' => $newer?->raw, 'kind' => self::kindOf($current, $newer), 'major' => $major?->raw];
    }

    /**
     * Like choose(), but a version only counts as available once it has been
     * out for the waiting period of its kind (patch / minor / major). The
     * newest version of the same major line that has waited long enough is
     * offered; a newer one still waiting is reported with the day it comes free.
     *
     * @param string[] $tags
     * @param \Closure(string): ?int $createdOf build time (unix) of a tag, null if unknown
     * @return array{newer: ?string, kind: ?string, major: ?string, waitingTag: ?string, waitingUntil: ?int, majorPublished: ?int, majorEligibleAt: ?int}
     */
    public static function chooseWithRules(VersionTag $current, array $tags, VersionRules $rules, \Closure $createdOf, int $now): array
    {
        $sameMajor = [];
        $major = null;

        foreach ($tags as $tag) {
            $candidate = VersionTag::parse($tag);
            if ($candidate === null || !$candidate->sameShapeAs($current) || $candidate->compareTo($current) <= 0) {
                continue;
            }

            if ($candidate->sameMajorAs($current)) {
                $sameMajor[] = $candidate;
            } elseif ($major === null || $candidate->compareTo($major) > 0) {
                $major = $candidate;
            }
        }

        usort($sameMajor, static fn (VersionTag $a, VersionTag $b) => $b->compareTo($a));

        $newer = null;
        $kind = null;
        $waitingTag = null;
        $waitingUntil = null;
        foreach (array_slice($sameMajor, 0, self::MAX_CANDIDATES) as $candidate) {
            $candidateKind = self::kindOf($current, $candidate);
            $days = $rules->waitDays($candidateKind);

            if ($days > 0) {
                $created = $createdOf($candidate->raw);
                // a date nobody can tell is treated as "too new": better a late update than an untested one
                if ($created === null || $now - $created < $days * 86400) {
                    if ($waitingTag === null) {
                        $waitingTag = $candidate->raw;
                        $waitingUntil = $created !== null ? $created + $days * 86400 : null;
                    }
                    continue;
                }
            }

            $newer = $candidate;
            $kind = $candidateKind;
            break;
        }

        $majorPublished = null;
        $majorEligibleAt = null;
        if ($major !== null) {
            $majorPublished = $createdOf($major->raw);
            $majorEligibleAt = $majorPublished !== null ? $majorPublished + $rules->waitDays('major') * 86400 : null;
        }

        return [
            'newer' => $newer?->raw,
            'kind' => $kind,
            'major' => $major?->raw,
            'waitingTag' => $waitingTag,
            'waitingUntil' => $waitingUntil,
            'majorPublished' => $majorPublished,
            'majorEligibleAt' => $majorEligibleAt,
        ];
    }

    private static function kindOf(VersionTag $current, ?VersionTag $newer): ?string
    {
        if ($newer === null) {
            return null;
        }

        return array_slice($newer->numbers, 0, 2) === array_slice($current->numbers, 0, 2) ? VersionUpdate::PATCH : VersionUpdate::MINOR;
    }

    /**
     * "n8nio/n8n:2.37.11" -> "n8nio/n8n", "ghcr.io/x/y@sha256:..." -> "ghcr.io/x/y"
     */
    public static function repositoryOf(string $image): string
    {
        $image = explode('@', $image, 2)[0];
        $slash = strrpos($image, '/');
        $colon = strrpos($image, ':');
        if ($colon !== false && ($slash === false || $colon > $slash)) {
            $image = substr($image, 0, $colon);
        }

        return $image;
    }

    /**
     * "https://github.com/example/app-b" -> "example/app-b"
     */
    public static function githubRepoOf(string $sourceUrl): ?string
    {
        return preg_match('#^https://github\.com/([^/\s]+/[^/\s]+?)(?:\.git)?/?$#', trim($sourceUrl), $m) === 1 ? $m[1] : null;
    }

    /**
     * The version in use as a tag of this repository. Taken from the tag the
     * container was started with; for an image pinned by digest (or running a
     * floating tag like "latest") from the image's own version label, matched
     * against the tags that really exist (some repositories write "v0.11.4",
     * others "0.11.4").
     *
     * @param array<string, mixed> $imageInfo
     * @param string[] $tags
     */
    private function currentTag(ImageReference $ref, array $imageInfo, array $tags): ?VersionTag
    {
        if ($ref->tag !== null && !$ref->isDigestPinned()) {
            $fromTag = VersionTag::parse($ref->tag);
            if ($fromTag !== null) {
                return $fromTag;
            }
            // a floating tag (latest, main, stable): what version is inside?
            // Only the image's own label can tell - see below.
        }

        $fromLabel = $this->labelVersion($imageInfo, $ref->repository);
        if ($fromLabel === null) {
            return null;
        }

        foreach ([$fromLabel->raw, 'v' . ltrim($fromLabel->raw, 'v'), ltrim($fromLabel->raw, 'v')] as $candidate) {
            if (in_array($candidate, $tags, true)) {
                return VersionTag::parse($candidate);
            }
        }

        return null; // the label names a version no tag matches: don't guess
    }

    /**
     * @param array<string, mixed> $imageInfo
     */
    private function labelVersion(array $imageInfo, string $repository): ?VersionTag
    {
        $label = $imageInfo['Config']['Labels']['org.opencontainers.image.version'] ?? null;
        if (!is_string($label) || VersionTag::isOsBaseVersion($label, $repository)) {
            return null; // the label of an image built on Ubuntu often names Ubuntu's version, not the application's
        }

        return VersionTag::parse($label);
    }

    /**
     * @param array<string, mixed> $imageInfo
     */
    private function viaGithubRelease(ImageReference $ref, string $image, array $imageInfo): ?VersionUpdate
    {
        $repo = self::githubRepoOf((string) ($imageInfo['Config']['Labels']['org.opencontainers.image.source'] ?? ''));
        $label = $this->labelVersion($imageInfo, $ref->repository);
        if ($repo === null || $label === null) {
            return null;
        }

        $releaseTag = $this->releaseTag($repo);
        $release = $releaseTag !== null ? VersionTag::parse($releaseTag) : null;
        if ($release === null) {
            return null;
        }

        // the registry tag looks like the release tag ("v0.12.4"), the label has no prefix ("0.11.4")
        $current = VersionTag::parse($release->prefix . $label->dotted() . $release->suffix);
        if ($current === null) {
            return null;
        }

        $update = $this->update($current, [$release->raw], $image);
        $target = $update->newer ?? $update->newerMajor ?? $update->waitingTag;
        if ($target !== null && !$this->tagExists($image, $target)) {
            return null; // released on GitHub, but no image was published for it (yet)
        }

        return $update;
    }

    private function tagExists(string $image, string $tag): bool
    {
        try {
            $this->registry->topDigest(ImageReference::parse(self::repositoryOf($image) . ':' . $tag));

            return true;
        } catch (RegistryException) {
            return false;
        }
    }

    private function created(string $image, string $tag): ?int
    {
        $reference = self::repositoryOf($image) . ':' . $tag;
        if (!array_key_exists($reference, $this->createdCache)) {
            try {
                $platform = $this->platform !== null ? ($this->platform)() : 'linux/amd64';
                $this->createdCache[$reference] = $this->registry->imageCreated(ImageReference::parse($reference), $platform);
            } catch (RegistryException|\JsonException|\RuntimeException) {
                $this->createdCache[$reference] = null;
            }
        }

        return $this->createdCache[$reference];
    }

    private function releaseTag(string $repo): ?string
    {
        if (!array_key_exists($repo, $this->releaseCache)) {
            $this->releaseCache[$repo] = $this->latestRelease !== null ? ($this->latestRelease)($repo) : self::fetchLatestRelease($repo);
        }

        return $this->releaseCache[$repo];
    }

    private static function fetchLatestRelease(string $repo): ?string
    {
        $ch = curl_init("https://api.github.com/repos/{$repo}/releases/latest");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Accept: application/vnd.github+json', 'User-Agent: stackwart'],
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($body === false || $status !== 200) {
            return null;
        }
        $data = json_decode($body, true);

        return is_array($data) && isset($data['tag_name']) && is_string($data['tag_name']) ? $data['tag_name'] : null;
    }

    /**
     * @return array{tags: string[], complete: bool}
     */
    private function tags(ImageReference $ref): array
    {
        $key = $ref->apiHost . '|' . $ref->repository;

        return $this->tagCache[$key] ??= $this->registry->listTags($ref);
    }
}
