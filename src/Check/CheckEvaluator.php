<?php

declare(strict_types=1);

namespace App\Check;

use App\Dashboard\Format;

/**
 * The verdicts of the system check: measured values in, status + plain explanation + remedy out.
 * Pure functions (no network, no file system), so every threshold is tested.
 */
final class CheckEvaluator
{
    /** free space below this is a warning / an error */
    public const DISK_WARN_BYTES = 5 * 1024 ** 3;
    public const DISK_ERROR_BYTES = 1 * 1024 ** 3;

    /** clock difference to the registries from which on it is reported / considered broken */
    public const CLOCK_WARN_SECONDS = 120;
    public const CLOCK_ERROR_SECONDS = 600;

    /** a registry answering slower than this is mentioned */
    public const SLOW_MS = 3000;

    /** a download slower than this (MB/s) is mentioned */
    public const SLOW_MB_PER_SECOND = 0.3;

    /** the scheduler writes a sign of life every minute */
    public const HEARTBEAT_WARN_SECONDS = 300;

    public const REQUIRED_EXTENSIONS = ['curl', 'json', 'pdo_sqlite', 'session', 'openssl', 'mbstring'];

    /**
     * @param array{version: array<string, mixed>, containers: int}|null $docker null if Docker could not be reached
     */
    public static function docker(?array $docker, ?string $error): CheckItem
    {
        if ($docker === null) {
            return new CheckItem(
                'docker',
                'Zugriff auf Docker',
                CheckItem::ERROR,
                'Docker ist nicht erreichbar' . ($error !== null && $error !== '' ? ' (' . $error . ')' : ''),
                'Das Tool arbeitet über den Docker-Socket. Ohne ihn kann es keine Container sehen oder aktualisieren.',
                'Prüfe, ob Docker läuft und ob in der Compose-Datei die Zeile "/var/run/docker.sock:/var/run/docker.sock" bei den Volumes des Tools steht. Danach "docker compose up -d" erneut ausführen.',
            );
        }

        $version = $docker['version'];
        $desktop = preg_match('/^Docker Desktop /', (string) ($version['Platform']['Name'] ?? '')) === 1;

        return new CheckItem(
            'docker',
            'Zugriff auf Docker',
            CheckItem::OK,
            'Docker ' . ($version['Version'] ?? '?') . ' (API ' . ($version['ApiVersion'] ?? '?') . '), ' . $docker['containers'] . ' Container, Docker Desktop: ' . ($desktop ? 'ja' : 'nein'),
            'Das Tool erreicht Docker und sieht die Container dieses Rechners.',
        );
    }

    /**
     * @param array{exists: bool, writable: bool, error: ?string} $result
     */
    public static function writable(string $id, string $title, string $what, array $result, bool $required = true): CheckItem
    {
        if ($result['exists'] && $result['writable']) {
            return new CheckItem($id, $title, CheckItem::OK, "{$what} ist vorhanden und beschreibbar", "Das Tool kann hier speichern.");
        }

        return new CheckItem(
            $id,
            $title,
            $required ? CheckItem::ERROR : CheckItem::WARN,
            $result['exists'] ? "{$what} ist nicht beschreibbar" . ($result['error'] !== null ? ' (' . $result['error'] . ')' : '') : "{$what} fehlt",
            $required ? "Ohne diesen Ort kann das Tool nichts speichern - Einstellungen, Prüfergebnisse oder Backups gehen verloren oder funktionieren nicht." : 'Das Tool läuft auch so, kann hier aber nichts speichern.',
            "Binde den Ort in der Compose-Datei ein (Volume oder Ordner) und starte neu. Bei einem Ordner auf dem Rechner: Schreibrechte für Docker/Benutzer prüfen.",
        );
    }

