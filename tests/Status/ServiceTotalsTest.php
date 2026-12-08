<?php

declare(strict_types=1);

namespace App\Tests\Status;

use App\Status\ContainerStatus;
use App\Status\ServiceState;
use PHPUnit\Framework\TestCase;

final class ServiceTotalsTest extends TestCase
{
    private static function svc(string $name, string $state = 'running', string $status = 'up_to_date', bool $update = false, ?string $error = null): ContainerStatus
    {
        return new ContainerStatus($name, $state, 'img:1', null, 'monitor', 'unless-stopped', $status, null, $update, null, null, $error);
    }

    public function testServicesTheToolCannotCheckAreNotCountedAsCurrent(): void
    {
        $statuses = [
            self::svc('a'),
            self::svc('b'),
            self::svc('c', status: 'pinned'),
            self::svc('d', status: 'update_available', update: true),
            self::svc('e', error: 'registry down'),
            self::svc('local-build', status: 'not_checkable'),
            self::svc('local-build-2', status: 'not_checkable'),
            self::svc('off', state: 'exited'),
        ];
        $states = [];
        foreach ($statuses as $s) {
            $states[$s->name] = ServiceState::of($s, static fn (int $t): string => '');
        }

        self::assertSame(['running' => 7, 'ok' => 3, 'update' => 1, 'error' => 1, 'notCheckable' => 2], ServiceState::totals($statuses, $states));
    }

    public function testNothingRunningIsAllZero(): void
    {
        $s = self::svc('off', state: 'exited');

        self::assertSame(
            ['running' => 0, 'ok' => 0, 'update' => 0, 'error' => 0, 'notCheckable' => 0],
            ServiceState::totals([$s], [$s->name => ServiceState::of($s, static fn (int $t): string => '')]),
        );
    }
}
