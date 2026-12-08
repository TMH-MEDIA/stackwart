<?php

declare(strict_types=1);

namespace App\Task;

use App\Check\CheckItem;
use App\Check\SystemCheck;
use App\Status\StatusRepository;

/**
 * "Prüfung starten": runs the system check in the background, reports every step into the task file
 * (the page polls it) and stores the result for the page and the diagnostic report.
 */
final class SystemCheckTask
{
    /**
     * @return string the summary text (the verdict)
     */
    public static function run(SystemCheck $check, StatusRepository $repository, TaskReporter $reporter): string
    {
        $reporter->setItems(array_values(SystemCheck::STEPS));

        $report = $check->run(static function (string $id, string $title, ?array $items) use ($reporter): void {
            if ($items === null) {
                $reporter->update($title, 'running');

                return;
            }
            [$state, $message] = self::stepState($items);
            $reporter->update($title, $state, $message);
        });

        $repository->saveSystemCheck($report);

        return $report->verdict();
    }

    /**
     * @param CheckItem[] $items
     * @return array{0: 'done'|'failed', 1: string}
     */
    public static function stepState(array $items): array
    {
        $errors = count(array_filter($items, static fn (CheckItem $i): bool => $i->status === CheckItem::ERROR));
        if ($errors > 0) {
            return ['failed', $errors === 1 ? '1 Fehler' : "{$errors} Fehler"];
        }
        $warnings = count(array_filter($items, static fn (CheckItem $i): bool => $i->status === CheckItem::WARN));
        if ($warnings > 0) {
            return ['done', $warnings === 1 ? '1 Warnung' : "{$warnings} Warnungen"];
        }

        return ['done', 'in Ordnung'];
    }
}