    /**
     * @param array{exists: bool, readable: bool, writable: bool} $config config.yaml
     * @param array{exists: bool, readable: bool, writable: bool} $secrets secrets.env
     */
    public static function configFiles(array $config, array $secrets): CheckItem
    {
        if (!$config['exists'] || !$config['readable']) {
            return new CheckItem(
                'write_config',
                'Einstellungsdateien',
                CheckItem::ERROR,
                $config['exists'] ? 'config.yaml ist nicht lesbar' : 'config.yaml fehlt',
                'Die Datei config.yaml enthält die Startwerte des Tools.',
                'Prüfe, ob der Ordner "config" eingebunden ist (Compose: "./config:/config"). Beim ersten Start legt das Tool die Dateien selbst an.',
            );
        }
        if (!$secrets['exists'] || !$secrets['writable']) {
            return new CheckItem(
                'write_config',
                'Einstellungsdateien',
                CheckItem::WARN,
                $secrets['exists'] ? 'config.yaml ist lesbar, secrets.env ist nicht beschreibbar' : 'config.yaml ist lesbar, secrets.env fehlt',
                'Zugangsdaten wie der n8n-Schlüssel werden in secrets.env abgelegt. Ist sie nicht beschreibbar, kann das Dashboard sie nicht speichern.',
                'Gib der Datei Schreibrechte, oder trage Schlüssel von Hand ein (Zeile NAME=Wert).',
            );
        }

        return new CheckItem('write_config', 'Einstellungsdateien', CheckItem::OK, 'config.yaml ist lesbar, secrets.env ist beschreibbar', 'Einstellungen und Zugangsdaten können gelesen und gespeichert werden.');
    }

    public static function disk(int $free, int $total): CheckItem
    {
        $summary = 'Frei: ' . Format::bytes($free) . ($total > 0 ? ' von ' . Format::bytes($total) : '');

        if ($free < self::DISK_ERROR_BYTES) {
            return new CheckItem('disk', 'Freier Speicherplatz', CheckItem::ERROR, $summary, 'Backups und heruntergeladene Images brauchen Platz. Mit so wenig Platz scheitern Updates und Sicherungen.', 'Schaffe Platz: nicht benutzte Images und Container entfernen ("docker system df" zeigt, was Platz braucht), alte Backups löschen.');
        }
        if ($free < self::DISK_WARN_BYTES) {
            return new CheckItem('disk', 'Freier Speicherplatz', CheckItem::WARN, $summary, 'Backups und neue Images (KI-Modelle besonders) brauchen mehrere GB. Es wird eng.', 'Schaffe Platz, bevor du größere Updates machst ("docker system df" zeigt, was Platz braucht).');
        }

        return new CheckItem('disk', 'Freier Speicherplatz', CheckItem::OK, $summary, 'Genug Platz für Backups und Updates.');
    }

    /**
     * @param array<string, bool> $resolved host => resolved
     */
    public static function dns(array $resolved): CheckItem
    {
        $failed = array_keys(array_filter($resolved, static fn (bool $ok): bool => !$ok));
        if ($failed === []) {
            return new CheckItem('dns', 'Namensauflösung (DNS)', CheckItem::OK, count($resolved) . ' von ' . count($resolved) . ' Registry-Namen werden aufgelöst', 'Das Tool findet die Registries im Internet.');
        }

        return new CheckItem(
            'dns',
            'Namensauflösung (DNS)',
            count($failed) === count($resolved) ? CheckItem::ERROR : CheckItem::WARN,
            'Nicht auflösbar: ' . implode(', ', $failed),
            'Ohne Namensauflösung kann das Tool nicht nachsehen, ob es neue Versionen gibt.',
            'Prüfe die Internetverbindung und den DNS-Server von Docker (Docker Desktop: Einstellungen → Netzwerk; VPN oder Webfilter pausieren und erneut prüfen).',
        );
    }

    /**
     * @param array<string, array{status: ?int, ms: int, date: ?int, error: ?string}> $heads registry host => answer
     */
    public static function registries(array $heads, bool $proxySet): CheckItem
    {
        $reachable = array_filter($heads, static fn (array $h): bool => $h['status'] !== null);
        $lines = [];
        foreach ($heads as $host => $h) {
            $lines[] = $host . ' ' . ($h['status'] === null ? 'nicht erreichbar' : $h['ms'] . ' ms');
        }
        $summary = implode('; ', $lines);
        $proxy = $proxySet ? ' Auf dem Rechner ist ein Proxy eingestellt (Umgebungsvariable HTTP_PROXY/HTTPS_PROXY): Er muss diese Adressen durchlassen.' : '';

        if ($reachable === []) {
            return new CheckItem('registries', 'Registries im Internet', CheckItem::ERROR, $summary, 'Keine der Registries antwortet. Das Tool kann nicht prüfen, ob es neue Versionen gibt.' . $proxy, 'Prüfe die Internetverbindung des Rechners und von Docker, eine Firewall oder einen Proxy.');
        }
        if (count($reachable) < count($heads)) {
            return new CheckItem('registries', 'Registries im Internet', CheckItem::WARN, $summary, 'Nicht alle Registries antworten. Images von den fehlenden können nicht geprüft werden.' . $proxy, 'Prüfe, ob eine Firewall oder ein Filter die genannten Adressen blockiert.');
        }
        $slow = array_filter($reachable, static fn (array $h): bool => $h['ms'] > self::SLOW_MS);
        if ($slow !== []) {
            return new CheckItem('registries', 'Registries im Internet', CheckItem::WARN, $summary, 'Alle antworten, einige aber sehr langsam (über ' . (self::SLOW_MS / 1000) . ' Sekunden). Prüfungen dauern dann lange.' . $proxy, 'Prüfe die Internetverbindung; ein VPN oder Webfilter kann bremsen.');
        }

        return new CheckItem('registries', 'Registries im Internet', CheckItem::OK, $summary, 'Docker Hub, GitHub (ghcr.io), Microsoft (mcr.microsoft.com) und Ollama antworten.');
    }

