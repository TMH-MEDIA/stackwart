<?php

declare(strict_types=1);

namespace App\Setup;

use App\Config\Config;
use App\Config\ContainerPolicy;
use App\Config\Secrets;
use App\Storage\SettingsRepository;

/**
 * "Das wurde eingerichtet" - the last page of the setup assistant.
 */
final class SetupSummary
{
    /**
     * @return array<int, array{label: string, text: string, done: bool}>
     */
    public static function lines(SettingsRepository $settings, Secrets $secrets, Config $effective): array
    {
        $policy = match ($settings->defaultPolicy()) {
            ContainerPolicy::Monitor => 'nur beobachten und melden',
            ContainerPolicy::PullOnly => 'Updates vorbereiten (herunterladen, Dienst bleibt unverändert)',
            ContainerPolicy::Restart => 'Dienste mit neuer Version ersetzen (nach Rückfrage)',
        };

        $models = count($effective->ollamaModels);
        $ollama = match (true) {
            $effective->ollamaEnabled && $models > 0
                => "an, {$models} Modell(e) unter Beobachtung" . ($effective->ollamaAutoPull ? ', neue Stände werden automatisch geladen' : ', neue Stände werden nur gemeldet'),
            $effective->ollamaEnabled
                => 'an, aber noch keine Modelle zur Beobachtung eingetragen (Einstellungen -> Ollama-Modelle -> "Installierte Modelle übernehmen")',
            // the assistant saved the address (typically after a successful connection test) but no models were taken over
            $settings->isStored('ollama_host')
                => 'Adresse gespeichert (' . $effective->ollamaHost . '), Beobachtung aus - die installierten Modelle kannst du später übernehmen (Einstellungen -> Ollama-Modelle)',
            default => 'aus',
        };

        $n8n = $settings->activityN8n();
        $keySet = $secrets->has($n8n['key_env']);
        $n8nText = $n8n['url'] === ''
            ? 'nicht eingerichtet'
            : ($keySet ? 'eingerichtet (' . $n8n['url'] . ')' : 'Adresse gespeichert, API-Key fehlt noch');

        $channels = count($settings->notifyChannels());

        return [
            ['label' => 'Was soll mit Updates passieren?', 'text' => $policy, 'done' => true],
            ['label' => 'KI-Modelle (Ollama)', 'text' => $ollama, 'done' => $effective->ollamaEnabled && $models > 0],
            ['label' => 'n8n', 'text' => $n8nText, 'done' => $n8n['url'] !== '' && $keySet],
            ['label' => 'Handy-Nachrichten', 'text' => $channels > 0 ? $channels . ' Kanal/Kanäle eingerichtet' : 'nicht eingerichtet (optional)', 'done' => $channels > 0],
        ];
    }
}
