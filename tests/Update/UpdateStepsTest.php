<?php

declare(strict_types=1);

namespace App\Tests\Update;

use App\Update\UpdateSteps;
use PHPUnit\Framework\TestCase;

final class UpdateStepsTest extends TestCase
{
    public function testWaitingIsZeroAndEveryFinishedStateIsFull(): void
    {
        self::assertSame(0.0, UpdateSteps::fraction(['state' => 'pending'], 1000));
        foreach (['updated', 'rolled_back', 'skipped', 'failed'] as $state) {
            self::assertSame(1.0, UpdateSteps::fraction(['state' => $state], 1000), $state);
        }
    }

    public function testARunningContainerMovesForwardStationByStation(): void
    {
        $fractions = [];
        $item = ['state' => 'running'];
        foreach ([UpdateSteps::BACKUP, UpdateSteps::PULL, UpdateSteps::SWAP, UpdateSteps::VERIFY] as $step) {
            $item['base'] = UpdateSteps::baseAfterReaching($item, $step);
            $item['step'] = $step;
            $item['stepAt'] = 1000;
            $fractions[] = UpdateSteps::fraction($item, 1000);
        }

        self::assertSame([0.0, 0.25, 0.6, 0.7], $fractions);
    }

    public function testTheBarNeverGoesBackWhenAStationIsReportedAgain(): void
    {
        // a compose group announces "pull" first, and every service of it then starts with its own backup
        $item = ['state' => 'running', 'base' => 0.0];
        $item['base'] = UpdateSteps::baseAfterReaching($item, UpdateSteps::PULL);
        $item['base'] = UpdateSteps::baseAfterReaching($item, UpdateSteps::BACKUP);

        self::assertSame(0.25, $item['base']);
    }

    public function testTheLastStationIsMeasuredByTimeAndNeverReachesFullWhileRunning(): void
    {
        $item = ['state' => 'running', 'step' => UpdateSteps::VERIFY, 'base' => 0.7, 'stepAt' => 1000];

        self::assertEqualsWithDelta(0.7, UpdateSteps::fraction($item, 1000), 0.0001);
        self::assertEqualsWithDelta(0.7 + 0.3 * 15 / 45, UpdateSteps::fraction($item, 1015), 0.0001);
        self::assertSame(0.99, UpdateSteps::fraction($item, 1000 + 3600), 'only a finished container shows 100 %');
    }

    public function testAnUnknownStationCountsAsTheLastKnownBase(): void
    {
        self::assertSame(0.25, UpdateSteps::fraction(['state' => 'running', 'step' => 'nonsense', 'base' => 0.25], 1000));
        self::assertSame(0.0, UpdateSteps::fraction(['state' => 'running'], 1000));
        self::assertSame('Wird vorbereitet', UpdateSteps::label(null));
    }

    public function testTheQueueWeighsSlowContainersMore(): void
    {
        $job = ['items' => [
            ['name' => 'quick', 'state' => 'updated', 'weight' => 30],
            ['name' => 'slow', 'state' => 'pending', 'weight' => 90],
        ]];

        self::assertEqualsWithDelta(0.25, UpdateSteps::overall($job, 1000), 0.0001);
        self::assertSame(90, UpdateSteps::remainingSeconds($job, 1000));
    }

    public function testTheQueueCountsTheRunningOneByItsStation(): void
    {
        $job = ['items' => [
            ['name' => 'a', 'state' => 'updated', 'weight' => 100],
            ['name' => 'b', 'state' => 'running', 'weight' => 100, 'step' => UpdateSteps::PULL, 'base' => 0.25],
        ]];

        self::assertEqualsWithDelta((100 + 25) / 200, UpdateSteps::overall($job, 1000), 0.0001);
    }

    public function testAJobWithoutWeightsStillGetsABar(): void
    {
        $job = ['items' => [['name' => 'a', 'state' => 'updated'], ['name' => 'b', 'state' => 'pending']]];

        self::assertEqualsWithDelta(0.5, UpdateSteps::overall($job, 1000), 0.0001);
        self::assertSame(0.0, UpdateSteps::overall(['items' => []], 1000));
    }
}
