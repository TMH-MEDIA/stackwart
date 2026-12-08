<?php

/**
 * System check page. Variables: $task (?array, latest background task), $running (bool), $report (?App\Check\CheckReport, the last result),
 * $flash (?string), $flashOk (bool), $berlin (callable int -> "d.m.Y H:i"). The anti-forgery field is added by Csrf::inject.
 */

use App\Check\CheckItem;
use App\Check\SystemCheck;

$h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$labels = [CheckItem::OK => 'OK', CheckItem::WARN => 'Warnung', CheckItem::ERROR => 'Fehler', CheckItem::SKIPPED => 'übersprungen'];
$taskStates = ['pending' => 'wartet', 'running' => 'läuft ...', 'done' => 'fertig', 'failed' => 'Fehler', 'skipped' => 'übersprungen'];
?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Systemprüfung - Stackwart</title>
<style>
  body { font-family: -apple-system, Segoe UI, Roboto, sans-serif; margin: 2rem; color: #1a1a1a; background: #fafafa; max-width: 960px; }
  h1 { margin-bottom: 0.3rem; }
  h2 { font-size: 1.1rem; margin: 1.6rem 0 0.4rem; }
  nav.top { display: flex; gap: 1rem; margin-bottom: 1rem; font-size: 0.95rem; }
  .box { background: #fff; border: 1px solid #e3e3e3; border-radius: 8px; padding: 0.8rem 1.2rem; margin: 1rem 0; }
  .muted { color: #666; font-size: 0.9rem; }
  .flash { padding: 0.7rem 1rem; border-radius: 6px; margin: 1rem 0; }
  .flash-ok { background: #e3f6e3; color: #1a7a1a; }
  .flash-error { background: #fde0e0; color: #a11; }
  .verdict { font-size: 1.15rem; font-weight: 600; padding: 0.8rem 1.2rem; border-radius: 8px; margin: 1rem 0; }
  .verdict.v-ok { background: #e3f6e3; color: #1a7a1a; }
  .verdict.v-warn { background: #fff4d6; color: #7a5a00; }
  .verdict.v-error { background: #fde0e0; color: #a11; }
  .item { border-top: 1px solid #eee; padding: 0.6rem 0; }
  .item:first-child { border-top: 0; }
  .chip { display: inline-block; min-width: 5.2rem; text-align: center; font-size: 0.8rem; font-weight: 600; padding: 0.1rem 0.5rem; border-radius: 10px; margin-right: 0.5rem; }
  .chip.s-ok { background: #e3f6e3; color: #1a7a1a; }
  .chip.s-warn { background: #fff4d6; color: #7a5a00; }
  .chip.s-error { background: #fde0e0; color: #a11; }
  .chip.s-skipped { background: #eee; color: #666; }
  .item p { margin: 0.25rem 0 0 0; }
  .remedy { background: #f3f7fc; border-left: 3px solid #1a5ba1; padding: 0.4rem 0.7rem; margin-top: 0.4rem !important; }
  button, a.button { cursor: pointer; padding: 0.4rem 1rem; border-radius: 4px; border: 1px solid #ccc; background: #fff; font: inherit; text-decoration: none; color: inherit; display: inline-block; }
  button.primary { background: #1a5ba1; color: #fff; border-color: #1a5ba1; }
  button[disabled] { opacity: 0.6; cursor: default; }
  ul.steps { margin: 0.3rem 0; padding-left: 1.2rem; }
  @media (max-width: 800px) { body { margin: 0.8rem; } }
</style>
</head>
<body>
<nav class="top"><a href="index.php">&larr; Dashboard</a><a href="?logs=1">Protokolle</a><a href="?diag=1">Diagnosebericht</a></nav>
<h1>Systemprüfung</h1>
<p class="muted">Schaut nach, ob alles da ist, was das Tool braucht: Zugriff auf Docker, Schreibrechte, Platz, Netz und Registries, der bekannte Download-Fehler von Docker Desktop (&bdquo;tls: bad record MAC&ldquo;), eingerichtete Dienste, Uhrzeit. <strong>Es wird nichts verändert</strong> (die Schreibtests legen eine kleine Datei an und löschen sie sofort wieder), und der Download-Test lädt nur ein Paket zum Messen herunter, ohne es in Docker abzulegen. Die Prüfung dauert bis zu einer Minute und läuft im Hintergrund.</p>

<?php if ($flash !== null && $flash !== ''): ?>
  <div class="flash <?= $flashOk ? 'flash-ok' : 'flash-error' ?>"><?= $h($flash) ?></div>
<?php endif; ?>

<form method="post" action="index.php">
  <input type="hidden" name="action" value="start-system-check">
  <button type="submit" class="primary" <?= $running ? 'disabled' : '' ?>><?= $running ? 'Prüfung läuft ...' : ($report === null ? 'Prüfung starten' : 'Prüfung erneut starten') ?></button>
</form>

<?php if ($running): ?>
  <div class="box" id="progress">
    <strong>Prüfung läuft</strong> (seit <?= $h($berlin((int) $task['startedAt'])) ?> Uhr). Die Seite zeigt das Ergebnis von selbst, sobald sie fertig ist.
    <ul class="steps" id="steps">
      <?php foreach ((array) ($task['items'] ?? []) as $item): ?>
        <li><?= $h((string) $item['name']) ?> &ndash; <?= $h($taskStates[$item['state']] ?? (string) $item['state']) ?><?= ($item['message'] ?? '') !== '' ? ': ' . $h((string) $item['message']) : '' ?></li>
      <?php endforeach; ?>
    </ul>
  </div>
<?php elseif ($task !== null && in_array($task['status'], ['failed', 'interrupted'], true)): ?>
  <div class="flash flash-error">Die letzte Prüfung ist nicht zu Ende gelaufen<?= !empty($task['error']) ? ': ' . $h((string) $task['error']) : ' (der Vorgang wurde unterbrochen)' ?>. Bitte noch einmal starten.</div>
<?php endif; ?>

<?php if ($report !== null): ?>
  <?php
  $problems = $report->problems();
  $class = $report->errorCount() > 0 ? 'v-error' : ($problems !== [] ? 'v-warn' : 'v-ok');
  ?>
  <div class="verdict <?= $class ?>"><?= $h($report->verdict()) ?></div>
  <p class="muted">Ergebnis vom <?= $h($berlin($report->finishedAt)) ?> Uhr<?= $running ? ' (die neue Prüfung läuft noch)' : '' ?>.</p>

  <?php
  $byStep = [];
  foreach ($report->items as $item) {
      $byStep[SystemCheck::STEP_OF[$item->id] ?? 'tool'][] = $item;
  }
  ?>
  <?php foreach (SystemCheck::STEPS as $stepId => $stepTitle): ?>
    <?php if (empty($byStep[$stepId])) { continue; } ?>
    <h2><?= $h($stepTitle) ?></h2>
    <div class="box">
      <?php foreach ($byStep[$stepId] as $item): ?>
        <div class="item" id="check-<?= $h($item->id) ?>">
          <span class="chip s-<?= $h($item->status) ?>"><?= $h($labels[$item->status] ?? $item->status) ?></span>
          <?php if ($item->title !== $stepTitle): ?><strong><?= $h($item->title) ?></strong> &ndash; <?php endif; ?><?= $h($item->summary) ?>
          <?php if ($item->explanation !== ''): ?><p class="muted"><?= $h($item->explanation) ?></p><?php endif; ?>
          <?php if ($item->remedy !== '' && $item->isProblem()): ?><p class="remedy"><strong>Was tun:</strong> <?= $h($item->remedy) ?></p><?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endforeach; ?>
  <p class="muted">Das Ergebnis steht auch im <a href="?diag=1">Diagnosebericht</a> (ohne Adressen und Pfade). Wenn ein Punkt nicht zu lösen ist, hilft die Protokollansicht: <a href="?logs=1">Protokolle ansehen</a>.</p>
<?php elseif (!$running): ?>
  <div class="box muted">Es gibt noch kein Ergebnis. Mit &bdquo;Prüfung starten&ldquo; geht es los.</div>
<?php endif; ?>

<?php if ($running): ?>
<script>
  (function () {
    var states = { pending: 'wartet', running: 'läuft ...', done: 'fertig', failed: 'Fehler', skipped: 'übersprungen' };
    var list = document.getElementById('steps');
    function render(items) {
      var frag = document.createDocumentFragment();
      (items || []).forEach(function (item) {
        var li = document.createElement('li');
        li.textContent = item.name + ' – ' + (states[item.state] || item.state) + (item.message ? ': ' + item.message : '');
        frag.appendChild(li);
      });
      list.replaceChildren(frag);
    }
    function poll() {
      fetch('index.php?task-status=system-check', { credentials: 'same-origin', cache: 'no-store' })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (data.status !== 'running') { window.location.href = 'index.php?check=1'; return; }
          render(data.items);
          setTimeout(poll, 2000);
        })
        .catch(function () { setTimeout(poll, 5000); });
    }
    setTimeout(poll, 2000);
  })();
</script>
<?php endif; ?>
</body>
</html>
