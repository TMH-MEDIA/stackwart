<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Auth\Auth;
use App\Auth\AuthException;
use App\Auth\Csrf;
use App\Bootstrap\Services;
use App\Compose\ComposePlan;
use App\Compose\ComposePlanner;
use App\Compose\PathMapper;
use App\Compose\StackMount;
use App\Diagnostics\DiagnosticMail;
use App\Diagnostics\DiagnosticReport;
use App\Diagnostics\DiagnosticUploadException;
use App\Diagnostics\DiagnosticUploader;
use App\Docker\DesktopRecheck;
use App\Registry\ImageReference;
use App\Diagnostics\Redactor;
use App\Logs\LogParser;
use App\Logs\LogView;
use App\Logs\ToolContainers;
use App\Config\ConfigLoader;
use App\Config\Paths;
use App\Config\ContainerPolicy;
use App\Notify\NotificationService;
use App\Auth\SessionStarter;
use App\Dashboard\ConfigLocation;
use App\Dashboard\Format;
use App\Dashboard\OllamaActions;
use App\Ollama\OllamaInventory;
use App\Ollama\OllamaModelRow;
use App\Ollama\OllamaModelStatus;
use App\Plan\MajorChecklist;
use App\Plan\ManualExplanation;
use App\Status\DisplayVersion;
use App\Status\ServiceState;
use App\Dashboard\OllamaSettings;
use App\Setup\SetupController;
use App\Setup\SetupResult;
use App\Setup\SetupState;
use App\Restore\RestoreService;
use App\Task\TaskKind;
use App\Status\ContainerStatus;
use App\Storage\SettingsRepository;
use App\Update\UpdateAction;
use App\Update\UpdateSteps;
use App\Update\UpdateStatus;
use App\Version\VersionRules;

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function requireOllamaOn(Services $services): void
{
    if (!$services->config->ollamaEnabled) {
        throw new \RuntimeException('Die KI-Modell-Überwachung ist ausgeschaltet - bitte unter Einstellungen einschalten.');
    }
    if ($services->taskStore->isRunning(TaskKind::OLLAMA_PULL) || $services->taskStore->isRunning(TaskKind::OLLAMA_STATUS)) {
        throw new \RuntimeException('Es läuft schon ein Vorgang mit den KI-Modellen - bitte warten, bis er fertig ist.');
    }
}

/**
 * "Jetzt auf neue Staende pruefen": compares the installed models with the
 * registry. Quick, downloads nothing - still a background task, so the page never waits for it.
 */
function handleOllamaStatusCheck(Services $services): string
{
    requireOllamaOn($services);
    $services->taskLauncher->launch(TaskKind::OLLAMA_STATUS);

    return 'Prüfung gestartet - sie dauert nur einige Sekunden, das Ergebnis erscheint in der Tabelle.';
}

/**
 * Downloading models can take minutes to hours: always a background task, one
 * at a time, and the page only shows its progress.
 *
 * @param string[] $models name:tag
 */
function startOllamaPull(Services $services, array $models): string
{
    requireOllamaOn($services);
    $services->taskLauncher->launch(TaskKind::OLLAMA_PULL, ['models' => array_values($models)]);

    return count($models) === 1
        ? "Laden von {$models[0]} gestartet - der Fortschritt steht in der Tabelle, die Seite bleibt bedienbar."
        : 'Laden von ' . count($models) . ' Modellen gestartet (nacheinander) - der Fortschritt steht in der Tabelle, die Seite bleibt bedienbar.';
}

function handleOllamaPullOne(Services $services, string $model): string
{
    return startOllamaPull($services, [OllamaActions::validModelName($model)]);
}

function handleOllamaPullAll(Services $services): string
{
    requireOllamaOn($services);
    $installed = $services->ollamaInventory->fetch(fresh: true);
    if (!$installed->reachable) {
        throw new \RuntimeException((string) $installed->error);
    }
    $models = OllamaActions::modelsWithUpdate($installed, $services->config->ollamaModels, $services->statusRepository->loadOllamaModels());
    if ($models === []) {
        throw new \RuntimeException('Es gibt keinen Stand zum Aktualisieren - erst "Jetzt auf neue Stände prüfen".');
    }

    return startOllamaPull($services, $models);
}

/**
 * "Installierte Modelle uebernehmen": asks Ollama (quick, nothing is pulled)
 * and adds the installed models to the monitored list.
 */
function handleAdoptOllamaModels(Services $services): string
{
    // the address typed in the settings form counts, even if it was not saved yet
    $posted = trim((string) ($_POST['ollama_host'] ?? ''));
    $inventory = $services->ollamaInventory;
    if ($posted !== '') {
        $host = OllamaSettings::cleanHost($posted);
        $services->settings->setOllamaHost($host);
        $inventory = new OllamaInventory($host, $services->dataDir . '/ollama-tags.json');
    }

    return (new OllamaSettings($services->settings))->adoptInstalled($inventory->fetch(fresh: true));
}

/**
 * "Jetzt auf Updates pruefen": the full check (containers + Docker Desktop)
 * takes about a minute, so it runs as a background task and the page shows
 * "laeuft ..." until the stored result is there.
 */
function handleRefreshStatus(Services $services): string
{
    if ($services->jobStore->isRunning()) {
        throw new \RuntimeException('Während eines Update-Laufs ist keine Prüfung möglich.');
    }

    $services->taskLauncher->launch(TaskKind::REFRESH);

    return 'Prüfung gestartet - sie läuft im Hintergrund (rund eine Minute), das Ergebnis erscheint hier von selbst.';
}

function handleDismissTask(Services $services, string $kind): string
{
    if (!TaskKind::isValid($kind)) {
        throw new \RuntimeException('Unbekannter Vorgang.');
    }
    $services->taskStore->dismiss($kind);

    return 'Meldung ausgeblendet.';
}

/**
 * Stores the n8n API key in secrets.env (the file, not the database); only the
 * name of the variable is a dashboard setting. The key itself is never shown,
 * logged or put into a redirect.
 */
function handleSaveN8nKey(Services $services, string $value): string
{
    $name = $services->settings->activityN8n()['key_env'];
    if (trim($value) === '') {
        throw new \RuntimeException('Bitte den API-Key eintragen.');
    }
    if (!$services->secrets->isWritable()) {
        throw new \RuntimeException('Die Datei secrets.env ist nicht beschreibbar (' . $services->secrets->file() . ') - bitte den Key von Hand eintragen: ' . $name . '=...');
    }

    try {
        $services->secrets->set($name, $value);
    } catch (\InvalidArgumentException $e) {
        throw new \RuntimeException($e->getMessage());
    }

    $note = $services->secrets->source($name) === 'environment'
        ? ' Achtung: Die Umgebungsvariable ' . $name . ' des Containers ist gesetzt und hat Vorrang vor secrets.env.'
        : '';

    return 'API-Key gespeichert (in ' . $services->secrets->file() . ').' . $note;
}

function handleRemoveN8nKey(Services $services): string
{
    $name = $services->settings->activityN8n()['key_env'];
    try {
        $services->secrets->remove($name);
    } catch (\RuntimeException $e) {
        throw new \RuntimeException('Die Datei secrets.env ist nicht beschreibbar - bitte die Zeile ' . $name . ' von Hand entfernen.');
    }

    return 'API-Key aus secrets.env entfernt.';
}

/** onsubmit attribute asking for confirmation (the text is escaped for HTML and JavaScript) */
function confirmAttr(string $text): string
{
    return 'onsubmit="return confirm(' . h((string) json_encode($text, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) . ');"';
}

function formatBytes(int $bytes): string
{
    return Format::bytes($bytes);
}

/**
 * Items of a background task as a list ("modell: Stand - Meldung").
 *
 * @param array<string, mixed> $task
 */
function renderTaskItems(array $task): string
{
    $labels = ['pending' => 'wartet', 'running' => 'läuft ...', 'done' => 'fertig', 'failed' => 'Fehler', 'skipped' => 'übersprungen'];
    $html = '';
    foreach ($task['items'] ?? [] as $item) {
        $html .= '<li><code>' . h((string) $item['name']) . '</code> &ndash; ' . h($labels[$item['state']] ?? (string) $item['state'])
            . ($item['message'] !== '' ? ': <span class="muted">' . h((string) $item['message']) . '</span>' : '') . '</li>';
    }

    return $html === '' ? '' : '<ul class="activity">' . $html . '</ul>';
}

/**
 * The one button of the update plan: the checked containers, and when. "Jetzt"
 * starts the run in the background at once (the dashboard is a single-threaded
 * PHP server - doing the work inside this request would freeze it for the
 * minutes the updates take); everything else is ordered and started later by
 * the scheduler.
 *
 * @param array<int, mixed> $names the ticked containers
 */
function handleStartPlan(Services $services, array $names, string $when, string $atTime): string
{
    $cached = $services->statusRepository->loadContainers();
    $byName = [];
    foreach ($cached['statuses'] ?? [] as $status) {
        $byName[$status->name] = $status;
    }

    $names = array_values(array_unique(array_map('strval', $names)));
    if ($names === []) {
        throw new \RuntimeException('Es ist nichts angehakt - bitte mindestens ein Update auswählen.');
    }
    foreach ($names as $name) {
        $status = $byName[$name] ?? null;
        if ($status === null) {
            throw new \RuntimeException("\"{$name}\" ist in der letzten Prüfung nicht enthalten - bitte erst neu prüfen.");
        }
        // compose-managed services are applied through the setup's files - only if the stored plan says it can be done
        $composePlan = $services->statusRepository->loadComposePlans()[$name] ?? null;
        $viaCompose = $composePlan !== null && $composePlan->canApply() && $status->version?->newer !== null;
        if (!$status->canApply() && !$viaCompose) {
            throw new \RuntimeException("\"{$name}\" kann nicht übernommen werden: " . ($composePlan !== null ? implode(' ', $composePlan->blockers) : ($status->applyBlocker ?? 'kein Update verfügbar')) . '.');
        }
    }

    $count = count($names);
    $now = time();

    switch ($when) {
        case 'now':
            $services->plannedRuns->cancelPending();
            $services->jobLauncher->launch($names);

            return "Update-Lauf gestartet ({$count} Container) - der Fortschritt steht im Abschnitt \"Update-Lauf\" direkt unter der Statusleiste, die Seite aktualisiert sich selbst.";

        case 'idle':
            $services->plannedRuns->create($names, $now, true, $now + 4 * 3600);

            return "Vorgemerkt: {$count} Container werden aktualisiert, sobald nichts mehr läuft (höchstens 4 Stunden Wartezeit). Du bekommst eine Meldung mit dem Ergebnis.";

        case 'in2h':
            $services->plannedRuns->create($names, $now + 2 * 3600, false, $now + 2 * 3600);

            return "Vorgemerkt: {$count} Container werden in 2 Stunden aktualisiert. Du bekommst eine Meldung mit dem Ergebnis.";

        case 'at':
            if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim($atTime), $m) !== 1) {
                throw new \RuntimeException('Bitte eine Uhrzeit im Format HH:MM angeben, z.B. 03:00.');
            }
            $zone = new \DateTimeZone('Europe/Berlin');
            $start = (new \DateTimeImmutable('now', $zone))->setTime((int) $m[1], (int) $m[2]);
            if ($start->getTimestamp() <= $now) {
                $start = $start->modify('+1 day');
            }
            $services->plannedRuns->create($names, $start->getTimestamp(), false, $start->getTimestamp());

            return "Vorgemerkt: {$count} Container werden {$start->format('d.m.Y')} um {$start->format('H:i')} Uhr aktualisiert. Du bekommst eine Meldung mit dem Ergebnis.";
    }

    throw new \RuntimeException('Bitte wählen, wann aktualisiert werden soll.');
}

function handleSaveVersionRules(SettingsRepository $settings, string $patch, string $minor, string $major): string
{
    $values = [];
    foreach (['Kleine Updates' => $patch, 'Funktions-Updates' => $minor, 'Hauptversionen' => $major] as $label => $raw) {
        $raw = trim($raw);
        if ($raw === '' || !ctype_digit($raw) || (int) $raw > 365) {
            throw new \RuntimeException("{$label}: bitte eine ganze Zahl zwischen 0 und 365 (Tage) eingeben.");
        }
        $values[] = (int) $raw;
    }

    $settings->setVersionRules(new VersionRules(...$values));

    return 'Versionsregeln gespeichert. Sie gelten ab der nächsten Prüfung ("Jetzt auf Updates prüfen").';
}

function handleCancelPlan(Services $services): string
{
    $services->plannedRuns->cancelPending();

    return 'Vorgemerktes Update abgebrochen.';
}

/** The ticks of the checklist before a major version. */
function handleSaveMajorChecklist(Services $services, string $name, string $target, array $submitted): string
{
    $status = null;
    foreach (($services->statusRepository->loadContainers()['statuses'] ?? []) as $candidate) {
        if ($candidate->name === $name && $candidate->version?->newerMajor === $target) {
            $status = $candidate;
            break;
        }
    }
    if ($status === null) {
        throw new \RuntimeException('Diese Hauptversion steht nicht mehr in der letzten Prüfung - bitte neu prüfen.');
    }
    $items = MajorChecklist::items($status->version->repository, $target);
    $ticked = MajorChecklist::sanitize($items, $submitted);
    $services->settings->setMajorChecklist(MajorChecklist::key($name, $target), $ticked);

    return 'Checkliste für ' . $name . ' ' . $target . ' gespeichert (' . count($ticked) . ' von ' . count($items) . ' erledigt).';
}

