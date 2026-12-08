<?php

declare(strict_types=1);

use App\Config\ContainerPolicy;
use App\Setup\SetupFlow;

/**
 * The setup assistant: one page per step (see public/index.php, ?setup=<step>).
 *
 * Expects: $step, $stepNo, $stepTotal, $isDesktop, $desktopVersion, $flash, $flashOk, $settings,
 * $config, $services, $ollamaFound (OllamaInventoryResult|null), $summary, $policyChoice.
 * Every value is escaped with h(); the anti-forgery field is added by Csrf::inject.
 */
$previous = SetupFlow::previous($step, $isDesktop);
$next = SetupFlow::next($step, $isDesktop);
$secretsFile = $services->secrets->file();
$n8n = $settings->activityN8n();
$keyName = $n8n['key_env'];
?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Einrichtung - Stackwart</title>
<?php include __DIR__ . '/styles.php'; ?>
</head>
<body>
<div class="wizard">

<header class="brand">
  <img src="assets/tmh-logo.jpg" alt="TMH Media - Marketing und IT-Lösungen" width="240" height="60">
  <div>
    <h1>Einrichtung</h1>
    <p class="muted">Schritt <?= (int) $stepNo ?> von <?= (int) $stepTotal ?></p>
  </div>
  <a href="index.php" style="margin-left:auto">Zur Startseite</a>
</header>

<div class="progress" role="progressbar" aria-valuemin="1" aria-valuemax="<?= (int) $stepTotal ?>" aria-valuenow="<?= (int) $stepNo ?>"><span style="width: <?= (int) round($stepNo / $stepTotal * 100) ?>%"></span></div>

<?php if ($flash !== null && $flash !== ''): ?>
  <div class="flash <?= $flashOk ? 'flash-ok' : 'flash-error' ?>"><?= h($flash) ?></div>
<?php endif; ?>

<?php if ($step === SetupFlow::WELCOME): ?>
  <h2>Willkommen bei Stackwart</h2>
  <p class="muted">Updates für Windows-Nutzer mit Docker Desktop und lokaler KI, ohne Linux-Kenntnisse.</p>
  <p>In ein paar kurzen Schritten richten wir das Wichtigste ein. Alles lässt sich später unter &bdquo;Einstellungen&ldquo; (Zahnrad oben) ändern, und fast jeder Schritt darf übersprungen werden.</p>
  <p class="muted">Gleich zu Beginn sinnvoll: die <a href="?check=1">Systemprüfung</a>. Sie zeigt in einer Minute, ob Docker, Schreibrechte, Netz und Registries in Ordnung sind &ndash; und sagt dir bei jedem Problem, was zu tun ist. Sie verändert nichts.</p>
  <form method="post" class="plan-box">
    <input type="hidden" name="action" value="setup-step">
    <input type="hidden" name="step" value="<?= h($step) ?>">
    <p class="lead">Was soll mit neuen Updates passieren?</p>
    <?php
    $choices = [
        ContainerPolicy::Monitor->value => ['Nur beobachten (empfohlen)', 'Das Tool zeigt dir, wenn es Updates gibt, und ändert nichts. Du entscheidest in Ruhe.'],
        ContainerPolicy::PullOnly->value => ['Updates vorbereiten', 'Die neue Version wird schon heruntergeladen, der laufende Dienst bleibt unverändert. Eingespielt wird erst, wenn du es willst.'],
        ContainerPolicy::Restart->value => ['Dienste mit der neuen Version ersetzen', 'Der Dienst wird kurz neu gestartet. Das Tool fragt vorher im Dashboard nach (einstellbar). Dienste, die über Compose verwaltet werden, ersetzt es nie von allein.'],
    ];
    foreach ($choices as $value => [$title, $text]): ?>
      <label class="choice">
        <input type="radio" name="policy" value="<?= h($value) ?>" <?= $policyChoice === $value ? 'checked' : '' ?>>
        <span><strong><?= h($title) ?></strong><br><span class="muted"><?= h($text) ?></span></span>
      </label>
    <?php endforeach; ?>
    <p class="wizard-nav">
      <button type="submit" name="do" value="save" class="primary">Weiter</button>
      <button type="submit" name="do" value="dismiss" class="subtle" formnovalidate>Einrichtung überspringen</button>
    </p>
  </form>

