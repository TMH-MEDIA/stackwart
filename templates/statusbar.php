<?php

declare(strict_types=1);

/**
 * Status bar at the top of the start page: three cards - services, AI models,
 * Docker Desktop - each a link to its section.
 *
 * Expects: $serviceTotals, $checkedAt, $refreshRunning, $config, $ollamaInstalled,
 * $ollamaCount, $desktop, $desktopDownload, $applicableCount (updates the plan can apply with one click)
 * (see public/index.php).
 */

// services
if ($checkedAt === null) {
    $dienste = ['class' => 'stat-neutral', 'value' => $refreshRunning ? 'Prüfung läuft ...' : 'Noch nicht geprüft', 'sub' => ''];
} else {
    $parts = [];
    if ($serviceTotals['update'] > 0) {
        $parts[] = ($serviceTotals['update'] === 1 ? '1 Update' : $serviceTotals['update'] . ' Updates') . ' verfügbar'
            . ($applicableCount > 0 && $applicableCount < $serviceTotals['update'] ? ', davon ' . $applicableCount . ' per Klick einspielbar' : '');
    }
    if ($serviceTotals['error'] > 0) {
        $parts[] = $serviceTotals['error'] === 1 ? '1 Fehler' : $serviceTotals['error'] . ' Fehler';
    }
    if ($serviceTotals['notCheckable'] > 0) {
        $parts[] = $serviceTotals['notCheckable'] . ' nicht prüfbar';
    }
    $dienste = [
        'class' => $serviceTotals['error'] > 0 ? 'stat-error' : ($serviceTotals['update'] > 0 ? 'stat-update' : 'stat-ok'),
        'value' => $serviceTotals['ok'] . ' aktuell',
        'sub' => implode(', ', $parts),
        // with updates waiting the card leads to the plan with its "Updates durchführen" button
        'href' => $serviceTotals['update'] > 0 ? '#update-plan' : '#dienste',
        // "Jetzt aktualisieren" only where the plan really has a button for it; otherwise the card says what is missing
        'cta' => $serviceTotals['update'] === 0 ? '' : ($applicableCount > 0 ? 'Jetzt aktualisieren' : 'Was fehlt noch?'),
    ];
}

// AI models
if (!$config->ollamaEnabled) {
    $ki = ['class' => 'stat-neutral', 'value' => 'Aus', 'sub' => 'Überwachung ist ausgeschaltet'];
} elseif ($ollamaInstalled === null || !$ollamaInstalled->reachable) {
    $ki = ['class' => 'stat-error', 'value' => 'Nicht erreichbar', 'sub' => 'Ollama antwortet nicht'];
} elseif ($ollamaCount['update'] > 0) {
    $ki = ['class' => 'stat-update', 'value' => $ollamaCount['update'] === 1 ? '1 neuer Stand' : $ollamaCount['update'] . ' neue Stände', 'sub' => 'zum Aktualisieren bereit'];
} elseif ($ollamaRows === []) {
    $ki = ['class' => 'stat-neutral', 'value' => 'Keine Modelle', 'sub' => 'auf dieser Ollama-Instanz'];
} elseif ($ollamaCount['unchecked'] > 0) {
    $ki = ['class' => 'stat-neutral', 'value' => count($ollamaRows) . ' Modelle', 'sub' => 'noch nicht auf neue Stände geprüft'];
} else {
    $ki = ['class' => 'stat-ok', 'value' => $ollamaCount['current'] . ' aktuell', 'sub' => $ollamaCount['unknown'] > 0 ? $ollamaCount['unknown'] . ' nicht prüfbar' : ''];
}

// Docker Desktop
if ($desktop === null) {
    $dd = ['class' => 'stat-neutral', 'value' => 'Unbekannt', 'sub' => 'noch nicht geprüft'];
} elseif (!$desktop->isDesktop) {
    $dd = ['class' => 'stat-neutral', 'value' => 'Nicht im Einsatz', 'sub' => 'hier läuft kein Docker Desktop'];
} elseif ($desktop->updateAvailable && $desktopDownload !== null) {
    $dd = ['class' => 'stat-ok', 'value' => 'Download gestartet', 'sub' => 'Installer im Download-Ordner starten', 'href' => '#desktop-plan'];
} elseif ($desktop->updateAvailable) {
    $dd = ['class' => 'stat-update', 'value' => 'Update verfügbar', 'sub' => (string) $desktop->installedVersion . ' -> ' . (string) $desktop->latestVersion, 'href' => '#desktop-plan', 'cta' => $desktop->installerUrl !== null ? 'Installer herunterladen' : ''];
} elseif ($desktop->latestVersion === null) {
    $dd = ['class' => 'stat-neutral', 'value' => 'Version ' . (string) $desktop->installedVersion, 'sub' => 'neueste Version nicht ermittelbar'];
} else {
    $dd = ['class' => 'stat-ok', 'value' => 'Aktuell', 'sub' => 'Version ' . (string) $desktop->installedVersion];
}
?>
<nav class="statusbar" aria-label="Übersicht">
  <a class="stat-card <?= h($dienste['class']) ?>" href="<?= h($dienste['href'] ?? '#dienste') ?>">
    <span class="label">Dienste</span>
    <span class="value"><?= h($dienste['value']) ?></span>
    <span class="sub"><?= h($dienste['sub']) ?></span>
    <?php if (($dienste['cta'] ?? '') !== ''): ?><span class="cta"><?= h($dienste['cta']) ?> &rarr;</span><?php endif; ?>
  </a>
  <a class="stat-card <?= h($ki['class']) ?>" href="#ki-modelle">
    <span class="label">KI-Modelle</span>
    <span class="value"><?= h($ki['value']) ?></span>
    <span class="sub"><?= h($ki['sub']) ?></span>
  </a>
  <a class="stat-card <?= h($dd['class']) ?>" href="<?= h($dd['href'] ?? '?settings=1#docker-desktop') ?>">
    <span class="label">Docker Desktop</span>
    <span class="value"><?= h($dd['value']) ?></span>
    <span class="sub"><?= h($dd['sub']) ?></span>
    <?php if (($dd['cta'] ?? '') !== ''): ?><span class="cta"><?= h($dd['cta']) ?> &rarr;</span><?php endif; ?>
  </a>
</nav>
