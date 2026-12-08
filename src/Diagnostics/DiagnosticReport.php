<?php

declare(strict_types=1);

namespace App\Diagnostics;

use App\Check\CheckItem;
use App\Check\CheckReport;
use App\Docker\DockerDesktopStatus;
use App\Status\ContainerStatus;

/**
 * Collects what is needed to find out why the tool does not behave in a
 * particular setup - and nothing else: versions, how each container is
 * set up (not what it holds), what the last check and update run said.
 * Never included: environment variables, labels' values, logs, file paths,
 * volume contents, notification addresses, keys, the password hash.
 *
 * The report is meant to be READ BY A PROGRAM as well (the maintainer evaluates
 * many of them), so its shape is a contract: "schema" names and versions it, the
 * sections have fixed keys and are present even when empty (null / []), and
 * every free text went through the Redactor. A change of the shape that could
 * break a reader raises the number in SCHEMA (see REFERENCE.md, "Diagnostic report").
 */
final class DiagnosticReport
{
    public const TOOL_VERSION = \App\SelfUpdate\ToolVersion::CURRENT;
    public const SCHEMA = 'stackwart-diagnostics/2';

    /**
     * @param ContainerStatus[] $statuses
     * @param array<string, mixed> $dockerVersion `GET /version` of the engine
     * @param array<string, mixed> $settings non-secret settings summary (see index.php)
     * @param array<string, mixed>|null $job the latest update run
     * @param array<int, array<string, mixed>> $backups latest backup rows (status + error only are used)
     * @param string|null $commit the commit this build was made from, if the image knows it (environment STACKWART_COMMIT)
     * @param CheckReport|null $systemCheck the result of the last system check (null = never run)
     * @return array<string, mixed>
     */
    public function build(
        Redactor $redactor,
        array $statuses,
        ?int $checkedAt,
        ?DockerDesktopStatus $desktop,
        array $dockerVersion,
        array $settings,
        ?array $job,
        array $backups,
        ?string $commit = null,
        ?CheckReport $systemCheck = null,
    ): array {
        // register every container name first, so aliases are stable and error texts get cleaned
        foreach ($statuses as $s) {
            $redactor->name($s->name);
        }

        $errors = [];
        $services = [];
        foreach ($statuses as $s) {
            $name = $redactor->name($s->name);
            $error = $s->error !== null ? $redactor->text($s->error) : null;
            if ($error !== null) {
                $errors[] = ['source' => 'service', 'name' => $name, 'message' => $error];
            }
            $services[] = [
                'name' => $name,
                'state' => $s->state,
                'image' => $redactor->image($s->image),
                'managed_by_compose' => $s->composeProject !== null,
                'restart_policy' => $s->restartPolicy,
                'update_policy' => $s->policy,
                'check_result' => $s->status,
                'update_available' => $s->updateAvailable,
                'version_in_use' => $s->version?->current,
                'newer_version' => $s->version?->newer,
                'newer_major' => $s->version?->newerMajor,
                'waiting_version' => $s->version?->waitingTag,
                'cannot_apply_because' => $s->applyBlocker !== null ? $redactor->text($s->applyBlocker) : null,
                'detail' => $s->detail !== null ? $redactor->text($s->detail) : null,
                'error' => $error,
            ];
        }

        $plan = ['updates_available' => 0, 'can_apply' => [], 'cannot_apply' => [], 'waiting' => [], 'newer_major' => []];
        foreach ($statuses as $s) {
            $name = $redactor->name($s->name);
            if ($s->updateAvailable) {
                $plan['updates_available']++;
                $plan[$s->canApply() ? 'can_apply' : 'cannot_apply'][] = $name;
            }
            if ($s->version?->waitingTag !== null) {
                $plan['waiting'][] = $name;
            }
            if ($s->version?->newerMajor !== null) {
                $plan['newer_major'][] = $name;
            }
        }

        $desktopSection = null;
        if ($desktop !== null) {
            $note = $desktop->note !== null ? $redactor->text($desktop->note) : null;
            $desktopSection = [
                'is_docker_desktop' => $desktop->isDesktop,
                'installed' => $desktop->installedVersion,
                'latest' => $desktop->latestVersion,
                'update_available' => $desktop->updateAvailable,
                'note' => $note,
            ];
            if ($desktop->isDesktop && $note !== null && $desktop->latestVersion === null) {
                $errors[] = ['source' => 'docker_desktop', 'name' => null, 'message' => $note];
            }
        }

        $lastRun = null;
        if ($job !== null) {
            $items = [];
            foreach ($job['items'] ?? [] as $i) {
                $message = $redactor->text((string) ($i['message'] ?? ''));
                $items[] = ['name' => $redactor->name((string) $i['name']), 'state' => $i['state'] ?? null, 'message' => $message];
                if (in_array($i['state'] ?? '', ['failed', 'rolled_back'], true)) {
                    $errors[] = ['source' => 'update_run', 'name' => $redactor->name((string) $i['name']), 'message' => $message];
                }
            }
            $lastRun = [
                'status' => $job['status'] ?? null,
                'started' => isset($job['startedAt']) ? gmdate('c', (int) $job['startedAt']) : null,
                'finished' => isset($job['finishedAt']) ? gmdate('c', (int) $job['finishedAt']) : null,
                'items' => $items,
            ];
        }

        $backupSection = [];
        foreach ($backups as $b) {
            $message = !empty($b['error_message']) ? $redactor->text((string) $b['error_message']) : null;
            $backupSection[] = ['container' => $redactor->name((string) $b['container_name']), 'status' => $b['status'] ?? null, 'error' => $message];
            if ($message !== null) {
                $errors[] = ['source' => 'backup', 'name' => $redactor->name((string) $b['container_name']), 'message' => $message];
            }
        }

        $systemCheckSection = null;
        if ($systemCheck !== null) {
            $checkItems = [];
            foreach ($systemCheck->items as $item) {
                $summary = $redactor->text($item->summary);
                $checkItems[] = ['id' => $item->id, 'title' => $item->title, 'status' => $item->status, 'summary' => $summary];
                if ($item->status === CheckItem::ERROR) {
                    $errors[] = ['source' => 'system_check', 'name' => $item->id, 'message' => $summary];
                }
            }
            $systemCheckSection = [
                'finished' => gmdate('Y-m-d\TH:i:s\Z', $systemCheck->finishedAt),
                'verdict' => $systemCheck->verdict(),
                'errors' => $systemCheck->errorCount(),
                'warnings' => $systemCheck->warningCount(),
                'items' => $checkItems,
            ];
        }

        return [
            'schema' => self::SCHEMA,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'tool' => ['version' => self::TOOL_VERSION, 'commit' => $commit !== null && $commit !== '' ? $commit : null],
            'privacy' => [
                'container_names' => $redactor->keepsNames() ? 'included' : 'replaced',
                'removed' => 'private registries, addresses, tokens and user names',
            ],
            'system' => ['php_version' => PHP_VERSION],
            'docker' => [
                'engine_version' => $dockerVersion['Version'] ?? null,
                'api_version' => $dockerVersion['ApiVersion'] ?? null,
                'platform' => $dockerVersion['Platform']['Name'] ?? null,
                'os' => $dockerVersion['Os'] ?? null,
                'arch' => $dockerVersion['Arch'] ?? null,
                'kernel' => $dockerVersion['KernelVersion'] ?? null,
            ],
            'docker_desktop' => $desktopSection,
            'last_check' => $checkedAt === null ? null : gmdate('Y-m-d\TH:i:s\Z', $checkedAt),
            'services' => $services,
            'plan' => $plan,
            'last_run' => $lastRun,
            'backups' => $backupSection,
            'settings' => $settings,
            'system_check' => $systemCheckSection,
            'errors' => $errors,
        ];
    }

    /**
     * @param array<string, mixed> $report
     */
    public static function toJson(array $report): string
    {
        return json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
