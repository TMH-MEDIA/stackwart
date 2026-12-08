<?php

/**
 * Diagnostic report page. Variables: $json (string), $keepNames (bool), $mailto (string), $mailAddress (string), $reportFileName (string),
 * $uploadHost (?string: host of the configured upload address, null = "Direkt senden" does not exist),
 * $flash (?string), $flashOk (bool). The anti-forgery field is added by Csrf::inject.
 */
$h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Diagnosebericht - Stackwart</title>
<style>
  body { font-family: -apple-system, Segoe UI, Roboto, sans-serif; margin: 2rem; color: #1a1a1a; background: #fafafa; max-width: 960px; }
  nav.top { display: flex; gap: 1rem; margin-bottom: 1rem; font-size: 0.95rem; }
  h1 { margin-bottom: 0.3rem; }
  h2 { font-size: 1.1rem; margin: 1.6rem 0 0.4rem; }
  .box { background: #fff; border: 1px solid #e3e3e3; border-radius: 8px; padding: 0.8rem 1.2rem; margin: 1rem 0; }
  .muted { color: #666; font-size: 0.9rem; }
  .flash { padding: 0.7rem 1rem; border-radius: 6px; margin: 1rem 0; }
  .flash-ok { background: #e3f6e3; color: #1a7a1a; }
  .flash-error { background: #fde0e0; color: #a11; }
  textarea { width: 100%; box-sizing: border-box; height: 28rem; font: 0.82rem ui-monospace, Consolas, monospace; padding: 0.6rem; border: 1px solid #ccc; border-radius: 6px; }
  button, a.button { cursor: pointer; padding: 0.4rem 1rem; border-radius: 4px; border: 1px solid #ccc; background: #fff; font: inherit; text-decoration: none; color: inherit; display: inline-block; }
  button.primary, a.button.primary { background: #1a5ba1; color: #fff; border-color: #1a5ba1; }
  ul { margin: 0.3rem 0; padding-left: 1.2rem; }
  code { background: #eee; padding: 0.1rem 0.3rem; border-radius: 3px; font-size: 0.85rem; overflow-wrap: anywhere; }
  @media (max-width: 800px) { body { margin: 0.8rem; } }
</style>
</head>
<body>
<nav class="top"><a href="index.php">&larr; Dashboard</a><a href="?check=1">Systemprüfung</a><a href="?logs=1">Protokolle</a></nav>
<h1>Diagnosebericht</h1>
<p class="muted">Hilft, Fehler in einem anderen Setup zu finden. <strong>Nichts wird von allein gesendet.</strong> Du siehst den Bericht hier komplett und entscheidest, ob und wie du ihn weitergibst: per E-Mail, als Datei (zum Beispiel als Anhang eines GitHub-Issues)<?= $uploadHost !== null ? ' oder &ndash; weil das so eingerichtet ist &ndash; direkt an ' . $h($uploadHost) : '' ?>. Gesendet wird nur nach einem Klick auf die entsprechende Schaltfläche weiter unten.</p>

<?php if ($flash !== null && $flash !== ''): ?>
  <div class="flash <?= $flashOk ? 'flash-ok' : 'flash-error' ?>"><?= $h($flash) ?></div>
<?php endif; ?>

<div class="box">
  <strong>Enthalten:</strong> Versionen (Tool, Docker, Docker Desktop), pro Container Image, Verwaltungsart, Neustart-Richtlinie, Prüfergebnis und Fehlermeldungen, der letzte Update-Lauf, Backup-Status, nicht geheime Einstellungen, das Ergebnis der letzten <a href="?check=1">Systemprüfung</a> (nur die Kurzfassung je Punkt).<br>
  <strong>Nie enthalten:</strong> Umgebungsvariablen, Zugangsdaten und Schlüssel, Logs, Dateipfade, Volume-Inhalte, Adressen der Benachrichtigungs-Kanäle, das Passwort. Adressen, E-Mail-Adressen, Tokens und Benutzernamen werden aus Fehlermeldungen entfernt, private Registries ausgeblendet.
  <?php if ($keepNames): ?><br><strong>Achtung:</strong> Die echten Containernamen sind enthalten.<?php else: ?><br>Containernamen sind durch <code>container-1, container-2 ...</code> ersetzt.<?php endif; ?>
  <br>Bitte trotzdem einmal durchlesen, bevor du den Bericht weitergibst.
</div>

<form method="get" class="muted">
  <input type="hidden" name="diag" value="1">
  <label><input type="checkbox" name="names" value="1" <?= $keepNames ? 'checked' : '' ?> onchange="this.form.submit()"> Echte Containernamen mitsenden (hilft bei der Zuordnung, verrät aber, was du betreibst)</label>
</form>

<h2>Bericht weitergeben</h2>
<p>
  <a class="button primary" id="mail" href="<?= $h($mailto) ?>">Bericht per E-Mail senden</a>
  <a class="button" href="index.php">&larr; Zurück zum Dashboard</a>
</p>
<p class="muted">Ein Klick öffnet eine vorbereitete E-Mail an <code><?= $h($mailAddress) ?></code>, speichert den Bericht als Datei und kopiert ihn in die Zwischenablage. In der E-Mail genügt <strong>eines von beiden</strong>: den Bericht <strong>einfügen (Strg+V)</strong> <em>oder</em> die Datei <strong>anhängen</strong>. Abgeschickt wird erst, wenn du in deinem Mailprogramm auf &bdquo;Senden&ldquo; klickst.</p>

<div class="flash flash-ok" id="done" hidden>
  <strong>&#10003; Erledigt &ndash; jetzt in der E-Mail:</strong>
  <ul>
    <li>Der Bericht ist <strong>in der Zwischenablage</strong>: in den Text der E-Mail klicken und <strong>Strg+V</strong> drücken.</li>
    <li><em>Oder</em> die Datei <code><?= $h($reportFileName) ?></code> anhängen: sie liegt im <strong>Download-Ordner</strong> (im Browser öffnet <strong>Strg+J</strong> die Liste). Anhängen kann nur dein Mailprogramm &ndash; eine Webseite darf aus Sicherheitsgründen keine Datei an eine E-Mail hängen.</li>
  </ul>
  Öffnete sich kein Mailprogramm? Dann schreibe selbst an <code><?= $h($mailAddress) ?></code> und füge den Bericht ein.
</div>

<details class="muted">
  <summary>Andere Wege: nur Datei oder nur Zwischenablage</summary>
  <p>
    <button type="button" id="save">Nur als Datei speichern</button>
    <button type="button" id="copy">Nur in die Zwischenablage kopieren</button>
    <span id="copied"></span>
  </p>
</details>

<?php if ($uploadHost !== null): ?>
  <h2>Direkt senden</h2>
  <details class="box">
    <summary><strong>Bericht an <?= $h($uploadHost) ?> senden ...</strong></summary>
    <form method="post">
      <input type="hidden" name="action" value="send-diagnostics">
      <?php if ($keepNames): ?><input type="hidden" name="names" value="1"><?php endif; ?>
      <textarea name="report" hidden><?= $h($json) ?></textarea>
      <p>Genau der Text aus dem Feld unten (<?= $h((string) strlen($json)) ?> Zeichen) wird per HTTPS an den Rechner <strong><?= $h($uploadHost) ?></strong> geschickt, den dein Administrator dafür eingerichtet hat. Nichts anderes wird mitgesendet, und ohne deinen Klick passiert nichts.</p>
      <p><label><input type="checkbox" name="confirm" value="1" required> Ich habe den Bericht gelesen und bin einverstanden, dass er an <strong><?= $h($uploadHost) ?></strong> gesendet wird.</label></p>
      <p><button type="submit" class="primary">Jetzt an <?= $h($uploadHost) ?> senden</button></p>
    </form>
  </details>
<?php endif; ?>

<h2>Der Bericht</h2>
<textarea id="report" readonly spellcheck="false"><?= $h($json) ?></textarea>
<p><a class="button" href="index.php">&larr; Zurück zum Dashboard</a></p>

<script>
  (function () {
    var area = document.getElementById('report');
    var note = document.getElementById('copied');
    function copyAll(message) {
      area.select();
      var done = function () { note.textContent = message; };
      if (navigator.clipboard) { navigator.clipboard.writeText(area.value).then(done, function () { document.execCommand('copy'); done(); }); }
      else { document.execCommand('copy'); done(); }
    }
    document.getElementById('copy').addEventListener('click', function () { copyAll('Kopiert.'); });
    var fileName = <?= json_encode($reportFileName, JSON_THROW_ON_ERROR) ?>;
    function download() {
      var blob = new Blob([area.value], { type: 'application/json' });
      var a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      a.download = fileName;
      document.body.appendChild(a);
      a.click();
      document.body.removeChild(a);
      URL.revokeObjectURL(a.href);
    }
    // the link itself opens the mail program; on the way the file is downloaded and the report copied
    document.getElementById('mail').addEventListener('click', function () {
      download();
      copyAll('');
      var done = document.getElementById('done');
      done.hidden = false;
      done.scrollIntoView({ block: 'nearest' });
    });
    document.getElementById('save').addEventListener('click', function () {
      download();
      note.textContent = 'Gespeichert als ' + fileName + ' (Download-Ordner).';
    });
  })();
</script>
</body>
</html>