<?php elseif ($step === SetupFlow::OLLAMA): ?>
  <h2>KI-Modelle (Ollama)</h2>
  <p>Läuft auf diesem Rechner Ollama (lokale KI-Modelle)? Dann kann das Tool zeigen, welche Modelle installiert sind, und dir melden, wenn es neuere Stände gibt. Dieser Schritt ist optional.</p>
  <form method="post" class="plan-box">
    <input type="hidden" name="action" value="setup-step">
    <input type="hidden" name="step" value="<?= h($step) ?>">
    <p>
      <label><strong>Adresse von Ollama</strong><br>
        <input type="text" name="ollama_host" value="<?= h($settings->ollamaHost()) ?>" size="40">
      </label>
      <button type="submit" name="do" value="test">Verbindung testen</button>
    </p>
    <p class="muted">Läuft Ollama auf demselben Rechner, ist <code>http://host.docker.internal:11434</code> richtig (&bdquo;localhost&ldquo; wäre der Container dieses Tools selbst).</p>

    <?php if ($ollamaFound !== null && $ollamaFound->reachable && $ollamaFound->models !== []): ?>
      <p class="lead">Gefundene Modelle</p>
      <p class="muted">Haken weg = dieses Modell wird nicht beobachtet.</p>
      <div class="model-list">
        <?php foreach ($ollamaFound->models as $model): ?>
          <label><input type="checkbox" name="models[]" value="<?= h($model['name']) ?>" checked> <code><?= h($model['name']) ?></code> <span class="muted"><?= h(\App\Dashboard\Format::bytes($model['size'])) ?></span></label>
        <?php endforeach; ?>
      </div>
      <p>
        <label><input type="checkbox" name="ollama_auto_pull" value="1">
          Neue Stände automatisch laden</label><br>
        <span class="muted">Aus (empfohlen): neue Stände werden nur gemeldet, geladen wird auf Knopfdruck &ndash; Modelle sind oft viele GB groß.</span>
      </p>
      <p><button type="submit" name="do" value="adopt" class="primary big">Installierte Modelle übernehmen</button></p>
      <p class="muted">Es wird nichts heruntergeladen. Die ausgewählten Modelle kommen in die Beobachtungsliste.</p>
    <?php endif; ?>

    <p class="wizard-nav">
      <button type="submit" name="do" value="save">Weiter ohne Modelle</button>
    </p>
  </form>

