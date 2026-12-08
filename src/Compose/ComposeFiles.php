<?php

declare(strict_types=1);

namespace App\Compose;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Finds a service in a compose project - which may be split over several files
 * (`include:`) - and reads its `image:` line.
 */
final class ComposeFiles
{
    private const MAX_DEPTH = 5;

    /**
     * @return array{file: string, image: string, variables: string[]}|null
     */
    public static function findService(string $file, string $service, int $depth = 0): ?array
    {
        $data = self::load($file);
        if ($data === null) {
            return null;
        }

        $definition = $data['services'][$service] ?? null;
        if (is_array($definition) && isset($definition['image']) && is_string($definition['image'])) {
            return ['file' => $file, 'image' => $definition['image'], 'variables' => self::variablesIn($definition)];
        }

        if ($depth >= self::MAX_DEPTH) {
            return null;
        }
        foreach ($data['include'] ?? [] as $include) {
            $paths = is_string($include) ? [$include] : (array) ($include['path'] ?? []);
            foreach ($paths as $path) {
                $found = self::findService(self::resolve(dirname($file), (string) $path), $service, $depth + 1);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    /**
     * Every service whose image line reads the variable - they all change when it does.
     *
     * @return string[] service names
     */
    public static function servicesUsingVariable(string $file, string $variable, int $depth = 0): array
    {
        $data = self::load($file);
        if ($data === null) {
            return [];
        }

        $names = [];
        foreach ($data['services'] ?? [] as $name => $definition) {
            $image = is_array($definition) ? ($definition['image'] ?? null) : null;
            if (is_string($image) && in_array($variable, ImageTemplate::parse($image)?->variables() ?? [], true)) {
                $names[] = (string) $name;
            }
        }

        if ($depth < self::MAX_DEPTH) {
            foreach ($data['include'] ?? [] as $include) {
                foreach (is_string($include) ? [$include] : (array) ($include['path'] ?? []) as $path) {
                    $names = array_merge($names, self::servicesUsingVariable(self::resolve(dirname($file), (string) $path), $variable, $depth + 1));
                }
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function load(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }

        try {
            $data = Yaml::parseFile($file);
        } catch (ParseException) {
            return null;
        }

        return is_array($data) ? $data : null;
    }

    private static function resolve(string $baseDir, string $path): string
    {
        return str_starts_with($path, '/') ? $path : $baseDir . '/' . $path;
    }

    /**
     * @param array<mixed> $definition
     * @return string[]
     */
    private static function variablesIn(array $definition): array
    {
        $names = [];
        array_walk_recursive($definition, static function ($value) use (&$names): void {
            if (is_string($value) && preg_match_all('/\$\{?([A-Za-z_][A-Za-z0-9_]*)/', $value, $m)) {
                foreach ($m[1] as $name) {
                    $names[$name] = true;
                }
            }
        });

        return array_keys($names);
    }
}
