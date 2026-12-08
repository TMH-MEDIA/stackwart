<?php

declare(strict_types=1);

use App\SelfUpdate\ReleaseSource;
use App\SelfUpdate\ToolVersion;

/**
 * Stackwart's own version: the offer to update, the progress and the result.
 *
 * Expects: $selfStatus (see SelfUpdater::status()), $latestRelease (?string), $settingsView.
 * Every value is escaped with h(); the anti-forgery field is added by Csrf::inject.
 */
$selfRunning = ($selfStatus['state'] ?? null) === 'running';
?>
<?php if ($selfRunning): ?>
  <div class="flash flash-info">
    <strong>Stackwart wird auf Version <?= h($selfStatus['version']) ?> aktualisiert.</strong>
    <span id="self-update-step"><?= h($selfStatus['message']) ?></span><br>
    <span class="muted">Die Seite ist dabei kurz nicht erreichbar und meldet sich von selbst. Danach bitte neu anmelden.</span>
  </div>
  <script>
  (function () {
    function poll() {
      setTimeout(function () {
        fetch('index.php?self-update-status=1', {cache: 'no-store'}).then(function (response) {
          if (!response.ok) { poll(); return; }
          return response.text().then(function (text) {
            var data;
            try { data = JSON.parse(text); } catch (e) { location.href = 'index.php'; return; } // the new version asks to log in
            if (data.state !== 'running') { location.href = 'index.php'; return; }
            document.getElementById('self-update-step').textContent = data.message;
            poll();
          });
        }).catch(poll); // restarting right now
      }, 3000);
    }
    poll();
  })();
  </script>
<?php else: ?>
  <?php if ($selfStatus !== null): ?>
    <div class="flash <?= $selfStatus['state'] === 'ok' ? 'flash-ok' : 'flash-error' ?>">
      <?= h($selfStatus['message']) ?>
      <form method="post" class="inline-form" style="display:inline">
        <input type="hidden" name="action" value="dismiss-self-update">
        <button type="submit">Ausblenden</button>
      </form>
    </div>
  <?php endif; ?>
  <?php if (ToolVersion::isNewer($latestRelease)): ?>
    <div class="flash flash-info">
      <strong>Neue Version von Stackwart: <?= h((string) $latestRelease) ?></strong> (du hast <?= h(ToolVersion::CURRENT) ?>).
      <a href="https://github.com/<?= h(ReleaseSource::REPOSITORY) ?>/commits/v<?= h((string) $latestRelease) ?>" target="_blank" rel="noopener noreferrer">Was ist neu?</a>
      <form method="post" class="inline-form" style="display:inline">
        <input type="hidden" name="action" value="self-update">
        <button type="submit">Stackwart aktualisieren</button>
      </form>
      <span class="muted">Einstellungen und Backups bleiben.</span>
    </div>
  <?php endif; ?>
<?php endif; ?>
<?php if ($settingsView): ?>
  <p class="muted">Stackwart Version <?= h(ToolVersion::CURRENT) ?></p>
<?php endif; ?>