/** The consent for reading and editing the compose files of the user's setup through a helper container. */
function handleStackAccess(Services $services, bool $allowed): string
{
    $services->settings->setStackAccess($allowed);
    if (!$allowed) {
        return 'Der Zugriff auf die Compose-Dateien über Hilfs-Container ist wieder ausgeschaltet.';
    }
    if (!$services->jobStore->isRunning()) {
        $services->taskLauncher->launch(TaskKind::REFRESH);
    }

    return 'Zugriff erlaubt. Die Prüfung läuft jetzt neu - danach erscheinen die Updates im Plan.';
}

/** The click on the installer download: the browser does the download, the dashboard only remembers that it was started. */
function handleDesktopDownloadStarted(Services $services): string
{
    $desktop = $services->statusRepository->loadDockerDesktop()['status'] ?? null;
    if ($desktop === null || !$desktop->updateAvailable || $desktop->latestVersion === null) {
        return 'Es gibt kein Docker-Desktop-Update zum Vermerken.';
    }
    $services->settings->setDesktopDownload($desktop->latestVersion, time());

    return 'Der Download des Docker-Desktop-Installers wurde gestartet. Er landet im Download-Ordner.';
}

function handleSaveActivity(Services $services, string $url, string $keyEnv, string $container, string $apiKey): string
{
    $message = saveActivitySettings($services->settings, $url, $keyEnv, $container);
    if (trim($apiKey) !== '') {
        $message .= ' ' . handleSaveN8nKey($services, $apiKey);
    }

    return $message;
}

function saveActivitySettings(SettingsRepository $settings, string $url, string $keyEnv, string $container): string
{
    $url = trim($url);
    if ($url !== '' && preg_match('#^https?://#', $url) !== 1) {
        throw new \RuntimeException('Die n8n-Adresse muss mit http:// oder https:// beginnen, z.B. http://host.docker.internal:5678');
    }
    $keyEnv = trim($keyEnv) === '' ? 'N8N_API_KEY' : trim($keyEnv);
    if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $keyEnv) !== 1) {
        throw new \RuntimeException('Der Name der Umgebungsvariable darf nur Buchstaben, Ziffern und _ enthalten.');
    }
    $settings->setActivityN8n($url, $keyEnv, trim($container) === '' ? 'n8n' : trim($container));

    return $url === '' ? 'n8n-Anbindung entfernt.' : 'n8n-Anbindung gespeichert.';
}

function handleDismissJob(Services $services): string
{
    $services->jobStore->dismiss();

    return 'Update-Lauf ausgeblendet.';
}

/** Nothing that would be cut off may be started while Stackwart replaces itself. */
function refuseWhileSelfUpdating(Services $services): void
{
    if ($services->selfUpdater->isRunning()) {
        throw new \RuntimeException('Stackwart aktualisiert sich gerade selbst - bitte warten, bis es fertig ist.');
    }
}

function handleSelfUpdate(Services $services): string
{
    if ($services->jobStore->isRunning()) {
        throw new \RuntimeException('Gerade läuft ein Update-Lauf - bitte erst danach Stackwart aktualisieren.');
    }
    if ($services->taskStore->isRunning(TaskKind::OLLAMA_PULL)) {
        throw new \RuntimeException('Gerade wird ein KI-Modell geladen - bitte erst danach Stackwart aktualisieren.');
    }
    $version = (string) $services->settings->latestToolRelease();
    $services->selfUpdater->start($version);

    return 'Das Update auf Version ' . $version . ' läuft.';
}

function berlinTime(int $timestamp): string
{
    return (new \DateTimeImmutable('@' . $timestamp))->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('d.m.Y H:i');
}

function handleRestore(RestoreService $restore, string $containerName, ?int $backupId): string
{
    if ($containerName === '') {
        throw new \RuntimeException('Container-Name fehlt.');
    }

    $result = $restore->restoreContainer($containerName, $backupId);

    return "{$containerName} wiederhergestellt (Backup {$result->backupDir}).";
}

function formatDuration(int $seconds): string
{
    return match (true) {
        $seconds % 604800 === 0 => ($seconds / 604800) . 'w',
        $seconds % 86400 === 0 => ($seconds / 86400) . 'd',
        $seconds % 3600 === 0 => ($seconds / 3600) . 'h',
        $seconds % 60 === 0 => ($seconds / 60) . 'm',
        default => $seconds . 's',
    };
}

function handleSaveSchedule(SettingsRepository $settings, string $checkInterval, string $ollamaCheckInterval, bool $autoApplyRestart): string
{
    try {
        $checkIntervalSeconds = ConfigLoader::parseDuration($checkInterval);
        $ollamaCheckIntervalSeconds = ConfigLoader::parseDuration($ollamaCheckInterval);
    } catch (\InvalidArgumentException $e) {
        throw new \RuntimeException($e->getMessage());
    }

    $settings->setCheckIntervalSeconds($checkIntervalSeconds);
    $settings->setOllamaCheckIntervalSeconds($ollamaCheckIntervalSeconds);
    $settings->setAutoApplyRestart($autoApplyRestart);

    return 'Scheduling-Einstellungen gespeichert.';
}

/**
 * @param array<int, mixed> $names parallel to $values (posted as two lists on purpose: PHP mangles
 *                                 dots in array keys, and container names may contain them)
 * @param array<int, mixed> $values
 */
function handleSavePolicies(SettingsRepository $settings, string $default, array $names, array $values): string
{
    $defaultPolicy = ContainerPolicy::tryFrom($default)
        ?? throw new \RuntimeException("Ungültige Standard-Policy \"{$default}\".");

    $perContainer = [];
    foreach ($names as $i => $name) {
        $value = (string) ($values[$i] ?? 'default');
        if ($value === 'default' || $value === '') {
            continue;
        }
        $perContainer[(string) $name] = ContainerPolicy::tryFrom($value)
            ?? throw new \RuntimeException("Ungültige Policy \"{$value}\" für \"{$name}\".");
    }

    $settings->setDefaultPolicy($defaultPolicy);
    $settings->setContainerPolicies($perContainer);

    return 'Update-Policies gespeichert.';
}

function handleSaveOllama(SettingsRepository $settings, bool $enabled, string $host, string $modelsText, bool $pullMissing, bool $autoPull): string
{
    return (new OllamaSettings($settings))->save($enabled, $host, $modelsText, $pullMissing, $autoPull);
}

function handleSaveBackup(SettingsRepository $settings, string $days): string
{
    if (!ctype_digit($days) || (int) $days > 3650) {
        throw new \RuntimeException('Aufbewahrung: bitte eine ganze Zahl von 0 bis 3650 Tagen angeben.');
    }

    $settings->setBackupRetentionDays((int) $days);

    return "Backups werden {$days} Tage aufbewahrt.";
}

function handleResetGroup(SettingsRepository $settings, string $group): string
{
    try {
        $settings->reset($group);
    } catch (\InvalidArgumentException $e) {
        throw new \RuntimeException($e->getMessage());
    }

    return 'Zurück auf die Werte aus config.yaml.';
}

/**
 * "Quelle" line for a settings group, with a reset button when the dashboard
 * has overridden what config.yaml says.
 */
function renderSource(SettingsRepository $settings, string $group): void
{
    if (!$settings->isOverridden($group)) {
        echo '<p class="muted">Quelle: <code>config.yaml</code> &ndash; Startwert, im Dashboard noch nichts geändert (was du hier speicherst, gewinnt künftig)</p>';

        return;
    }

    echo '<form method="post" class="inline-form"><span class="muted">Quelle: <strong>Dashboard</strong> &ndash; gewinnt gegenüber <code>config.yaml</code>, solange du es nicht zurücksetzt</span> '
        . '<input type="hidden" name="action" value="reset-group"><input type="hidden" name="group" value="' . h($group) . '">'
        . '<button type="submit" onclick="return confirm(\'Dashboard-Werte verwerfen und wieder die Werte aus config.yaml nutzen?\');">Auf config.yaml zurücksetzen</button></form>';
}

function handleAddNotifyChannel(SettingsRepository $settings, string $url, string $tokenEnv): string
{
    if ($url === '') {
        throw new \RuntimeException('ntfy-URL fehlt.');
    }

    $channels = $settings->notifyChannels();
    $channel = ['type' => 'ntfy', 'url' => $url];
    if ($tokenEnv !== '') {
        $channel['token_env'] = $tokenEnv;
    }
    $channels[] = $channel;
    $settings->setNotifyChannels($channels);

    return 'Notification-Kanal hinzugefügt.';
}

function handleTestNotification(SettingsRepository $settings): string
{
    $channels = $settings->notifyChannels();
    if ($channels === []) {
        throw new \RuntimeException('Es ist kein Notification-Kanal eingerichtet.');
    }

    $errors = (new NotificationService($channels, timeoutSeconds: 8))->send(
        'Stackwart: Testmeldung',
        'Wenn du das liest, kommen Meldungen von Stackwart bei dir an (' . date('d.m.Y H:i') . ').',
    );
    if ($errors !== []) {
        throw new \RuntimeException('Testmeldung fehlgeschlagen: ' . implode(' | ', $errors));
    }

    return 'Testmeldung an ' . count($channels) . ' Kanal/Kanäle gesendet - schau aufs Handy.';
}

function handleRemoveNotifyChannel(SettingsRepository $settings, int $index): string
{
    $channels = $settings->notifyChannels();
    if (!isset($channels[$index])) {
        throw new \RuntimeException('Kanal nicht gefunden.');
    }
    unset($channels[$index]);
    $settings->setNotifyChannels(array_values($channels));

    return 'Notification-Kanal entfernt.';
}

// --- bootstrap ---

$configPath = Paths::configFile();

try {
    $yamlConfig = ConfigLoader::loadFromFile($configPath);
} catch (\Throwable $e) {
    http_response_code(500);
    echo '<h1>Konfigurationsfehler</h1><pre>' . h($e->getMessage()) . '</pre>';
    exit;
}

$services = new Services($yamlConfig);
$config = $services->config; // config.yaml + whatever was changed on this page
$docker = $services->docker;
$db = $services->db;
$settings = $services->settings;

// --- login ---
// Nothing below runs for someone who is not logged in: the dashboard can
// replace containers and reaches the Docker socket.

$auth = new Auth($settings, $services->secrets);
SessionStarter::start(!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');

if (empty($_SESSION['authenticated'])) {
    $authError = null;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $authAction = $_POST['action'] ?? '';
        try {
            if (!Csrf::isValid($_SESSION, $_POST['csrf'] ?? null)) {
                throw new AuthException('Die Sitzung ist abgelaufen - bitte noch einmal versuchen.');
            }
            if ($authAction === 'setup-password' && !$auth->isConfigured()) {
                $auth->setPassword((string) ($_POST['password'] ?? ''), (string) ($_POST['confirm'] ?? ''));
                $loggedIn = true;
            } elseif ($authAction === 'login') {
                $loggedIn = $auth->attempt((string) ($_POST['password'] ?? ''));
                if (!$loggedIn) {
                    $authError = 'Falsches Passwort.';
                }
            } else {
                $loggedIn = false;
            }

            if ($loggedIn) {
                session_regenerate_id(true);
                $_SESSION['authenticated'] = true;
                header('Location: index.php');
                exit;
            }
        } catch (AuthException $e) {
            $authError = $e->getMessage();
        }
    }

    $mode = $auth->isConfigured() ? 'login' : 'setup';
    $error = $authError;
    $minLength = Auth::MIN_LENGTH;
    header('Cache-Control: no-store');
    ob_start();
    include dirname(__DIR__) . '/templates/auth.php';
    echo Csrf::inject((string) ob_get_clean(), Csrf::token($_SESSION));
    exit;
}

$csrfToken = Csrf::token($_SESSION);

// The login form, sent although this browser is already logged in (an older login page in a second tab, or
// "back" and send again): there is nothing to do - show the dashboard instead of complaining.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['login', 'setup-password'], true)) {
    header('Location: index.php');
    exit;
}

// Let go of the session file NOW. PHP locks it until the request ends, so a long
// request (compose preview, restore, ...) would otherwise block every other
// request of this browser - the page looked frozen. $_SESSION stays readable
// (login state, CSRF token); only "logout" still has to write to the session.
if (!($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'logout')) {
    SessionStarter::release();
}

