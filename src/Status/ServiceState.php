<?php

declare(strict_types=1);

namespace App\Status;

use App\Update\UpdateStatus;

/**
 * The one word for a service on the start page: Aktuell / Update bereit /
 * Feste Version / Wartet bis <Datum> / Fehler (and Gestoppt, Nicht pruefbar).
 */
final class ServiceState
{
    public const PINNED_EXPLANATION = "Dieser Dienst ist auf eine genaue Programmversion festgelegt (ein unveränderlicher Fingerabdruck, 'Digest'). Er ändert sich nur, wenn die Version bewusst umgestellt wird. Ob es eine neuere Version gibt, zeigt der Update-Plan.";
    private const WAITING_EXPLANATION = 'Eine neuere Version gibt es schon; sie wird erst nach der eingestellten Wartezeit angeboten.';

    public const OK = 'ok';
    public const UPDATE = 'update';
    public const PINNED = 'pinned';
    public const WAITING = 'waiting';
    public const ERROR = 'error';
    public const STOPPED = 'stopped';
    public const NOT_CHECKABLE = 'not_checkable';

    /**
     * @param \Closure(int): string $date formats a unix time (the page's timezone)
     * @return array{key: string, label: string, badge: string, title: ?string, detail: ?string}
     */
    public static function of(ContainerStatus $s, \Closure $date): array
    {
        $waiting = $s->version?->waitingTag !== null && $s->version->waitingUntil !== null;

        return match (true) {
            !$s->isRunning() => self::make(self::STOPPED, 'Gestoppt', 'badge-neutral', null, $s->state),
            $s->error !== null => self::make(self::ERROR, 'Fehler', 'badge-error', null, $s->error),
            $s->updateAvailable => self::make(self::UPDATE, 'Update bereit', 'badge-update'),
            $waiting => self::make(self::WAITING, 'Wartet bis ' . $date((int) $s->version->waitingUntil), 'badge-neutral', self::WAITING_EXPLANATION),
            $s->status === UpdateStatus::Pinned->value => self::make(self::PINNED, 'Feste Version', 'badge-neutral', self::PINNED_EXPLANATION),
            $s->status === UpdateStatus::NotCheckable->value => self::make(self::NOT_CHECKABLE, 'Nicht prüfbar', 'badge-neutral', null, 'Lokal gebaut oder privat - das Tool kann nicht prüfen, ob es eine neuere Version gibt.'),
            default => self::make(self::OK, 'Aktuell', 'badge-ok'),
        };
    }

    /**
     * The numbers for the status bar. Only running services count; a service the tool
     * cannot check at all (locally built, private image) is NOT "aktuell" - it has its own number.
     *
     * @param ContainerStatus[] $statuses
     * @param array<string, array{key: string}> $states the result of of() by container name
     * @return array{running: int, ok: int, update: int, error: int, notCheckable: int}
     */
    public static function totals(array $statuses, array $states): array
    {
        $totals = ['running' => 0, 'ok' => 0, 'update' => 0, 'error' => 0, 'notCheckable' => 0];
        foreach ($statuses as $s) {
            if (!$s->isRunning()) {
                continue;
            }
            $totals['running']++;
            $totals[match ($states[$s->name]['key']) {
                self::UPDATE => 'update',
                self::ERROR => 'error',
                self::NOT_CHECKABLE => 'notCheckable',
                default => 'ok', // current, fixed version, waiting for the waiting period
            }]++;
        }

        return $totals;
    }

    /**
     * @return array{key: string, label: string, badge: string, title: ?string, detail: ?string}
     */
    private static function make(string $key, string $label, string $badge, ?string $title = null, ?string $detail = null): array
    {
        return ['key' => $key, 'label' => $label, 'badge' => $badge, 'title' => $title, 'detail' => $detail];
    }
}
