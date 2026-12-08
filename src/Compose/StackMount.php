<?php

declare(strict_types=1);

namespace App\Compose;

/**
 * Is the folder of the user's compose setup mounted into this container - and may it be
 * written? (docker-compose.example.yml: the optional "- /path/to/your/stack:/stack" line.)
 * The compose preview says so in plain words instead of assuming.
 */
final class StackMount
{
    public const NONE = 'none';
    public const READ_ONLY = 'readonly';
    public const WRITABLE = 'writable';

    /** mounts that belong to the tool itself and are no compose setup */
    private const OWN_DESTINATIONS = ['/config', '/data', '/backups'];

    /**
     * @param array<int, array<string, mixed>> $mounts `Mounts` of `docker inspect` of the tool's own container
     * @return array{state: string, destinations: string[]}
     */
    public static function of(array $mounts): array
    {
        $destinations = [];
        $writable = false;
        foreach ($mounts as $mount) {
            $destination = (string) ($mount['Destination'] ?? '');
            if (($mount['Type'] ?? '') !== 'bind' || str_ends_with($destination, '.sock') || in_array($destination, self::OWN_DESTINATIONS, true)) {
                continue;
            }
            $destinations[] = $destination;
            $writable = $writable || ($mount['RW'] ?? true) !== false;
        }

        return ['state' => $destinations === [] ? self::NONE : ($writable ? self::WRITABLE : self::READ_ONLY), 'destinations' => $destinations];
    }

    /**
     * One sentence for the top of the preview.
     */
    public static function describe(string $state): string
    {
        return match ($state) {
            self::WRITABLE => 'Der Ordner deines Compose-Setups ist schreibbar eingebunden: Die Vorschau ist möglich, und das Tool darf die Version dort eintragen. Es werden nur die Zeilen der Versionsvariablen gelesen, nie die übrigen Einträge (Passwörter) der .env-Dateien.',
            self::READ_ONLY => 'Der Ordner deines Compose-Setups ist nur lesbar eingebunden: Die Vorschau ist möglich, einspielen kann das Tool die Version so nicht. Dafür muss der Ordner schreibbar eingebunden werden (ohne ":ro"). Es werden nur die Zeilen der Versionsvariablen gelesen, nie die übrigen Einträge (Passwörter) der .env-Dateien.',
            default => 'Es ist kein Compose-Ordner eingebunden. Ohne ihn kann das Tool die Dateien deines Setups nicht lesen; die Vorschau kann nur sagen, was fehlt. Einbinden: in docker-compose.example.yml die Zeile "- /pfad/zu/deinem/stack:/stack" aktivieren (lesend reicht für die Vorschau, zum Einspielen schreibbar).',
        };
    }
}
