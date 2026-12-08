<?php

declare(strict_types=1);

use App\Dashboard\Format;
use App\Dashboard\OllamaActions;
use App\Ollama\OllamaModelRow;
use App\Task\TaskKind;

/**
 * "KI-Modelle": the installed Ollama models and the monitored ones, whether each
 * is current (registry check, nothing downloaded) and buttons to load them.
 * Downloads always run as a background task; the page only shows the progress.
 *
 * Expects: $config, $ollamaInstalled, $ollamaStored, $ollamaRows, $ollamaCount,
 * $ollamaPullTask, $ollamaStatusTask, $ollamaPullRunning, $ollamaStatusRunning, $ollamaBusy
 * (see public/index.php).
 */
?>
<h2 id="ki-modelle">KI-Modelle</h2>
<?php if (!$config->ollamaEnabled): ?>
  <div class="plan-box">
    <p class="lead">Die Überwachung der KI-Modelle ist aus.</p>
    <p class="muted">Wenn auf diesem Rechner Ollama läuft, zeigt das Tool hier, welche Modelle installiert sind und ob es neuere Stände gibt &ndash; und lädt sie auf Knopfdruck. Einschalten: <a href="?settings=1#settings-ollama">Einstellungen &rarr; Ollama-Modelle</a> (&bdquo;Überwachung aktiv&ldquo; ankreuzen, Adresse prüfen, speichern).</p>
  </div>
