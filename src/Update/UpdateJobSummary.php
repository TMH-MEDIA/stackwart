<?php

declare(strict_types=1);

namespace App\Update;

/**
 * The one message the user gets when an update run is over - the result, not
 * the steps.
 */
final class UpdateJobSummary
{
    /**
     * @param array<string, mixed> $job
     * @return array{title: string, message: string, ok: bool}
     */
    public static function of(array $job): array
    {
        $done = [];
        $problems = [];
        foreach ($job['items'] ?? [] as $item) {
            match ($item['state']) {
                'updated' => $done[] = $item['name'],
                'skipped' => null,
                'rolled_back' => $problems[] = "{$item['name']}: zurückgerollt ({$item['message']})",
                default => $problems[] = "{$item['name']}: {$item['message']}",
            };
        }

        $lines = [];
        if ($done !== []) {
            $lines[] = 'Aktualisiert: ' . implode(', ', $done) . '.';
        }
        foreach ($problems as $problem) {
            $lines[] = 'Problem - ' . $problem;
        }
        if ($lines === []) {
            $lines[] = 'Es wurde nichts verändert.';
        }

        $ok = $problems === [];

        return [
            'title' => $ok ? 'Stackwart: Updates fertig' : 'Stackwart: Updates mit Problemen',
            'message' => implode("\n", $lines),
            'ok' => $ok,
        ];
    }
}
