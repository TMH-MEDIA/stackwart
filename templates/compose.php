<?php

use App\Compose\StackMount;

/**
 * Compose preview page. Variables: $rows (array of ['name' => string, 'plan' => App\Compose\ComposePlan]), $stackMount (the result of StackMount::of()).
 */
$h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

// the same reason for every service (typically: no compose folder mounted) is said once, on top
$commonBlockers = [];
if (count($rows) > 1) {
    $first = $rows[0]['plan']->blockers;
    $same = $first !== [];
    foreach ($rows as $row) {
        $same = $same && $row['plan']->blockers === $first;
    }
    $commonBlockers = $same ? $first : [];
}
?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Compose-Vorschau - Stackwart</title>
<style>
  body { font-family: -apple-system, Segoe UI, Roboto, sans-serif; margin: 2rem; color: #1a1a1a; background: #fafafa; max-width: 1000px; }
  h1 { margin-bottom: 0.3rem; }
  .box { background: #fff; border: 1px solid #e3e3e3; border-radius: 8px; padding: 0.8rem 1.2rem; margin: 1rem 0; }
  .ok { border-left: 5px solid #1a7a1a; }
  .blocked { border-left: 5px solid #c77700; }
  .muted { color: #666; font-size: 0.9rem; }
  code { background: #eee; padding: 0.1rem 0.3rem; border-radius: 3px; font-size: 0.85rem; word-break: break-all; }
  .badge { display: inline-block; padding: 0.1rem 0.5rem; border-radius: 4px; font-size: 0.8rem; font-weight: 600; }
  .badge-ok { background: #e3f6e3; color: #1a7a1a; }
  .badge-warn { background: #fff3cd; color: #8a6100; }
  ul { margin: 0.3rem 0; padding-left: 1.2rem; }
  a.button { padding: 0.4rem 1rem; border-radius: 4px; border: 1px solid #ccc; background: #fff; text-decoration: none; color: inherit; display: inline-block; }
  del { color: #a11; } ins { color: #1a7a1a; text-decoration: none; font-weight: 600; }
</style>
</head>
<body>
<h1>Compose-Vorschau</h1>
<p class="muted">Zeigt, was sich ändern müsste, um neue Versionen in Diensten einzuspielen, die von Compose verwaltet werden. <strong>Diese Seite ändert nichts.</strong></p>
<p class="muted"><?= $h(StackMount::describe($stackMount['state'])) ?></p>
<?php if ($commonBlockers !== []): ?>
  <div class="box blocked">
    <p><strong>Warum nicht (gilt für alle unten genannten Dienste):</strong></p>
    <ul><?php foreach ($commonBlockers as $b): ?><li><?= $h($b) ?></li><?php endforeach; ?></ul>
  </div>
<?php endif; ?>
<p><a class="button" href="index.php">Zurück zum Dashboard</a></p>

<?php if ($rows === []): ?>
  <div class="box">Keine von Compose verwalteten Dienste mit einer neuen, angebotenen Version. Entweder ist alles aktuell, oder neue Versionen warten noch (Versionsregeln).</div>
<?php endif; ?>

<?php foreach ($rows as $row): $plan = $row['plan']; ?>
  <div class="box <?= $plan->canApply() ? 'ok' : 'blocked' ?>">
    <strong><?= $h($row['name']) ?></strong>
    <code><?= $h($plan->fromVersion) ?> &rarr; <?= $h($plan->toVersion) ?></code>
    <?php if ($plan->canApply()): ?><span class="badge badge-ok">bereit</span><?php else: ?><span class="badge badge-warn">nicht möglich</span><?php endif; ?>
    <span class="muted">(Projekt <?= $h($plan->project) ?>, Dienst <?= $h($plan->service) ?>)</span>

    <?php if (($row['sharedWith'] ?? []) !== []): ?>
      <p class="muted"><span class="badge badge-warn">gemeinsame Version</span>
        Dieselbe Einstellung gilt auch für <?= $h(implode(', ', $row['sharedWith'])) ?> - diese Dienste werden nur zusammen auf die neue Version gestellt (beim nächsten Neustart eines davon zieht er sonst die neue Version ohne Vorbereitung).</p>
    <?php endif; ?>

    <?php if ($plan->changes !== []): ?>
      <p>Das würde geändert:</p>
      <ul>
        <?php foreach ($plan->changes as $c): ?>
          <li><code><?= $h($c->describe()) ?></code><br>
            <del><?= $h($c->old) ?></del> &rarr; <ins><?= $h($c->new) ?></ins>
            <span class="muted">(<?= $h($c->file) ?>)</span></li>
        <?php endforeach; ?>
      </ul>
      <?php if ($plan->canApply()): ?>
        <p class="muted">Danach würde der Dienst <code><?= $h($plan->service) ?></code> mit Compose neu gestartet (<code>up -d --no-deps <?= $h($plan->service) ?></code>), geprüft und bei einem Fehler samt Datei zurückgesetzt - vorher mit Sicherungskopie der Datei und Backup des Dienstes. Eingespielt wird im Update-Plan auf der Startseite.</p>
      <?php endif; ?>
    <?php endif; ?>

    <?php if ($plan->blockers !== [] && $commonBlockers === []): ?>
      <p><strong>Warum nicht:</strong></p>
      <ul><?php foreach ($plan->blockers as $b): ?><li><?= $h($b) ?></li><?php endforeach; ?></ul>
    <?php endif; ?>

    <?php if ($plan->warnings !== []): ?>
      <p class="muted"><strong>Hinweise:</strong></p>
      <ul class="muted"><?php foreach ($plan->warnings as $w): ?><li><?= $h($w) ?></li><?php endforeach; ?></ul>
    <?php endif; ?>
  </div>
<?php endforeach; ?>
</body>
</html>