// --- compose preview (read-only page: what it would take to update compose-managed services) ---

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['compose'] ?? '') === '1') {
    try {
        $ownMounts = $docker->inspectContainer((string) gethostname())['Mounts'] ?? [];
    } catch (\Throwable) {
        $ownMounts = [];
    }
    $planner = new ComposePlanner(PathMapper::fromMounts($ownMounts));
    $digestOf = static fn (string $reference): string => $services->registry->topDigest(ImageReference::parse($reference));

    $rows = [];
    foreach ($services->statusRepository->loadContainers()['statuses'] ?? [] as $s) {
        if ($s->composeProject === null || $s->version?->newer === null) {
            continue;
        }
        try {
            $labels = $docker->inspectContainer($s->name)['Config']['Labels'] ?? [];
            $rows[] = ['name' => $s->name, 'plan' => $planner->plan($labels, $s->version, $digestOf)];
        } catch (\Throwable $e) {
            $rows[] = ['name' => $s->name, 'plan' => new ComposePlan((string) $s->composeProject, $s->name, $s->version->current, (string) $s->version->newer, [], [$e->getMessage()])];
        }
    }
    // services that read the same variable (n8n and its bridges) can only be updated together
    $byChange = [];
    foreach ($rows as $row) {
        foreach ($row['plan']->changes as $c) {
            $byChange[$c->file . ':' . $c->line][] = $row['name'];
        }
    }
    foreach ($rows as $i => $row) {
        $shared = [];
        foreach ($row['plan']->changes as $c) {
            foreach ($byChange[$c->file . ':' . $c->line] as $other) {
                if ($other !== $row['name']) {
                    $shared[$other] = true;
                }
            }
        }
        $rows[$i]['sharedWith'] = array_keys($shared);
    }

    $stackMount = StackMount::of($ownMounts);
    header('Cache-Control: no-store');
    include dirname(__DIR__) . '/templates/compose.php';
    exit;
}

// --- diagnostic report (a page to read; sending is a separate, explicit click) ---

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['diag'] ?? '') === '1') {
    $keepNames = ($_GET['names'] ?? '') === '1';
    $cachedForReport = $services->statusRepository->loadContainers();
    $desktopForReport = $services->statusRepository->loadDockerDesktop();
    try {
        $dockerVersion = $docker->version();
    } catch (\Throwable) {
        $dockerVersion = [];
    }
    $report = (new DiagnosticReport())->build(
        new Redactor($keepNames),
        $cachedForReport['statuses'] ?? [],
        $cachedForReport['checkedAt'] ?? null,
        $desktopForReport['status'] ?? null,
        $dockerVersion,
        [
            'check_interval_seconds' => $settings->checkIntervalSeconds(),
            'default_update_policy' => $config->defaultPolicy->value,
            'auto_apply_restart' => $settings->autoApplyRestart(),
            'ollama_enabled' => $config->ollamaEnabled,
            'notification_channels' => count($settings->notifyChannels()),
            'n8n_activity_configured' => $settings->activityN8n()['url'] !== '' && $services->secrets->has($settings->activityN8n()['key_env']),
            'backup_retention_days' => $config->backupRetentionDays,
        ],
        $services->jobStore->latest(),
        $db->pdo->query('SELECT container_name, status, error_message FROM backups ORDER BY started_at DESC LIMIT 10')->fetchAll(\PDO::FETCH_ASSOC),
        getenv('STACKWART_COMMIT') ?: null,
        $services->statusRepository->loadSystemCheck(),
    );
    $json = DiagnosticReport::toJson($report);
    $reportFileName = DiagnosticMail::fileName($report);
    $mailto = DiagnosticMail::mailtoUrl($report, $reportFileName);
    $mailAddress = DiagnosticMail::ADDRESS;
    $uploadHost = null; // "Direkt senden" exists only with a valid upload address
    if ($config->diagnosticsUploadUrl !== '') {
        try {
            $uploadHost = DiagnosticUploader::hostOf(DiagnosticUploader::validateUrl($config->diagnosticsUploadUrl));
        } catch (DiagnosticUploadException) {
            $uploadHost = null;
        }
    }
    $flash = isset($_GET['flash']) ? (string) $_GET['flash'] : null;
    $flashOk = ($_GET['ok'] ?? '1') === '1';
    header('Cache-Control: no-store');
    ob_start();
    include dirname(__DIR__) . '/templates/diagnostics.php';
    echo Csrf::inject((string) ob_get_clean(), $csrfToken);
    exit;
}

// "Direkt senden": only on a click with the confirmation ticked, only to the address from the configuration
// (never one from the form), only the text that was shown. The token (secrets.env) never reaches the page.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send-diagnostics') {
    try {
        if (!Csrf::isValid($_SESSION, $_POST['csrf'] ?? null)) {
            throw new RuntimeException('Die Sitzung ist abgelaufen - bitte die Seite neu laden und noch einmal versuchen.');
        }
        if (($_POST['confirm'] ?? '') !== '1') {
            throw new RuntimeException('Bitte erst ankreuzen, dass du den Bericht gelesen hast und mit dem Senden einverstanden bist.');
        }
        if ($config->diagnosticsUploadUrl === '') {
            throw new RuntimeException('Es ist keine Upload-Adresse eingerichtet.');
        }
        $message = (new DiagnosticUploader(DiagnosticUploader::overCurl(), $services->secrets->get('DIAGNOSTICS_UPLOAD_TOKEN')))
            ->upload($config->diagnosticsUploadUrl, str_replace("\r\n", "\n", (string) ($_POST['report'] ?? ''))); // browsers send line breaks as CRLF; the file has LF
        $sentOk = true;
    } catch (RuntimeException $e) {
        $message = $e->getMessage();
        $sentOk = false;
    } catch (Throwable) {
        $message = 'Beim Senden ist ein unerwarteter Fehler aufgetreten.';
        $sentOk = false;
    }
    header('Location: index.php?' . http_build_query(['diag' => '1'] + (($_POST['names'] ?? '') === '1' ? ['names' => '1'] : []) + ['flash' => $message, 'ok' => $sentOk ? '1' : '0']));
    exit;
}

// --- setup assistant (one page per step) ---

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['setup'])) {
    header('Cache-Control: no-store');
    echo Csrf::inject(
        SetupController::render($services, (string) $_GET['setup'], isset($_GET['flash']) ? (string) $_GET['flash'] : null, ($_GET['ok'] ?? '1') === '1', isset($_GET['tested'])),
        $csrfToken,
    );
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'setup-step') {
    try {
        if (!Csrf::isValid($_SESSION, $_POST['csrf'] ?? null)) {
            throw new RuntimeException('Die Sitzung ist abgelaufen - bitte die Seite neu laden und noch einmal versuchen.');
        }
        $setupResult = SetupController::handlePost($services, $_POST);
    } catch (Throwable $e) {
        $setupResult = new SetupResult((string) ($_POST['step'] ?? 'welcome'), $e->getMessage(), false);
    }
    $query = $setupResult->step === null ? [] : ['setup' => $setupResult->step] + ($setupResult->tested ? ['tested' => '1'] : []);
    $query += ['flash' => $setupResult->message, 'ok' => $setupResult->ok ? '1' : '0'];
    header('Location: index.php?' . http_build_query($query));
    exit;
}

// --- system check (a page; the check itself runs as a background task) ---

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'start-system-check') {
    try {
        if (!Csrf::isValid($_SESSION, $_POST['csrf'] ?? null)) {
            throw new RuntimeException('Die Sitzung ist abgelaufen - bitte die Seite neu laden und noch einmal versuchen.');
        }
        $services->taskLauncher->launch(TaskKind::SYSTEM_CHECK);
        $checkFlash = null;
    } catch (\Throwable $e) {
        $checkFlash = $e->getMessage();
    }
    header('Location: index.php?check=1' . ($checkFlash !== null ? '&flash=' . urlencode($checkFlash) : ''));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['check'] ?? '') === '1') {
    $task = $services->taskStore->latest(TaskKind::SYSTEM_CHECK);
    $running = ($task['status'] ?? null) === 'running';
    $report = $services->statusRepository->loadSystemCheck();
    $flash = isset($_GET['flash']) ? (string) $_GET['flash'] : null;
    $flashOk = false;
    $berlin = berlinTime(...);
    header('Cache-Control: no-store');
    ob_start();
    include dirname(__DIR__) . '/templates/check.php';
    echo Csrf::inject((string) ob_get_clean(), $csrfToken);
    exit;
}

// --- log view (read-only: the last lines of the tool's own containers, cleaned before they are shown) ---

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['logs'] ?? '') === '1') {
    $lines = LogView::validLines($_GET['lines'] ?? null);
    $onlyProblems = ($_GET['problems'] ?? '') === '1';
    $redactor = new Redactor(true); // our own containers' names are no secret to their owner; addresses, tokens and paths still go
    $sections = [];
    $problem = null;
    try {
        $found = ToolContainers::find($docker);
        if ($found === []) {
            $problem = 'Die Container dieses Tools konnten nicht ermittelt werden (sie werden daran erkannt, dass sie dasselbe Image nutzen und das Datenvolumen teilen). Die Systemprüfung zeigt, ob Docker erreichbar ist.';
        }
        foreach ($found as $container) {
            try {
                $sections[$container['role']] = LogView::rows(LogParser::parse($docker->containerLogsTail($container['id'], $lines)), $onlyProblems, $redactor);
            } catch (\Throwable $e) {
                $sections[$container['role']] = [];
                $problem = ($problem !== null ? $problem . ' ' : '') . 'Das Protokoll von "' . $container['role'] . '" konnte nicht gelesen werden: ' . $redactor->text($e->getMessage());
            }
        }
    } catch (\Throwable $e) {
        $problem = 'Docker ist nicht erreichbar: ' . $redactor->text($e->getMessage());
    }
    $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin'));
    $text = LogView::asText($sections, $now->format('d.m.Y H:i:s'));
    $fileName = 'stackwart-logs-' . $now->format('Ymd-His') . '.txt';
    header('Cache-Control: no-store');
    ob_start();
    include dirname(__DIR__) . '/templates/logs.php';
    echo Csrf::inject((string) ob_get_clean(), $csrfToken);
    exit;
}

// --- progress of Stackwart's own update (polled by the page, read-only) ---

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['self-update-status'])) {
    header('Cache-Control: no-store');
    header('Content-Type: application/json');
    $self = $services->selfUpdater->status();
    echo json_encode(['state' => $self['state'] ?? 'none', 'message' => $self['message'] ?? ''], JSON_THROW_ON_ERROR);
    exit;
}

// --- progress of a background task (polled by the page, read-only) ---

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['task-status'])) {
    $kind = (string) $_GET['task-status'];
    header('Cache-Control: no-store');
    header('Content-Type: application/json');
    if (!TaskKind::isValid($kind)) {
        http_response_code(404);
        echo '{}';
        exit;
    }
    $task = $services->taskStore->latest($kind);
    echo json_encode([
        'status' => $task['status'] ?? 'none',
        'summary' => $task['summary'] ?? null,
        'error' => $task['error'] ?? null,
        'items' => $task['items'] ?? [],
    ], JSON_THROW_ON_ERROR);
    exit;
}

// --- handle actions (POST-redirect-GET) ---

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    try {
        if (!Csrf::isValid($_SESSION, $_POST['csrf'] ?? null)) {
            throw new \RuntimeException('Die Sitzung ist abgelaufen - bitte die Seite neu laden und noch einmal versuchen.');
        }
        if ($action === 'logout') {
            $_SESSION = [];
            session_destroy();
            header('Location: index.php');
            exit;
        }

        if (in_array($action, ['refresh-status', 'start-plan', 'restore', 'ollama-pull-one', 'ollama-pull-all'], true)) {
            refuseWhileSelfUpdating($services);
        }

        $message = match ($action) {
            'self-update' => handleSelfUpdate($services),
            'dismiss-self-update' => (static function () use ($services): string {
                $services->selfUpdater->dismiss();

                return 'Ausgeblendet.';
            })(),
            'refresh-status' => handleRefreshStatus($services),
            'start-plan' => handleStartPlan($services, (array) ($_POST['containers'] ?? []), (string) ($_POST['when'] ?? ''), (string) ($_POST['at_time'] ?? '')),
            'cancel-plan' => handleCancelPlan($services),
            'desktop-download-started' => handleDesktopDownloadStarted($services),
            'save-major-checklist' => handleSaveMajorChecklist($services, (string) ($_POST['name'] ?? ''), (string) ($_POST['target'] ?? ''), (array) ($_POST['items'] ?? [])),
            'allow-stack-access' => handleStackAccess($services, true),
            'deny-stack-access' => handleStackAccess($services, false),
            'save-version-rules' => handleSaveVersionRules($settings, (string) ($_POST['wait_patch'] ?? ''), (string) ($_POST['wait_minor'] ?? ''), (string) ($_POST['wait_major'] ?? '')),
            'save-activity' => handleSaveActivity($services, (string) ($_POST['n8n_url'] ?? ''), (string) ($_POST['n8n_key_env'] ?? ''), (string) ($_POST['n8n_container'] ?? ''), (string) ($_POST['n8n_key'] ?? '')),
            'remove-n8n-key' => handleRemoveN8nKey($services),
            'dismiss-job' => handleDismissJob($services),
            'dismiss-task' => handleDismissTask($services, (string) ($_POST['kind'] ?? '')),
            'restore' => handleRestore($services->restore, $_POST['container'] ?? '', isset($_POST['backup_id']) ? (int) $_POST['backup_id'] : null),
            'check-ollama-status' => handleOllamaStatusCheck($services),
            'ollama-pull-one' => handleOllamaPullOne($services, (string) ($_POST['model'] ?? '')),
            'ollama-pull-all' => handleOllamaPullAll($services),
            'adopt-ollama-models' => handleAdoptOllamaModels($services),
            'save-schedule' => handleSaveSchedule(
                $settings,
                $_POST['check_interval'] ?? '',
                $_POST['ollama_check_interval'] ?? '',
                ($_POST['auto_apply_restart'] ?? '0') === '1',
            ),
            'save-policies' => handleSavePolicies(
                $settings,
                $_POST['default_policy'] ?? '',
                (array) ($_POST['policy_names'] ?? []),
                (array) ($_POST['policy_values'] ?? []),
            ),
            'save-ollama' => handleSaveOllama($settings, ($_POST['ollama_enabled'] ?? '0') === '1', (string) ($_POST['ollama_host'] ?? ''), (string) ($_POST['models'] ?? ''), ($_POST['pull_missing'] ?? '0') === '1', ($_POST['ollama_auto_pull'] ?? '0') === '1'),
            'save-backup' => handleSaveBackup($settings, trim((string) ($_POST['retention_days'] ?? ''))),
            'reset-group' => handleResetGroup($settings, (string) ($_POST['group'] ?? '')),
            'test-notification' => handleTestNotification($settings),
            'add-notify-channel' => handleAddNotifyChannel($settings, trim($_POST['url'] ?? ''), trim($_POST['token_env'] ?? '')),
            'remove-notify-channel' => handleRemoveNotifyChannel($settings, (int) ($_POST['index'] ?? -1)),
            default => throw new \RuntimeException("Unbekannte Aktion \"{$action}\"."),
        };
        $ok = true;
    } catch (\Throwable $e) {
        $message = $e->getMessage();
        $ok = false;
    }

    // a started update run: scroll to its progress instead of leaving the user at the top of a long page
    $anchor = '';
    if ($ok && ($action ?? '') === 'start-plan') {
        $anchor = ($_POST['when'] ?? '') === 'now' ? '#update-lauf' : '#update-plan';
    } elseif (($action ?? '') === 'save-major-checklist') {
        $anchor = '#hauptversionen';
    }
    // a form of the settings page leads back to the settings page
    $fromSettings = ($_POST['return'] ?? '') === 'settings';
    header('Location: index.php?' . ($fromSettings ? 'settings=1&' : '') . 'flash=' . urlencode($message) . '&ok=' . ($ok ? '1' : '0') . ($fromSettings ? '' : $anchor));
    exit;
}

