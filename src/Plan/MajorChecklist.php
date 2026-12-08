<?php

declare(strict_types=1);

namespace App\Plan;

/**
 * The checklist before a new MAJOR version: the tool never applies those on its own, so before a person does it
 * by hand there is a list of things to have done. The ticks are kept per service and target version; the tool
 * does not check them (it cannot know) - the list exists so that nothing is forgotten.
 */
final class MajorChecklist
{
    public const NOTES = 'notes';
    public const BACKUP = 'backup';
    public const TIMING = 'timing';
    public const N8N_REPORT = 'n8n-report';
    public const N8N_INSTANCE = 'n8n-instance';

    private const N8N_BREAKING_CHANGES_3 = 'https://docs.n8n.io/changelog/v30-breaking-changes';

    /**
     * @param string $repository the image without tag ("n8nio/n8n")
     * @param string $target the new major version as a tag ("3.1.0")
     * @return array<int, array{id: string, text: string, hint: ?string, link: ?string}>
     */
    public static function items(string $repository, string $target): array
    {
        $isN8n = str_ends_with($repository, 'n8nio/n8n');
        $items = [[
            'id' => self::NOTES,
            'text' => 'Release Notes und Hinweise zu geänderten Funktionen gelesen',
            'hint' => 'Eine Hauptversion darf Dinge ändern, die vorher funktionierten: Datenformate, Einstellungen, entfernte Funktionen.',
            'link' => $isN8n && str_starts_with($target, '3.') ? self::N8N_BREAKING_CHANGES_3 : null,
        ]];

        if ($isN8n) {
            $items[] = [
                'id' => self::N8N_REPORT,
                'text' => 'In n8n unter Einstellungen → Migration Report: keine offenen Workflow-Probleme',
                'hint' => 'Der Report nennt die betroffenen Workflows. Für einige gibt es dort einen „Migrate“-Knopf (er legt nur eine neue Version an, die du selbst veröffentlichst). Probleme lassen sich schon vor dem Wechsel beheben.',
                'link' => null,
            ];
            $items[] = [
                'id' => self::N8N_INSTANCE,
                'text' => 'Im Migration Report den Reiter „Instance issues“ abgearbeitet',
                'hint' => 'Das sind Umgebungsvariablen und Einstellungen der Installation (in deinen Compose-Dateien), die n8n nicht selbst ändert. Nicht alles erkennt der Report: Die Seite mit den Änderungen nennt den Rest.',
                'link' => $target !== '' && str_starts_with($target, '3.') ? self::N8N_BREAKING_CHANGES_3 : null,
            ];
        }

        $items[] = [
            'id' => self::BACKUP,
            'text' => 'Eigenes Backup der Daten (Datenbank) gemacht, unabhängig vom Backup des Tools',
            'hint' => 'Das Tool sichert vor jedem Update die Daten des Containers und kann zurücksetzen. Ob sich Daten nach der Umstellung einer Hauptversion wieder in die alte Version zurückführen lassen, ist Sache des Herstellers - ein eigenes Backup ist die sichere Rückfahrkarte.',
            'link' => null,
        ];
        $items[] = [
            'id' => self::TIMING,
            'text' => 'Ruhigen Zeitpunkt gewählt: nichts Wichtiges läuft, und danach ist Zeit zum Prüfen',
            'hint' => null,
            'link' => null,
        ];

        return $items;
    }

    /** The key one checklist is stored under. */
    public static function key(string $name, string $target): string
    {
        return $name . '@' . $target;
    }

    /**
     * Only ids that exist on the list, in the list's order, each once.
     *
     * @param array<int, array{id: string}> $items
     * @param array<mixed> $submitted
     * @return string[]
     */
    public static function sanitize(array $items, array $submitted): array
    {
        $wanted = array_map('strval', array_values($submitted));

        return array_values(array_filter(array_map(static fn (array $i): string => $i['id'], $items), static fn (string $id): bool => in_array($id, $wanted, true)));
    }

    /**
     * @param array<int, array{id: string}> $items
     * @param string[] $ticked
     */
    public static function isComplete(array $items, array $ticked): bool
    {
        return $items !== [] && count(self::sanitize($items, $ticked)) === count($items);
    }
}
