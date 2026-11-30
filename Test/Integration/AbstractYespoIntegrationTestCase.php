<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration;

use Yespo\Cdp\Model\Api\CurlClientInterface;
use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Test\Integration\Fixture\FakeCurlClient;
use Yespo\Cdp\Test\Integration\Fixture\ImmediatePublisher;
use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

/**
 * Base for integration tests: real database, fake HTTP transport.
 */
abstract class AbstractYespoIntegrationTestCase extends TestCase
{
    /**
     * @var ObjectManagerInterface
     */
    protected $objectManager;

    /**
     * @var FakeCurlClient
     */
    protected $curl;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->objectManager = Bootstrap::getObjectManager();
        $this->objectManager->configure([
            'preferences' => [
                CurlClientInterface::class => FakeCurlClient::class,
                Publisher::class           => ImmediatePublisher::class,
            ],
        ]);
        $this->curl = $this->objectManager->get(FakeCurlClient::class);
    }

    /**
     * @return AdapterInterface
     */
    protected function connection(): AdapterInterface
    {
        return $this->objectManager->get(ResourceConnection::class)->getConnection();
    }

    /**
     * @param string $table
     * @return string
     */
    protected function table(string $table): string
    {
        return $this->objectManager->get(ResourceConnection::class)->getTableName($table);
    }

    /**
     * @param string $path
     * @param string $value
     * @return void
     */
    protected function setConfig(string $path, string $value): void
    {
        $config = $this->objectManager->get(MutableScopeConfigInterface::class);
        $config->setValue($path, $value, 'default');

        $storeManager = $this->objectManager->get(StoreManagerInterface::class);
        foreach ($storeManager->getWebsites() as $website) {
            $config->setValue($path, $value, 'websites', $website->getCode());
        }
        foreach ($storeManager->getStores() as $store) {
            $config->setValue($path, $value, 'stores', $store->getCode());
        }
    }

    /**
     * @param string $path
     * @param string $value
     * @return void
     */
    protected function setRawConfig(string $path, string $value): void
    {
        $this->connection()->insertOnDuplicate(
            $this->table('core_config_data'),
            ['scope' => 'default', 'scope_id' => 0, 'path' => $path, 'value' => $value],
            ['value']
        );
    }

    /**
     * @param string $path
     * @param string $value
     * @return void
     */
    protected function setStoredConfig(string $path, string $value): void
    {
        $this->setRawConfig($path, $value);
        $this->setConfig($path, $value);
    }

    /**
     * @param string $path
     * @return string
     */
    protected function rawConfig(string $path): string
    {
        return (string) $this->connection()->fetchOne(
            $this->connection()->select()
                ->from($this->table('core_config_data'), ['value'])
                ->where('path = ?', $path)
                ->where('scope = ?', 'default')
                ->where('scope_id = ?', 0)
        );
    }

    /**
     * @param string $topic
     * @return list<array<string, mixed>>
     */
    protected function queuedPayloads(string $topic): array
    {
        $bodies = $this->connection()->fetchCol(
            $this->connection()->select()
                ->from($this->table('queue_message'), ['body'])
                ->where('topic_name = ?', $topic)
                ->order('id ASC')
        );

        $payloads = [];
        foreach ($bodies as $body) {
            $inner      = json_decode((string) $body, true);
            $decoded    = is_string($inner) ? json_decode($inner, true) : $inner;
            $payloads[] = is_array($decoded) ? $decoded : [];
        }
        return $payloads;
    }

    /**
     * @param string $topic
     * @return string|null
     */
    protected function takeQueued(string $topic): ?string
    {
        $row = $this->connection()->fetchRow(
            $this->connection()->select()
                ->from($this->table('queue_message'), ['id', 'body'])
                ->where('topic_name = ?', $topic)
                ->order('id ASC')
                ->limit(1)
        );
        if (!is_array($row)) {
            return null;
        }
        $this->connection()->delete($this->table('queue_message'), ['id = ?' => (int) $row['id']]);

        $inner = json_decode((string) $row['body'], true);
        return is_string($inner) ? $inner : (string) $row['body'];
    }

    /**
     * @param class-string $controller
     * @return array<string, mixed>
     */
    protected function executeAdminAction(string $controller): array
    {
        $json     = $this->objectManager->create($controller)->execute();
        $property = new \ReflectionProperty($json, 'json');
        return (array) json_decode((string) $property->getValue($json), true);
    }
}
