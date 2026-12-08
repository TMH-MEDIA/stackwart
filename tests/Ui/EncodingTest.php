<?php

declare(strict_types=1);

namespace App\Tests\Ui;

use PHPUnit\Framework\TestCase;

/**
 * The texts people read are German with real umlauts (Prüfung, übernehmen, Größe), in UTF-8 without
 * a byte order mark, and every complete HTML page says so.
 */
final class EncodingTest extends TestCase
{
    /** transcriptions (ae/oe/ue/ss) that must not come back in a text a person reads */
    private const TRANSCRIBED = [
        'aendern', 'aendert', 'Aenderungen', 'Aktivitaet', 'Anfuehrungszeichen', 'ausfuehren', 'ausgewaehlten', 'ausser',
        'auswaehlen', 'beschaeftigt', 'bestaetigen', 'Dafuer', 'durchfuehren', 'Durchfuehren', 'durchgefuehrt', 'einfuegen',
        'Eintraege', 'enthaelt', 'fuehrt', 'fuer', 'Fuer', 'geaendert', 'gegenueber', 'gehoert', 'geprueft', 'Geprueft',
        'Groesse', 'gross', 'grosser', 'heisst', 'Hinzufuegen', 'hinzugefuegt', 'hoechstens', 'Kanaele', 'koennen', 'kuenftig',
        'laedt', 'laenger', 'laesst', 'laeuft', 'Laeuft', 'liesse', 'Loesungen', 'moechte', 'moeglich', 'Moeglichkeiten',
        'muessen', 'muesste', 'naechsten', 'Naechster', 'naechstes', 'noetig', 'oeffentlich', 'oeffentliche', 'Passwoerter',
        'pruefbar', 'pruefe', 'pruefen', 'Pruefen', 'Pruefergebnis', 'prueft', 'Pruefung', 'Rueckfrage', 'rueckgaengig',
        'schaetzt', 'Schaetzung', 'Schluessel', 'schreibgeschuetzt', 'spaeter', 'Staende', 'standardmaessig', 'traegt', 'ueber',
        'uebernehmen', 'Uebernehmen', 'uebernimmt', 'uebernommen', 'ueberschreibt', 'Uebersicht', 'ueberspringe',
        'ueberspringen', 'Ueberspringen', 'uebersprungen', 'ueberwachen', 'ueberwacht', 'ueberwachte', 'ueberwachter',
        'Ueberwachung', 'Ueberwachungsliste', 'uebrigen', 'umhaengen', 'unberuehrt', 'Ungueltige', 'Ungueltiger', 'unterstuetzt',
        'unveraenderlichen', 'unveraenderlicher', 'unveraendert', 'veraendert', 'verfuegbar', 'VERFUEGBAR', 'veroeffentlicht',
        'veroeffentlichte', 'Veroeffentlichung', 'verraet', 'vollstaendig', 'Vorgaenge', 'waehlen', 'Waehrend', 'waehrend',
        'waehrenddessen', 'waere', 'wuerde', 'wuerden', 'Zeilenumbrueche', 'Zurueck', 'zurueckgedreht', 'zurueckgerollt',
        'zurueckgesetzt', 'zurueckkommt', 'zuruecksetzen', 'zuruecksetzt',
    ];

    /**
     * @return string[]
     */
    private static function sourceFiles(): array
    {
        $root = dirname(__DIR__, 2);
        $files = [$root . '/public/index.php'];
        foreach (['templates', 'src', 'bin'] as $dir) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        }

        return $files;
    }

    public function testEveryFileIsValidUtf8WithoutByteOrderMark(): void
    {
        foreach (self::sourceFiles() as $file) {
            $text = (string) file_get_contents($file);
            self::assertStringStartsNotWith("\xEF\xBB\xBF", $text, "BOM in {$file}");
            self::assertSame(1, preg_match('//u', $text), "not valid UTF-8: {$file}");
        }
    }

    public function testCompleteHtmlPagesDeclareUtf8(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (['public/index.php', 'templates/auth.php', 'templates/compose.php', 'templates/diagnostics.php', 'templates/setup.php'] as $page) {
            self::assertStringContainsString('<meta charset="utf-8">', (string) file_get_contents($root . '/' . $page), $page);
        }
    }

    public function testNoTranscribedUmlautsInTextsPeopleRead(): void
    {
        $pattern = '/(?<![A-Za-z0-9_$])(' . implode('|', array_map('preg_quote', self::TRANSCRIBED)) . ')(?![A-Za-z0-9_])/';
        $found = [];
        foreach (self::sourceFiles() as $file) {
            foreach (explode("\n", (string) file_get_contents($file)) as $i => $line) {
                $trimmed = ltrim($line);
                if (preg_match('#^(//|\*|/\*|\#)#', $trimmed) === 1 || str_contains($line, 'legacy-ascii')) {
                    continue; // comments, and the one text kept in the old spelling on purpose
                }
                if (preg_match($pattern, $line, $m) === 1) {
                    $found[] = basename($file) . ':' . ($i + 1) . ' "' . $m[1] . '"';
                }
            }
        }

        self::assertSame([], $found);
    }
}