    /**
     * @param array{bytes: int, seconds: float, image: string}|null $result
     */
    public static function tlsDownload(?array $result, ?string $error): CheckItem
    {
        $title = 'Download-Test (TLS)';
        if ($result === null) {
            $isTls = $error !== null && preg_match('/tls|ssl|bad record|mac|handshake|certificate|reset|eof/i', $error) === 1;

            return new CheckItem(
                'tls_download',
                $title,
                CheckItem::ERROR,
                'Der Download ist gescheitert' . ($error !== null && $error !== '' ? ': ' . $error : ''),
                $isTls
                    ? 'Das ist das bekannte Problem mancher Docker-Desktop-Versionen ("tls: bad record MAC"): größere Downloads brechen ab. Dadurch scheitert auch der erste Build des Tools und das Laden größerer Images.'
                    : 'Ein Stück Daten (wenige MB) konnte nicht sicher aus einer Registry geladen werden. Größere Updates werden dann ebenfalls scheitern.',
                'Siehe README, Abschnitt "Wenn etwas nicht klappt":den Befehl wiederholen, die Basis-Images einzeln mit "docker pull" laden, Docker Desktop aktualisieren oder neu starten, VPN/Webfilter pausieren.',
            );
        }

        $mb = $result['bytes'] / 1e6;
        $speed = $result['seconds'] > 0 ? $mb / $result['seconds'] : 0.0;
        $summary = sprintf('%s MB in %s s (%s MB/s), Prüfsumme stimmt', number_format($mb, 1, ',', '.'), number_format($result['seconds'], 1, ',', '.'), number_format($speed, 1, ',', '.'));
        if ($speed < self::SLOW_MB_PER_SECOND) {
            return new CheckItem('tls_download', $title, CheckItem::WARN, $summary, 'Der Download klappt, ist aber sehr langsam. Große Updates (KI-Modelle) dauern dann sehr lange.', 'Prüfe die Internetverbindung; ein VPN oder Webfilter kann bremsen.');
        }

        return new CheckItem('tls_download', $title, CheckItem::OK, $summary, 'Ein Datenpaket wurde fehlerfrei und mit richtiger Prüfsumme geladen: das Problem "tls: bad record MAC" tritt hier nicht auf.');
    }

    public static function hostGateway(bool $resolves): CheckItem
    {
        return $resolves
            ? new CheckItem('host_gateway', 'Zugriff auf den Rechner (host.docker.internal)', CheckItem::OK, 'host.docker.internal wird aufgelöst', 'Dienste, die direkt auf dem Rechner laufen (zum Beispiel Ollama), sind für das Tool erreichbar.')
            : new CheckItem('host_gateway', 'Zugriff auf den Rechner (host.docker.internal)', CheckItem::WARN, 'host.docker.internal wird nicht aufgelöst', 'Ohne diesen Namen erreicht das Tool keine Dienste, die auf dem Rechner selbst laufen (zum Beispiel Ollama).', 'In der Compose-Datei muss beim Tool "extra_hosts: host.docker.internal:host-gateway" stehen (steht im Beispiel). Alternativ die Adressen anderer Container verwenden.');
    }

    public static function ollama(?string $version, ?string $error, bool $configured): CheckItem
    {
        $title = 'Ollama';
        if (!$configured) {
            return new CheckItem('ollama', $title, CheckItem::SKIPPED, 'nicht eingerichtet', 'Die Überwachung der KI-Modelle ist aus. Das ist in Ordnung, wenn du Ollama nicht nutzt.');
        }
        if ($version === null) {
            return new CheckItem('ollama', $title, CheckItem::WARN, 'Ollama antwortet nicht' . ($error !== null && $error !== '' ? ' (' . $error . ')' : ''), 'Die KI-Modelle können nicht angezeigt oder geprüft werden.', 'Läuft Ollama? Läuft es auf dem Rechner, nicht im Docker, lautet die Adresse http://host.docker.internal:11434 (nicht localhost). Unter Linux muss Ollama dafür auf 0.0.0.0 lauschen (OLLAMA_HOST=0.0.0.0).');
        }

        return new CheckItem('ollama', $title, CheckItem::OK, 'Ollama ' . $version . ' antwortet', 'Die KI-Modelle können angezeigt und geprüft werden.');
    }

