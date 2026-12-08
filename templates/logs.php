<?php

/**
 * Log page. Variables: $sections (array<role, array<int, {time, level, text}>>), $problem (?string, why no logs could be read),
 * $lines (int), $onlyProblems (bool), $text (string, the plain-text version for save/copy), $fileName (string).
 */
$h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Protokolle - Stackwart</title>
<style>
  body { font-family: -apple-system, Segoe UI, Roboto, sans-serif; margin: 2rem; color: #1a1a1a; background: #fafafa; max-width: 1200px; }
  h1 { margin-bottom: 0.3rem; }
  h2 { font-size: 1.1rem; margin: 1.6rem 0 0.4rem; }
  nav.top { display: flex; gap: 1rem; margin-bottom: 1rem; font-size: 0.95rem; }
  .box { background: #fff; border: 1px solid #e3e3e3; border-radius: 8px; padding: 0.8rem 1.2rem; margin: 1rem 0; }
  .muted { color: #666; font-size: 0.9rem; }
  .flash-error { padding: 0.7rem 1rem; border-radius: 6px; margin: 1rem 0; background: #fde0e0; color: #a11; }
  form.controls { display: flex; flex-wrap: wrap; gap: 1rem; align-items: center; }
  select, button, a.button { padding: 0.35rem 0.8rem; border-radius: 4px; border: 1px solid #ccc; background: #fff; font: inherit; cursor: pointer; text-decoration: none; color: inherit; display: inline-block; }
  button.primary { background: #1a5ba1; color: #fff; border-color: #1a5ba1; }
  pre.log { margin: 0; overflow-x: auto; font: 0.8rem/1.45 ui-monospace, Consolas, monospace; background: #fff; border: 1px solid #e3e3e3; border-radius: 6px; padding: 0.5rem 0; }
  .row { display: block; padding: 0 0.8rem; white-space: pre-wrap; overflow-wrap: anywhere; }
  .row .t { color: #777; margin-right: 0.8rem; }
  .row.error { background: #fde8e8; color: #7a1010; }
  .row.warn { background: #fff6dc; color: #6b4e00; }
  .none { padding: 0.6rem 0.8rem; color: #666; }
  @media (max-width: 800px) { body { margin: 0.8rem; } }
</style>
</head>
<body>
<nav class="top"><a href="index.php">&larr; Dashboard</a><a href="?check=1">Systemprüfung</a><a href="?diag=1">Diagnosebericht</a></nav>
<h1>Protokolle</h1>
<p class="muted">Die letzten Zeilen aus den Protokollen der beiden Tool-Container (Dashboard und Scheduler), direkt von Docker gelesen. Die Zeit in der ersten Spalte ist die Berliner Zeit, zu der Docker die Zeile erhalten hat; Zeitangaben <em>im</em> Text stammen vom jeweiligen Programm und sind meist UTC. <strong>Vor der Anzeige werden Zugangsdaten, Adressen, E-Mail-Adressen und Dateipfade des Rechners entfernt</strong> &ndash; Datei und Zwischenablage enthalten genau den hier gezeigten Text. Es wird nichts verändert.</p>

<form method="get" class="box controls">
  <input type="hidden" name="logs" value="1">
  <label>Zeilen je Container:
    <select name="lines" onchange="this.form.submit()">
      <?php foreach (App\Logs\LogView::LINE_CHOICES as $n): ?>
        <option value="<?= $n ?>" <?= $n === $lines ? 'selected' : '' ?>>letzte <?= $n ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label><input type="checkbox" name="problems" value="1" <?= $onlyProblems ? 'checked' : '' ?> onchange="this.form.submit()"> nur Fehler und Warnungen</label>
  <button type="submit">Neu laden</button>
  <span style="margin-left:auto">
    <button type="button" id="save">Als Datei speichern</button>
    <button type="button" id="copy">In Zwischenablage</button>
    <span class="muted" id="note"></span>
  </span>
</form>

<?php if ($problem !== null): ?>
  <div class="flash-error"><?= $h($problem) ?></div>
<?php endif; ?>

<?php foreach ($sections as $role => $rows): ?>
  <h2><?= $h((string) $role) ?> <span class="muted">(<?= count($rows) ?> Zeilen<?= $onlyProblems ? ', nur Fehler und Warnungen aus den letzten ' . $lines : '' ?>)</span></h2>
  <?php if ($rows === []): ?>
    <div class="box none"><?= $onlyProblems ? 'Keine Fehler oder Warnungen in den letzten ' . $lines . ' Zeilen.' : 'Das Protokoll ist leer.' ?></div>
  <?php else: ?>
    <pre class="log"><?php foreach ($rows as $row): ?><span class="row <?= $h($row['level']) ?>"><?php if ($row['time'] !== ''): ?><span class="t"><?= $h($row['time']) ?></span><?php endif; ?><?= $h($row['text']) ?></span><?php endforeach; ?></pre>
  <?php endif; ?>
<?php endforeach; ?>

<textarea id="plain" hidden><?= $h($text) ?></textarea>
<script>
  (function () {
    var area = document.getElementById('plain');
    var note = document.getElementById('note');
    var fileName = <?= json_encode($fileName, JSON_THROW_ON_ERROR) ?>;
    document.getElementById('save').addEventListener('click', function () {
      var blob = new Blob([area.value], { type: 'text/plain;charset=utf-8' });
      var a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      a.download = fileName;
      document.body.appendChild(a);
      a.click();
      document.body.removeChild(a);
      URL.revokeObjectURL(a.href);
      note.textContent = 'Gespeichert als ' + fileName + ' (Download-Ordner).';
    });
    document.getElementById('copy').addEventListener('click', function () {
      var done = function () { note.textContent = 'Kopiert.'; };
      if (navigator.clipboard) {
        navigator.clipboard.writeText(area.value).then(done, function () { fallback(); done(); });
      } else { fallback(); done(); }
    });
    function fallback() {
      area.hidden = false; area.select(); document.execCommand('copy'); area.hidden = true;
    }
  })();
</script>
</body>
</html>
