<?php

declare(strict_types=1);

namespace App\Tests\Docker;

use App\Docker\HelperContainers;
use PHPUnit\Framework\TestCase;

final class HelperContainersTest extends TestCase
{
    public function testTheToolsOwnHelpersAreRecognisedByTheirLabel(): void
    {
        self::assertTrue(HelperContainers::isNotAService(HelperContainers::labels()));
        self::assertSame('1', HelperContainers::labels()['stackwart.helper']);
    }

    public function testComposeOneOffRunsAreNotServices(): void
    {
        self::assertTrue(HelperContainers::isNotAService(['com.docker.compose.oneoff' => 'True']));
        self::assertTrue(HelperContainers::isNotAService(['com.docker.compose.oneoff' => 'true']));
    }

    public function testRealServicesAreNot(): void
    {
        self::assertFalse(HelperContainers::isNotAService([]));
        self::assertFalse(HelperContainers::isNotAService(['com.docker.compose.project' => 'stack', 'com.docker.compose.oneoff' => 'False']));
        self::assertFalse(HelperContainers::isNotAService(['stackwart.helper' => '0']));
    }
}
