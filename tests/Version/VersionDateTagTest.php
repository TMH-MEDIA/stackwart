<?php

declare(strict_types=1);

namespace App\Tests\Version;

use App\Version\VersionFinder;
use App\Version\VersionTag;
use PHPUnit\Framework\TestCase;

/**
 * A build date used as a tag ("20260805") must not be read as a version -
 * it showed up as the "major version" 3 -> 20260805.
 */
final class VersionDateTagTest extends TestCase
{
    public function testBuildDatesAreNotVersions(): void
    {
        foreach (['20260805', 'v20260805', '20260805.1', '20260805-slim', '10000000'] as $tag) {
            self::assertNull(VersionTag::parse($tag), $tag);
        }
    }

    public function testRealVersionsStillParse(): void
    {
        foreach (['3', '2.37.11', 'v0.11.4', '3.11-slim', '9999999', '2026.8.5'] as $tag) {
            self::assertNotNull(VersionTag::parse($tag), $tag);
        }
    }

    public function testADateTagIsNeverOfferedAsANewerMajorOfAShortVersion(): void
    {
        $result = VersionFinder::choose(VersionTag::parse('3'), ['3', '4', '20260805', '20250101', 'latest']);

        self::assertSame('4', $result['major'] ?? null, 'only real versions count');
        self::assertNull($result['newer']);
    }

    public function testImagesWhoseOnlyOtherTagsAreDatesHaveNothingNewer(): void
    {
        $result = VersionFinder::choose(VersionTag::parse('3'), ['20260805', '20260101']);

        self::assertNull($result['newer']);
        self::assertNull($result['major'] ?? null);
    }
}
