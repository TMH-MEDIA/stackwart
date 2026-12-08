<?php

declare(strict_types=1);

namespace App\Tests\Dashboard;

use App\Dashboard\ConfigLocation;
use PHPUnit\Framework\TestCase;

final class ConfigLocationTest extends TestCase
{
    public function testABindMountShowsTheFolderOnTheHost(): void
    {
        $mounts = [
            ['Type' => 'bind', 'Source' => '/host/stack/config', 'Destination' => '/config'],
            ['Type' => 'volume', 'Name' => 'stackwart-data', 'Destination' => '/data'],
        ];

        $hint = ConfigLocation::hostHint($mounts, '/config/config.yaml');

        self::assertNotNull($hint);
        self::assertStringContainsString('/host/stack/config', $hint);
    }

    public function testANamedVolumeIsNamedAsSuchWithAHintToUseAFolder(): void
    {
        $mounts = [['Type' => 'volume', 'Name' => 'stackwart-config', 'Destination' => '/config']];

        $hint = ConfigLocation::hostHint($mounts, '/config/secrets.env');

        self::assertStringContainsString('Docker-Volume "stackwart-config"', (string) $hint);
        self::assertStringContainsString('Ordner', (string) $hint);
    }

    public function testTheMostSpecificMountWins(): void
    {
        $mounts = [
            ['Type' => 'bind', 'Source' => '/outer', 'Destination' => '/config'],
            ['Type' => 'bind', 'Source' => '/inner', 'Destination' => '/config/sub'],
        ];

        self::assertStringContainsString('/inner', (string) ConfigLocation::hostHint($mounts, '/config/sub/config.yaml'));
    }

    public function testAFileOutsideAnyMountHasNoHint(): void
    {
        self::assertNull(ConfigLocation::hostHint([['Type' => 'bind', 'Source' => '/x', 'Destination' => '/config']], '/var/www/html/config/config.yaml'));
        self::assertNull(ConfigLocation::hostHint([], '/config/config.yaml'));
    }

    public function testAMountNamedLikeAPrefixButNotAFolderDoesNotMatch(): void
    {
        self::assertNull(ConfigLocation::hostHint([['Type' => 'bind', 'Source' => '/x', 'Destination' => '/conf']], '/config/config.yaml'));
    }

    public function testTheDatabaseVolumeIsNotMentionedAsSomethingToEdit(): void
    {
        $mounts = [['Type' => 'volume', 'Name' => 'stackwart-data', 'Destination' => '/data']];

        self::assertSame('liegt im Docker-Volume "stackwart-data"', ConfigLocation::hostHint($mounts, '/data/updates.db', toBeEdited: false));
    }
}
