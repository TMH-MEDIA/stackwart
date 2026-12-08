<?php

declare(strict_types=1);

namespace App\Tests\Plan;

use App\Compose\ComposePlan;
use App\Compose\StackBridge;
use App\Plan\ManualExplanation;
use App\Plan\PlanBuilder;
use App\Plan\TimingRepository;
use App\Status\ContainerStatus;
use App\Storage\Database;
use App\Update\UpdateCheckResult;
use App\Version\VersionUpdate;
use PHPUnit\Framework\TestCase;

final class ManualExplanationTest extends TestCase
{
    private function build(array $statuses, array $composePlans = []): array
    {
        return (new PlanBuilder(new TimingRepository(new Database(':memory:'))))->build($statuses, null, $composePlans)->manual;
    }

    public function testTheToolsOwnContainerIsRecognisedAndGetsASimpleNextStep(): void
    {
        $self = new ContainerStatus('stackwart-dashboard', 'running', 'stackwart:local', 'Stackwart', 'monitor', 'unless-stopped', 'update_available', null, true, null, UpdateCheckResult::SELF_BLOCKER);

        $manual = $this->build([$self]);
        $why = ManualExplanation::of($manual[0]);

        self::assertSame(ManualExplanation::SELF, $manual[0]['kind']);
        self::assertStringContainsString('gehört zum Tool selbst', $why['text']);
        self::assertStringContainsString('docker compose pull', $why['next']);
        self::assertSame(UpdateCheckResult::SELF_BLOCKER, $why['details'], 'the long technical text is kept as details');
        self::assertFalse($why['info']);
    }

    public function testTheOwnContainerIsAlsoRecognisedFromACheckStoredBeforeTheTextsGotUmlauts(): void
    {
        // the status cache of an installation that has not checked again yet still holds the old spelling
        $stored = new ContainerStatus('stackwart-dashboard', 'running', 'stackwart:local', 'Stackwart', 'monitor', 'unless-stopped', 'update_available', null, true, null, UpdateCheckResult::LEGACY_SELF_BLOCKER);

        $manual = $this->build([$stored]);

        self::assertSame(ManualExplanation::SELF, $manual[0]['kind']);
        self::assertTrue(UpdateCheckResult::isSelfBlocker(UpdateCheckResult::SELF_BLOCKER));
        self::assertTrue(UpdateCheckResult::isSelfBlocker(UpdateCheckResult::EARLIER_SELF_BLOCKER), 'stored under the earlier name');
        self::assertTrue(UpdateCheckResult::isSelfBlocker(UpdateCheckResult::LEGACY_SELF_BLOCKER));
        self::assertFalse(UpdateCheckResult::isSelfBlocker('von Compose verwaltet'));
        self::assertFalse(UpdateCheckResult::isSelfBlocker(null));
    }

    public function testAComposeServiceFollowingAMovingTagIsExplainedAsSuch(): void
    {
        $floating = new ContainerStatus('app-b', 'running', 'ghcr.io/example/app-b:main', 'stack', 'monitor', 'unless-stopped', 'update_available', null, true, null, 'von Compose verwaltet (Projekt "stack") - ...');

        $why = ManualExplanation::of($this->build([$floating])[0]);

        self::assertStringContainsString('folgt immer der neuesten Version eines Tags', $why['text']);
        self::assertStringContainsString('docker compose pull app-b', $why['next']);
    }

