<?php

declare(strict_types=1);

namespace App\Tests\Registry;

use App\Registry\TarWriter;
use PHPUnit\Framework\TestCase;

final class TarWriterTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/tarwriter-test-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testWritesAReadableArchiveWithDirectoriesStringsAndFiles(): void
    {
        $blob = $this->dir . '/blob.bin';
        $payload = random_bytes(1500); // not a multiple of 512, exercises padding
        file_put_contents($blob, $payload);

        $tarPath = $this->dir . '/out.tar';
        $tar = new TarWriter($tarPath);
        $tar->addDirectory('blobs');
        $tar->addString('oci-layout', '{"imageLayoutVersion":"1.0.0"}');
        $tar->addFile('blobs/sha256-test', $blob);
        $tar->close();

        self::assertSame(0, filesize($tarPath) % 512, 'tar must be a multiple of 512-byte blocks');

        $phar = new \PharData($tarPath);
        self::assertSame('{"imageLayoutVersion":"1.0.0"}', file_get_contents($phar['oci-layout']->getPathname()));
        self::assertSame($payload, file_get_contents($phar['blobs/sha256-test']->getPathname()));
        self::assertTrue($phar['blobs']->isDir());
    }

    public function testGnuTarAcceptsTheArchiveWhenAvailable(): void
    {
        if (trim((string) shell_exec('tar --version 2>&1')) === '' || !str_contains((string) shell_exec('tar --version 2>&1'), 'tar')) {
            self::markTestSkipped('no tar binary available');
        }

        $tarPath = $this->dir . '/out.tar';
        $tar = new TarWriter($tarPath);
        $tar->addString('hello.txt', 'hello');
        $tar->close();

        $listing = (string) shell_exec('tar -tf ' . escapeshellarg($tarPath) . ' 2>&1');
        self::assertStringContainsString('hello.txt', $listing);
    }
}
