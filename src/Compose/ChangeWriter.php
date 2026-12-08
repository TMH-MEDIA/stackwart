<?php

declare(strict_types=1);

namespace App\Compose;

/**
 * Writes one Change into its file - after checking that the file still says
 * what the preview showed. Everything else in the file stays byte for byte.
 */
final class ChangeWriter
{
    /**
     * @return string|null why the change cannot be made, null if it can
     */
    public static function check(Change $change): ?string
    {
        if (!is_file($change->file)) {
            return "{$change->file} existiert nicht.";
        }
        if (!is_writable($change->file)) {
            return basename($change->file) . ' ist im Tool nicht schreibbar (der Ordner ist nur lesend eingebunden).';
        }

        $content = (string) file_get_contents($change->file);
        $lines = explode("\n", $content);
        $index = ($change->line ?? 0) - 1;
        if (!isset($lines[$index])) {
            return basename($change->file) . ': Zeile ' . $change->line . ' gibt es nicht mehr.';
        }

        return self::replaced($change, $lines[$index]) === null
            ? basename($change->file) . ': Zeile ' . $change->line . ' hat sich seit der Vorschau geändert (steht nicht mehr auf "' . $change->old . '").'
            : null;
    }

    /**
     * @throws \RuntimeException if the file no longer matches
     */
    public static function apply(Change $change): void
    {
        $error = self::check($change);
        if ($error !== null) {
            throw new \RuntimeException($error);
        }

        $lines = explode("\n", (string) file_get_contents($change->file));
        $index = (int) $change->line - 1;
        $lines[$index] = (string) self::replaced($change, $lines[$index]);

        if (file_put_contents($change->file, implode("\n", $lines), LOCK_EX) === false) {
            throw new \RuntimeException('Schreiben in ' . $change->file . ' fehlgeschlagen.');
        }
    }

    /**
     * @return string|null the line with the new value, null if the line does not hold the old one
     */
    private static function replaced(Change $change, string $line): ?string
    {
        if ($change->kind === Change::COMPOSE) {
            return str_contains($line, $change->old) ? str_replace($change->old, $change->new, $line) : null;
        }

        $found = EnvLocator::locateInLine($line, (string) $change->variable);
        if ($found === null || $found !== $change->old) {
            return null;
        }

        return EnvLocator::replaceValue($line, $change->new);
    }
}