    public function testAMissingComposeMountIsExplainedWithTheLineToActivate(): void
    {
        $version = new VersionUpdate('2.37.11', '2.46.0', 'minor', null, 'n8nio/n8n');
        $status = new ContainerStatus('n8n', 'running', 'n8nio/n8n:2.37.11', 'stack', 'monitor', 'unless-stopped', 'up_to_date', null, true, null, 'von Compose verwaltet', null, null, $version);
        $plan = new ComposePlan('stack', 'n8n', '2.37.11', '2.46.0', [], ['Der Compose-Ordner (/x) ist im Tool nicht eingebunden. Binde ihn ein']);

        $manual = $this->build([$status], ['n8n' => $plan]);
        $why = ManualExplanation::of($manual[0]);

        self::assertSame(ManualExplanation::COMPOSE_BLOCKED, $manual[0]['kind']);
        self::assertStringContainsString('nicht eingebunden', $why['text']);
        self::assertStringContainsString('stack-einbinden.bat', $why['next']);
        self::assertStringContainsString('(/x)', $why['next'], 'the folder Docker reported is named');
        self::assertStringContainsString('nicht eingebunden', (string) $why['details']);
        self::assertArrayNotHasKey('consent', $why, 'no button for this case');
    }

    public function testWithoutConsentTheExplanationOffersTheButtonInsteadOfAMount(): void
    {
        $version = new VersionUpdate('2.37.11', '2.46.0', 'minor', null, 'n8nio/n8n');
        $status = new ContainerStatus('n8n', 'running', 'n8nio/n8n:2.37.11', 'stack', 'monitor', 'unless-stopped', 'up_to_date', null, true, null, 'von Compose verwaltet', null, null, $version);
        $plan = new ComposePlan('stack', 'n8n', '2.37.11', '2.46.0', [], ['Der Compose-Ordner (/srv/stack) ist im Tool nicht eingebunden. ' . StackBridge::CONSENT_MARKER]);

        $why = ManualExplanation::of($this->build([$status], ['n8n' => $plan])[0]);

        self::assertTrue($why['consent']);
        self::assertStringContainsString('Zugriff erlauben', $why['next']);
        self::assertStringContainsString('/srv/stack', $why['next']);
        self::assertStringNotContainsString('stack-einbinden.bat', $why['next'], 'no setup step is needed any more');
    }

    public function testASetupThatAlreadyNamesTheNewVersionIsAnInformationNotAnError(): void
    {
        $version = new VersionUpdate('2.37.11', '2.46.1', 'minor', null, 'n8nio/n8n');
        $status = new ContainerStatus('n8n', 'running', 'n8nio/n8n:2.37.11', 'stack', 'monitor', 'unless-stopped', 'up_to_date', null, true, null, null, null, null, $version);
        $plan = new ComposePlan('stack', 'n8n', '2.37.11', '2.46.1', [], ['N8N_VERSION steht auf "2.46.0", der laufende Container aber auf "2.37.11" - Setup und laufender Stand weichen ab, bitte zuerst angleichen.'], fileVersion: '2.46.0');

        $manual = $this->build([$status], ['n8n' => $plan]);
        $why = ManualExplanation::of($manual[0]);

        self::assertSame(ManualExplanation::SETUP_DIFFERS, $manual[0]['kind']);
        self::assertTrue($why['info'], 'shown as information');
        self::assertSame('Die Einstellungsdatei steht schon auf 2.46.0, der Dienst läuft noch auf 2.37.11 - ein Update-Lauf ist vermutlich gerade aktiv oder wurde unterbrochen.', $why['text']);
        self::assertStringContainsString('docker compose up -d n8n', $why['next']);
    }

    public function testAFileOlderThanTheRunningServiceIsNotCalledAnUpdateRun(): void
    {
        $why = ManualExplanation::of(['name' => 'n8n', 'kind' => ManualExplanation::SETUP_DIFFERS, 'fileVersion' => '2.30.0', 'running' => '2.37.11', 'reason' => 'x']);

        self::assertSame('Die Einstellungsdatei nennt 2.30.0, der Dienst läuft aber auf 2.37.11.', $why['text']);
    }

    public function testEverythingElseGetsAGenericButHonestAnswer(): void
    {
        $why = ManualExplanation::of(['name' => 'x', 'reason' => 'Fehler: Registry nicht erreichbar']);

        self::assertStringContainsString('nicht selbst einspielen', $why['text']);
        self::assertSame('Fehler: Registry nicht erreichbar', $why['details']);
    }
}
