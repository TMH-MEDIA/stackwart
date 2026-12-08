<?php

declare(strict_types=1);

namespace App\Setup;

use App\Bootstrap\Services;
use App\Config\ContainerPolicy;
use App\Docker\DockerDesktopChecker;
use App\Notify\NotificationService;
use App\Ollama\OllamaInventory;
use App\Plan\Activity\N8nActivityProvider;

/**
 * Connects the setup assistant to the running tool: wires the real Ollama / n8n /
 * notification calls into SetupActions and renders the page. Kept out of
 * public/index.php so that file stays thin.
 */
final class SetupController
{
    /**
     * Docker Desktop (not a plain Docker Engine)? Asked of the engine itself - quick, no network.
     *
     * @return string|null the Docker Desktop version, null on any other Docker
     */
    public static function desktopVersion(Services $services): ?string
    {
        try {
            return DockerDesktopChecker::parseInstalledVersion((string) ($services->docker->version()['Platform']['Name'] ?? ''));
        } catch (\Throwable) {
            return null;
        }
    }

    public static function actions(Services $services): SetupActions
    {
        return new SetupActions(
            $services->settings,
            $services->secrets,
            static fn (string $host, bool $fresh) => (new OllamaInventory($host, $services->dataDir . '/ollama-tags.json'))->fetch($fresh),
            static fn (string $url, string $key): int => N8nActivityProvider::overHttp($url, $key)->workflowCount(),
            static function (array $channels) use ($services): array {
                $services->secrets->exportToEnvironment(); // a token saved a moment ago is not in this process' environment yet

                return (new NotificationService($channels, timeoutSeconds: 8))->send(
                    'Stackwart: Testmeldung',
                    'Wenn du das liest, kommen Meldungen von Stackwart bei dir an (' . date('d.m.Y H:i') . ').',
                );
            },
            self::desktopVersion($services) !== null,
        );
    }

    /**
     * A click in the assistant -> where to go next.
     *
     * @param array<string, mixed> $post
     */
    public static function handlePost(Services $services, array $post): SetupResult
    {
        $result = self::actions($services)->handle((string) ($post['step'] ?? ''), (string) ($post['do'] ?? 'save'), $post);

        if ($result->launchRefresh) {
            try {
                $services->taskLauncher->launch(\App\Task\TaskKind::REFRESH);
            } catch (\Throwable) {
                // already running or not startable: the start page has the button
            }
        }

        return $result;
    }

    /**
     * The page of one step.
     */
    public static function render(Services $services, string $requestedStep, ?string $flash, bool $flashOk, bool $tested): string
    {
        $desktopVersion = self::desktopVersion($services);
        $isDesktop = $desktopVersion !== null;
        $step = SetupFlow::normalize($requestedStep, $isDesktop);
        [$stepNo, $stepTotal] = SetupFlow::position($step, $isDesktop);

        $settings = $services->settings;
        $config = $services->config;
        $policyChoice = $settings->isStored('default_update_policy') ? $settings->defaultPolicy()->value : ContainerPolicy::Monitor->value;
        $ollamaFound = $step === SetupFlow::OLLAMA && $tested && $config->ollamaHost !== '' ? $services->ollamaInventory->fetch() : null;
        $summary = $step === SetupFlow::FINISH ? SetupSummary::lines($settings, $services->secrets, $config) : [];

        ob_start();
        include dirname(__DIR__, 2) . '/templates/setup.php';

        return (string) ob_get_clean();
    }
}