<?php else: ?>
  <p class="muted">
    Ollama unter <code><?= h($config->ollamaHost) ?></code> &middot;
    zuletzt auf neue Stände geprüft: <strong><?= $ollamaStored !== null ? h(berlinTime($ollamaStored['checkedAt'])) . ' Uhr' : 'noch nie' ?></strong>
  </p>

  <?php if (!$ollamaInstalled->reachable): ?>
    <div class="flash flash-error"><?= h((string) $ollamaInstalled->error) ?></div>
  <?php else: ?>
    <?php
    $withUpdate = OllamaActions::modelsWithUpdate($ollamaInstalled, $config->ollamaModels, $ollamaStored);
    $updateBytes = OllamaActions::approximateBytes($ollamaInstalled, $withUpdate);
    $allText = count($withUpdate) . ($withUpdate === [] || count($withUpdate) > 1 ? ' Modelle werden' : ' Modell wird') . ' nacheinander aktualisiert (zusammen bis zu ca. ' . Format::bytes($updateBytes)
        . '). Das kann Minuten bis Stunden dauern; die Seite bleibt bedienbar. Jetzt starten?';
    ?>
    <div class="toolbar">
      <form method="post" class="inline-form">
        <input type="hidden" name="action" value="check-ollama-status">
        <button type="submit" <?= $ollamaBusy ? 'disabled' : '' ?>>Jetzt auf neue Stände prüfen</button>
        <span class="muted">schnell, lädt nichts herunter</span>
      </form>
      <form method="post" class="inline-form" <?= confirmAttr($allText) ?>>
        <input type="hidden" name="action" value="ollama-pull-all">
        <button type="submit" <?= $ollamaBusy || $withUpdate === [] ? 'disabled' : '' ?>>Alle aktualisieren<?= $withUpdate !== [] ? ' (' . count($withUpdate) . ')' : '' ?></button>
      </form>
      <form method="post" class="inline-form" onsubmit="return confirm('Modell &quot;' + this.model.value + '&quot; herunterladen? Das kann viele GB groß sein und Minuten bis Stunden dauern; es wird im Hintergrund geladen.');">
        <input type="hidden" name="action" value="ollama-pull-one">
        <input type="text" name="model" placeholder="Name:Tag, z.B. llama3.2:3b" size="28" required <?= $ollamaBusy ? 'disabled' : '' ?>>
        <button type="submit" <?= $ollamaBusy ? 'disabled' : '' ?>>Modell herunterladen</button>
      </form>
    </div>

    <?php if ($ollamaRows === []): ?>
      <p class="muted">Auf dieser Ollama-Instanz ist noch kein Modell installiert. Unten kannst du eines herunterladen.</p>
    <?php else: ?>
      <div class="table-wrap">
        <table class="models">
          <tr><th>Modell</th><th>Größe</th><th>Zuletzt geändert</th><th>Lokaler Stand</th><th>Status</th><th></th></tr>
          <?php foreach ($ollamaRows as $row): ?>
            <tr>
              <td><strong><?= h($row->name) ?></strong><?= $row->installed && $row->configured ? ' <span class="muted">(überwacht)</span>' : '' ?></td>
              <td><?= $row->installed ? h(Format::bytes($row->size)) : '-' ?></td>
              <td><?= $row->installed ? h(Format::isoDate($row->modifiedAt)) : '-' ?></td>
              <td><?= $row->installed ? '<code>' . h($row->shortDigest()) . '</code>' : '-' ?></td>
              <td>
                <?php if ($row->status === OllamaModelRow::CURRENT): ?><span class="badge badge-ok">Aktuell</span>
                <?php elseif ($row->status === OllamaModelRow::UPDATE): ?><span class="badge badge-update">Neuer Stand verfügbar</span>
                <?php elseif ($row->status === OllamaModelRow::MISSING): ?><span class="badge badge-update">Nicht installiert</span>
                <?php elseif ($row->status === OllamaModelRow::UNKNOWN): ?><span class="badge badge-neutral">Nicht prüfbar</span> <span class="muted"><?= h((string) $row->reason) ?></span>
                <?php else: ?><span class="badge badge-neutral">Noch nicht geprüft</span><?php endif; ?>
              </td>
              <td>
                <?php
                $rowText = $row->installed
                    ? "Modell {$row->name} neu laden? Ein neuer Stand wird komplett heruntergeladen (bisher " . Format::bytes($row->size) . '); das kann Minuten bis Stunden dauern.'
                    : "Modell {$row->name} herunterladen? Das kann viele GB groß sein und Minuten bis Stunden dauern.";
                ?>
                <form method="post" <?= confirmAttr($rowText) ?>>
                  <input type="hidden" name="action" value="ollama-pull-one">
                  <input type="hidden" name="model" value="<?= h($row->name) ?>">
                  <?php if ($row->status === OllamaModelRow::UPDATE): ?>
                    <button type="submit" class="primary small" <?= $ollamaBusy ? 'disabled' : '' ?>>Aktualisieren</button>
                  <?php elseif ($row->status === OllamaModelRow::MISSING): ?>
                    <button type="submit" class="primary small" <?= $ollamaBusy ? 'disabled' : '' ?>>Herunterladen</button>
                  <?php else: ?>
                    <button type="submit" class="subtle" <?= $ollamaBusy ? 'disabled' : '' ?>>Erneut laden</button>
                  <?php endif; ?>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </table>
      </div>
    <?php endif; ?>

    <?php if ($config->ollamaModels === []): ?>
      <p><strong>Noch keine Modelle zur Überwachung eingetragen.</strong>
        <?php if ($ollamaInstalled->models !== []): ?>
          Gefunden auf <?= h($config->ollamaHost) ?>: <?= h(implode(', ', $ollamaInstalled->modelNames())) ?>.
        <?php endif; ?>
        Nur überwachte Modelle prüft der Scheduler automatisch und meldet neue Stände per Benachrichtigung.
      </p>
      <?php if ($ollamaInstalled->models !== []): ?>
        <form method="post" class="inline-form">
          <input type="hidden" name="action" value="adopt-ollama-models">
          <button type="submit" class="primary">Installierte Modelle übernehmen</button>
          <span class="muted">trägt diese Modelle in die Überwachungsliste ein (schnell, es wird nichts geladen).</span>
        </form>
      <?php endif; ?>
    <?php endif; ?>
    <p class="muted">
      Neuer Stand erkannt = der Fingerabdruck des installierten Modells weicht von dem in der Ollama-Registry ab. Geladen wird nur, wenn du &bdquo;Aktualisieren&ldquo; klickst
      <?= $config->ollamaAutoPull ? '&ndash; <strong>außer</strong>: &bdquo;Neue Stände automatisch laden&ldquo; ist an, dann lädt auch der Scheduler selbst (Einstellungen &rarr; Ollama-Modelle).' : '(automatisches Laden durch den Scheduler ist aus).' ?>
    </p>
  <?php endif; ?>

  <?php foreach ([TaskKind::OLLAMA_PULL => $ollamaPullTask, TaskKind::OLLAMA_STATUS => $ollamaStatusTask] as $kind => $task): ?>
    <?php
    if ($task === null) {
        continue;
    }
    $running = ($task['status'] ?? '') === 'running';
    $ok = ($task['status'] ?? '') === 'finished';
    // a finished quick check needs no box of its own - the table says it all
    if ($kind === TaskKind::OLLAMA_STATUS && $ok) {
        continue;
    }
    ?>
    <div class="plan-box ollama-task" data-kind="<?= h($kind) ?>" data-running="<?= $running ? '1' : '0' ?>">
      <strong><?= $kind === TaskKind::OLLAMA_PULL ? 'Modelle laden' : 'Prüfung auf neue Stände' ?></strong>
      <span class="badge task-status <?= $running ? 'badge-monitor' : ($ok ? 'badge-ok' : 'badge-error') ?>">
        <?= $running ? 'läuft ...' : ($ok ? 'fertig' : (($task['status'] ?? '') === 'interrupted' ? 'unterbrochen' : 'fehlgeschlagen')) ?>
      </span>
      <span class="muted">gestartet <?= h(berlinTime((int) $task['startedAt'])) ?> Uhr<?= $task['finishedAt'] ? ', beendet ' . h(berlinTime((int) $task['finishedAt'])) . ' Uhr' : '' ?></span>
      <div class="task-items"><?= renderTaskItems($task) ?></div>
      <p class="task-text">
        <?php if (($task['status'] ?? '') === 'interrupted'): ?>
          Der Vorgang wurde unterbrochen (z.B. Neustart von Docker oder des Tools). Ein halb geladenes Modell setzt Ollama beim nächsten Laden fort.
        <?php else: ?>
          <?= h((string) ($task['summary'] ?? $task['error'] ?? '')) ?>
        <?php endif; ?>
      </p>
      <?php if ($running): ?>
        <p class="muted">Die Anzeige aktualisiert sich von selbst; die Seite bleibt bedienbar.</p>
      <?php else: ?>
        <form method="post" class="inline-form">
          <input type="hidden" name="action" value="dismiss-task">
          <input type="hidden" name="kind" value="<?= h($kind) ?>">
          <button type="submit">Ausblenden</button>
        </form>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
<?php endif; ?>
