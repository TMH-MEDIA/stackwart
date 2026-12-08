<?php

declare(strict_types=1);

namespace App\Tests\Plan;

use App\Compose\Change;
use App\Compose\ComposePlan;
use App\Docker\DockerDesktopStatus;
use App\Version\VersionUpdate;
use App\Plan\PlanBuilder;
use App\Plan\PlannedRun;
use App\Plan\PlannedRunRepository;
use App\Plan\TimingRepository;
use App\Status\ContainerStatus;
use App\Storage\Database;
use App\Update\UpdateJobSummary;
use PHPUnit\Framework\TestCase;

final class PlanTest extends TestCase
{
    private Database $db;

    protected function setUp(): void
    {
        $this->db = new Database(':memory:');
    }

    public function testEstimateIsTheDefaultUntilARunWasMeasured(): void
    {
        $timings = new TimingRepository($this->db);

        self::assertSame(['seconds' => TimingRepository::DEFAULT_SECONDS, 'measured' => false], $timings->estimate('n8n'));
    }

    public function testEstimateIsTheMedianOfRecentRunsRoundedUpToTenSeconds(): void
    {
        $timings = new TimingRepository($this->db);
        foreach ([40, 200, 95] as $i => $seconds) {
            $timings->record('n8n', $seconds, 1000 + $i);
        }
        $timings->record('other', 999);

        // sorted: 40, 95, 200 -> median 95 -> 100
        self::assertSame(['seconds' => 100, 'measured' => true], $timings->estimate('n8n'));
    }

    public function testPlanSplitsApplicableFromManualAndHidesCurrentOnes(): void
    {
        $statuses = [
            $this->makeStatus('web', 'nginx:1', updateAvailable: true),
            $this->makeStatus('web2', 'nginx:1', updateAvailable: false),
            $this->makeStatus('compose-one', 'n8n:2', updateAvailable: true, blocker: 'von Compose verwaltet'),
            $this->makeStatus('current', 'redis:7', updateAvailable: false),
        ];

        $plan = (new PlanBuilder(new TimingRepository($this->db)))->build($statuses, null);

        self::assertSame(['web'], $plan->itemNames());
        self::assertSame(['web2'], $plan->items[0]->sharesImageWith, 'a container on the same image is mentioned, not updated along');
        self::assertCount(1, $plan->manual);
        self::assertSame('compose-one', $plan->manual[0]['name']);
        self::assertSame('von Compose verwaltet', $plan->manual[0]['reason']);
        self::assertFalse($plan->isEmpty());
    }

    public function testServicesSharingAVersionAreOneEntryButCountedAsSeveralServices(): void
    {
        [$statuses, $plans] = $this->sharedVersionGroup(['bridge-a', 'bridge-b', 'n8n']);
        $statuses[] = $this->makeStatus('web', 'nginx:1', updateAvailable: true);

        $plan = (new PlanBuilder(new TimingRepository($this->db)))->build($statuses, null, $plans);

        self::assertSame(['bridge-a', 'web'], $plan->itemNames());
        self::assertSame(['bridge-b', 'n8n'], $plan->items[0]->groupMembers);
        self::assertSame(4, $plan->serviceCount(), 'the status bar speaks of services, not of rows');
        self::assertSame(3 * TimingRepository::DEFAULT_SECONDS, $plan->items[0]->estimatedSeconds, 'a guess counts every service of the group');
    }

    public function testAMeasuredGroupTimeIsNotMultipliedByTheNumberOfServices(): void
    {
        // Regression: the run records the time of the whole group under its leader - 15 minutes were shown as 45
        [$statuses, $plans] = $this->sharedVersionGroup(['bridge-a', 'bridge-b', 'n8n']);
        $timings = new TimingRepository($this->db);
        $timings->record('bridge-a', 900);

        $plan = (new PlanBuilder($timings))->build($statuses, null, $plans);

        self::assertSame(900, $plan->items[0]->estimatedSeconds);
        self::assertTrue($plan->items[0]->estimateMeasured);
    }

