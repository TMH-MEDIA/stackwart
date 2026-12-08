<?php

declare(strict_types=1);

namespace App\Logs;

use App\Diagnostics\Redactor;

/**
 * The log page's content: the lines of each container, filtered and cleaned (Redactor) BEFORE anything is shown.
 */
final class LogView
{
    public const LINE_CHOICES = [100, 300, 1000];

    public static function validLines(mixed $value): int
    {
        return in_array((int) $value, self::LINE_CHOICES, true) ? (int) $value : self::LINE_CHOICES[1];
    }

    /**
     * @param LogLine[] $lines
     * @return array<int, array{time: string, level: string, text: string}>
     */
    public static function rows(array $lines, bool $onlyProblems, Redactor $redactor): array
    {
        $rows = [];
        foreach ($lines as $line) {
            if ($onlyProblems && !$line->isProblem()) {
                continue;
            }
            $rows[] = ['time' => $line->timeIn(), 'level' => $line->level, 'text' => $redactor->text($line->text)];
        }

        return $rows;
    }

    /**
     * Plain text for "save as file" and "copy": the same cleaned lines the page shows.
     *
     * @param array<string, array<int, array{time: string, level: string, text: string}>> $sections by container role
     */
    public static function asText(array $sections, string $generatedAt): string
    {
        $out = "Stackwart log - {$generatedAt} (Europe/Berlin)\n";
        foreach ($sections as $role => $rows) {
            $out .= "\n=== {$role} (" . count($rows) . " lines) ===\n";
            foreach ($rows as $row) {
                $out .= ($row['time'] !== '' ? $row['time'] . '  ' : '') . strtoupper($row['level']) . '  ' . $row['text'] . "\n";
            }
        }

        return $out;
    }
}
