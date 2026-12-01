<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration\Model\Api;

use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Model\Api\HttpClient;
use Yespo\Cdp\Test\Integration\AbstractYespoIntegrationTestCase;

/**
 * How API failures change the stored integration state.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class HttpClientStateTest extends AbstractYespoIntegrationTestCase
{
    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->connection()->delete($this->table('core_config_data'), ['path IN (?)' => [
            'yespo_cdp_options/advanced/connection_failure_count',
            'yespo_cdp/integration/disabled_reason',
        ]]);
        $this->setRawConfig('yespo_cdp/integration/enabled', '1');
        $this->objectManager->get(\Magento\Framework\App\Config\ReinitableConfigInterface::class)->reinit();
        $this->setConfig('yespo_cdp_options/advanced/connection_failure_threshold', '3');
        $this->setConfig('yespo_cdp/integration/api_key', 'test-key');
    }

    /**
     * @param callable $call
     * @return void
     */
    private function expectApiFailure(callable $call): void
    {
        try {
            $call();
            $this->fail('Expected ApiException.');
        } catch (ApiException) {
        }
    }

    /**
     * @return void
     */
    public function testConsecutiveConnectionFailuresInOneProcessPauseTheIntegration(): void
    {
        $httpClient = $this->objectManager->get(HttpClient::class);
        $this->curl->failWith('Connection refused')->failWith('Connection refused')->failWith('Connection refused');

        for ($i = 0; $i < 3; $i++) {
            $this->expectApiFailure(static fn () => $httpClient->get('/api/v1/importstatus/s-1'));
        }

        $this->assertSame('0', $this->rawConfig('yespo_cdp/integration/enabled'));
        $this->assertSame('connection_failure', $this->rawConfig('yespo_cdp/integration/disabled_reason'));
    }

    /**
     * The Web Push, site script and account requests belong to the setup, not to the data transfer: their
     * connection failures never pause the integration, however often a setup step is tried
     *
     * @return void
     */
    public function testSetupRequestFailuresNeverPauseTheIntegration(): void
    {
        $api = $this->objectManager->get(\Yespo\Cdp\Api\ApiClientInterface::class);
        for ($i = 0; $i < 6; $i++) {
            $this->curl->failWith('Operation timed out after 5001 milliseconds');
        }

        for ($i = 0; $i < 5; $i++) {
            $this->expectApiFailure(static fn () => $api->enableWebPushDomain(['domain' => 'example.com']));
        }
        $this->expectApiFailure(static fn () => $api->getAccountInfo());

        $this->assertSame('1', $this->rawConfig('yespo_cdp/integration/enabled'));
        $this->assertSame('', $this->rawConfig('yespo_cdp/integration/disabled_reason'));
        $this->assertSame('', $this->rawConfig('yespo_cdp_options/advanced/connection_failure_count'));
    }

    /**
     * @return void
     */
    public function testASuccessResetsTheFailureCount(): void
    {
        $httpClient = $this->objectManager->get(HttpClient::class);
        $this->curl->failWith('Connection refused')->failWith('Connection refused')->respond(200, ['ok' => true])
            ->failWith('Connection refused')->failWith('Connection refused');

        $this->expectApiFailure(static fn () => $httpClient->get('/api/v1/importstatus/s-1'));
        $this->expectApiFailure(static fn () => $httpClient->get('/api/v1/importstatus/s-1'));
        $httpClient->get('/api/v1/importstatus/s-1');
        $this->expectApiFailure(static fn () => $httpClient->get('/api/v1/importstatus/s-1'));
        $this->expectApiFailure(static fn () => $httpClient->get('/api/v1/importstatus/s-1'));

        $this->assertSame('1', $this->rawConfig('yespo_cdp/integration/enabled'), 'only two failures since the success');
    }

    /**
     * @return void
     */
    public function testAnInvalidKeyDisablesTheIntegration(): void
    {
        $this->curl->respond(401, ['error' => 'Unauthorized']);

        $this->expectApiFailure(fn () => $this->objectManager->get(HttpClient::class)->get('/api/v1/account/info'));

        $this->assertSame('0', $this->rawConfig('yespo_cdp/integration/enabled'));
        $this->assertSame('invalid_key', $this->rawConfig('yespo_cdp/integration/disabled_reason'));
    }

    /**
     * @return void
     */
    public function testValidatingANewKeyWith401ChangesNoState(): void
    {
        $this->curl->respond(401, ['error' => 'Unauthorized']);

        $this->expectApiFailure(
            fn () => $this->objectManager->get(ApiClientInterface::class)->validateApiKey('typed-key')
        );

        $this->assertSame('1', $this->rawConfig('yespo_cdp/integration/enabled'));
        $this->assertSame('', $this->rawConfig('yespo_cdp/integration/disabled_reason'));
    }

    /**
     * @return void
     */
    public function testLogDeliveryFailuresChangeNoState(): void
    {
        $httpClient = $this->objectManager->get(HttpClient::class);
        $this->curl->respond(401)->failWith('Connection refused')->failWith('Connection refused')->failWith('Connection refused');

        for ($i = 0; $i < 4; $i++) {
            $this->expectApiFailure(static fn () => $httpClient->postLog('https://events.yespo.io/logs/v1/plugin', ['m' => $i]));
        }

        $this->assertSame('1', $this->rawConfig('yespo_cdp/integration/enabled'));
        $this->assertSame('', $this->rawConfig('yespo_cdp/integration/disabled_reason'));
        $this->assertSame('', $this->rawConfig('yespo_cdp_options/advanced/connection_failure_count'));
    }

    /**
     * @return void
     */
    public function testTrackerConnectionFailuresChangeNoState(): void
    {
        $api = $this->objectManager->get(\Yespo\Cdp\Api\ApiClientInterface::class);
        $this->curl->respond(503)->failWith('Connection refused')->failWith('Connection refused')->failWith('Connection refused');

        for ($i = 0; $i < 4; $i++) {
            $this->expectApiFailure(static fn () => $api->sendTrackingEvent(['GeneralInfo' => ['eventName' => 'PageView']]));
        }

        $this->assertSame('1', $this->rawConfig('yespo_cdp/integration/enabled'));
        $this->assertSame('', $this->rawConfig('yespo_cdp/integration/disabled_reason'));
        $this->assertSame('', $this->rawConfig('yespo_cdp_options/advanced/connection_failure_count'));
    }

    /**
     * @return void
     */
    public function testTracker401KeepsTheIntegrationOn(): void
    {
        $api = $this->objectManager->get(\Yespo\Cdp\Api\ApiClientInterface::class);
        $this->curl->respond(401);

        $this->expectApiFailure(static fn () => $api->sendTrackingEvent(['GeneralInfo' => ['eventName' => 'PageView']]));

        $this->assertSame('1', $this->rawConfig('yespo_cdp/integration/enabled'));
        $this->assertSame('', $this->rawConfig('yespo_cdp/integration/disabled_reason'));
        $this->assertSame('', $this->rawConfig('yespo_cdp_options/advanced/connection_failure_count'));
    }
}
