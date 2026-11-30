<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Setup;

use PHPUnit\Framework\Attributes\DataProvider;
use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Config\StateWriter;
use Yespo\Cdp\Model\Setup\ConnectionRecoveryService;
use Yespo\Cdp\Model\Setup\PauseCatchUp;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ConnectionRecoveryServiceTest extends TestCase
{
    private ApiClientInterface&MockObject $apiClient;
    private StateWriter&MockObject $stateWriter;
    private PauseCatchUp&MockObject $pauseCatchUp;
    private Logger&MockObject $logger;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->apiClient     = $this->createMock(ApiClientInterface::class);
        $this->stateWriter  = $this->createMock(StateWriter::class);
        $this->pauseCatchUp  = $this->createMock(PauseCatchUp::class);
        $this->logger        = $this->createMock(Logger::class);
    }

    /**
     * @param bool $enabled
     * @param string $reason
     * @param string $apiKey
     * @return ConnectionRecoveryService
     */
    private function service(bool $enabled, string $reason, string $apiKey = 'key'): ConnectionRecoveryService
    {
        $config = $this->createMock(Config::class);
        $config->method('getApiKey')->willReturn($apiKey);
        $config->method('isEnabledRaw')->willReturn($enabled);
        $config->method('getDisabledReasonRaw')->willReturn($reason);
        $config->method('getConnectionFailureSinceRaw')->willReturn('2026-10-05 10:00:00');

        return new ConnectionRecoveryService(
            $this->apiClient,
            $config,
            $this->stateWriter,
            $this->pauseCatchUp,
            $this->logger
        );
    }

    /**
     * @return array<string, array{bool, string, string}>
     */
    public static function notPausedByConnectionFailures(): array
    {
        return [
            'enabled'                 => [true, '', 'key'],
            'disabled without reason' => [false, '', 'key'],
            'invalid key'             => [false, Config::DISABLED_REASON_INVALID_KEY, 'key'],
            'not connected'           => [false, Config::DISABLED_REASON_CONNECTION_FAILURE, ''],
        ];
    }

    /**
     * @dataProvider notPausedByConnectionFailures
     * @param bool $enabled
     * @param string $reason
     * @param string $apiKey
     * @return void
     */
    #[DataProvider('notPausedByConnectionFailures')]
    public function testDoesNothingUnlessThePauseCameFromConnectionFailures(bool $enabled, string $reason, string $apiKey): void
    {
        $this->apiClient->expects($this->never())->method('getAccountInfo');
        $this->stateWriter->expects($this->never())->method('save');
        $this->pauseCatchUp->expects($this->never())->method('queue');

        $this->service($enabled, $reason, $apiKey)->recover();
    }

    /**
     * @return void
     */
    public function testStaysPausedWhileYespoDoesNotAnswer(): void
    {
        $this->apiClient->method('getAccountInfo')->willThrowException(new ApiException('timeout', true, 0));
        $this->stateWriter->expects($this->never())->method('save');
        $this->stateWriter->expects($this->never())->method('delete');
        $this->pauseCatchUp->expects($this->never())->method('queue');

        $this->service(false, Config::DISABLED_REASON_CONNECTION_FAILURE)->recover();
    }

    /**
     * @return void
     */
    public function testReEnablesTheIntegrationAndQueuesTheChangesOfThePause(): void
    {
        $this->apiClient->expects($this->once())->method('getAccountInfo')->willReturn(['orgId' => 1]);
        $saved = [];
        $this->stateWriter->method('save')->willReturnCallback(
            function (string $path, string $value) use (&$saved): void {
                $saved[$path] = $value;
            }
        );
        $deleted = [];
        $this->stateWriter->method('delete')->willReturnCallback(
            function (string $path) use (&$deleted): void {
                $deleted[] = $path;
            }
        );
        $this->pauseCatchUp->expects($this->once())->method('queue')->with('2026-10-05 10:00:00')
            ->willReturn(['customers' => 4, 'orders' => 1]);
        $this->stateWriter->expects($this->once())->method('cleanConfigCache');

        $this->service(false, Config::DISABLED_REASON_CONNECTION_FAILURE)->recover();

        $this->assertSame(['yespo_cdp/integration/enabled' => '1'], $saved);
        $this->assertEqualsCanonicalizing([
            'yespo_cdp/integration/disabled_reason',
            'yespo_cdp_options/advanced/connection_failure_count',
            'yespo_cdp_options/advanced/connection_failure_since',
        ], $deleted);
    }

    /**
     * @return void
     */
    public function testTheIntegrationStaysOnWhenCatchingUpFails(): void
    {
        $this->apiClient->method('getAccountInfo')->willReturn([]);
        $this->pauseCatchUp->method('queue')->willThrowException(new \RuntimeException('db gone'));
        $this->stateWriter->expects($this->once())->method('save')->with('yespo_cdp/integration/enabled', '1');
        $this->logger->expects($this->once())->method('error')->with($this->stringContains('catching up'));

        $this->service(false, Config::DISABLED_REASON_CONNECTION_FAILURE)->recover();
    }
}
