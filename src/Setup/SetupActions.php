<?php

declare(strict_types=1);

namespace App\Setup;

use App\Config\ContainerPolicy;
use App\Config\Secrets;
use App\Dashboard\OllamaSettings;
use App\Ollama\OllamaInventoryResult;
use App\Storage\SettingsRepository;

/**
 * What the buttons of the setup assistant do. Everything that talks to the
 * outside world (Ollama, n8n, the notification server) is handed in as a
 * closure, so this is testable without a network - and the secrets (the n8n key,
 * the ntfy token) go into secrets.env, never into the database or a message.
 */
final class SetupActions
{
    public const NTFY_TOKEN_NAME = 'NTFY_TOKEN';

    /**
     * @param \Closure(string, bool): OllamaInventoryResult $inventory (host, fresh) the installed Ollama models
     * @param \Closure(string, string): int $n8nWorkflowCount (url, api key) the number of workflows; throws RuntimeException with a message
     * @param \Closure(array<int, array<string, mixed>>): string[] $sendTestNotification (channels) the errors, empty when it arrived
     */
    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly Secrets $secrets,
        private readonly \Closure $inventory,
        private readonly \Closure $n8nWorkflowCount,
        private readonly \Closure $sendTestNotification,
        private readonly bool $isDesktop,
    ) {
    }

    /**
     * @param array<string, mixed> $post what the page submitted
     * @param string $do the button: save, test, adopt, check, finish, dismiss
     */
    public function handle(string $step, string $do, array $post): SetupResult
    {
        $step = SetupFlow::normalize($step, $this->isDesktop);

        if ($do === 'dismiss') {
            $this->settings->setSetupDone('skipped');

            return new SetupResult(null, 'Einrichtung übersprungen - du kannst sie jederzeit über "Einrichtung" oben auf der Seite starten.');
        }

        try {
            return match ($step) {
                SetupFlow::WELCOME => $this->welcome($post),
                SetupFlow::OLLAMA => $this->ollama($do, $post),
                SetupFlow::N8N => $this->n8n($do, $post),
                SetupFlow::NOTIFY => $this->notify($do, $post),
                SetupFlow::FINISH => $this->finish($do),
                default => new SetupResult(SetupFlow::next($step, $this->isDesktop), ''),
            };
        } catch (\RuntimeException $e) {
            return new SetupResult($step, $e->getMessage(), ok: false);
        }
    }

    /**
     * @param array<string, mixed> $post
     */
    private function welcome(array $post): SetupResult
    {
        $policy = ContainerPolicy::tryFrom((string) ($post['policy'] ?? ''))
            ?? throw new \RuntimeException('Bitte eine der drei Möglichkeiten auswählen.');

        $this->settings->setSetupStarted();
        $this->settings->setDefaultPolicy($policy);

        return new SetupResult(SetupFlow::OLLAMA, 'Gespeichert.');
    }

    /**
     * @param array<string, mixed> $post
     */
    private function ollama(string $do, array $post): SetupResult
    {
        $host = OllamaSettings::cleanHost((string) ($post['ollama_host'] ?? ''));
        $this->settings->setSetupStarted();
        $this->settings->setOllamaHost($host);

        if ($do === 'test') {
            $found = ($this->inventory)($host, true);
            if (!$found->reachable) {
                return new SetupResult(SetupFlow::OLLAMA, (string) $found->error, ok: false);
            }

            return new SetupResult(
                SetupFlow::OLLAMA,
                $found->models === []
                    ? 'Ollama antwortet, aber es ist noch kein Modell installiert.'
                    : 'Verbindung steht: ' . count($found->models) . ' Modell(e) gefunden.',
                tested: true,
            );
        }

        if ($do === 'adopt') {
            $installed = ($this->inventory)($host, true);
            $message = (new OllamaSettings($this->settings))->adoptSelected(
                $installed,
                array_map('strval', (array) ($post['models'] ?? [])),
                ($post['ollama_auto_pull'] ?? '0') === '1',
            );

            return new SetupResult(SetupFlow::N8N, $message);
        }

        return new SetupResult(SetupFlow::N8N, 'Adresse gespeichert.');
    }

    /**
     * @param array<string, mixed> $post
     */
    private function n8n(string $do, array $post): SetupResult
    {
        $url = rtrim(trim((string) ($post['n8n_url'] ?? '')), '/');
        $key = trim((string) ($post['n8n_key'] ?? ''));

        if ($url === '' && $key === '') {
            return $do === 'test'
                ? new SetupResult(SetupFlow::N8N, 'Bitte die n8n-Adresse und den API-Key eintragen.', ok: false)
                : new SetupResult(SetupFlow::NOTIFY, 'n8n übersprungen.');
        }
        if ($url === '' || preg_match('#^https?://\S+$#', $url) !== 1) {
            throw new \RuntimeException('Die n8n-Adresse muss mit http:// oder https:// beginnen, z.B. http://host.docker.internal:5678');
        }

        $current = $this->settings->activityN8n();
        $keyName = $current['key_env'];
        $this->settings->setSetupStarted();
        $this->settings->setActivityN8n($url, $keyName, $current['container']);

        $note = $key !== '' ? $this->storeSecret($keyName, $key) : '';

        if ($do === 'test') {
            $useKey = $key !== '' ? $key : $this->secrets->get($keyName);
            if ($useKey === '') {
                throw new \RuntimeException('Es ist noch kein API-Key eingetragen.' . $note);
            }

            try {
                $count = ($this->n8nWorkflowCount)($url, $useKey);
            } catch (\Throwable $e) {
                throw new \RuntimeException('Verbindung zu n8n fehlgeschlagen: ' . $e->getMessage() . '.' . $note);
            }

            return new SetupResult(SetupFlow::N8N, "Verbindung steht: {$count} Workflows gefunden." . $note);
        }

        return new SetupResult(SetupFlow::NOTIFY, 'n8n gespeichert.' . $note);
    }

    /**
     * @param array<string, mixed> $post
     */
    private function notify(string $do, array $post): SetupResult
    {
        $url = trim((string) ($post['notify_url'] ?? ''));
        $token = trim((string) ($post['notify_token'] ?? ''));

        if ($url === '') {
            return $do === 'test'
                ? new SetupResult(SetupFlow::NOTIFY, 'Bitte die Adresse (URL) des ntfy-Themas eintragen.', ok: false)
                : new SetupResult(SetupFlow::next(SetupFlow::NOTIFY, $this->isDesktop), 'Benachrichtigungen übersprungen.');
        }
        if (preg_match('#^https?://\S+$#', $url) !== 1) {
            throw new \RuntimeException('Die Adresse muss mit http:// oder https:// beginnen, z.B. http://192.168.1.20:2586/stackwart');
        }

        $note = $token !== '' ? $this->storeSecret(self::NTFY_TOKEN_NAME, $token) : '';
        $channel = ['type' => 'ntfy', 'url' => $url];
        if ($token !== '' || $this->secrets->has(self::NTFY_TOKEN_NAME)) {
            $channel['token_env'] = self::NTFY_TOKEN_NAME;
        }

        $channels = array_values(array_filter(
            $this->settings->notifyChannels(),
            static fn (array $c): bool => ($c['url'] ?? '') !== $url,
        ));
        $channels[] = $channel;
        $this->settings->setSetupStarted();
        $this->settings->setNotifyChannels($channels);

        if ($do === 'test') {
            $errors = ($this->sendTestNotification)([$channel]);
            if ($errors !== []) {
                throw new \RuntimeException('Testmeldung fehlgeschlagen: ' . implode(' | ', $errors) . $note);
            }

            return new SetupResult(SetupFlow::NOTIFY, 'Testmeldung gesendet - schau aufs Handy.' . $note);
        }

        return new SetupResult(SetupFlow::next(SetupFlow::NOTIFY, $this->isDesktop), 'Benachrichtigung gespeichert.' . $note);
    }

    private function finish(string $do): SetupResult
    {
        $this->settings->setSetupDone('1');

        return $do === 'check'
            ? new SetupResult(null, 'Einrichtung abgeschlossen - die erste Prüfung läuft.', launchRefresh: true)
            : new SetupResult(null, 'Einrichtung abgeschlossen.');
    }

    /**
     * Puts a secret into secrets.env. Where the file cannot be written the user is
     * told which line to add themselves - with a placeholder, never the value.
     *
     * @return string a note for the message ('' when it was stored)
     */
    private function storeSecret(string $name, string $value): string
    {
        if (!$this->secrets->isWritable()) {
            return " Die Datei {$this->secrets->file()} ist nicht beschreibbar - bitte diese Zeile selbst dort eintragen: {$name}=<dein Wert>";
        }

        try {
            $this->secrets->set($name, $value);
        } catch (\InvalidArgumentException $e) {
            throw new \RuntimeException($e->getMessage());
        } catch (\RuntimeException) {
            return " Die Datei {$this->secrets->file()} konnte nicht geschrieben werden - bitte diese Zeile selbst eintragen: {$name}=<dein Wert>";
        }

        return '';
    }
}