    public static function n8n(?int $workflows, ?string $error, bool $configured, bool $keySet): CheckItem
    {
        $title = 'n8n';
        if (!$configured) {
            return new CheckItem('n8n', $title, CheckItem::SKIPPED, 'nicht eingerichtet', 'Ohne n8n-Anbindung schätzt das Tool nur, was gerade läuft. Das ist in Ordnung, wenn du n8n nicht nutzt.');
        }
        if (!$keySet) {
            return new CheckItem('n8n', $title, CheckItem::WARN, 'die Adresse ist eingetragen, aber der API-Schlüssel fehlt', 'Ohne Schlüssel darf das Tool n8n nicht fragen, welche Workflows laufen.', 'Erzeuge in n8n unter Einstellungen → n8n API einen Schlüssel und trage ihn im Dashboard ein (Einstellungen → Aktivität).');
        }
        if ($workflows === null) {
            return new CheckItem('n8n', $title, CheckItem::WARN, 'n8n antwortet nicht wie erwartet' . ($error !== null && $error !== '' ? ' (' . $error . ')' : ''), 'Das Tool kann nicht anzeigen, welche Workflows bei einem Neustart abgebrochen würden.', 'Prüfe die n8n-Adresse (aus Sicht des Tools, zum Beispiel http://host.docker.internal:5678) und den API-Schlüssel.');
        }

        return new CheckItem('n8n', $title, CheckItem::OK, "n8n antwortet, {$workflows} Workflows", 'Adresse und Schlüssel stimmen.');
    }

    /**
     * @param array<string, array{status: ?int, ms: int, date: ?int, error: ?string}> $heads label => answer (label = "Kanal 1", ...)
     */
    public static function ntfy(array $heads): CheckItem
    {
        $title = 'Benachrichtigungen (ntfy)';
        if ($heads === []) {
            return new CheckItem('ntfy', $title, CheckItem::SKIPPED, 'nicht eingerichtet', 'Es sind keine Handy-Nachrichten eingerichtet. Das ist eine Zusatz-Funktion.');
        }
        $down = array_keys(array_filter($heads, static fn (array $h): bool => $h['status'] === null));
        if ($down !== []) {
            return new CheckItem('ntfy', $title, CheckItem::WARN, 'nicht erreichbar: ' . implode(', ', $down), 'Der Server für die Handy-Nachrichten antwortet nicht. Meldungen kommen so nicht an.', 'Prüfe die Adresse und ob der ntfy-Server läuft und vom Tool aus erreichbar ist (zum Beispiel http://host.docker.internal:2586).');
        }

        return new CheckItem('ntfy', $title, CheckItem::OK, count($heads) === 1 ? 'der Server antwortet' : 'alle ' . count($heads) . ' Server antworten', 'Es wird nur geprüft, ob der Server antwortet - gesendet wird nichts.');
    }

    /**
     * @param int|null $skewSeconds registry's clock minus own clock (positive: own clock is behind); null if unknown
     */
    public static function clock(?int $skewSeconds): CheckItem
    {
        $title = 'Uhrzeit';
        if ($skewSeconds === null) {
            return new CheckItem('clock', $title, CheckItem::SKIPPED, 'nicht prüfbar (keine Registry hat geantwortet)', 'Die Uhr wird mit der Uhrzeit der Registries verglichen.');
        }
        $abs = abs($skewSeconds);
        $summary = $abs < 2 ? 'Die Uhr geht richtig (Abweichung unter 2 Sekunden)' : 'Abweichung zur Registry-Uhr: ' . self::duration($abs) . ($skewSeconds > 0 ? ' (die eigene Uhr geht nach)' : ' (die eigene Uhr geht vor)');

        if ($abs >= self::CLOCK_ERROR_SECONDS) {
            return new CheckItem('clock', $title, CheckItem::ERROR, $summary, 'Eine so falsche Uhr führt zu Fehlern bei verschlüsselten Verbindungen und Anmelde-Tokens der Registries.', 'Stelle die Uhr des Rechners richtig (automatische Zeit einschalten). Bei Docker Desktop hilft oft ein Neustart von Docker.');
        }
        if ($abs >= self::CLOCK_WARN_SECONDS) {
            return new CheckItem('clock', $title, CheckItem::WARN, $summary, 'Die Uhr geht merklich falsch. Zeiten im Dashboard und Wartezeiten für neue Versionen stimmen dann nicht.', 'Stelle die Uhr des Rechners richtig (automatische Zeit einschalten). Bei Docker Desktop hilft oft ein Neustart von Docker.');
        }

        return new CheckItem('clock', $title, CheckItem::OK, $summary, 'Zeitangaben und Wartezeiten stimmen.');
    }