// --- first visit of a fresh installation: the setup assistant comes first ---
// (an installation somebody has already set up by hand is left alone, see SetupState)

if ($_SERVER['REQUEST_METHOD'] === 'GET' && SetupState::shouldAutoStart($settings)) {
    header('Location: index.php?setup=welcome');
    exit;
}

// --- gather data for display ---

// The page shows the LAST check (its own button or the scheduler made it) and
// says when that was - it doesn't hit the registries on every page load.
// Only the very first visit, with nothing stored yet, starts a check - in the
// background (it takes about a minute); the page says so and refreshes itself.
$cached = $services->statusRepository->loadContainers();
$refreshTask = $services->taskStore->latest(TaskKind::REFRESH);
if ($cached === null && $refreshTask === null) {
    try {
        $services->taskLauncher->launch(TaskKind::REFRESH);
    } catch (\Throwable) {
        // shown below as "noch keine Pruefung"; the button works the same
    }
    $refreshTask = $services->taskStore->latest(TaskKind::REFRESH);
}
$refreshRunning = ($refreshTask['status'] ?? null) === 'running';
$ollamaPullTask = $services->taskStore->latest(TaskKind::OLLAMA_PULL);
$ollamaStatusTask = $services->taskStore->latest(TaskKind::OLLAMA_STATUS);
$ollamaPullRunning = ($ollamaPullTask['status'] ?? null) === 'running';
$ollamaStatusRunning = ($ollamaStatusTask['status'] ?? null) === 'running';
$ollamaBusy = $ollamaPullRunning || $ollamaStatusRunning;

// Ollama: the quick look (GET /api/tags, short timeouts) - never a pull - and what the last registry check said.
$ollamaInstalled = $config->ollamaEnabled ? $services->ollamaInventory->fetch() : null;
$ollamaStored = $services->statusRepository->loadOllamaModels();
$ollamaRows = $ollamaInstalled !== null && $ollamaInstalled->reachable ? OllamaModelStatus::rows($ollamaInstalled, $config->ollamaModels, $ollamaStored) : [];
$ollamaCount = [OllamaModelRow::CURRENT => 0, OllamaModelRow::UPDATE => 0, OllamaModelRow::UNKNOWN => 0, OllamaModelRow::MISSING => 0, OllamaModelRow::UNCHECKED => 0];
foreach ($ollamaRows as $row) {
    $ollamaCount[$row->status]++;
}
$ollamaPollKind = $ollamaPullRunning ? TaskKind::OLLAMA_PULL : ($ollamaStatusRunning ? TaskKind::OLLAMA_STATUS : null);

// Where the user's files live, as far as Docker tells us (only this container's mounts are read)
try {
    $ownMounts = $docker->inspectContainer((string) gethostname())['Mounts'] ?? [];
} catch (\Throwable) {
    $ownMounts = [];
}
/** @var ContainerStatus[] $statuses */
$statuses = $cached['statuses'] ?? [];
$checkedAt = $cached['checkedAt'] ?? null;
$desktopRow = $services->statusRepository->loadDockerDesktop();
$desktop = $desktopRow['status'] ?? null;
// Docker Desktop installed since the last check: look again now instead of offering the old update until tomorrow
if ($desktop !== null) {
    $rechecked = DesktopRecheck::ifReinstalled($desktop, static fn (): string => (string) ($docker->version()['Platform']['Name'] ?? ''), $services->dockerDesktop);
    if ($rechecked !== null) {
        $services->statusRepository->saveDockerDesktop($rechecked);
        $desktop = $rechecked;
    }
}
// the started installer download is remembered until Docker Desktop is up to date (then the note is obsolete)
$desktopDownload = $services->settings->desktopDownload();
if ($desktopDownload !== null && $desktop !== null && $desktop->isDesktop && $desktop->latestVersion !== null && !$desktop->updateAvailable) {
    $services->settings->clearDesktopDownload();
    $desktopDownload = null;
}
if ($desktopDownload !== null && ($desktop === null || $desktop->latestVersion !== $desktopDownload['version'])) {
    $desktopDownload = null; // a newer version came out since - the old download is not the one to run
}
$job =$services->jobStore->latest();
$jobRunning = ($job['status'] ?? null) === 'running';
// the gear in the header: settings and technical details live on their own page, the start page stays short
$settingsView = isset($_GET['settings']);

$applicable = array_values(array_filter($statuses, static fn (ContainerStatus $s) => $s->canApply()));
$blocked = array_values(array_filter($statuses, static fn (ContainerStatus $s) => $s->updateAvailable && !$s->canApply()));
$withoutRestartPolicy = array_values(array_filter($statuses, static fn (ContainerStatus $s) => $s->isRunning() && $s->restartPolicy === 'no'));

// The update plan: what can be updated, how long each takes, and what is running right now.
$composePlans = $services->statusRepository->loadComposePlans();
$plan = $services->planBuilder->build($statuses, $desktop, $composePlans);
$statusByName = [];
foreach ($statuses as $s) {
    $statusByName[$s->name] = $s;
}
$activity = [];
foreach ($plan->items as $item) {
    $activity[$item->name] = $services->activity->report($statusByName[$item->name]);
}
$pendingPlan = $services->plannedRuns->pending();

// the start page's one-word state per service, and the totals for the status bar
$stateOf = static fn (ContainerStatus $s): array => ServiceState::of($s, static fn (int $t): string => (new DateTimeImmutable('@' . $t))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('d.m.'));
$serviceStates = [];
foreach ($statuses as $s) {
    $serviceStates[$s->name] = $stateOf($s);
}
$serviceTotals = ServiceState::totals($statuses, $serviceStates);
$anyPinned = in_array(ServiceState::PINNED, array_column($serviceStates, 'key'), true);
$n8nActivity = $settings->activityN8n();

$backupRows = $db->pdo->query('SELECT * FROM backups ORDER BY started_at DESC LIMIT 50')->fetchAll(\PDO::FETCH_ASSOC);

$flash = isset($_GET['flash']) ? (string) $_GET['flash'] : null;
$flashOk = ($_GET['ok'] ?? '1') === '1';

// every POST form of the page gets the session's anti-forgery token
header('Cache-Control: no-store');
ob_start(static function (string $html) use ($csrfToken, $settingsView): string {
    $html = Csrf::inject($html, $csrfToken);
    // the forms of the settings page lead back to the settings page (the browser sends no referer, see nginx.conf)
    return $settingsView ? (string) preg_replace('/(<form\b[^>]*\bmethod="post"[^>]*>)/i', '$1<input type="hidden" name="return" value="settings">', $html) : $html;
});

?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php if (!$settingsView && ($jobRunning || $refreshRunning)): ?>
<?php // not <meta refresh> alone: on an address with "#update-lauf" the browser treats that as a jump within the page and never reloads ?>
<script>setTimeout(function () { location.reload(); }, 4000);</script>
<noscript><meta http-equiv="refresh" content="4"></noscript>
<?php endif; ?>
<title>Stackwart</title>
<?php include __DIR__ . '/../templates/styles.php'; ?>
</head>
<body>

<header class="brand">
  <img src="assets/tmh-logo.jpg" alt="TMH Media - Marketing und IT-Lösungen" width="240" height="60">
  <div>
    <h1>Stackwart</h1>
    <p class="muted">Updates für Windows-Nutzer mit Docker Desktop und lokaler KI, ohne Linux-Kenntnisse</p>
  </div>
  <a href="?check=1" style="margin-left:auto">Systemprüfung</a>
  <a href="?logs=1">Protokolle</a>
  <a href="?setup=welcome">Einrichtung</a>
  <a href="?settings=1" class="gear" title="Einstellungen und Technik"><span aria-hidden="true">&#9881;&#65038;</span> Einstellungen</a>
  <form method="post">
    <input type="hidden" name="action" value="logout">
    <button type="submit">Abmelden</button>
  </form>
</header>

<?php if ($flash !== null): ?>
  <div class="flash <?= $flashOk ? 'flash-ok' : 'flash-error' ?>"><?= h($flash) ?></div>
<?php endif; ?>

<?php
$selfStatus = $services->selfUpdater->status();
$latestRelease = $services->settings->latestToolRelease();
include __DIR__ . '/../templates/self-update.php';
?>

<?php if ($refreshTask !== null): ?>
  <?php if ($refreshRunning): ?>
    <div class="flash flash-info">
      <strong>Prüfung läuft</strong> (seit <?= h(berlinTime((int) $refreshTask['startedAt'])) ?> Uhr). Sie dauert rund eine Minute und läuft im Hintergrund &ndash; die Seite aktualisiert sich von selbst und bleibt bedienbar.
    </div>
  <?php elseif (($refreshTask['status'] ?? '') === 'finished' || ($refreshTask['status'] ?? '') === 'failed' || ($refreshTask['status'] ?? '') === 'interrupted'): ?>
    <div class="flash <?= ($refreshTask['status'] ?? '') === 'finished' ? 'flash-ok' : 'flash-error' ?>">
      <?php if (($refreshTask['status'] ?? '') === 'finished'): ?>
        <?= h((string) $refreshTask['summary']) ?>
      <?php elseif (($refreshTask['status'] ?? '') === 'interrupted'): ?>
        Die Prüfung wurde unterbrochen (z.B. Neustart von Docker) &ndash; bitte noch einmal starten.
      <?php else: ?>
        Die Prüfung ist fehlgeschlagen: <?= h((string) $refreshTask['error']) ?>
      <?php endif; ?>
      <form method="post" class="inline-form" style="display:inline">
        <input type="hidden" name="action" value="dismiss-task">
        <input type="hidden" name="kind" value="<?= h(TaskKind::REFRESH) ?>">
        <button type="submit">Ausblenden</button>
      </form>
    </div>
  <?php endif; ?>
<?php endif; ?>

<?php if ($settingsView): ?>
  <p><a href="index.php">&larr; Zurück zum Dashboard</a></p>
<?php else: ?>
<?php $applicableCount = $plan->serviceCount(); include __DIR__ . '/../templates/statusbar.php'; ?>

