<?php

declare(strict_types=1);

namespace App\Plan;

use App\Compose\StackBridge;
use App\Version\VersionTag;

/**
 * "Update vorhanden, aber nicht automatisch moeglich": for every reason a plain
 * explanation and the next step. The long technical text stays available as details.
 */
final class ManualExplanation
{
    /** the setup's files and the running container name different versions */
    public const SETUP_DIFFERS = 'setup_differs';
    /** the tool's own container */
    public const SELF = 'self';
    /** compose service following a moving tag (latest, 2025-latest, ...) */
    public const COMPOSE_FLOATING = 'compose_floating';
    /** compose service with a newer version, but the tool cannot edit the setup */
    public const COMPOSE_BLOCKED = 'compose_blocked';
    public const OTHER = 'other';

    /**
     * The folder named in "Der Compose-Ordner (<folder>) ist im Tool nicht eingebunden ...".
     */
    public static function mountFolder(string $reason): ?string
    {
        return preg_match('/Der Compose-Ordner \((.+?)\) ist im Tool nicht eingebunden/u', $reason, $m) === 1 ? $m[1] : null;
    }

    /**
     * @param array<string, mixed> $entry an entry of UpdatePlan::$manual
     * @return array{text: string, next: string, details: ?string, info: bool, consent?: bool} info = not a problem, probably an update run is in progress; consent = the dashboard offers the "Zugriff erlauben" button
     */
    public static function of(array $entry): array
    {
        $name = (string) $entry['name'];
        $reason = (string) ($entry['reason'] ?? '');
        $kind = (string) ($entry['kind'] ?? self::OTHER);

        switch ($kind) {
            case self::SETUP_DIFFERS:
                $file = (string) ($entry['fileVersion'] ?? '?');
                $running = (string) ($entry['running'] ?? '?');
                $fileTag = VersionTag::parse($file);
                $runningTag = VersionTag::parse($running);
                $ahead = $fileTag !== null && $runningTag !== null && $fileTag->sameShapeAs($runningTag) && $fileTag->compareTo($runningTag) > 0;

                return [
                    'text' => $ahead
                        ? "Die Einstellungsdatei steht schon auf {$file}, der Dienst läuft noch auf {$running} - ein Update-Lauf ist vermutlich gerade aktiv oder wurde unterbrochen."
                        : "Die Einstellungsdatei nennt {$file}, der Dienst läuft aber auf {$running}.",
                    'next' => "Warte, bis ein laufender Update-Lauf fertig ist, und prüfe dann noch einmal. Bleibt es so: den Dienst im Compose-Ordner mit \"docker compose up -d {$name}\" neu starten, oder die Datei wieder auf {$running} stellen.",
                    'details' => $reason !== '' ? $reason : null,
                    'info' => true,
                ];

            case self::SELF:
                return [
                    'text' => 'Dieser Dienst gehört zum Tool selbst (es läuft darin). Ein Update-Lauf kann sich nicht selbst ersetzen.',
                    'next' => 'Neues Image holen und den Container neu anlegen: im Compose-Ordner "docker compose pull" und danach "docker compose up -d".',
                    'details' => $reason,
                    'info' => false,
                ];

            case self::COMPOSE_FLOATING:
                return [
                    'text' => 'Dieser Dienst folgt immer der neuesten Version eines Tags (z.B. "latest" oder "2025-latest"). Updates kommen durch ein Neuladen des Images.',
                    'next' => "Im Compose-Ordner \"docker compose pull {$name}\" und danach \"docker compose up -d {$name}\" ausführen.",
                    'details' => $reason,
                    'info' => false,
                ];

            case self::COMPOSE_BLOCKED:
                $notMounted = str_contains($reason, 'nicht eingebunden');
                $folder = self::mountFolder($reason);

                if (str_contains($reason, StackBridge::CONSENT_MARKER)) {
                    return [
                        'text' => 'Das Tool darf die Dateien dieses Compose-Setups noch nicht lesen und ändern. Deshalb kann es dieses Update nicht selbst einspielen.',
                        'next' => 'Klicke auf "Zugriff erlauben" - das Tool öffnet dann' . ($folder !== null ? " den Ordner {$folder}" : ' den Ordner deines Setups') . ' über einen kurzen Hilfs-Container (der danach wieder verschwindet), liest die Compose-Dateien und trägt beim Update nur die Zeile mit der Version neu ein, vorher mit einer Sicherungskopie. Es ist keine Einrichtung nötig. Oder von Hand: neue Version in den Compose-Ordner eintragen und "docker compose up -d".',
                        'details' => $reason,
                        'info' => false,
                        'consent' => true,
                    ];
                }

                return [
                    'text' => $notMounted
                        ? 'Das Tool kommt an die Dateien dieses Compose-Setups nicht heran, weil der Compose-Ordner nicht eingebunden ist.'
                        : 'Das Tool kann die Version in den Dateien dieses Compose-Setups nicht sicher ändern.',
                    'next' => $notMounted
                        ? 'Einmal den Ordner einbinden' . ($folder !== null ? " ({$folder})" : '') . ': im Ordner des Tools auf "stack-einbinden.bat" doppelklicken und den Ordner einfügen (unter Linux/macOS: UT_STACK=<Ordner> in die Datei .env und den Start mit "-f docker-compose.stack.yml", siehe README). Danach kann das Tool diesen Dienst per Klick aktualisieren. Oder von Hand: neue Version in den Compose-Ordner eintragen und "docker compose up -d".'
                        : 'Die Details unten nennen den Grund. Alternativ von Hand: neue Version in den Compose-Ordner eintragen und "docker compose up -d".',
                    'details' => $reason,
                    'info' => false,
                ];
        }

        return [
            'text' => 'Dieses Update kann das Tool nicht selbst einspielen.',
            'next' => 'Die Details unten nennen den Grund.',
            'details' => $reason !== '' ? $reason : null,
            'info' => false,
        ];
    }
}