<?php elseif ($step === SetupFlow::N8N): ?>
  <h2>n8n (optional)</h2>
  <p>Nutzt du n8n (Automatisierung)? Dann kann das Tool vor einem Neustart anzeigen, welche Workflows gerade laufen und abgebrochen würden. Dafür braucht es die Adresse von n8n und einen API-Key.</p>
  <details class="plan-box" open>
    <summary><strong>So erzeugst du den Key in n8n</strong></summary>
    <p>In n8n: <strong>Einstellungen &rarr; n8n API &rarr; Create API Key</strong>. Trage dort ein:</p>
    <table class="plan-table">
      <tr><th>Label (Name)</th><td><code>Stackwart</code> &ndash; irgendein Name, an dem du den Key später wiedererkennst</td></tr>
      <tr><th>Expiration (Ablauf)</th><td><strong>No expiration</strong> (läuft nie ab). Wählst du eine Frist, zeigt das Tool nach Ablauf nicht mehr an, welche Workflows laufen, bis du einen neuen Key einträgst.</td></tr>
      <tr><th>Berechtigungen (Scopes)</th><td>Nur <strong>Lesen</strong>: Workflows und Ausführungen (Executions) lesen und auflisten. Das Tool schreibt nie etwas in n8n. Die Auswahl der Berechtigungen bietet n8n nur in manchen Ausführungen an (Enterprise). Siehst du sie nicht, hat der Key vollen Zugriff &ndash; das Tool nutzt ihn trotzdem nur lesend.</td></tr>
    </table>
    <p class="muted">Danach kopierst du den Key (n8n zeigt ihn nur einmal) und fügst ihn unten ein. Er wird in der Datei <code><?= h($secretsFile) ?></code> abgelegt, nicht in der Datenbank, und nie wieder angezeigt.</p>
  </details>
  <form method="post" class="plan-box">
    <input type="hidden" name="action" value="setup-step">
    <input type="hidden" name="step" value="<?= h($step) ?>">
    <p>
      <label><strong>Adresse von n8n</strong><br>
        <input type="text" name="n8n_url" value="<?= h($n8n['url']) ?>" size="40" placeholder="http://host.docker.internal:5678">
      </label>
    </p>
    <p>
      <label><strong>API-Key</strong>
        <span class="badge <?= $services->secrets->has($keyName) ? 'badge-ok' : 'badge-neutral' ?>"><?= $services->secrets->has($keyName) ? 'gesetzt' : 'nicht gesetzt' ?></span><br>
        <input type="password" name="n8n_key" value="" size="40" autocomplete="off" placeholder="<?= $services->secrets->has($keyName) ? 'leer lassen = unverändert' : 'API-Key hier einfügen' ?>">
      </label>
    </p>
    <?php if (!$services->secrets->isWritable()): ?>
      <div class="flash flash-info">Die Datei <code><?= h($secretsFile) ?></code> ist nicht beschreibbar. Trage den Key dort selbst ein, als Zeile: <code><?= h($keyName) ?>=&lt;dein Key&gt;</code></div>
    <?php endif; ?>
    <p class="wizard-nav">
      <button type="submit" name="do" value="test">Speichern und testen</button>
      <button type="submit" name="do" value="save" class="primary">Speichern und weiter</button>
    </p>
  </form>

<?php elseif ($step === SetupFlow::NOTIFY): ?>
  <h2>Zusatz-Funktion: Handy-Nachrichten <span class="badge badge-neutral">optional</span></h2>
  <p>Das Tool kann dir eine Nachricht aufs Handy schicken, wenn es etwas Neues gibt. Dafür brauchst du einen <strong>ntfy-Server</strong> (ein kleines Zusatzprogramm, das du selbst betreibst), die <strong>ntfy-App</strong> auf dem Handy mit einem abonnierten Thema &ndash; und der Server muss vom Handy aus erreichbar sein (zu Hause im WLAN geht das, unterwegs nur über VPN).</p>
  <p class="muted">Das sind einige Minuten Aufwand. Wenn du unsicher bist: einfach überspringen &ndash; die Startseite zeigt alle Updates auch ohne Nachrichten, und du kannst es später nachholen.</p>
  <p class="wizard-nav"><a class="button primary" href="?setup=<?= h((string) $next) ?>">Überspringen (empfohlen)</a></p>
  <details class="plan-box" <?= $flash !== null && $flash !== '' ? 'open' : '' ?>>
    <summary><strong>Ich habe einen ntfy-Server und möchte ihn eintragen</strong></summary>
    <form method="post">
      <input type="hidden" name="action" value="setup-step">
      <input type="hidden" name="step" value="<?= h($step) ?>">
      <p>
        <label><strong>Adresse des Themas</strong><br>
          <input type="text" name="notify_url" value="" size="46" placeholder="http://192.168.1.20:2586/stackwart">
        </label>
      </p>
      <p>
        <label><strong>Zugangs-Token</strong> <span class="muted">(nur wenn dein Server eine Anmeldung verlangt)</span><br>
          <input type="password" name="notify_token" value="" size="46" autocomplete="off">
        </label>
      </p>
      <?php if (!$services->secrets->isWritable()): ?>
        <div class="flash flash-info">Die Datei <code><?= h($secretsFile) ?></code> ist nicht beschreibbar. Ein Token musst du dort selbst eintragen, als Zeile: <code>NTFY_TOKEN=&lt;dein Token&gt;</code></div>
      <?php endif; ?>
      <p class="wizard-nav">
        <button type="submit" name="do" value="test">Speichern und Testmeldung senden</button>
        <button type="submit" name="do" value="save">Speichern und weiter</button>
      </p>
    </form>
  </details>
  <?php if ($settings->notifyChannels() !== []): ?>
    <p class="muted">Schon eingerichtet: <?= count($settings->notifyChannels()) ?> Kanal/Kanäle.</p>
  <?php endif; ?>