<?php if ($job !== null): ?>
  <h2 id="update-lauf">Update-Lauf
    <?php if ($jobRunning): ?><span class="badge badge-monitor">läuft ...</span>
    <?php elseif (($job['status'] ?? '') === 'interrupted'): ?><span class="badge badge-error">unterbrochen</span>
    <?php else: ?><span class="badge badge-ok">fertig</span><?php endif; ?>
  </h2>
  <p class="muted">
    gestartet <?= h(berlinTime((int) $job['startedAt'])) ?> Uhr<?= $job['finishedAt'] ? ', beendet ' . h(berlinTime((int) $job['finishedAt'])) . ' Uhr' : '' ?>.
    <?php if ($jobRunning): ?>Die Seite aktualisiert sich alle paar Sekunden von selbst. Pro Container dauert es rund eine Minute (Sicherung, neue Version laden, Dienst ersetzen, prüfen).<?php endif; ?>
    <?php if (($job['status'] ?? '') === 'interrupted'): ?>Der Prozess wurde beendet, bevor alle Container fertig waren (z.B. Neustart von Docker) - bitte neu prüfen und den Stand ansehen.<?php endif; ?>
  </p>
  <?php if ($jobRunning):
    $now = time();
    $queueTotal = count($job['items']);
    $queueDone = count(array_filter($job['items'], static fn (array $i): bool => !in_array($i['state'], ['pending', 'running'], true)));
    $queuePercent = (int) floor(UpdateSteps::overall($job, $now) * 100);
    $queueLeft = UpdateSteps::remainingSeconds($job, $now);
    $queueLeftText = $queueLeft === null ? '' : ($queueLeft < 90 ? 'noch ca. ' . max(10, (int) (ceil($queueLeft / 10) * 10)) . ' Sek.' : 'noch ca. ' . (int) ceil($queueLeft / 60) . ' Min.');
  ?>
    <div class="queue-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $queuePercent ?>" aria-label="Gesamtfortschritt">
      <div class="queue-bar-text"><strong>Gesamt: <?= $queueDone ?> von <?= $queueTotal ?> fertig</strong> &ndash; <?= $queuePercent ?> %<?= $queueLeftText !== '' ? ' &ndash; ' . h($queueLeftText) : '' ?></div>
      <div class="bar"><div class="bar-fill" style="width:<?= $queuePercent ?>%"></div></div>
    </div>
  <?php endif; ?>
  <div class="table-wrap"><table>
    <tr><th>Container</th><th>Stand</th><th>Meldung</th></tr>
    <?php foreach ($job['items'] as $item): ?>
      <tr>
        <td><?= h($item['name']) ?></td>
        <td>
          <?php if ($item['state'] === 'pending'): ?><span class="badge badge-neutral">wartet</span>
          <?php elseif ($item['state'] === 'running'):
              $itemPercent = (int) floor(UpdateSteps::fraction($item, time()) * 100);
              $itemSince = max(0, time() - (int) ($item['startedAt'] ?? time()));
          ?>
            <div class="bar bar-item" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $itemPercent ?>"><div class="bar-fill bar-active" style="width:<?= max(4, $itemPercent) ?>%"></div></div>
            <div class="muted bar-note"><?= h(UpdateSteps::label($item['step'] ?? null)) ?> &ndash; seit <?= $itemSince < 60 ? $itemSince . ' Sek.' : intdiv($itemSince, 60) . ' Min. ' . ($itemSince % 60) . ' Sek.' ?></div>
          <?php elseif ($item['state'] === 'updated'): ?><span class="badge badge-ok">aktualisiert</span>
          <?php elseif ($item['state'] === 'rolled_back'): ?><span class="badge badge-error">zurückgerollt</span>
          <?php elseif ($item['state'] === 'skipped'): ?><span class="badge badge-neutral">übersprungen</span>
          <?php else: ?><span class="badge badge-error">fehlgeschlagen</span><?php endif; ?>
        </td>
        <td class="muted"><?= h((string) $item['message']) ?></td>
      </tr>
    <?php endforeach; ?>
  </table></div>
  <?php if (!$jobRunning): ?>
    <form method="post" class="inline-form">
      <input type="hidden" name="action" value="dismiss-job">
      <button type="submit">Ausblenden</button>
    </form>
  <?php endif; ?>
<?php endif; ?>

<?php
/** "ca. 45 Sek." / "ca. 2 Min." / "ca. 2 Std." for the plan. */
function formatEstimate(int $seconds): string
{
    if ($seconds < 60) {
        return 'ca. ' . max(10, (int) (ceil($seconds / 10) * 10)) . ' Sek.';
    }
    if ($seconds < 3600) {
        return 'ca. ' . (int) ceil($seconds / 60) . ' Min.';
    }

    return 'ca. ' . (int) ceil($seconds / 3600) . ' Std.';
}

$whenLabel = static function (\App\Plan\PlannedRun $run): string {
    if ($run->waitForIdle) {
        return 'sobald nichts mehr läuft (höchstens bis ' . berlinTime($run->deadlineAt) . ' Uhr)';
    }

    return berlinTime($run->startAt) . ' Uhr';
};
?>
<h2 id="update-plan">Update-Plan</h2>
<form method="post" class="inline-form">
  <input type="hidden" name="action" value="refresh-status">
  <button type="submit" <?= $jobRunning ? 'disabled title="während eines Update-Laufs nicht möglich"' : ($refreshRunning ? 'disabled title="die Prüfung läuft bereits"' : '') ?>>Jetzt auf Updates prüfen</button>
  <span class="muted">
    Zuletzt geprüft: <strong><?= $checkedAt !== null ? h(berlinTime($checkedAt)) . ' Uhr' : 'noch nie' ?></strong>
    - automatisch alle <?= h(formatDuration($settings->checkIntervalSeconds())) ?>.
  </span>
</form>

<?php if ($pendingPlan !== null): ?>
  <div class="plan-box plan-pending">
    <strong>Vorgemerkt:</strong> <?= h(implode(', ', $pendingPlan->names)) ?> &ndash; startet <?= h($whenLabel($pendingPlan)) ?>.
    <form method="post" class="inline-form" style="display:inline">
      <input type="hidden" name="action" value="cancel-plan">
      <button type="submit">Abbrechen</button>
    </form>
  </div>
<?php endif; ?>

<?php if ($checkedAt === null): ?>
  <div class="plan-box">
    <p class="lead"><?= $refreshRunning ? 'Die erste Prüfung läuft ...' : 'Noch keine Prüfung vorhanden.' ?></p>
    <p class="muted"><?= $refreshRunning ? 'Sobald sie fertig ist, erscheint hier der Update-Plan.' : 'Mit &bdquo;Jetzt auf Updates prüfen&ldquo; starten.' ?></p>
  </div>
<?php elseif ($plan->isEmpty()): ?>
  <div class="plan-box plan-allclear">
    <p class="lead">&#10003; Alles aktuell.</p>
    <p class="muted">Es gibt nichts zu tun. Dienste mit &bdquo;Feste Version&ldquo; (siehe &bdquo;Deine Dienste&ldquo; weiter unten) erscheinen hier erst, wenn eine neuere Version gefunden wurde.</p>
  </div>
<?php else: ?>
  <?php if ($plan->items !== []): ?>
    <form method="post" id="plan-form" class="plan-box">
      <input type="hidden" name="action" value="start-plan">
      <?php $planServices = $plan->serviceCount(); ?>
      <p class="lead"><?= $planServices === 1 ? '1 Update ist bereit.' : $planServices . ' Updates sind bereit.' ?></p>
      <p class="muted">Vorher wird gesichert, bei einem Fehler geht es automatisch zurück. Haken weg = bleibt unverändert.</p>

      <div class="table-wrap"><table class="plan-table">
        <tr><th></th><th>Dienst</th><th>Dauer</th><th>Läuft gerade</th></tr>
        <?php foreach ($plan->items as $item): $act = $activity[$item->name]; ?>
          <tr>
            <td><input type="checkbox" name="containers[]" value="<?= h($item->name) ?>" data-seconds="<?= (int) $item->estimatedSeconds ?>" id="c-<?= h($item->name) ?>" checked></td>
            <td>
              <label for="c-<?= h($item->name) ?>"><strong><?= h(implode(', ', [$item->name, ...$item->groupMembers])) ?></strong></label><br>
              <code><?= h($item->image) ?></code>
              <?php if ($item->change !== null): ?>
                <br>Neue Version: <strong><?= h($item->change) ?></strong>
                <span class="muted">(<?= $item->kind === 'patch' ? 'Fehlerbehebungen' : 'neue Funktionen, gleiche Hauptversion' ?>)</span>
              <?php else: ?>
                <br><span class="muted">Neuer Stand desselben Tags</span>
              <?php endif; ?>
              <?php if ($item->writesTo !== null): ?>
                <br><span class="muted">Version wird in <code><?= h($item->writesTo) ?></code> eingetragen.</span>
              <?php endif; ?>
              <?php if ($item->groupMembers !== []): ?>
                <br><span class="badge badge-update">gemeinsam</span> <span class="muted"><?= 1 + count($item->groupMembers) ?> Dienste, eine Version &ndash; alle oder keiner.</span>
              <?php endif; ?>
              <?php if ($item->sharesImageWith !== []): ?>
                <br><span class="muted">Dasselbe Programmpaket (Image) nutzen auch <?= h(implode(', ', $item->sharesImageWith)) ?> &ndash; diese werden nicht mit aktualisiert.</span>
              <?php endif; ?>
              <?php if ($item->restartPolicy === 'no'): ?>
                <br><span class="muted">Hat keine Neustart-Richtlinie.</span>
              <?php endif; ?>
            </td>
            <td><?= h(formatEstimate($item->estimatedSeconds)) ?><?= $item->estimateMeasured ? '' : ' <span class="muted">(Schätzung)</span>' ?></td>
            <td>
              <?php if ($act->known && $act->busy): ?>
                <span class="badge badge-update">aktiv</span>
                <ul class="activity"><?php foreach ($act->lines as $line): ?><li><?= h($line) ?></li><?php endforeach; ?></ul>
                <span class="muted">Diese Vorgänge würden unterbrochen.</span>
              <?php elseif ($act->known): ?>
                <span class="badge badge-ok">ruhig</span>
                <?php if ($act->note !== null): ?><span class="muted"><?= h($act->note) ?></span><?php endif; ?>
              <?php else: ?>
                <span class="badge badge-neutral">unbekannt</span> <span class="muted"><?= h((string) $act->note) ?></span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </table></div>

      <p><strong>Wann?</strong></p>
      <p class="when">
        <label><input type="radio" name="when" value="now" checked> Jetzt</label>
        <label><input type="radio" name="when" value="idle"> Sobald nichts mehr läuft</label>
        <label><input type="radio" name="when" value="in2h"> In 2 Stunden</label>
        <label><input type="radio" name="when" value="at"> Heute/nächstes Mal um <input type="text" name="at_time" value="03:00" size="5" aria-label="Uhrzeit HH:MM"> Uhr</label>
      </p>
      <details class="tech"><summary>Was bedeutet &bdquo;Sobald nichts mehr läuft&ldquo;?</summary>
        <p class="muted">Es wartet bis zu 4 Stunden und startet nie gegen laufende Vorgänge. War nie Ruhe, passiert nichts und du bekommst eine Meldung. Das gilt nur, wo Aktivität erkennbar ist (&bdquo;unbekannt&ldquo; heißt: nicht erkennbar).</p>
      </details>

      <p>
        <button type="submit" class="primary" <?= $jobRunning ? 'disabled title="es läuft bereits ein Update-Lauf"' : '' ?>>Updates durchführen</button>
        <span class="muted" id="plan-total"></span>
      </p>
    </form>
  <?php endif; ?>

  <?php if ($plan->desktopUpdateAvailable()): ?>
    <?php $installerFile = $plan->desktop->installerUrl !== null ? rawurldecode(basename((string) parse_url($plan->desktop->installerUrl, PHP_URL_PATH))) : ''; ?>
    <div class="plan-box <?= $desktopDownload !== null ? 'plan-allclear' : '' ?>" id="desktop-plan">
      <strong>Docker Desktop <?= h((string) $plan->desktop->installedVersion) ?> &rarr; <?= h((string) $plan->desktop->latestVersion) ?></strong>
      <span class="badge badge-update">selbst installieren</span><br>
      <span class="muted">Alle Container sind dabei 5&ndash;10 Minuten weg. <a href="?settings=1#desktop-hints">Anleitung</a></span>
      <?php if ($desktopDownload !== null): ?>
        <p class="lead">&#10003; Download gestartet <span class="muted">(<?= h(berlinTime($desktopDownload['at'])) ?> Uhr)</span></p>
        <ol>
          <li>Backup ziehen, laufende Vorgänge abwarten.</li>
          <li>Download-Liste im Browser öffnen (<strong>Strg + J</strong>) und <?= $installerFile !== '' ? '<code>' . h($installerFile) . '</code>' : 'den Installer' ?> starten. Docker startet dabei neu.</li>
          <li>Danach diese Seite neu laden.</li>
        </ol>
      <?php endif; ?>
      <?php if ($plan->desktop->installerUrl !== null): ?>
        <form method="post" id="desktop-download-form" class="inline-form">
          <input type="hidden" name="action" value="desktop-download-started">
          <a class="button primary" id="desktop-download" href="<?= h($plan->desktop->installerUrl) ?>" rel="noopener"><?= $desktopDownload !== null ? 'Installer noch einmal herunterladen' : 'Installer ' . h((string) $plan->desktop->latestVersion) . ' herunterladen' ?><?= $plan->desktop->installerBytes !== null ? ' (' . h(Format::bytes($plan->desktop->installerBytes)) . ')' : '' ?></a>
          <span class="muted">direkt von Docker</span>
        </form>
        <script>
          // the link starts the download; on the way the click is reported, so the status bar can show "Download gestartet"
          (function () {
            var link = document.getElementById('desktop-download');
            var form = document.getElementById('desktop-download-form');
            link.addEventListener('click', function () {
              setTimeout(function () {
                fetch('index.php', { method: 'POST', body: new FormData(form), credentials: 'same-origin' })
                  .then(function () { window.location.replace('index.php?dl=1#desktop-plan'); })
                  .catch(function () {});
              }, 400);
            });
          })();
        </script>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <?php if ($plan->manual !== []): ?>
    <div class="plan-box">
      <strong>Update vorhanden, aber das Tool kann es nicht selbst einspielen:</strong>
      <a href="?compose=1" style="margin-left:1rem">Compose-Vorschau: was müsste sich ändern?</a>
      <?php if (count(array_filter($plan->manual, static fn (array $m): bool => (ManualExplanation::of($m)['consent'] ?? false) === true)) > 0): ?>
        <form method="post" class="inline-form">
          <input type="hidden" name="action" value="allow-stack-access">
          <p>
            <button type="submit" class="primary">Zugriff erlauben und neu prüfen</button>
            <span class="muted">Das Tool darf die Compose-Dateien deines Setups über einen kurzen Hilfs-Container lesen und bei einem Update nur die Zeile mit der Version ändern (vorher Sicherungskopie). Du kannst das später unter Einstellungen (Zahnrad oben) wieder ausschalten.</span>
          </p>
        </form>
      <?php endif; ?>
      <ul class="manual">
        <?php foreach ($plan->manual as $m): $why = ManualExplanation::of($m); ?>
          <li class="<?= $why['info'] ? 'manual-info' : '' ?>">
            <strong><?= h($m['name']) ?></strong>
            <?php if (($m['change'] ?? null) !== null): ?><code><?= h($m['change']) ?></code><?php else: ?><span class="muted">neuer Stand verfügbar</span><?php endif; ?>
            <details class="tech"><summary>Warum, und was tun?</summary>
              <p><?= h($why['text']) ?></p>
              <p><strong>Nächster Schritt:</strong> <?= h($why['next']) ?></p>
              <?php if ($why['details'] !== null): ?><p class="muted"><?= h($why['details']) ?></p><?php endif; ?>
            </details>
          </li>
        <?php endforeach; ?>
      </ul>
    </div>
  <?php endif; ?>
