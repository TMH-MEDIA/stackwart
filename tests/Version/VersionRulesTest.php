<?php

declare(strict_types=1);

namespace App\Tests\Version;

use App\Version\VersionFinder;
use App\Version\VersionRules;
use App\Version\VersionTag;
use PHPUnit\Framework\TestCase;

final class VersionRulesTest extends TestCase
{
    private const NOW = 2_000_000_000;
    private const DAY = 86400;

    public function testWithoutWaitingPeriodsTheNewestVersionOfTheMajorLineIsOfferedAndNoDateIsLookedUp(): void
    {
        $lookups = 0;
        $result = VersionFinder::chooseWithRules(
            VersionTag::parse('2.37.11'),
            ['2.37.12', '2.44.6', '2.45.3'],
            new VersionRules(0, 0, 28),
            function (string $tag) use (&$lookups): ?int {
                $lookups++;

                return self::NOW;
            },
            self::NOW,
        );

        self::assertSame('2.45.3', $result['newer']);
        self::assertNull($result['waitingTag']);
        self::assertSame(0, $lookups, 'a waiting period of 0 days needs no date - and no request');
    }

    public function testAVersionThatIsTooNewWaitsAndTheNewestOldEnoughOneIsOfferedInstead(): void
    {
        $created = [
            '2.45.3' => self::NOW - 2 * self::DAY,  // too new for 7 days
            '2.45.2' => self::NOW - 10 * self::DAY, // old enough
            '2.44.6' => self::NOW - 30 * self::DAY,
        ];

        $result = VersionFinder::chooseWithRules(
            VersionTag::parse('2.37.11'),
            ['2.44.6', '2.45.2', '2.45.3'],
            new VersionRules(0, 7, 28),
            static fn (string $tag): ?int => $created[$tag] ?? null,
            self::NOW,
        );

        self::assertSame('2.45.2', $result['newer']);
        self::assertSame('minor', $result['kind']);
        self::assertSame('2.45.3', $result['waitingTag']);
        self::assertSame($created['2.45.3'] + 7 * self::DAY, $result['waitingUntil']);
    }

    public function testNothingIsOfferedWhileEveryNewerVersionIsStillWaiting(): void
    {
        $result = VersionFinder::chooseWithRules(
            VersionTag::parse('2.37.11'),
            ['2.37.12'],
            new VersionRules(3, 7, 28),
            static fn (string $tag): ?int => self::NOW - self::DAY,
            self::NOW,
        );

        self::assertNull($result['newer']);
        self::assertSame('2.37.12', $result['waitingTag']);
        self::assertSame(self::NOW + 2 * self::DAY, $result['waitingUntil']);
    }

    public function testAnUnknownAgeCountsAsTooNewNeverAsOldEnough(): void
    {
        $result = VersionFinder::chooseWithRules(
            VersionTag::parse('2.37.11'),
            ['2.37.12'],
            new VersionRules(3, 7, 28),
            static fn (string $tag): ?int => null,
            self::NOW,
        );

        self::assertNull($result['newer'], 'a late update is better than an untested one');
        self::assertSame('2.37.12', $result['waitingTag']);
        self::assertNull($result['waitingUntil']);
    }

    public function testMajorVersionReportsWhenItBecomesFree(): void
    {
        $result = VersionFinder::chooseWithRules(
            VersionTag::parse('2.37.11'),
            ['3.0.0'],
            new VersionRules(0, 0, 28),
            static fn (string $tag): ?int => self::NOW - 10 * self::DAY,
            self::NOW,
        );

        self::assertNull($result['newer']);
        self::assertSame('3.0.0', $result['major']);
        self::assertSame(self::NOW - 10 * self::DAY, $result['majorPublished']);
        self::assertSame(self::NOW - 10 * self::DAY + 28 * self::DAY, $result['majorEligibleAt']);
    }

    public function testRulesPickTheDaysByKind(): void
    {
        $rules = new VersionRules(1, 2, 3);

        self::assertSame(1, $rules->waitDays('patch'));
        self::assertSame(2, $rules->waitDays('minor'));
        self::assertSame(3, $rules->waitDays('major'));
        self::assertSame(0, $rules->waitDays(null));
        self::assertSame([0, 0, 28], [(new VersionRules())->patchDays, (new VersionRules())->minorDays, (new VersionRules())->majorDays], 'defaults: updates at once, majors after 28 days (the old tool\'s rule)');
    }
}
