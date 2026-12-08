<?php

declare(strict_types=1);

namespace App\Logs;

/**
 * Turns what Docker's log endpoint returns into lines. For a container without a terminal that is a
 * multiplexed stream: every chunk has an 8-byte header (stream 1 = stdout / 2 = stderr, three zero bytes, the
 * length as a 32-bit number) followed by the text. With the option "timestamps" every line starts with the
 * time Docker received it, in UTC ("2026-10-30T10:04:05.123456789Z ...").
 */
final class LogParser
{
    /**
     * @return LogLine[] in the order of the log
     */
    public static function parse(string $raw): array
    {
        $lines = [];
        foreach (explode("\n", str_replace("\r\n", "\n", self::demultiplex($raw))) as $line) {
            if (trim($line) === '') {
                continue;
            }
            [$time, $text] = self::splitTimestamp($line);
            $lines[] = new LogLine($time, $text, self::classify($text));
        }

        return $lines;
    }

    /**
     * How serious a line looks: errors (error, fatal, exception, failed, an HTTP 5xx), warnings (warning, deprecated), the rest.
     */
    public static function classify(string $text): string
    {
        if (preg_match('/\b(emerg(ency)?|alert|crit(ical)?|fatal|error|exception|failed|failure)\b/i', $text) === 1
            || preg_match('/"\s5\d\d(\s|$)/', $text) === 1) {
            return LogLine::ERROR;
        }
        if (preg_match('/\b(warn(ing)?|deprecated)\b/i', $text) === 1) {
            return LogLine::WARN;
        }

        return LogLine::INFO;
    }

    /**
     * @return array{0: ?int, 1: string} unix time (null if the line has none), the rest of the line
     */
    public static function splitTimestamp(string $line): array
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2}:\d{2})(?:\.\d+)?Z (.*)$/s', $line, $m) !== 1
            && preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2}:\d{2})(?:\.\d+)?Z$/', $line, $m) !== 1) {
            return [null, $line];
        }
        $time = strtotime($m[1] . ' ' . $m[2] . ' UTC');

        return [$time === false ? null : $time, $m[3] ?? ''];
    }

    /** the payload of all chunks (or the text itself if it is not a multiplexed stream) */
    public static function demultiplex(string $raw): string
    {
        $length = strlen($raw);
        if ($length < 8 || !self::looksMultiplexed($raw)) {
            return $raw;
        }

        $out = '';
        $pos = 0;
        while ($pos + 8 <= $length) {
            if (!in_array(ord($raw[$pos]), [0, 1, 2], true) || substr($raw, $pos + 1, 3) !== "\0\0\0") {
                // not a header: keep the rest as it is rather than lose it
                $out .= substr($raw, $pos);
                break;
            }
            $size = unpack('N', substr($raw, $pos + 4, 4))[1];
            $out .= substr($raw, $pos + 8, $size);
            $pos += 8 + $size;
        }

        return $out;
    }

    private static function looksMultiplexed(string $raw): bool
    {
        return in_array(ord($raw[0]), [0, 1, 2], true) && substr($raw, 1, 3) === "\0\0\0";
    }
}
