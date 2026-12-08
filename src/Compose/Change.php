<?php

declare(strict_types=1);

namespace App\Compose;

/**
 * One edit of one file: a version variable in an env file, or an image line
 * in a compose file.
 */
final class Change
{
    public const ENV = 'env';
    public const COMPOSE = 'compose';

    public function __construct(
        public readonly string $kind,
        /** path inside this container */
        public readonly string $file,
        /** line number (1-based) of the variable, or of the image line for compose files; null if unknown */
        public readonly ?int $line,
        /** variable name for env changes */
        public readonly ?string $variable,
        /** the text as it stands now (value, or the whole image reference) */
        public readonly string $old,
        public readonly string $new,
    ) {
    }

    public function describe(): string
    {
        $where = basename($this->file) . ($this->line !== null ? ':' . $this->line : '');

        return $this->kind === self::ENV
            ? "{$where}: {$this->variable}"
            : "{$where}: image";
    }

    /** Two services that share an edit (one variable) must move together. */
    public function key(): string
    {
        return $this->file . ':' . ($this->line ?? '?') . ':' . $this->kind;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /**
     * @param array<string, mixed> $d
     */
    public static function fromArray(array $d): self
    {
        return new self((string) $d['kind'], (string) $d['file'], isset($d['line']) ? (int) $d['line'] : null, $d['variable'] ?? null, (string) $d['old'], (string) $d['new']);
    }
}