    /**
     * @param string[] $names
     * @return array{0: ContainerStatus[], 1: array<string, ComposePlan>}
     */
    private function sharedVersionGroup(array $names): array
    {
        $statuses = [];
        $plans = [];
        foreach ($names as $name) {
            $version = new VersionUpdate('2.1.0', '2.1.5', 'patch', null, 'example/app');
            $statuses[] = new ContainerStatus($name, 'running', 'example/app:2.1.0', 'stack', 'monitor', 'unless-stopped', 'update_available', 'monitored', true, null, 'von Compose verwaltet', version: $version);
            $change = new Change(Change::ENV, '/stack/versions.env', 1, 'APP_VERSION', '2.1.0', '2.1.5');
            $plans[$name] = new ComposePlan('stack', $name, '2.1.0', '2.1.5', [$change], [], targetImage: 'example/app:2.1.5');
        }

        return [$statuses, $plans];
    }

    public function testPlanIsEmptyWhenNothingIsDue(): void
    {
        $plan = (new PlanBuilder(new TimingRepository($this->db)))->build([$this->makeStatus('a', 'x:1', updateAvailable: false)], null);

        self::assertTrue($plan->isEmpty());
    }

    public function testDockerDesktopAloneMakesThePlanNonEmptyButAddsNoCheckbox(): void
    {
        $desktop = new DockerDesktopStatus(true, '29.0', '4.85.0', '4.96.3', '2026-10-20', true, 'https://example.test');

        $plan = (new PlanBuilder(new TimingRepository($this->db)))->build([], $desktop);

        self::assertFalse($plan->isEmpty());
        self::assertTrue($plan->desktopUpdateAvailable());
        self::assertSame([], $plan->items);
    }

    public function testOnlyOneRunIsPendingAndANewOrderReplacesTheOldOne(): void
    {
        $runs = new PlannedRunRepository($this->db);

        $first = $runs->create(['a'], 1000, false, 1000);
        $second = $runs->create(['a', 'b'], 2000, true, 9000);

        $pending = $runs->pending();
        self::assertSame($second->id, $pending->id);
        self::assertNotSame($first->id, $pending->id);
        self::assertSame(['a', 'b'], $pending->names);
        self::assertTrue($pending->waitForIdle);

        $runs->cancelPending();
        self::assertNull($runs->pending());
        self::assertSame(PlannedRun::PENDING, $pending->status);
    }

    public function testSummaryReportsResultNotSteps(): void
    {
        $ok = UpdateJobSummary::of(['items' => [
            ['name' => 'a', 'state' => 'updated', 'message' => ''],
            ['name' => 'b', 'state' => 'updated', 'message' => ''],
        ]]);
        self::assertTrue($ok['ok']);
        self::assertSame('Aktualisiert: a, b.', $ok['message']);

        $bad = UpdateJobSummary::of(['items' => [
            ['name' => 'a', 'state' => 'updated', 'message' => ''],
            ['name' => 'b', 'state' => 'rolled_back', 'message' => 'Container wurde nicht gesund'],
        ]]);
        self::assertFalse($bad['ok']);
        self::assertStringContainsString('Problem - b: zurückgerollt', $bad['message']);
        self::assertStringContainsString('Aktualisiert: a.', $bad['message']);

        $nothing = UpdateJobSummary::of(['items' => [['name' => 'a', 'state' => 'skipped', 'message' => 'schon aktuell']]]);
        self::assertTrue($nothing['ok']);
        self::assertSame('Es wurde nichts verändert.', $nothing['message']);
    }

    private function makeStatus(string $name, string $image, bool $updateAvailable, ?string $blocker = null): ContainerStatus
    {
        return new ContainerStatus($name, 'running', $image, null, 'monitor', 'unless-stopped', 'update_available', 'monitored', $updateAvailable, null, $blocker);
    }
}
