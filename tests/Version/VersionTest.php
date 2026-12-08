<?php

declare(strict_types=1);

namespace App\Tests\Version;

use App\Version\VersionFinder;
use App\Version\VersionTag;
use PHPUnit\Framework\TestCase;

final class VersionTest extends TestCase
{
    private const N8N_TAGS = ['latest', 'next', '2.37.10', '2.37.11', '2.37.14', '2.44.6', '2.44.6-rc.1', '2.44', '2', '1.99.0', '3.0.1', '2.45.0-beta', 'nightly'];

    public function testParsesVersionTagsAndRejectsOthers(): void
    {
        self::assertSame([2, 37, 11], VersionTag::parse('2.37.11')->numbers);
        self::assertSame('v', VersionTag::parse('v0.11.4')->prefix);
        self::assertSame('-slim', VersionTag::parse('3.11-slim')->suffix);
        self::assertSame('0.11.4', VersionTag::parse('v0.11.4')->dotted());

        foreach (['latest', 'main', 'stable', '2025-', 'sha256:abc', '2.x'] as $notAVersion) {
            self::assertNull(VersionTag::parse($notAVersion), $notAVersion);
        }
    }

    public function testNewerPatchAndMinorWithinTheSameMajorAreApplicableAndTheNewestWins(): void
    {
        $result = VersionFinder::choose(VersionTag::parse('2.37.11'), self::N8N_TAGS);

        self::assertSame('2.44.6', $result['newer']);
        self::assertSame('minor', $result['kind']);
        self::assertSame('3.0.1', $result['major'], 'a new major is reported, never offered for applying');
    }

    public function testPrereleasesNightliesAndOtherShapesAreIgnored(): void
    {
        $result = VersionFinder::choose(VersionTag::parse('2.44.6'), ['2.44.6-rc.1', '2.45.0-beta', 'nightly', '2.44', '2', 'latest']);

        self::assertNull($result['newer']);
        self::assertNull($result['major']);
    }

    public function testPatchKindWhenOnlyTheLastNumberMoves(): void
    {
        $result = VersionFinder::choose(VersionTag::parse('2.37.11'), ['2.37.12', '2.37.14', '2.36.0']);

        self::assertSame('2.37.14', $result['newer']);
        self::assertSame('patch', $result['kind']);
    }

    public function testSuffixAndPrefixMustMatchSoAlpineIsNotOfferedForSlim(): void
    {
        $result = VersionFinder::choose(VersionTag::parse('v1.62.1-noble'), ['v1.63.0-noble', 'v1.64.0-jammy', '1.65.0-noble', 'v1.63.0']);

        self::assertSame('v1.63.0-noble', $result['newer']);
    }

    public function testShortVersionsAreAlwaysTreatedAsMajorChanges(): void
    {
        // python 3.11 -> 3.12 and ntfy v2 -> v3 can break things: never offered, only reported
        $python = VersionFinder::choose(VersionTag::parse('3.11-slim'), ['3.11-slim', '3.12-slim', '3.14-slim']);
        self::assertNull($python['newer']);
        self::assertSame('3.14-slim', $python['major']);

        $ntfy = VersionFinder::choose(VersionTag::parse('v2'), ['v1', 'v2', 'v3']);
        self::assertNull($ntfy['newer']);
        self::assertSame('v3', $ntfy['major']);
    }

    public function testNumbersCompareNumericallyNotAsText(): void
    {
        $result = VersionFinder::choose(VersionTag::parse('2.9.0'), ['2.10.0', '2.9.5']);

        self::assertSame('2.10.0', $result['newer']);
    }

    public function testGithubRepositoryIsReadFromTheImageSourceLabel(): void
    {
        self::assertSame('example/app-b', VersionFinder::githubRepoOf('https://github.com/example/app-b'));
        self::assertSame('a/b', VersionFinder::githubRepoOf('https://github.com/a/b.git'));
        self::assertSame('a/b', VersionFinder::githubRepoOf('https://github.com/a/b/'));
        self::assertNull(VersionFinder::githubRepoOf('https://gitlab.com/a/b'));
        self::assertNull(VersionFinder::githubRepoOf(''));
    }

    public function testReleaseTagClassifiesAgainstTheCurrentVersionLikeATagList(): void
    {
        // the GitHub-release path feeds the one release tag through the same rules
        $current = VersionTag::parse('v0.11.4');

        self::assertSame(['newer' => 'v0.12.4', 'kind' => 'minor', 'major' => null], VersionFinder::choose($current, ['v0.12.4']));
        self::assertSame(['newer' => null, 'kind' => null, 'major' => 'v1.0.0'], VersionFinder::choose($current, ['v1.0.0']));
        self::assertSame(['newer' => null, 'kind' => null, 'major' => null], VersionFinder::choose($current, ['v0.11.4']));
    }

    public function testRepositoryOfStripsTagAndDigestButKeepsRegistryPorts(): void
    {
        self::assertSame('n8nio/n8n', VersionFinder::repositoryOf('n8nio/n8n:2.37.11'));
        self::assertSame('ghcr.io/example/app-b', VersionFinder::repositoryOf('ghcr.io/example/app-b@sha256:abc'));
        self::assertSame('ghcr.io/x/y', VersionFinder::repositoryOf('ghcr.io/x/y:v1@sha256:abc'));
        self::assertSame('localhost:5000/app', VersionFinder::repositoryOf('localhost:5000/app:1.2.3'));
        self::assertSame('localhost:5000/app', VersionFinder::repositoryOf('localhost:5000/app'));
    }
}