<?php endif; ?>

<?php if ($plan->majorNotes !== []): ?>
  <details class="plan-box fold" id="hauptversionen">
    <summary><strong>Neue Hauptversionen (<?= count($plan->majorNotes) ?>)</strong>
      <span class="muted"><?= h(implode(', ', array_map(static fn (array $n): string => $n['name'] . ' ' . $n['newerMajor'], $plan->majorNotes))) ?> &ndash; nie automatisch</span></summary>
    <p class="muted">Hauptversionen können Daten und Einstellungen umstellen, und das lässt sich nicht einfach rückgängig machen. Deshalb: <?= (int) $settings->versionRules()->majorDays ?> Tage Wartezeit (Einstellungen &rarr; Versionsregeln), dann entscheidest du.</p>
    <ul>
      <?php foreach ($plan->majorNotes as $n): ?>
        <li>
          <strong><?= h($n['name']) ?></strong> <code><?= h($n['current']) ?> &rarr; <?= h($n['newerMajor']) ?></code>
          <span class="muted">
            <?php if ($n['eligibleAt'] === null): ?>
              &ndash; Alter der Version unbekannt, Wartezeit nicht prüfbar.
            <?php elseif (time() >= $n['eligibleAt']): ?>
              &ndash; Wartezeit erreicht (seit <?= h(berlinTime((int) $n['published'])) ?>). Jetzt Release Notes lesen, sichern und bewusst selbst durchführen.
            <?php else: ?>
              &ndash; erst <?= (int) floor((time() - (int) $n['published']) / 86400) ?> Tage alt, frei ab <?= h(berlinTime((int) $n['eligibleAt'])) ?> Uhr.
            <?php endif; ?>
          </span>
          <?php
          $checkItems = MajorChecklist::items((string) $n['repository'], (string) $n['newerMajor']);
          $checkTicked = MajorChecklist::sanitize($checkItems, $settings->majorChecklist(MajorChecklist::key($n['name'], (string) $n['newerMajor'])));
          $checkDone = MajorChecklist::isComplete($checkItems, $checkTicked);
          ?>
          <details class="hints" <?= $checkTicked !== [] && !$checkDone ? 'open' : '' ?>>
            <summary>Checkliste vor dem Wechsel &ndash; <?= count($checkTicked) ?> von <?= count($checkItems) ?> erledigt
              <?php if ($checkDone): ?><span class="badge badge-ok">alles abgehakt</span><?php endif; ?></summary>
            <form method="post" class="inline-form">
              <input type="hidden" name="action" value="save-major-checklist">
              <input type="hidden" name="name" value="<?= h($n['name']) ?>">
              <input type="hidden" name="target" value="<?= h((string) $n['newerMajor']) ?>">
              <?php foreach ($checkItems as $item): ?>
                <p style="margin:0.5rem 0">
                  <label><input type="checkbox" name="items[]" value="<?= h($item['id']) ?>" <?= in_array($item['id'], $checkTicked, true) ? 'checked' : '' ?>> <?= h($item['text']) ?></label>
                  <?php if ($item['link'] !== null): ?> <a href="<?= h($item['link']) ?>" target="_blank" rel="noopener noreferrer">(Seite öffnen)</a><?php endif; ?>
                  <?php if ($item['hint'] !== null): ?><br><span class="muted"><?= h($item['hint']) ?></span><?php endif; ?>
                </p>
              <?php endforeach; ?>
              <p><button type="submit" class="small">Haken speichern</button>
                <span class="muted">Das Tool prüft die Punkte nicht &ndash; die Liste soll nur verhindern, dass etwas vergessen wird.</span></p>
            </form>
            <?php if ($checkDone): ?>
              <p><strong>Alles abgehakt.</strong> Den Wechsel führst du selbst durch: die neue Version in deinen Compose-Dateien eintragen und den Dienst neu starten (<code>docker compose up -d</code>). Das Tool spielt Hauptversionen bewusst nicht selbst ein.</p>
            <?php endif; ?>
          </details>
        </li>
      <?php endforeach; ?>
    </ul>
  </details>
  <?php // saving a checklist leads back to "#hauptversionen": open the fold then ?>
  <script>if (location.hash === '#hauptversionen') { document.getElementById('hauptversionen').open = true; }</script>
<?php endif; ?>

<?php if ($plan->waiting !== []): ?>
  <details class="plan-box fold">
    <summary><strong>Neuere Versionen, die noch warten (<?= count($plan->waiting) ?>)</strong></summary>
    <p class="muted">Frisch veröffentlichte Versionen werden erst nach einer Wartezeit angeboten.</p>
    <ul>
      <?php foreach ($plan->waiting as $w): ?>
        <li><strong><?= h($w['name']) ?></strong> <code><?= h($w['current']) ?> &rarr; <?= h($w['tag']) ?></code>
          <span class="muted">&ndash; <?= $w['until'] !== null ? 'frei ab ' . h(berlinTime((int) $w['until'])) . ' Uhr' : 'Alter unbekannt' ?></span></li>
      <?php endforeach; ?>
    </ul>
  </details>
<?php endif; ?>

<script>
  (function () {
    var form = document.getElementById('plan-form');
    if (!form) { return; }
    var total = document.getElementById('plan-total');
    function update() {
      var boxes = form.querySelectorAll('input[name="containers[]"]');
      var n = 0, seconds = 0;
      boxes.forEach(function (b) { if (b.checked) { n++; seconds += parseInt(b.getAttribute('data-seconds'), 10) || 0; } });
      var minutes = Math.max(1, Math.round(seconds / 60));
      total.textContent = n === 0 ? 'Nichts angehakt.' : n + ' Dienst(e), nacheinander - insgesamt etwa ' + minutes + ' Min., jeder davon nur kurz nicht erreichbar.';
      form.querySelector('button.primary').disabled = n === 0 || <?= $jobRunning ? 'true' : 'false' ?>;
    }
    form.addEventListener('change', update);
    update();
  })();
</script>

<?php include __DIR__ . '/../templates/services.php'; ?>

<?php include __DIR__ . '/../templates/ollama-card.php'; ?>
<?php endif; ?>

<?php if ($settingsView): ?>
<section id="expert">
  <h2 style="margin-top:0.5rem">Einstellungen und Technik</h2>
  <p class="muted">Docker Desktop, Container, Backups und alle Einstellungen. Für den Alltag brauchst du diese Seite nicht &ndash; die Startseite zeigt, was zu tun ist.</p>
