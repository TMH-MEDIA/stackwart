<?php

declare(strict_types=1);

namespace App\Compose;

/**
 * Just enough of the tar format (ustar) to move a few text files through Docker's
 * copy-files API: read the files out of an archive, build one to write them back.
 * Names are relative paths; long names (over 100 characters) are not supported.
 */
final class Tar
{
    /**
     * @param array<string, array{content: string, mode?: int, uid?: int, gid?: int, mtime?: int}> $files relative path => file
     */
    public static function pack(array $files): string
    {
        $out = '';
        foreach ($files as $name => $file) {
            if (strlen($name) > 100) {
                throw new \InvalidArgumentException("Dateiname zu lang für das Tar-Format: {$name}");
            }
            $content = $file['content'];
            $header = str_pad($name, 100, "\0")
                . sprintf('%07o', $file['mode'] ?? 0644) . "\0"
                . sprintf('%07o', $file['uid'] ?? 0) . "\0"
                . sprintf('%07o', $file['gid'] ?? 0) . "\0"
                . sprintf('%011o', strlen($content)) . "\0"
                . sprintf('%011o', $file['mtime'] ?? time()) . "\0"
                . '        '            // checksum placeholder: eight spaces
                . '0'                   // regular file
                . str_repeat("\0", 100) // link name
                . "ustar\0" . '00'
                . str_repeat("\0", 32 + 32 + 8 + 8 + 155 + 12);
            $sum = array_sum(array_map('ord', str_split($header)));
            $header = substr($header, 0, 148) . sprintf('%06o', $sum) . "\0 " . substr($header, 156);

            $out .= $header . $content . str_repeat("\0", (512 - strlen($content) % 512) % 512);
        }

        return $out . str_repeat("\0", 1024);
    }

    /**
     * Regular files only; directories, links and the like are skipped.
     *
     * @return array<string, array{content: string, mode: int, uid: int, gid: int, mtime: int}> relative path (no leading "./") => file
     */
    public static function unpack(string $tar): array
    {
        $files = [];
        $length = strlen($tar);
        $offset = 0;
        while ($offset + 512 <= $length) {
            $header = substr($tar, $offset, 512);
            if (trim($header, "\0") === '') {
                break;
            }
            $name = rtrim(substr($header, 0, 100), "\0");
            $prefix = rtrim(substr($header, 345, 155), "\0");
            if ($prefix !== '') {
                $name = $prefix . '/' . $name;
            }
            $size = (int) octdec(trim(substr($header, 124, 12), "\0 "));
            $type = $header[156];
            $offset += 512;

            if (($type === '0' || $type === "\0") && !str_ends_with($name, '/')) {
                $files[preg_replace('#^(\./)+#', '', $name)] = [
                    'content' => substr($tar, $offset, $size),
                    'mode' => (int) octdec(trim(substr($header, 100, 8), "\0 ")),
                    'uid' => (int) octdec(trim(substr($header, 108, 8), "\0 ")),
                    'gid' => (int) octdec(trim(substr($header, 116, 8), "\0 ")),
                    'mtime' => (int) octdec(trim(substr($header, 136, 12), "\0 ")),
                ];
            }
            $offset += (int) (ceil($size / 512) * 512);
        }

        return $files;
    }
}
