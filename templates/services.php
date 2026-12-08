<?php

declare(strict_types=1);

use App\Status\DisplayVersion;
use App\Status\ServiceState;

/**
 * "Deine Dienste": one line per container with the version in plain words and
 * one status word. Technical details (digest, compose project, restart policy)
 * are in the expert view.
 *
 * Expects: $statuses, $serviceStates, $anyPinned, $composePlans (see public/index.php).
 */
?>
<h2 id="dienste">Deine Dienste</h2>
<?php if ($statuses === []): ?>
  <p class="muted">Noch keine Prüfung vorhanden bzw. keine Container gefunden.</p>
<?php else: ?>
  <div class="table-wrap">
    <table class="services">
      <tr><th>Dienst</th><th>Version</th><th>Status</th></tr>
      <?php
      // what needs attention first: problems, then updates, then the calm ones, the not checkable and stopped last
      $rank = [ServiceState::ERROR => 0, ServiceState::UPDATE => 1, ServiceState::WAITING => 2, ServiceState::OK => 3, ServiceState::PINNED => 3, ServiceState::NOT_CHECKABLE => 4, ServiceState::STOPPED => 5];
      $ordered = $statuses;
      usort($ordered, static fn ($a, $b): int => ($rank[$serviceStates[$a->name]['key']] ?? 3) <=> ($rank[$serviceStates[$b->name]['key']] ?? 3) ?: strcmp($a->name, $b->name));
      foreach ($ordered as $s): $st = $serviceStates[$s->name]; ?>
        <tr>
          <td><strong><?= h($s->name) ?></strong></td>
          <td><?= h(DisplayVersion::of($s, isset($composePlans[$s->name]) ? $composePlans[$s->name]->fileVersion : null)) ?></td>
          <td>
            <span class="badge <?= h($st['badge']) ?>"<?= $st['title'] !== null ? ' title="' . h($st['title']) . '"' : '' ?>><?= h($st['label']) ?></span>
            <?php if ($st['key'] === ServiceState::UPDATE && $s->version?->newer !== null): ?>
              <span class="muted">&rarr; <?= h($s->version->newer) ?></span>
            <?php elseif ($st['key'] === ServiceState::UPDATE): ?>
              <span class="muted">neuer Stand desselben Tags</span>
            <?php elseif ($st['key'] === ServiceState::ERROR || $st['key'] === ServiceState::NOT_CHECKABLE): ?>
              <span class="muted"><?= h(strlen((string) $st['detail']) > 140 ? substr((string) $st['detail'], 0, 137) . '...' : (string) $st['detail']) ?></span>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </table>
  </div>
  <?php if ($anyPinned): ?>
    <p class="muted"><strong>Feste Version:</strong> Dieser Dienst ist auf eine genaue Programmversion festgelegt und ändert sich nur, wenn jemand die Version bewusst umstellt. Ob es eine neuere Version gibt, zeigt der Update-Plan.</p>
  <?php endif; ?>
<?php endif; ?>