<?php if ($desktop !== null): ?>
  <h3 id="docker-desktop">Docker Desktop</h3>
  <p>
    <?php if (!$desktop->isDesktop): ?>
      <span class="muted"><?= h((string) $desktop->note) ?></span>
    <?php elseif ($desktop->latestVersion === null): ?>
      Installiert: <code><?= h((string) $desktop->installedVersion) ?></code> (Engine <?= h($desktop->engineVersion) ?>)
      <span class="muted">- neueste Version nicht ermittelbar: <?= h((string) $desktop->note) ?></span>
    <?php elseif ($desktop->updateAvailable): ?>
      <span class="badge badge-update">Update verfügbar</span>
      Installiert <code><?= h((string) $desktop->installedVersion) ?></code>, neu <code><?= h((string) $desktop->latestVersion) ?></code>
      (Engine <?= h($desktop->engineVersion) ?>)
    <?php else: ?>
      <span class="badge badge-ok">aktuell</span>
      <code><?= h((string) $desktop->installedVersion) ?></code> (Engine <?= h($desktop->engineVersion) ?>)
    <?php endif; ?>
    <span class="muted">- geprüft <?= $desktopRow !== null ? h(berlinTime($desktopRow['checkedAt'])) . ' Uhr' : '' ?></span>
  </p>

  <?php if ($desktop->isDesktop): ?>
  <details class="hints" id="desktop-hints" <?= $plan->desktopUpdateAvailable() ? 'open' : '' ?>>
    <summary>Hinweise zum Docker-Desktop-Update</summary>
    <p class="muted">Docker Desktop lässt sich nicht aus einem Container heraus aktualisieren und muss es auch nicht sein: Das Update ersetzt Docker selbst, dabei werden <strong>Docker und alle Container neu gestartet</strong> (rund 1-5 Minuten, in denen z.B. n8n und die Bridges nicht erreichbar sind).</p>
    <p><strong>Vorher</strong></p>
    <ol>
      <li>Einen ruhigen Zeitpunkt wählen und laufende Workflows und Importe abwarten.</li>
      <li>Ein Backup ziehen: im Abschnitt "Backups" dieses Dashboards bzw. mit deinem gewohnten Backup-Werkzeug.</li>
      <li><a href="<?= h($desktop->releaseNotesUrl) ?>" target="_blank" rel="noopener">Release Notes</a> kurz auf Hinweise zu "breaking changes" ansehen.</li>
      <li>
        Prüfen, was nach dem Neustart <strong>von selbst zurückkommt</strong>:
        <?php if ($withoutRestartPolicy === []): ?>
          alle laufenden Container haben eine Neustart-Richtlinie (z.B. <code>unless-stopped</code>) - gut.
        <?php else: ?>
          <span class="badge badge-update">Achtung</span> diese laufenden Container haben <strong>keine</strong> Neustart-Richtlinie und bleiben nach dem Update aus, bis du sie von Hand startest:
          <?= h(implode(', ', array_map(static fn (ContainerStatus $s) => $s->name, $withoutRestartPolicy))) ?>.
        <?php endif; ?>
        Container, die du bewusst nur bei Bedarf startest (z.B. Compose-Profile "on-demand"/"batch"), bleiben ebenfalls aus - das ist normal.
      </li>
    </ol>
    <p><strong>Durchführen</strong></p>
    <ol>
      <li>
        Docker Desktop zeigt das Update selbst an (Installieren / "Update"),
        <?php if ($desktop->installerUrl !== null): ?>
          oder der <a href="<?= h($desktop->installerUrl) ?>" rel="noopener">Installer <?= h((string) $desktop->latestVersion) ?></a> wird direkt von Docker geladen,
        <?php endif; ?>
        <em>oder</em> in PowerShell: <code>winget upgrade Docker.DockerDesktop</code>.
      </li>
      <li>Warten, bis das Docker-Symbol wieder "running" zeigt. Dieses Dashboard ist währenddessen kurz nicht erreichbar.</li>
    </ol>
    <p><strong>Danach prüfen</strong></p>
    <ol>
      <li>Hier auf "Jetzt auf Updates prüfen" klicken: alle erwarteten Container müssen wieder laufen (die Tabelle "Container" unten zeigt gestoppte als "gestoppt").</li>
      <li>Wichtige Dienste kurz antesten (zum Beispiel deren Weboberflächen und Ollama unter <code>http://localhost:11434</code>).</li>
      <li>Fehlt etwas: im Ordner des Compose-Setups die betroffenen Dienste mit <code>docker compose up -d</code> starten bzw. den Update-Lauf wiederholen.</li>
      <li>Bei neuen Docker-Versionen kann sich das Download-Verhalten ändern: ob <code>docker pull</code> großer Images nun wieder ohne "tls: bad record MAC" klappt, ist einen Test wert - der Fallback dieses Tools bleibt als Sicherheitsnetz bestehen.</li>
    </ol>
  </details>
  <?php endif; ?>
<?php endif; ?>

<h2>Container</h2>
<div class="table-wrap"><table>
  <tr><th>Name</th><th>Image</th><th>Policy</th><th>Verwaltet von</th><th>Neustart</th><th>Status</th></tr>
  <?php foreach ($statuses as $s): ?>
    <tr>
      <td><?= h($s->name) ?></td>
      <td><code><?= h($s->image) ?></code></td>
      <td><?= h($config->policyFor($s->name)->value) ?></td>
      <td><?= $s->composeProject !== null ? h('Compose: ' . $s->composeProject) : '-' ?></td>
      <td><?= h($s->restartPolicy) ?></td>
      <td>
        <?php if (!$s->isRunning()): ?>
          <span class="badge badge-neutral">gestoppt (<?= h($s->state) ?>)</span>
        <?php elseif ($s->error !== null): ?>
          <span class="badge badge-error">Fehler</span> <?= h($s->error) ?>
        <?php elseif ($s->updateAvailable): ?>
          <span class="badge badge-update">Update verfügbar</span>
          <?php if ($s->action === UpdateAction::Pulled->value): ?><span class="muted">(Image geladen, Container unverändert)</span><?php endif; ?>
        <?php elseif ($s->status === UpdateStatus::Pinned->value): ?>
          <span class="badge badge-neutral" title="<?= h(ServiceState::PINNED_EXPLANATION) ?>">Feste Version</span>
        <?php elseif ($s->status === UpdateStatus::NotCheckable->value): ?>
          <span class="badge badge-neutral">nicht prüfbar</span> <span class="muted"><?= h((string) $s->detail) ?></span>
        <?php else: ?>
          <span class="badge badge-ok">aktuell</span>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  <?php if ($statuses === []): ?>
    <tr><td colspan="6" class="muted">Keine Container gefunden.</td></tr>
  <?php endif; ?>
</table></div>
<p class="muted">
  <strong>Feste Version</strong> (technisch: per Digest gepinnt) heißt: der Container wurde mit dem unveränderlichen "Fingerabdruck" des Images gestartet (<code>image@sha256:...</code>) statt mit einem Tag, das der Hersteller jederzeit auf eine neue Version umhängen kann. Er bleibt deshalb auf exakt diesem Stand, bis jemand den Fingerabdruck in der Konfiguration austauscht - ein Update heißt dort: Pin ändern (bei einem Setup, das seine Versionen in Dateien festschreibt, ändert man die Datei), nicht "neu laden".
  Der Vergleich fragt nur die Registry ab (HEAD), es wird nichts heruntergeladen.
</p>

<h2>Backups &amp; Wiederherstellung</h2>
<div class="table-wrap"><table>
  <tr><th>Container</th><th>Zeitpunkt (UTC)</th><th>Status</th><th>Verzeichnis</th><th></th></tr>
  <?php foreach ($backupRows as $b): ?>
    <tr>
      <td><?= h($b['container_name']) ?></td>
      <td><?= h($b['started_at']) ?></td>
      <td>
        <?php if ($b['status'] === 'success'): ?>
          <span class="badge badge-ok">ok</span>
        <?php else: ?>
          <span class="badge badge-error"><?= h($b['status']) ?></span>
        <?php endif; ?>
      </td>
      <td><code><?= h($b['backup_dir']) ?></code></td>
      <td>
        <?php if ($b['status'] === 'success'): ?>
          <form method="post" onsubmit="return confirm('<?= h($b['container_name']) ?> aus diesem Backup wiederherstellen? Der aktuell laufende Container wird ersetzt und seine Daten-Volumes werden auf den Stand dieses Backups zurückgesetzt.');">
            <input type="hidden" name="action" value="restore">
            <input type="hidden" name="container" value="<?= h($b['container_name']) ?>">
            <input type="hidden" name="backup_id" value="<?= (int) $b['id'] ?>">
            <button type="submit">Wiederherstellen</button>
          </form>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  <?php if ($backupRows === []): ?>
    <tr><td colspan="5" class="muted">Noch keine Backups vorhanden.</td></tr>
  <?php endif; ?>
</table></div>

<h2 id="einstellungen">Allgemeine Einstellungen</h2>
<div class="plan-box">
  <p class="lead">Welche Einstellung gilt?</p>
  <p>
    <strong>Das Dashboard gewinnt.</strong> Was du hier speicherst, gilt und überschreibt <code>config.yaml</code>.
    <code>config.yaml</code> ist nur der <em>Startwert</em> &ndash; er gilt für alles, was du hier noch nicht geändert hast
    (und wieder, wenn du einen Bereich mit &bdquo;Auf config.yaml zurücksetzen&ldquo; zurücksetzt). Die Datei selbst wird nie verändert.
    Du musst sie nie bearbeiten &ndash; alles, was das Dashboard anzeigt, kannst du hier einstellen.
    Zugangsdaten (API-Keys) stehen dagegen nie in der Datenbank: Umgebungsvariable des Containers vor <code>secrets.env</code>.
  </p>
  <div class="table-wrap"><table class="settings-table">
    <tr>
      <td><code>config.yaml</code></td>
      <td><code><?= h($configPath) ?></code></td>
      <td class="muted"><?= is_file($configPath) ? 'vorhanden' : 'fehlt' ?><?= is_file($configPath) && !is_writable($configPath) ? ', schreibgeschützt' : '' ?><?php $hint = ConfigLocation::hostHint($ownMounts, $configPath); ?><?= $hint !== null ? ' &ndash; ' . h($hint) : '' ?></td>
    </tr>
    <tr>
      <td><code>secrets.env</code></td>
      <td><code><?= h($services->secrets->file()) ?></code></td>
      <td class="muted"><?= $services->secrets->fileExists() ? 'vorhanden' : 'noch nicht angelegt' ?><?= $services->secrets->fileExists() && !$services->secrets->isWritable() ? ', schreibgeschützt' : '' ?><?php $hint = ConfigLocation::hostHint($ownMounts, $services->secrets->file()); ?><?= $hint !== null ? ' &ndash; ' . h($hint) : '' ?></td>
    </tr>
    <tr>
      <td>Dashboard-Einstellungen</td>
      <td><code>/data/updates.db</code></td>
      <td class="muted">Datenbank<?php $hint = ConfigLocation::hostHint($ownMounts, '/data/updates.db', toBeEdited: false); ?><?= $hint !== null ? ' &ndash; ' . h($hint) : '' ?></td>
    </tr>
  </table></div>
  <p class="muted">Der Scheduler übernimmt Änderungen beim nächsten Durchlauf (innerhalb einer Minute).</p>
</div>

<h3>Update-Policy</h3>
<?php renderSource($settings, 'policies'); ?>
<form method="post" class="settings-form">
  <input type="hidden" name="action" value="save-policies">
  <p>
    <label>Standard für alle Container ohne eigene Einstellung
      <select name="default_policy">
        <?php foreach (ContainerPolicy::cases() as $p): ?>
          <option value="<?= h($p->value) ?>" <?= $config->defaultPolicy === $p ? 'selected' : '' ?>><?= h($p->value) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
  </p>
  <p class="muted">
    <strong>monitor</strong> = nur melden, nichts laden oder ändern &middot;
    <strong>pull-only</strong> = neues Image laden, Container unberührt &middot;
    <strong>restart</strong> = Container ersetzen (bei Compose-verwalteten Containern nie automatisch).
  </p>
  <div class="table-wrap"><table class="settings-table">
    <?php
    $policyNames = array_keys($config->containerPolicies);
    foreach ($statuses as $r) {
        $policyNames[] = $r->name;
    }
    foreach (array_values(array_unique($policyNames)) as $pname):
        $own = $config->containerPolicies[$pname] ?? null;
    ?>
      <tr>
        <td><?= h($pname) ?></td>
        <td>
          <input type="hidden" name="policy_names[]" value="<?= h($pname) ?>">
          <select name="policy_values[]">
            <option value="default" <?= $own === null ? 'selected' : '' ?>>Standard (<?= h($config->defaultPolicy->value) ?>)</option>
            <?php foreach (ContainerPolicy::cases() as $p): ?>
              <option value="<?= h($p->value) ?>" <?= $own === $p ? 'selected' : '' ?>><?= h($p->value) ?></option>
            <?php endforeach; ?>
          </select>
        </td>
      </tr>
    <?php endforeach; ?>
  </table></div>
  <button type="submit">Speichern</button>
</form>

<h3>Zeitplan &amp; Verhalten</h3>
<?php renderSource($settings, 'schedule'); ?>
<form method="post" class="settings-form">
  <input type="hidden" name="action" value="save-schedule">
  <div class="table-wrap"><table class="settings-table">
    <tr>
      <td>Container prüfen alle</td>
      <td><input type="text" name="check_interval" value="<?= h(formatDuration($settings->checkIntervalSeconds())) ?>" size="6"></td>
      <td class="muted">z.B. 24h, 6h, 7d</td>
    </tr>
    <tr>
      <td>Ollama-Modelle prüfen alle</td>
      <td><input type="text" name="ollama_check_interval" value="<?= h(formatDuration($settings->ollamaCheckIntervalSeconds())) ?>" size="6"></td>
      <td class="muted">z.B. 7d</td>
    </tr>
    <tr>
      <td>Bei policy=restart</td>
      <td colspan="2">
        <label><input type="radio" name="auto_apply_restart" value="0" <?= !$settings->autoApplyRestart() ? 'checked' : '' ?>> Nachfragen (manuell im Dashboard bestätigen)</label><br>
        <label><input type="radio" name="auto_apply_restart" value="1" <?= $settings->autoApplyRestart() ? 'checked' : '' ?>> Direkt updaten (automatisch; gilt nie für Compose-verwaltete Container)</label>
      </td>
    </tr>
  </table></div>
  <button type="submit">Speichern</button>
</form>

<h3 id="settings-ollama">Ollama-Modelle</h3>
<?php renderSource($settings, 'ollama'); ?>
<form method="post" class="settings-form">
  <input type="hidden" name="action" value="save-ollama">
  <button type="submit" tabindex="-1" aria-hidden="true" style="position:absolute;left:-9999px">Speichern</button><?php /* Enter in a field saves - it must not trigger "übernehmen" below */ ?>
  <p>
    <label><input type="checkbox" name="ollama_enabled" value="1" <?= $config->ollamaEnabled ? 'checked' : '' ?>>
      <strong>Ollama-Überwachung aktiv</strong> (Modelle auf Updates prüfen &ndash; von Hand und durch den Scheduler)</label>
  </p>
  <p>
    <label>Ollama-Adresse <input type="text" name="ollama_host" value="<?= h($config->ollamaHost) ?>" size="40" placeholder="<?= h(ConfigLoader::DEFAULT_OLLAMA_HOST) ?>"></label>
  </p>
  <p class="muted">So, wie dieses Tool Ollama erreicht. Läuft Ollama auf dem Rechner (nicht im selben Docker-Stack): <code><?= h(ConfigLoader::DEFAULT_OLLAMA_HOST) ?></code> &ndash; <code>localhost</code> wäre der Container dieses Tools selbst. Läuft es als Container im selben Netz: <code>http://&lt;Containername&gt;:11434</code>.</p>
  <p>
    <button type="submit" name="action" value="adopt-ollama-models" class="primary">Installierte Modelle übernehmen</button>
    <span class="muted">der schnellste Weg: fragt Ollama unter der Adresse oben, welche Modelle installiert sind, und trägt sie in die Liste ein. Es wird nichts heruntergeladen. Streichen, was du nicht beobachten willst, kannst du danach in der Liste.</span>
  </p>
  <p class="muted">Modelle zur Überwachung: ein Modell pro Zeile, genau so wie in <code>ollama list</code> (z.B. <code>llama3</code> oder <code>qwen3-embedding:0.6b</code>).</p>
  <p><textarea name="models" rows="8" cols="50"><?= h(implode("\n", $config->ollamaModels)) ?></textarea></p>
  <?php if ($config->ollamaModels === []): ?>
    <p class="muted">
      <strong>Noch keine Modelle zur Überwachung eingetragen.</strong>
      <?php if ($ollamaInstalled !== null && $ollamaInstalled->reachable && $ollamaInstalled->models !== []): ?>
        Gefunden auf <?= h($config->ollamaHost) ?>: <?= h(implode(', ', $ollamaInstalled->modelNames())) ?>.
      <?php elseif ($ollamaInstalled !== null && !$ollamaInstalled->reachable): ?>
        <?= h((string) $ollamaInstalled->error) ?>
      <?php else: ?>
        Mit &bdquo;Installierte Modelle übernehmen&ldquo; (Knopf oben) kannst du die auf der Ollama-Instanz installierten Modelle eintragen lassen.
      <?php endif; ?>
    </p>
  <?php endif; ?>
  <p>
    <label><input type="checkbox" name="pull_missing" value="1" <?= $config->ollamaPullMissing ? 'checked' : '' ?>>
      Nicht vorhandene Modelle <strong>herunterladen</strong> (kann viele GB groß sein; aus = sie werden nur gemeldet)</label>
  </p>
  <p>
    <label><input type="checkbox" name="ollama_auto_pull" value="1" <?= $config->ollamaAutoPull ? 'checked' : '' ?>>
      Neue Stände automatisch laden (Scheduler)</label>
  </p>
  <p class="muted">
    <strong>Aus (empfohlen):</strong> der Scheduler prüft nur, ob es neue Stände gibt, und meldet das per Benachrichtigung (einmal pro Fund) &ndash; geladen wird erst, wenn du in der Karte &bdquo;KI-Modelle&ldquo; auf &bdquo;Aktualisieren&ldquo; klickst.
    <strong>An:</strong> der Scheduler lädt neue Stände überwachter Modelle selbst herunter &ndash; Modelle sind oft viele GB groß.
  </p>
  <button type="submit">Speichern</button>
</form>

<h3>Backups</h3>
<?php renderSource($settings, 'backup'); ?>
<form method="post" class="settings-form">
  <input type="hidden" name="action" value="save-backup">
  <label>Backups aufbewahren für <input type="text" name="retention_days" value="<?= (int) $config->backupRetentionDays ?>" size="4"> Tage</label>
  <button type="submit">Speichern</button>
  <span class="muted">Speicherort (<code><?= h((string) $config->backupPath) ?></code>, Volume <code><?= h($config->backupVolumeName) ?></code>) ist Infrastruktur: der Name kommt von der Compose-Datei (sonst aus config.yaml).</span>
</form>

<h3>Handy-Nachrichten (Notification-Kanäle) &ndash; Zusatz-Funktion (optional)</h3>
<p class="muted">Optional: Meldungen aufs Handy per ntfy. Braucht einen ntfy-Server und die ntfy-App; ohne zeigt die Startseite alle Updates trotzdem.</p>
<?php renderSource($settings, 'notify'); ?>
<div class="table-wrap"><table>
  <tr><th>Typ</th><th>URL</th><th>Token-Env-Var</th><th></th></tr>
  <?php foreach ($settings->notifyChannels() as $i => $channel): ?>
    <tr>
      <td><?= h($channel['type']) ?></td>
      <td><code><?= h($channel['url']) ?></code></td>
      <td><?= h($channel['token_env'] ?? (isset($channel['token']) ? '(Token aus config.yaml)' : '-')) ?></td>
      <td>
        <form method="post">
          <input type="hidden" name="action" value="remove-notify-channel">
          <input type="hidden" name="index" value="<?= (int) $i ?>">
          <button type="submit">Entfernen</button>
        </form>
      </td>
    </tr>
  <?php endforeach; ?>
  <?php if ($settings->notifyChannels() === []): ?>
    <tr><td colspan="4" class="muted">Keine Notification-Kanäle konfiguriert.</td></tr>
  <?php endif; ?>
</table></div>
<?php if ($settings->notifyChannels() !== []): ?>
  <form method="post" class="inline-form">
    <input type="hidden" name="action" value="test-notification">
    <button type="submit">Testmeldung senden</button>
    <span class="muted">schickt sofort eine Meldung an alle Kanäle oben</span>
  </form>
<?php endif; ?>

<form method="post" class="settings-form">
  <input type="hidden" name="action" value="add-notify-channel">
  <p class="muted">Nur ntfy wird aktuell unterstützt. Das Token wird nie direkt gespeichert - nur der Name der Umgebungsvariable, aus der es zur Sendezeit gelesen wird (leer lassen für öffentliche Topics ohne Auth). Topics sind öffentlich lesbar: einen schwer erratbaren Namen wählen.</p>
  <label>ntfy-URL <input type="text" name="url" placeholder="https://ntfy.sh/dein-topic" size="40"></label>
  <label>Token-Env-Var (optional) <input type="text" name="token_env" placeholder="NTFY_TOKEN" size="20"></label>
  <button type="submit">Hinzufügen</button>
</form>


<h3>Versionsregeln</h3>
<?php renderSource($settings, 'versions'); $rules = $settings->versionRules(); ?>
<form method="post" class="settings-form">
  <input type="hidden" name="action" value="save-version-rules">
  <p class="muted">
    Wie lange eine neue Version veröffentlicht sein muss, bevor sie im Update-Plan angeboten wird. <strong>0 = sofort.</strong>
    Gemessen wird ab dem Zeitpunkt, an dem das Image gebaut wurde - bei Release-Builds ist das der Tag der Veröffentlichung.
  </p>
  <div class="table-wrap"><table class="settings-table">
    <tr>
      <td>Kleine Updates (Fehlerbehebungen, z.B. 2.37.11 &rarr; 2.37.14)</td>
      <td><input type="text" name="wait_patch" value="<?= (int) $rules->patchDays ?>" size="3"> Tage</td>
    </tr>
    <tr>
      <td>Funktions-Updates (z.B. 2.37 &rarr; 2.45)</td>
      <td><input type="text" name="wait_minor" value="<?= (int) $rules->minorDays ?>" size="3"> Tage</td>
    </tr>
    <tr>
      <td>Hauptversionen (z.B. 2.x &rarr; 3.0)</td>
      <td><input type="text" name="wait_major" value="<?= (int) $rules->majorDays ?>" size="3"> Tage</td>
    </tr>
  </table></div>
  <p class="muted">
    <strong>Warum werden Hauptversionen nicht sofort übernommen?</strong> Eine Hauptversion (z. B. 2 &rarr; 3) verändert oft Grundlegendes:
    Gespeicherte Daten werden umgebaut (danach lässt sich die alte Version meist nicht mehr zurückholen), Einstellungen heißen anders,
    Erweiterungen und Workflows funktionieren womöglich nicht mehr. In den ersten Wochen erscheinen außerdem meist mehrere Korrekturversionen.
    Deshalb gilt: erst abwarten, dann die Release Notes lesen, eine Sicherung ziehen und <strong>selbst entscheiden</strong>.
    Eine Hauptversion wird nie von allein eingespielt, auch nicht nach Ablauf der Wartezeit.
  </p>
  <button type="submit">Speichern</button>
</form>

<h3>Zugriff auf Compose-Dateien</h3>
<p class="muted">Damit das Tool Updates von Compose-Diensten (z.B. n8n) einspielen kann, muss es die Version in den Dateien deines Setups ändern. Das geschieht über einen kurzen Hilfs-Container, ohne dass du Ordner einbinden musst; es wird nur die Zeile mit der Version geändert, vorher gibt es eine Sicherungskopie.</p>
<form method="post" class="inline-form">
  <?php if ($settings->stackAccess()): ?>
    <span class="badge badge-ok">erlaubt</span>
    <input type="hidden" name="action" value="deny-stack-access">
    <button type="submit">Zugriff wieder ausschalten</button>
  <?php else: ?>
    <span class="badge badge-neutral">nicht erlaubt</span>
    <input type="hidden" name="action" value="allow-stack-access">
    <button type="submit">Zugriff erlauben</button>
  <?php endif; ?>
</form>

<h3>Diagnose</h3>
<p class="muted">Etwas funktioniert in deinem Setup nicht wie erwartet? Der Diagnosebericht fasst zusammen, wie das Tool dein Setup sieht - ohne Zugangsdaten, Adressen und (standardmäßig) Containernamen. Du siehst ihn komplett, <strong>es wird nichts gesendet</strong>.</p>
<form method="get" class="inline-form">
  <input type="hidden" name="diag" value="1">
  <button type="submit">Diagnosebericht ansehen</button>
</form>
<p class="muted">Läuft etwas nicht? Die <a href="?check=1">Systemprüfung</a> testet Docker, Schreibrechte, Platz, Netz, Registries, den bekannten Download-Fehler von Docker Desktop und die eingerichteten Dienste &ndash; und nennt zu jedem Problem die Abhilfe. In den <a href="?logs=1">Protokollen</a> stehen die letzten Meldungen von Dashboard und Scheduler (Zugangsdaten und Adressen werden vor der Anzeige entfernt).</p>

<h3>Aktivität (was läuft gerade?)</h3>
<?php renderSource($settings, 'activity'); ?>
<form method="post" class="settings-form">
  <input type="hidden" name="action" value="save-activity">
  <p class="muted">
    Damit der Update-Plan zeigt, welche <strong>n8n-Workflows</strong> gerade laufen und beim Neustart abgebrochen würden.
    In n8n: <em>Einstellungen &rarr; n8n API &rarr; Create API Key</em>. Label: <code>Stackwart</code>, Expiration: <em>No expiration</em>,
    Berechtigungen (falls n8n sie anbietet): nur Lesen &ndash; Workflows und Ausführungen. Den Key unten einfügen.
    Der Key wird <strong>nicht in der Datenbank</strong>, sondern in der Datei <code><?= h($services->secrets->file()) ?></code> gespeichert
    (nie im Repository, wird bei jedem Aufruf neu gelesen &ndash; kein Neustart nötig) und danach <strong>nie wieder angezeigt</strong>; hier steht nur, ob einer gesetzt ist.
    Ohne diese Angaben schätzt das Tool die Aktivität aus der Auslastung (CPU) und kennzeichnet das als Schätzung.
  </p>
  <?php
  $n8nKeySource = $services->secrets->source($n8nActivity['key_env']);
  $n8nKeyStatus = match ($n8nKeySource) {
      'environment' => 'gesetzt (aus der Umgebung des Containers)',
      'file' => 'gesetzt (in secrets.env)',
      default => 'nicht gesetzt',
  };
  ?>
  <div class="table-wrap"><table class="settings-table">
    <tr>
      <td>n8n-Adresse (vom Tool aus erreichbar)</td>
      <td><input type="text" name="n8n_url" value="<?= h($n8nActivity['url']) ?>" size="34" placeholder="http://host.docker.internal:5678"></td>
    </tr>
    <tr>
      <td>n8n-API-Key</td>
      <td>
        <input type="password" name="n8n_key" value="" size="34" autocomplete="off" placeholder="<?= $n8nKeySource === 'none' ? 'API-Key hier einfügen' : 'leer lassen = unverändert' ?>">
        <span class="badge <?= $n8nKeySource === 'none' ? 'badge-neutral' : 'badge-ok' ?>"><?= h($n8nKeyStatus) ?></span>
      </td>
    </tr>
    <tr>
      <td>Name des Eintrags in <code>secrets.env</code> <span class="muted">(Normalfall: so lassen)</span></td>
      <td><input type="text" name="n8n_key_env" value="<?= h($n8nActivity['key_env']) ?>" size="20"></td>
    </tr>
    <tr>
      <td>Name des n8n-Containers</td>
      <td><input type="text" name="n8n_container" value="<?= h($n8nActivity['container']) ?>" size="20"></td>
    </tr>
  </table></div>
  <button type="submit">Speichern</button>
  <span class="muted">Status: <?= $n8nActivity['url'] === '' ? 'nicht eingerichtet (n8n-Adresse fehlt)' : ($n8nKeySource === 'none' ? 'Adresse gesetzt, aber der API-Key fehlt noch &ndash; oben einfügen und speichern' : 'eingerichtet') ?></span>
</form>
<?php if ($n8nKeySource === 'file'): ?>
  <form method="post" class="inline-form" onsubmit="return confirm('API-Key aus secrets.env entfernen?');">
    <input type="hidden" name="action" value="remove-n8n-key">
    <button type="submit">API-Key entfernen</button>
  </form>
<?php endif; ?>

<p><a href="index.php">&larr; Zurück zum Dashboard</a></p>
</section>
<?php endif; ?>

<?php if ($ollamaPollKind !== null): ?>
<script>
  // Loading a model can take hours: poll its progress instead of reloading the whole page
  // (a reload would throw away what someone is typing in the settings below).
  (function () {
    var states = { pending: 'wartet', running: 'läuft ...', done: 'fertig', failed: 'Fehler', skipped: 'übersprungen' };
    var box = document.querySelector('.ollama-task[data-kind="<?= h($ollamaPollKind) ?>"]');
    var itemsBox = box ? box.querySelector('.task-items') : null;
    function render(data) {
      if (!itemsBox) { return; }
      var ul = document.createElement('ul');
      ul.className = 'activity';
      (data.items || []).forEach(function (item) {
        var li = document.createElement('li');
        var code = document.createElement('code');
        code.textContent = item.name;
        li.appendChild(code);
        li.appendChild(document.createTextNode(' – ' + (states[item.state] || item.state) + (item.message ? ': ' + item.message : '')));
        ul.appendChild(li);
      });
      itemsBox.replaceChildren(ul);
    }
    function poll() {
      fetch('index.php?task-status=<?= h($ollamaPollKind) ?>', { credentials: 'same-origin', cache: 'no-store' })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (data.status !== 'running') { window.location.reload(); return; }
          render(data);
          setTimeout(poll, 3000);
        })
        .catch(function () { setTimeout(poll, 10000); });
    }
    setTimeout(poll, 3000);
  })();
</script>
<?php endif; ?>

</body>
</html>
