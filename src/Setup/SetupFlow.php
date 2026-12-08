<?php

declare(strict_types=1);

namespace App\Setup;

/**
 * The order of the setup assistant's pages. The Docker Desktop page only exists
 * on a computer that runs Docker Desktop.
 */
final class SetupFlow
{
    public const WELCOME = 'welcome';
    public const OLLAMA = 'ollama';
    public const N8N = 'n8n';
    public const NOTIFY = 'notify';
    public const DESKTOP = 'desktop';
    public const FINISH = 'finish';

    /**
     * @return string[]
     */
    public static function steps(bool $isDesktop): array
    {
        return array_values(array_filter(
            [self::WELCOME, self::OLLAMA, self::N8N, self::NOTIFY, $isDesktop ? self::DESKTOP : null, self::FINISH],
            static fn (?string $s): bool => $s !== null,
        ));
    }

    /** An unknown (or, without Docker Desktop, hidden) page name leads to the first page. */
    public static function normalize(string $step, bool $isDesktop): string
    {
        return in_array($step, self::steps($isDesktop), true) ? $step : self::WELCOME;
    }

    public static function next(string $step, bool $isDesktop): ?string
    {
        $steps = self::steps($isDesktop);
        $i = array_search($step, $steps, true);

        return $i === false ? null : ($steps[$i + 1] ?? null);
    }

    public static function previous(string $step, bool $isDesktop): ?string
    {
        $steps = self::steps($isDesktop);
        $i = array_search($step, $steps, true);

        return $i === false || $i === 0 ? null : $steps[$i - 1];
    }

    /**
     * @return array{0: int, 1: int} "Schritt N von M"
     */
    public static function position(string $step, bool $isDesktop): array
    {
        $steps = self::steps($isDesktop);
        $i = array_search($step, $steps, true);

        return [($i === false ? 0 : $i) + 1, count($steps)];
    }
}