    /**
     * @param array{version: string, commit: ?string, php: string, missing_extensions: string[], missing_tables: string[], database_ok: bool, heartbeat: ?int} $tool
     * @return CheckItem[]
     */
    public static function tool(array $tool, int $now): array
    {
        $items = [];
        $items[] = new CheckItem('tool_version', 'Das Tool selbst', CheckItem::OK, 'Version ' . $tool['version'] . ($tool['commit'] !== null ? ' (' . $tool['commit'] . ')' : '') . ', PHP ' . $tool['php'], 'Das ist die Version, die gerade läuft.');

        $items[] = $tool['missing_extensions'] === []
            ? new CheckItem('tool_php', 'PHP-Erweiterungen', CheckItem::OK, 'alle nötigen Erweiterungen sind da', 'Das Tool hat, was es zum Arbeiten braucht.')
            : new CheckItem('tool_php', 'PHP-Erweiterungen', CheckItem::ERROR, 'fehlen: ' . implode(', ', $tool['missing_extensions']), 'Ohne diese Teile von PHP kann das Tool nicht richtig arbeiten.', 'Das Image wurde nicht wie vorgesehen gebaut: neu bauen mit "docker compose build --no-cache".');

        if ($tool['missing_tables'] !== [] || !$tool['database_ok']) {
            $items[] = new CheckItem(
                'tool_database',
                'Datenbank des Tools',
                CheckItem::ERROR,
                $tool['missing_tables'] !== [] ? 'Tabellen fehlen: ' . implode(', ', $tool['missing_tables']) : 'die Datenbank meldet einen Fehler',
                'In der Datenbank liegen die im Dashboard gespeicherten Einstellungen und Prüfergebnisse.',
                'Sichere das Volume "…-data" und lege es neu an (die Einstellungen müssen dann neu gemacht werden), oder melde den Fehler mit dem Diagnosebericht.',
            );
        } else {
            $items[] = new CheckItem('tool_database', 'Datenbank des Tools', CheckItem::OK, 'in Ordnung', 'Einstellungen und Prüfergebnisse werden sicher gespeichert.');
        }

        $beat = $tool['heartbeat'];
        if ($beat === null) {
            $items[] = new CheckItem('tool_scheduler', 'Hintergrunddienst (Scheduler)', CheckItem::WARN, 'noch kein Lebenszeichen', 'Der Scheduler prüft regelmäßig im Hintergrund und sendet Meldungen. Er hat sich noch nie gemeldet.', 'Läuft der zweite Container ("…-scheduler")? In Docker Desktop unter "Containers" nachsehen und ihn bei Bedarf starten.');
        } elseif ($now - $beat > self::HEARTBEAT_WARN_SECONDS) {
            $items[] = new CheckItem('tool_scheduler', 'Hintergrunddienst (Scheduler)', CheckItem::WARN, 'zuletzt aktiv vor ' . self::duration($now - $beat), 'Der Scheduler meldet sich normalerweise jede Minute. Er läuft vermutlich nicht mehr.', 'Sieh in der Protokollansicht oder in Docker Desktop (Container "…-scheduler") nach, warum er steht, und starte ihn neu.');
        } else {
            $items[] = new CheckItem('tool_scheduler', 'Hintergrunddienst (Scheduler)', CheckItem::OK, 'zuletzt aktiv vor ' . self::duration(max(0, $now - $beat)), 'Der Scheduler läuft und prüft planmäßig.');
        }

        return $items;
    }

    public static function duration(int $seconds): string
    {
        return match (true) {
            $seconds < 120 => $seconds . ' Sekunden',
            $seconds < 7200 => intdiv($seconds, 60) . ' Minuten',
            $seconds < 172800 => intdiv($seconds, 3600) . ' Stunden',
            default => intdiv($seconds, 86400) . ' Tagen',
        };
    }
}
