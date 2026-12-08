<?php

declare(strict_types=1);

namespace App\Config;

/**
 * Where the user's own files live: config.yaml and secrets.env.
 *
 * In the container these are /config/config.yaml and /config/secrets.env
 * (CONFIG_PATH / SECRETS_FILE are set by the image). Without a container
 * (development, php -S) the default is the config/ folder of the project; a
 * file that still lies in the project root (old installations) is used as a
 * fallback, the config/ folder wins when both exist.
 */
final class Paths
{
    public static function projectDir(): string
    {
        return dirname(__DIR__, 2);
    }

    public static function configFile(?string $projectDir = null): string
    {
        return self::resolve(getenv('CONFIG_PATH') ?: null, 'config.yaml', $projectDir ?? self::projectDir());
    }

    public static function secretsFile(?string $projectDir = null): string
    {
        return self::resolve(getenv('SECRETS_FILE') ?: null, 'secrets.env', $projectDir ?? self::projectDir());
    }

    /**
     * Explicit setting (environment) first; otherwise config/<name>, then the
     * legacy project-root file if only that exists; if neither exists the new
     * location (so a file created later lands there).
     */
    public static function resolve(?string $fromEnv, string $name, string $projectDir): string
    {
        if ($fromEnv !== null && $fromEnv !== '') {
            return $fromEnv;
        }

        $new = $projectDir . '/config/' . $name;
        $legacy = $projectDir . '/' . $name;

        return !is_file($new) && is_file($legacy) ? $legacy : $new;
    }
}
