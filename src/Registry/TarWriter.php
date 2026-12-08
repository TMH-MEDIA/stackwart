<?php

declare(strict_types=1);

namespace App\Registry;

/**
 * Minimal streaming ustar writer - just enough to hand an OCI image layout
 * to `docker load` without first duplicating multi-GB blobs on disk (PharData
 * would copy everything into a second archive before we could upload it).
 */
final class TarWriter
{
    /** @var resource */
    private $handle;

    public function __construct(string $path)
    {
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            throw new RegistryException("cannot write tar file {$path}");
        }
        $this->handle = $handle;
    }

    public function addDirectory(string $name): void
    {
        fwrite($this->handle, $this->header(rtrim($name, '/') . '/', 0, '5'));
    }

    public function addString(string $name, string $contents): void
    {
        fwrite($this->handle, $this->header($name, strlen($contents), '0'));
        fwrite($this->handle, $contents);
        $this->padTo512(strlen($contents));
    }

    public function addFile(string $name, string $sourcePath): void
    {
        $size = filesize($sourcePath);
        $in = fopen($sourcePath, 'rb');
        if ($size === false || $in === false) {
            throw new RegistryException("cannot read {$sourcePath}");
        }

        fwrite($this->handle, $this->header($name, $size, '0'));
        stream_copy_to_stream($in, $this->handle);
        fclose($in);
        $this->padTo512($size);
    }

    public function close(): void
    {
        fwrite($this->handle, str_repeat("\0", 1024));
        fclose($this->handle);
    }

    private function padTo512(int $size): void
    {
        $remainder = $size % 512;
        if ($remainder !== 0) {
            fwrite($this->handle, str_repeat("\0", 512 - $remainder));
        }
    }

    private function header(string $name, int $size, string $type): string
    {
        if (strlen($name) > 100) {
            throw new RegistryException("tar entry name too long: {$name}");
        }

        $fields = [
            str_pad($name, 100, "\0"),
            sprintf('%07o', $type === '5' ? 0755 : 0644) . "\0",
            sprintf('%07o', 0) . "\0",
            sprintf('%07o', 0) . "\0",
            sprintf('%011o', $size) . "\0",
            sprintf('%011o', time()) . "\0",
            '        ',
            $type,
            str_repeat("\0", 100),
            "ustar\0",
            '00',
            str_pad('', 32, "\0"),
            str_pad('', 32, "\0"),
            sprintf('%07o', 0) . "\0",
            sprintf('%07o', 0) . "\0",
            str_repeat("\0", 155),
        ];
        $header = str_pad(implode('', $fields), 512, "\0");

        $sum = 0;
        for ($i = 0; $i < 512; $i++) {
            $sum += ord($header[$i]);
        }

        return substr($header, 0, 148) . sprintf('%06o', $sum) . "\0 " . substr($header, 156);
    }
}
