<?php

declare(strict_types=1);

namespace App\Compose;

/**
 * Finds where a compose variable gets its value: a `.env` file next to the
 * project (what compose reads on its own) or another `*.env` file nearby (a
 * versions file the user's scripts load). Only the line of the variable that
 * was asked for is ever returned - other lines of such files may be secrets.
 */
final class EnvLocator
{
    /**
     * @param string[] $dirs folders to look in, in order
     * @return array{file: string, line: int, value: string, raw: string}|null
     */
    public static function locate(string $variable, array $dirs): ?array
    {
        foreach ($dirs as $dir) {
            foreach (self::candidates($dir) as $file) {
                $lines = @file($file, FILE_IGNORE_NEW_LINES);
                if ($lines === false) {
                    continue;
                }
                foreach ($lines as $i => $line) {
                    $value = self::locateInLine($line, $variable);
                    if ($value !== null) {
                        return ['file' => $file, 'line' => $i + 1, 'value' => $value, 'raw' => $line];
                    }
                }
            }
        }

        return null;
    }

    /**
     * The value of $variable if this one line defines it, otherwise null.
     */
    public static function locateInLine(string $line, string $variable): ?string
    {
        return preg_match('/^\s*(?:export\s+)?' . preg_quote($variable, '/') . '\s*=\s*(.*?)\s*$/', $line, $m) === 1 ? self::unquote($m[1]) : null;
    }

    /**
     * Rewrites the value of one variable line, keeping its quotes and the rest of the file byte for byte.
     */
    public static function replaceValue(string $rawLine, string $newValue): string
    {
        if (preg_match('/^(\s*(?:export\s+)?[A-Za-z_][A-Za-z0-9_]*\s*=\s*)(.*)$/', $rawLine, $m) !== 1) {
            throw new \RuntimeException('not a variable line: ' . $rawLine);
        }

        [$prefix, $rest] = [$m[1], $m[2]];
        $quote = $rest !== '' && ($rest[0] === '"' || $rest[0] === "'") ? $rest[0] : '';

        if ($quote !== '') {
            $end = strpos($rest, $quote, 1);
            if ($end === false) {
                throw new \RuntimeException('unterminated quote: ' . $rawLine);
            }

            // everything after the closing quote (spaces, a comment) stays as it was
            return $prefix . $quote . $newValue . $quote . substr($rest, $end + 1);
        }

        // unquoted: the value ends at the first " #" (a comment) or at the end of the line
        $tail = '';
        if (preg_match('/^(.*?)(\s+#.*)$/', $rest, $parts) === 1) {
            $tail = $parts[2];
        } else {
            $tail = (string) (preg_match('/\s+$/', $rest, $ws) === 1 ? $ws[0] : '');
        }

        return $prefix . $newValue . $tail;
    }

    /**
     * @return string[]
     */
    private static function candidates(string $dir): array
    {
        $files = [];
        if (is_file($dir . '/.env')) {
            $files[] = $dir . '/.env';
        }
        $others = glob($dir . '/*.env') ?: [];
        sort($others);

        return array_merge($files, $others);
    }

    private static function unquote(string $value): string
    {
        if ($value !== '' && ($value[0] === '"' || $value[0] === "'")) {
            $end = strpos($value, $value[0], 1);
            if ($end !== false) {
                return substr($value, 1, $end - 1); // what follows the closing quote is a comment
            }
        }

        // an unquoted value ends at a comment
        return rtrim(preg_replace('/\s+#.*$/', '', $value) ?? $value);
    }
}
