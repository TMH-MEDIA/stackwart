<?php

declare(strict_types=1);

namespace App\Compose;

/**
 * The `image:` line of a compose service, which usually is not a plain image
 * name but has the version in a variable:
 *
 *   n8nio/n8n:${N8N_VERSION:?must be set}        tag in a variable
 *   ghcr.io/x/y@${X_DIGEST}                      digest in a variable
 *   ${QDRANT_IMAGE}                              the whole reference in a variable
 *   mcr.microsoft.com/playwright:v1.62@${DIGEST} literal tag + digest variable
 *
 * To update such a service the right place has to be found and changed.
 */
final class ImageTemplate
{
    /**
     * @param array{raw: string, variable: ?string} $tag the tag part (null if there is none)
     * @param array{raw: string, variable: ?string} $digest the part after "@" (null if there is none)
     */
    private function __construct(
        public readonly string $raw,
        /** the repository, e.g. "n8nio/n8n" - empty if the whole reference is a variable */
        public readonly string $repository,
        public readonly ?array $tag,
        public readonly ?array $digest,
        /** set if the WHOLE image reference is one variable */
        public readonly ?string $wholeVariable,
    ) {
    }

    /**
     * @return self|null null if the repository itself contains a variable (not supported)
     */
    public static function parse(string $image): ?self
    {
        $image = $raw = trim($image);

        $whole = self::variableOf($image);
        if ($whole !== null) {
            return new self($raw, '', null, null, $whole);
        }

        $at = self::lastTopLevel($image, '@');
        $digest = null;
        if ($at !== null) {
            $digestRaw = substr($image, $at + 1);
            $digest = ['raw' => $digestRaw, 'variable' => self::variableOf($digestRaw)];
            $image = substr($image, 0, $at);
        }

        $slash = self::lastTopLevel($image, '/') ?? -1;
        $colon = self::lastTopLevel($image, ':');
        $tag = null;
        if ($colon !== null && $colon > $slash) {
            $tagRaw = substr($image, $colon + 1);
            $tag = ['raw' => $tagRaw, 'variable' => self::variableOf($tagRaw)];
            $image = substr($image, 0, $colon);
        }

        if (str_contains($image, '$')) {
            return null;
        }

        return new self($raw, $image, $tag, $digest, null);
    }

    /**
     * @return string[] every variable name the image line uses
     */
    public function variables(): array
    {
        return array_values(array_filter([$this->wholeVariable, $this->tag['variable'] ?? null, $this->digest['variable'] ?? null]));
    }

    /**
     * "NAME" for "${NAME}", "${NAME:?text}", "${NAME:-x}", "$NAME" - only if the text is exactly one reference.
     */
    public static function variableOf(string $text): ?string
    {
        if (preg_match('/^\$\{([A-Za-z_][A-Za-z0-9_]*)(?::?[-?+][^}]*)?\}$/', $text, $m) === 1) {
            return $m[1];
        }
        if (preg_match('/^\$([A-Za-z_][A-Za-z0-9_]*)$/', $text, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    /**
     * Position of the last $char that is not inside "${...}".
     */
    private static function lastTopLevel(string $text, string $char): ?int
    {
        $depth = 0;
        $found = null;
        for ($i = 0, $n = strlen($text); $i < $n; $i++) {
            if ($text[$i] === '{' && $i > 0 && $text[$i - 1] === '$') {
                $depth++;
            } elseif ($text[$i] === '}' && $depth > 0) {
                $depth--;
            } elseif ($depth === 0 && $text[$i] === $char) {
                $found = $i;
            }
        }

        return $found;
    }
}