<?php elseif ($step === SetupFlow::DESKTOP): ?>
  <h2>Docker Desktop</h2>
  <p>Auf diesem Rechner läuft Docker Desktop<?= $desktopVersion !== null ? ' (Version ' . h($desktopVersion) . ')' : '' ?>. Docker Desktop kann <strong>nicht aus diesem Tool heraus</strong> aktualisiert werden: Beim Update starten Docker und alle Container neu.</p>
  <p class="muted">Das Tool sagt dir trotzdem Bescheid: In der Karte &bdquo;Docker Desktop&ldquo; oben auf der Startseite steht, wenn es eine neue Version gibt &ndash; mit dem Download-Link und einer Schritt-für-Schritt-Anleitung. Hier musst du nichts einstellen.</p>

<?php elseif ($step === SetupFlow::FINISH): ?>
  <h2>Fertig</h2>
  <p>Das ist eingerichtet:</p>
  <div class="table-wrap">
    <table>
      <?php foreach ($summary as $line): ?>
        <tr>
          <td><?= h($line['label']) ?></td>
          <td><span class="badge <?= $line['done'] ? 'badge-ok' : 'badge-neutral' ?>"><?= $line['done'] ? 'ok' : 'offen' ?></span></td>
          <td><?= h($line['text']) ?></td>
        </tr>
      <?php endforeach; ?>
    </table>
  </div>
  <p class="muted">Alles lässt sich jederzeit unter &bdquo;Einstellungen&ldquo; unter dem Zahnrad oben ändern, und die Einrichtung kannst du über den Link &bdquo;Einrichtung&ldquo; oben auf der Startseite noch einmal durchgehen.</p>
  <form method="post" class="plan-box">
    <input type="hidden" name="action" value="setup-step">
    <input type="hidden" name="step" value="<?= h($step) ?>">
    <p class="wizard-nav">
      <button type="submit" name="do" value="check" class="primary big">Jetzt zum ersten Mal prüfen</button>
      <button type="submit" name="do" value="finish">Fertig, später prüfen</button>
    </p>
    <p class="muted">Die erste Prüfung dauert etwa eine Minute und läuft im Hintergrund; die Startseite zeigt das Ergebnis, sobald es da ist.</p>
  </form>
<?php endif; ?>

<?php if (!in_array($step, [SetupFlow::FINISH, SetupFlow::WELCOME], true)): ?>
  <form method="post" class="wizard-quit">
    <input type="hidden" name="action" value="setup-step">
    <input type="hidden" name="step" value="<?= h($step) ?>">
    <button type="submit" name="do" value="dismiss" class="subtle" formnovalidate>Einrichtung beenden (später über &bdquo;Einrichtung&ldquo; oben auf der Startseite)</button>
  </form>
<?php endif; ?>

<p class="wizard-footer">
  <?php if ($previous !== null): ?><a href="?setup=<?= h($previous) ?>">&larr; Zurück</a><?php endif; ?>
  <?php if ($next !== null && !in_array($step, [SetupFlow::WELCOME, SetupFlow::NOTIFY], true)): ?>
    <a href="?setup=<?= h($next) ?>"><?= $step === SetupFlow::DESKTOP ? 'Weiter' : 'Diesen Schritt überspringen' ?> &rarr;</a>
  <?php endif; ?>
</p>

</div>
</body>
</html>
