<?php

declare(strict_types=1);

namespace App\Tests\Compose;

use App\Compose\Tar;
use PHPUnit\Framework\TestCase;

final class TarTest extends TestCase
{
    public function testFilesSurviveAPackAndUnpackRoundTrip(): void
    {
        $files = [
            '.env' => ['content' => "N8N_VERSION=\"2.37.11\"\r\nPASSWORD=a\tb\n", 'mode' => 0640, 'uid' => 1000, 'gid' => 1000, 'mtime' => 1_700_000_000],
            'services/n8n.yml' => ['content' => str_repeat('x', 1500) . "\0\xff binary-safe", 'mode' => 0644, 'uid' => 0, 'gid' => 0, 'mtime' => 1_700_000_001],
            'empty.env' => ['content' => '', 'mode' => 0600, 'uid' => 0, 'gid' => 0, 'mtime' => 1_700_000_002],
        ];

        $back = Tar::unpack(Tar::pack($files));

        self::assertSame(array_keys($files), array_keys($back));
        foreach ($files as $name => $file) {
            self::assertSame($file, $back[$name], $name);
        }
    }

    public function testTheArchiveIsAValidTarThatTheTarProgramReads(): void
    {
        $tar = Tar::pack(['a/b.txt' => ['content' => "hello\n"]]);
        $file = tempnam(sys_get_temp_dir(), 'tar');
        file_put_contents($file, $tar);
        try {
            $listing = shell_exec('tar -tvf ' . escapeshellarg($file) . ' 2>&1');
        } finally {
            unlink($file);
        }

        self::assertStringContainsString('a/b.txt', (string) $listing);
        self::assertStringNotContainsString('checksum', strtolower((string) $listing));
    }

    public function testPathsOfDockerArchivesLoseTheirLeadingDotSlash(): void
    {
        $tar = Tar::pack(['./x/.env' => ['content' => 'A=1']]);

        self::assertSame(['x/.env'], array_keys(Tar::unpack($tar)));
    }

    public function testNamesTooLongForTheFormatAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Tar::pack([str_repeat('a', 101) => ['content' => 'x']]);
    }
}
