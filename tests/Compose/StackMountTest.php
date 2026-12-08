<?php

declare(strict_types=1);

namespace App\Tests\Compose;

use App\Compose\StackMount;
use PHPUnit\Framework\TestCase;

final class StackMountTest extends TestCase
{
    /** @return array<int, array<string, mixed>> */
    private static function ownMounts(): array
    {
        return [
            ['Type' => 'bind', 'Source' => '/var/run/docker.sock', 'Destination' => '/var/run/docker.sock', 'RW' => true],
            ['Type' => 'bind', 'Source' => '/host/config', 'Destination' => '/config', 'RW' => true],
            ['Type' => 'volume', 'Name' => 'stackwart-data', 'Destination' => '/data', 'RW' => true],
            ['Type' => 'volume', 'Name' => 'stackwart-backups', 'Destination' => '/backups', 'RW' => true],
        ];
    }

    public function testNothingMountedIsSaidPlainly(): void
    {
        $mount = StackMount::of(self::ownMounts());

        self::assertSame(StackMount::NONE, $mount['state'], 'the tools own folders and the Docker socket are no compose setup');
        $text = StackMount::describe($mount['state']);
        self::assertStringContainsString('kein Compose-Ordner eingebunden', $text);
        self::assertStringNotContainsString('nur lesbar eingebunden', $text, 'the old text claimed this even with nothing mounted');
    }

    public function testAReadOnlyMountAllowsThePreviewButNotApplying(): void
    {
        $mounts = self::ownMounts();
        $mounts[] = ['Type' => 'bind', 'Source' => '/host/stack', 'Destination' => '/stack', 'RW' => false];

        $mount = StackMount::of($mounts);

        self::assertSame(StackMount::READ_ONLY, $mount['state']);
        self::assertSame(['/stack'], $mount['destinations']);
        self::assertStringContainsString('nur lesbar eingebunden', StackMount::describe($mount['state']));
    }

    public function testAWritableMountAllowsApplying(): void
    {
        $mounts = self::ownMounts();
        $mounts[] = ['Type' => 'bind', 'Source' => '/host/stack', 'Destination' => '/stack', 'RW' => true];

        $mount = StackMount::of($mounts);

        self::assertSame(StackMount::WRITABLE, $mount['state']);
        self::assertStringContainsString('schreibbar eingebunden', StackMount::describe($mount['state']));
    }
}
