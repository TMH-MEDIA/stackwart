<?php

declare(strict_types=1);

namespace App\Config;

/**
 * Where API keys and tokens come from: the process environment first, then a
 * small local file (secrets.env, never committed). The file means a key can be
 * added by editing one line - no need to recreate the tool's containers just
 * to pass a new environment variable.
 *
 * File format: NAME=value per line, '#' starts a comment, optional quotes.
 */
final class Secrets
{
    /** @var array<string, string>|null */
    private ?array $fromFile = null;

    public function __construct(private readonly string $file)
    {
    }

    public function get(string $name): string
    {
        $env = getenv($name);
        if ($env !== false && $env !== '') {
            return $env;
        }

        return $this->fileValues()[$name] ?? '';
    }

    public function has(string $name): bool
    {
        return $this->get($name) !== '';
    }

    /**
     * Makes the values of the file visible as environment variables of this
     * process (where none is set already), so code that reads a token by its
     * variable name - the notification channels do - finds it without caring
     * whether it came from the environment or from secrets.env.
     */
    public function exportToEnvironment(): void
    {
        foreach ($this->fileValues() as $name => $value) {
            $current = getenv($name);
            if (($current === false || $current === '') && $value !== '') {
                putenv($name . '=' . $value);
            }
        }
    }

    public function file(): string
    {
        return $this->file;
    }

    public function fileExists(): bool
    {
        return is_file($this->file);
    }

    /** Whether set()/remove() can work: the file itself, or - if it does not exist yet - its folder is writable. */
    public function isWritable(): bool
    {
        return is_file($this->file) ? is_writable($this->file) : is_writable(dirname($this->file));
    }

    /**
     * Where the value of a secret comes from: 'environment' (wins), 'file' or 'none'.
     * Never reveals the value.
     */
    public function source(string $name): string
    {
        $env = getenv($name);
        if ($env !== false && $env !== '') {
            return 'environment';
        }

        return ($this->fileValues()[$name] ?? '') !== '' ? 'file' : 'none';
    }

    /**
     * Writes NAME=value into the file (other lines, comments included, stay as
     * they are). The value is never echoed or logged by this class. The file is
     * replaced atomically and kept private (0600) where the filesystem allows it.
     *
     * @throws \InvalidArgumentException for a name or value that cannot be stored safely
     * @throws \RuntimeException if the file cannot be written
     */
    public function set(string $name, string $value): void
    {
        self::assertValidName($name);
        $value = trim($value);
        if ($value === '' || strlen($value) > 1024 || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new \InvalidArgumentException('Der Wert darf nicht leer sein, keine Zeilenumbrüche oder Steuerzeichen enthalten und nicht länger als 1024 Zeichen sein.');
        }
        if (in_array($value[0], ['"', "'"], true) || in_array($value[strlen($value) - 1], ['"', "'"], true)) {
            throw new \InvalidArgumentException('Der Wert darf nicht mit einem Anführungszeichen beginnen oder enden.');
        }

        $this->rewrite($name, $name . '=' . $value);
    }

    /**
     * @throws \RuntimeException if the file cannot be written
     */
    public function remove(string $name): void
    {
        self::assertValidName($name);
        if (!is_file($this->file)) {
            return;
        }

        $this->rewrite($name, null);
    }

    private static function assertValidName(string $name): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
            throw new \InvalidArgumentException('Der Name darf nur Buchstaben, Ziffern und _ enthalten.');
        }
    }

    /**
     * Replaces the line(s) of $name by $newLine (null = delete them); appends when there is none.
     */
    private function rewrite(string $name, ?string $newLine): void
    {
        $lines = is_file($this->file) ? (file($this->file, FILE_IGNORE_NEW_LINES) ?: []) : [];

        $out = [];
        $done = false;
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed !== '' && $trimmed[0] !== '#' && str_contains($trimmed, '=') && trim(explode('=', $trimmed, 2)[0]) === $name) {
                if (!$done && $newLine !== null) {
                    $out[] = $newLine;
                }
                $done = true;
                continue;
            }
            $out[] = $line;
        }
        if (!$done && $newLine !== null) {
            $out[] = $newLine;
        }

        $this->writeFile(implode("\n", $out) . ($out === [] ? '' : "\n"));
        $this->fromFile = null; // read again next time
    }

    private function writeFile(string $content): void
    {
        $dir = dirname($this->file);
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new \RuntimeException('Der Ordner der Datei existiert nicht und konnte nicht angelegt werden.');
        }

        $tmp = $dir . '/.secrets-' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $content, LOCK_EX) !== false) {
            @chmod($tmp, 0600);
            if (@rename($tmp, $this->file)) {
                return;
            }
            @unlink($tmp);
        }

        // e.g. the file itself is a single-file bind mount: it cannot be replaced, only written to
        if (@file_put_contents($this->file, $content, LOCK_EX) === false) {
            throw new \RuntimeException('Die Datei ist nicht beschreibbar.');
        }
        @chmod($this->file, 0600);
    }

    /**
     * @return array<string, string>
     */
    private function fileValues(): array
    {
        if ($this->fromFile !== null) {
            return $this->fromFile;
        }

        $values = [];
        if (is_file($this->file)) {
            foreach (file($this->file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                    continue;
                }
                [$key, $value] = explode('=', $line, 2);
                $value = trim($value);
                if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && str_ends_with($value, $value[0])) {
                    $value = substr($value, 1, -1);
                }
                $values[trim($key)] = $value;
            }
        }

        return $this->fromFile = $values;
    }
}
