<?php

declare(strict_types=1);

namespace App\Diagnostics;

/**
 * "Bericht per E-Mail senden": a mailto: link whose body holds a compact, readable text version of the
 * diagnostic report and asks to attach the downloaded report file. A mailto: link cannot attach a file (there is
 * no standard for it) and can only be so long (mail programs and browsers cut long ones - on Windows around 2000
 * characters), so the text is shortened to a safe length AFTER encoding. The page downloads the complete JSON
 * file (the one to attach) and puts the same text on the clipboard.
 */
final class DiagnosticMail
{
    /** where reports go - the one place that knows the address */
    public const ADDRESS = 'kontakt@tmh-media.info';
    public const SUBJECT = 'Stackwart Diagnosebericht';

    /** upper limit for the whole link, "mailto:" and subject included */
    public const MAX_LINK_LENGTH = 1800;

    public const CUT_NOTE = '… (gekürzt - der vollständige Bericht steht in der angehängten Datei)';
    public const PASTE_HINT = "\n\n(Der vollständige Bericht liegt außerdem in der Zwischenablage - falls der Anhang nicht klappt: hier einfügen mit Strg+V.)";

    /** The name of the file the page offers: with the date of the report, e.g. stackwart-diagnose-2026-10-29.json */
    public static function fileName(array $report): string
    {
        $date = substr((string) ($report['created_at'] ?? ''), 0, 10);

        return 'stackwart-diagnose-' . (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : gmdate('Y-m-d')) . '.json';
    }

    /** The sentence at the top of the mail - it is never cut off. */
    public static function attachSentence(string $fileName): string
    {
        return "Bitte die heruntergeladene Datei {$fileName} anhängen (aus dem Download-Ordner hineinziehen).";
    }

    /**
     * The report as plain text for people: versions, the services with state and errors, the last run.
     *
     * @param array<string, mixed> $report DiagnosticReport::build()
     */
    public static function summary(array $report): string
    {
        $lines = ['Stackwart Diagnosebericht (Kurzfassung)'];
        $privacy = (array) ($report['privacy'] ?? []);
        $lines[] = 'Erstellt: ' . ($report['created_at'] ?? '?') . ' | Containernamen: ' . (($privacy['container_names'] ?? '') === 'included' ? 'echt' : 'ersetzt');

        $docker = (array) ($report['docker'] ?? []);
        $tool = (array) ($report['tool'] ?? []);
        $system = (array) ($report['system'] ?? []);
        $lines[] = 'Tool ' . ($tool['version'] ?? '?') . ', PHP ' . ($system['php_version'] ?? '?')
            . ' | Docker ' . ($docker['engine_version'] ?? '?') . ' (' . ($docker['platform'] ?? '?') . ', ' . ($docker['os'] ?? '?') . '/' . ($docker['arch'] ?? '?') . ')';

        $desktop = $report['docker_desktop'] ?? null;
        if (is_array($desktop) && ($desktop['is_docker_desktop'] ?? false)) {
            $lines[] = 'Docker Desktop ' . ($desktop['installed'] ?? '?') . (($desktop['update_available'] ?? false) ? ' -> ' . ($desktop['latest'] ?? '?') . ' verfügbar' : ' (aktuell)');
        }

        $lines[] = 'Letzte Prüfung: ' . ($report['last_check'] ?? 'noch nie');

        $services = (array) ($report['services'] ?? []);
        $lines[] = '';
        $lines[] = 'Dienste (' . count($services) . '):';
        foreach ($services as $c) {
            $parts = [
                $c['name'] ?? '?',
                $c['image'] ?? '?',
                ($c['state'] ?? '?') . (($c['managed_by_compose'] ?? false) ? ', Compose' : ''),
                $c['check_result'] ?? 'nicht geprüft',
            ];
            if ($c['update_available'] ?? false) {
                $parts[] = 'Update' . (isset($c['newer_version']) ? ' ' . ($c['version_in_use'] ?? '?') . ' -> ' . $c['newer_version'] : '');
            }
            foreach (['cannot_apply_because' => 'nicht automatisch', 'detail' => 'Hinweis', 'error' => 'FEHLER'] as $key => $label) {
                if (isset($c[$key]) && $c[$key] !== '') {
                    $parts[] = $label . ': ' . $c[$key];
                }
            }
            $lines[] = '- ' . implode(' | ', array_map('strval', $parts));
        }

        $run = $report['last_run'] ?? null;
        $lines[] = '';
        if (is_array($run)) {
            $lines[] = 'Letzter Update-Lauf: ' . ($run['status'] ?? '?') . ' seit ' . ($run['started'] ?? '?');
            foreach ((array) ($run['items'] ?? []) as $item) {
                $lines[] = '- ' . ($item['name'] ?? '?') . ': ' . ($item['state'] ?? '?') . (($item['message'] ?? '') !== '' ? ' - ' . $item['message'] : '');
            }
        } else {
            $lines[] = 'Letzter Update-Lauf: keiner';
        }

        $problems = array_filter((array) ($report['backups'] ?? []), static fn ($b): bool => ($b['status'] ?? 'success') !== 'success');
        if ($problems !== []) {
            $lines[] = '';
            $lines[] = 'Backups mit Problemen:';
            foreach ($problems as $b) {
                $lines[] = '- ' . ($b['container'] ?? '?') . ': ' . ($b['status'] ?? '?') . (isset($b['error']) ? ' - ' . $b['error'] : '');
            }
        }

        return implode("\n", $lines);
    }

    /**
     * The mailto: link. Never longer than MAX_LINK_LENGTH; if the text had to be cut, it says so at the end.
     * Cut only between whole characters (never inside a multi-byte character or a %XX sequence), and
     * preferably at the end of a line.
     *
     * @param array<string, mixed> $report
     */
    public static function mailtoUrl(array $report, ?string $fileName = null, int $maxLength = self::MAX_LINK_LENGTH): string
    {
        $prefix = 'mailto:' . self::ADDRESS . '?subject=' . rawurlencode(self::SUBJECT) . '&body='
            . self::encode(self::attachSentence($fileName ?? self::fileName($report)) . "\n\n");
        $tail = self::encode(self::PASTE_HINT);
        $note = self::encode("\n" . self::CUT_NOTE);

        $text = self::summary($report);
        $whole = self::encode($text);
        if (strlen($prefix) + strlen($whole) + strlen($tail) <= $maxLength) {
            return $prefix . $whole . $tail;
        }

        // too long: keep what fits together with the cut note, whole characters only
        $budget = $maxLength - strlen($prefix) - strlen($note) - strlen($tail);
        $head = '';
        $used = 0;
        foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            $cost = strlen(self::encode($char));
            if ($used + $cost > $budget) {
                break;
            }
            $head .= $char;
            $used += $cost;
        }
        $lastBreak = strrpos($head, "\n");
        if ($lastBreak !== false && $lastBreak > strlen($head) - 300) {
            $head = substr($head, 0, $lastBreak); // end at a line, not in the middle of a word
        }

        return $prefix . self::encode($head) . $note . $tail;
    }

    /** Line breaks as CRLF (what mail programs expect), everything percent-encoded as UTF-8. */
    private static function encode(string $text): string
    {
        return rawurlencode(str_replace("\n", "\r\n", $text));
    }
}
