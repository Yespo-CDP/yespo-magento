<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model;

use PHPUnit\Framework\Attributes\DataProvider;
use Yespo\Cdp\Model\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Serialize\SerializerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ConfigTest extends TestCase
{
    private ScopeConfigInterface&MockObject $scopeConfig;
    private EncryptorInterface&MockObject $encryptor;
    private ResourceConnection&MockObject $resourceConnection;
    private AdapterInterface&MockObject $dbAdapter;
    private SerializerInterface&MockObject $serializer;
    private Config $config;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->scopeConfig        = $this->createMock(ScopeConfigInterface::class);
        $this->encryptor          = $this->createMock(EncryptorInterface::class);
        $this->resourceConnection = $this->createMock(ResourceConnection::class);
        $this->dbAdapter          = $this->createMock(AdapterInterface::class);

        $this->resourceConnection->method('getConnection')->willReturn($this->dbAdapter);
        $this->resourceConnection->method('getTableName')->willReturnArgument(0);
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $this->dbAdapter->method('select')->willReturn($select);

        $this->serializer = $this->createMock(SerializerInterface::class);

        $this->config = new Config($this->scopeConfig, $this->encryptor, $this->resourceConnection, $this->serializer);
    }

    /**
     * @param string|false $value
     * @return void
     */
    private function mockRawSyncValue(string|false $value): void
    {
        $this->dbAdapter->method('fetchOne')->willReturn($value);
    }

    /**
     * @return void
     */
    public function testIsEnabledReturnsTrueWhenFlagSet(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->assertTrue($this->config->isEnabled());
    }

    /**
     * @return void
     */
    public function testIsEnabledReturnsFalseWhenFlagNotSet(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(false);
        $this->assertFalse($this->config->isEnabled());
    }

    /**
     * @return void
     */
    public function testIsDebugEnabledReturnsTrueWhenFlagSet(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->assertTrue($this->config->isDebugEnabled());
    }

    /**
     * @return void
     */
    public function testIsDebugEnabledReturnsFalseWhenFlagNotSet(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(false);
        $this->assertFalse($this->config->isDebugEnabled());
    }

    /**
     * @return void
     */
    public function testGetApiKeyDecryptsValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('encrypted_value');
        $this->encryptor->expects($this->once())->method('decrypt')->with('encrypted_value')->willReturn('plain_key');
        $this->assertSame('plain_key', $this->config->getApiKey());
    }

    /**
     * @return void
     */
    public function testGetApiKeyReturnsEmptyStringWhenNotSet(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);
        $this->encryptor->expects($this->never())->method('decrypt');
        $this->assertSame('', $this->config->getApiKey());
    }

    /**
     * @return void
     */
    public function testGetConnectedWebsiteIdReturnsIdWhenSet(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('3');
        $this->assertSame(3, $this->config->getConnectedWebsiteId());
    }

    /**
     * @return void
     */
    public function testGetConnectedWebsiteIdReturnsNullWhenNotSet(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);
        $this->assertNull($this->config->getConnectedWebsiteId());
    }

    /**
     * @return void
     */
    public function testGetOrgIdReturnsStringValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('12345');
        $this->assertSame('12345', $this->config->getOrgId());
    }

    /**
     * @return void
     */
    public function testGetConnectionFailureSinceReturnsTheStoredTime(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(' 2026-10-05 10:00:00 ');
        $this->assertSame('2026-10-05 10:00:00', $this->config->getConnectionFailureSince());
    }

    /**
     * @return void
     */
    public function testGetHttpTimeoutWebPushReturnsConfiguredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('60');
        $this->assertSame(60, $this->config->getHttpTimeoutWebPush());
    }

    /**
     * @return void
     */
    public function testGetRateLimitDefaultReturnsConfiguredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('120');
        $this->assertSame(120, $this->config->getRateLimitDefault());
    }

    /**
     * @return void
     */
    public function testGetRateLimitEventV3ReturnsConfiguredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('275');
        $this->assertSame(275, $this->config->getRateLimitEventV3());
    }

    /**
     * @return void
     */
    public function testGetRateLimitTrackerReturnsConfiguredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('40');
        $this->assertSame(40, $this->config->getRateLimitTracker());
    }

    /**
     * @return void
     */
    public function testGetConnectionFailureThresholdReturnsValueWhenPositive(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('10');
        $this->assertSame(10, $this->config->getConnectionFailureThreshold());
    }

    /**
     * @return void
     */
    public function testGetConnectionFailureThresholdFallsBackTo5WhenZero(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('0');
        $this->assertSame(5, $this->config->getConnectionFailureThreshold());
    }

    /**
     * @return void
     */
    public function testGetConnectionFailureCountReturnsStoredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('3');
        $this->assertSame(3, $this->config->getConnectionFailureCount());
    }

    /**
     * @return void
     */
    public function testGetConnectionFailureCountReturnsZeroWhenNotSet(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);
        $this->assertSame(0, $this->config->getConnectionFailureCount());
    }

    /**
     * @return void
     */
    public function testGetQueueBacklogThresholdReturnsValueWhenPositive(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('1000');
        $this->assertSame(1000, $this->config->getQueueBacklogThreshold());
    }

    /**
     * @return void
     */
    public function testGetQueueBacklogThresholdFallsBackTo500WhenZero(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('0');
        $this->assertSame(500, $this->config->getQueueBacklogThreshold());
    }

    /**
     * @return void
     */
    public function testGetQueueBacklogDetectedQueueReturnsStoredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('yespo.order.sync');
        $this->assertSame('yespo.order.sync', $this->config->getQueueBacklogDetectedQueue());
    }

    /**
     * @return void
     */
    public function testGetQueueBacklogDetectedQueueReturnsEmptyStringWhenNotSet(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);
        $this->assertSame('', $this->config->getQueueBacklogDetectedQueue());
    }

    /**
     * @return void
     */
    public function testGetStuckMessageThresholdMinutesReturnsValueWhenPositive(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('20');
        $this->assertSame(20, $this->config->getStuckMessageThresholdMinutes());
    }

    /**
     * @return void
     */
    public function testGetStuckMessageThresholdMinutesFallsBackTo15WhenZero(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('0');
        $this->assertSame(15, $this->config->getStuckMessageThresholdMinutes());
    }

    /**
     * @return void
     */
    public function testGetAmqpNoConsumerThresholdMinutesReturnsValueWhenPositive(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('10');
        $this->assertSame(10, $this->config->getAmqpNoConsumerThresholdMinutes());
    }

    /**
     * @return void
     */
    public function testGetAmqpNoConsumerThresholdMinutesFallsBackTo5WhenZero(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('0');
        $this->assertSame(5, $this->config->getAmqpNoConsumerThresholdMinutes());
    }

    /**
     * @return void
     */
    public function testGetAmqpNoConsumerSinceQueueReturnsStoredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('yespo.contact.sync');
        $this->assertSame('yespo.contact.sync', $this->config->getAmqpNoConsumerSinceQueue());
    }

    /**
     * @return void
     */
    public function testGetAmqpNoConsumerSinceReturnsStoredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('1700000000');
        $this->assertSame(1700000000, $this->config->getAmqpNoConsumerSince());
    }

    /**
     * @return void
     */
    public function testGetAmqpNoConsumerDetectedQueueReturnsStoredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('yespo.order.sync');
        $this->assertSame('yespo.order.sync', $this->config->getAmqpNoConsumerDetectedQueue());
    }

    /**
     * @return void
     */
    public function testGetAmqpNoConsumerDetectedQueueReturnsEmptyStringWhenNotSet(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);
        $this->assertSame('', $this->config->getAmqpNoConsumerDetectedQueue());
    }

    /**
     * @return void
     */
    public function testGetAmqpBacklogDetectedQueueReturnsStoredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('yespo.contact.bulk_batch');
        $this->assertSame('yespo.contact.bulk_batch', $this->config->getAmqpBacklogDetectedQueue());
    }

    /**
     * @return void
     */
    public function testGetAmqpBacklogDetectedQueueReturnsEmptyStringWhenNotSet(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);
        $this->assertSame('', $this->config->getAmqpBacklogDetectedQueue());
    }

    /**
     * @return void
     */
    public function testGetDisabledReasonReturnsStoredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(Config::DISABLED_REASON_CONNECTION_FAILURE);
        $this->assertSame(Config::DISABLED_REASON_CONNECTION_FAILURE, $this->config->getDisabledReason());
    }

    /**
     * @return void
     */
    public function testGetDisabledReasonReturnsEmptyStringWhenNotSet(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);
        $this->assertSame('', $this->config->getDisabledReason());
    }

    /**
     * @return void
     */
    public function testGetOptionsCacheLifetimeReturnsValueWhenPositive(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('7200');
        $this->assertSame(7200, $this->config->getOptionsCacheLifetime());
    }

    /**
     * @return void
     */
    public function testGetOptionsCacheLifetimeFallsBackTo3600WhenZero(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('0');
        $this->assertSame(3600, $this->config->getOptionsCacheLifetime());
    }

    /**
     * @return void
     */
    public function testGetBaseUrlTrimsTrailingSlash(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('https://api.esputnik.com/');
        $this->assertSame('https://api.esputnik.com', $this->config->getBaseUrl());
    }

    /**
     * @return void
     */
    public function testIsSyncPhoneEnabledReturnsTrueWhenFlagSet(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->assertTrue($this->config->isSyncPhoneEnabled());
    }

    /**
     * @return void
     */
    public function testIsSyncPhoneEnabledReturnsFalseWhenFlagNotSet(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(false);
        $this->assertFalse($this->config->isSyncPhoneEnabled());
    }

    /**
     * @return void
     */
    public function testGetPhoneAttributeCodeReturnsStoredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('mobile_phone');
        $this->assertSame('mobile_phone', $this->config->getPhoneAttributeCode());
    }

    /**
     * @return void
     */
    public function testIsSyncAddressEnabledReturnsTrueWhenFlagSet(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->assertTrue($this->config->isSyncAddressEnabled());
    }

    /**
     * @return void
     */
    public function testIsSyncAddressEnabledReturnsFalseWhenFlagNotSet(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(false);
        $this->assertFalse($this->config->isSyncAddressEnabled());
    }

    /**
     * @return void
     */
    public function testIsSyncOnUpdateEnabledReturnsTrueWhenFlagSet(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->assertTrue($this->config->isSyncOnUpdateEnabled());
    }

    /**
     * @return void
     */
    public function testIsSyncOnUpdateEnabledReturnsFalseWhenFlagNotSet(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(false);
        $this->assertFalse($this->config->isSyncOnUpdateEnabled());
    }

    /**
     * @return void
     */
    public function testGetContactDeleteModeReturnsStoredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(Config::CONTACT_DELETE_MODE_MANUAL);
        $this->assertSame(Config::CONTACT_DELETE_MODE_MANUAL, $this->config->getContactDeleteMode());
    }

    /**
     * @return void
     */
    public function testGetContactDeleteModeDefaultsToManualWhenUnset(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('');
        $this->assertSame(Config::CONTACT_DELETE_MODE_MANUAL, $this->config->getContactDeleteMode());
    }

    /**
     * @return void
     */
    public function testGetContactDeleteModeTreatsAnUnknownValueAsManual(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('3');
        $this->assertSame(Config::CONTACT_DELETE_MODE_MANUAL, $this->config->getContactDeleteMode());
    }

    /**
     * @return void
     */
    public function testGetContactDeleteModeKeepsAnExplicitGdprChoice(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(Config::CONTACT_DELETE_MODE_GDPR);
        $this->assertSame(Config::CONTACT_DELETE_MODE_GDPR, $this->config->getContactDeleteMode());
    }

    /**
     * @return void
     */
    public function testGetEventKeyForNewContactsReturnsStoredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('new_contact_event');
        $this->assertSame('new_contact_event', $this->config->getEventKeyForNewContacts());
    }

    /**
     * @return void
     */
    public function testGetContactsBulkBatchSizeReturnsValueWhenPositive(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('500');
        $this->assertSame(500, $this->config->getContactsBulkBatchSize());
    }

    /**
     * @return void
     */
    public function testGetContactsBulkBatchSizeFallsBackTo2000WhenZero(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('0');
        $this->assertSame(2000, $this->config->getContactsBulkBatchSize());
    }

    /**
     * @return void
     */
    public function testGetContactsBulkBatchSizeIsCappedAt2000(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('5000');
        $this->assertSame(2000, $this->config->getContactsBulkBatchSize());
    }

    /**
     * @return void
     */
    public function testGetRetryMaxAttemptsReturnsValueWhenPositive(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('8');
        $this->assertSame(8, $this->config->getRetryMaxAttempts());
    }

    /**
     * @return void
     */
    public function testGetRetryMaxAttemptsFallsBackTo5WhenUnset(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('0');
        $this->assertSame(5, $this->config->getRetryMaxAttempts());
    }

    /**
     * @return void
     */
    public function testGetRetryMaxAttemptsFallsBackToLegacyPathWhenNewPathUnset(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['yespo_cdp_options/sync_advanced/retry_max_attempts', 'store', null, null],
            ['yespo_cdp_options/contacts_advanced/contact_retry_max_attempts', 'store', null, '9'],
        ]);
        $this->assertSame(9, $this->config->getRetryMaxAttempts());
    }

    /**
     * @return void
     */
    public function testGetBulkRetryScheduleParsesCsv(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('2, 4 ,8');
        $this->assertSame([2, 4, 8], $this->config->getBulkRetrySchedule());
    }

    /**
     * @return void
     */
    public function testGetBulkRetryScheduleDefaultsWhenBlankOrInvalid(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('x,-1,0');
        $this->assertSame([1, 5, 10], $this->config->getBulkRetrySchedule());
    }

    /**
     * @return void
     */
    public function testGetRealtimeRetryScheduleDefaultsWhenBlank(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('');
        $this->assertSame([1, 2, 5], $this->config->getRealtimeRetrySchedule());
    }

    /**
     * @return void
     */
    public function testGetContactDeleteEraseRateLimitReturnsValueWhenPositive(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('20');
        $this->assertSame(20, $this->config->getContactDeleteEraseRateLimit());
    }

    /**
     * @return void
     */
    public function testGetContactDeleteEraseRateLimitFallsBackTo13WhenZero(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('0');
        $this->assertSame(13, $this->config->getContactDeleteEraseRateLimit());
    }

    /**
     * @return void
     */
    public function testIsDataSyncEnabledReturnsStoredFlag(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->assertTrue($this->config->isDataSyncEnabled());
    }

    /**
     * @return void
     */
    public function testWasDataSyncEverStartedReadsStickyFlag(): void
    {
        $this->scopeConfig->method('isSetFlag')
            ->with('yespo_cdp_contacts/sync/data_sync_ever_started')
            ->willReturn(true);
        $this->assertTrue($this->config->wasDataSyncEverStarted());
    }

    /**
     * @return void
     */
    public function testWasDataSyncEverStartedFalseWhenUnset(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(false);
        $this->assertFalse($this->config->wasDataSyncEverStarted());
    }

    /**
     * @return void
     */
    public function testGetDataSyncStateDefaultsToDefaultWhenUnset(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('');
        $this->assertSame(Config::DATA_SYNC_STATE_DEFAULT, $this->config->getDataSyncState());
    }

    /**
     * @return void
     */
    public function testGetDataSyncStateReturnsStoredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(Config::DATA_SYNC_STATE_ERROR);
        $this->assertSame(Config::DATA_SYNC_STATE_ERROR, $this->config->getDataSyncState());
    }

    /**
     * @return void
     */
    public function testGetContactsRowStateDefaultsToDefaultWhenUnset(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('');
        $this->assertSame(Config::DATA_SYNC_STATE_DEFAULT, $this->config->getContactsRowState());
    }

    /**
     * @return void
     */
    public function testGetDataSyncStateRawReturnsStoredValueBypassingCache(): void
    {
        $this->mockRawSyncValue(Config::DATA_SYNC_STATE_ERROR);
        $this->assertSame(Config::DATA_SYNC_STATE_ERROR, $this->config->getDataSyncStateRaw());
    }

    /**
     * @return void
     */
    public function testGetDataSyncStateRawDefaultsToDefaultWhenUnset(): void
    {
        $this->mockRawSyncValue('');
        $this->assertSame(Config::DATA_SYNC_STATE_DEFAULT, $this->config->getDataSyncStateRaw());
    }

    /**
     * @return void
     */
    public function testGetContactsRowStateRawReturnsStoredValueBypassingCache(): void
    {
        $this->mockRawSyncValue(Config::DATA_SYNC_STATE_LOADING);
        $this->assertSame(Config::DATA_SYNC_STATE_LOADING, $this->config->getContactsRowStateRaw());
    }

    /**
     * @return void
     */
    public function testGetContactsRowStateRawDefaultsToDefaultWhenUnset(): void
    {
        $this->mockRawSyncValue(false);
        $this->assertSame(Config::DATA_SYNC_STATE_DEFAULT, $this->config->getContactsRowStateRaw());
    }

    /**
     * @return void
     */
    public function testGetContactsTotalReturnsStoredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('42');
        $this->assertSame(42, $this->config->getContactsTotal());
    }

    /**
     * @return void
     */
    public function testGetContactsTotalRawReturnsStoredValueBypassingCache(): void
    {
        $this->mockRawSyncValue('42');
        $this->assertSame(42, $this->config->getContactsTotalRaw());
    }

    /**
     * @return void
     */
    public function testGetContactsSynchronizedReturnsStoredValue(): void
    {
        $this->mockRawSyncValue('10');
        $this->assertSame(10, $this->config->getContactsSynchronized());
    }

    /**
     * @return void
     */
    public function testGetContactsSuccessReturnsStoredValue(): void
    {
        $this->mockRawSyncValue('9');
        $this->assertSame(9, $this->config->getContactsSuccess());
    }

    /**
     * @return void
     */
    public function testGetContactsFailedReturnsStoredValue(): void
    {
        $this->mockRawSyncValue('1');
        $this->assertSame(1, $this->config->getContactsFailed());
    }

    /**
     * @return void
     */
    public function testGetContactsNextBatchDefaultsTo1WhenUnset(): void
    {
        $this->mockRawSyncValue('0');
        $this->assertSame(1, $this->config->getContactsNextBatch());
    }

    /**
     * @return void
     */
    public function testGetContactsNextBatchReturnsStoredValue(): void
    {
        $this->mockRawSyncValue('5');
        $this->assertSame(5, $this->config->getContactsNextBatch());
    }

    /**
     * @return void
     */
    public function testGetContactsNextBatchDefaultsTo1WhenRowMissing(): void
    {
        $this->mockRawSyncValue(false);
        $this->assertSame(1, $this->config->getContactsNextBatch());
    }

    /**
     * @return void
     */
    public function testGetDataSyncRunIdReturnsStoredValue(): void
    {
        $this->mockRawSyncValue('4');
        $this->assertSame(4, $this->config->getDataSyncRunId());
    }

    /**
     * @return array<string, array{string, string, mixed}>
     */
    public static function adminStateReaders(): array
    {
        return [
            'disabled reason'            => ['getDisabledReasonRaw', 'invalid_key', 'invalid_key'],
            'connected website'          => ['getConnectedWebsiteIdRaw', '2', 2],
            'no connected website'       => ['getConnectedWebsiteIdRaw', '', null],
            'api key stored'             => ['isConnectedRaw', '0:3:abc', true],
            'no api key'                 => ['isConnectedRaw', '', false],
            'organisation'               => ['getOrganisationNameRaw', 'Acme', 'Acme'],
            'domain registered'          => ['isDomainRegisteredRaw', '1', true],
            'domain not registered'      => ['isDomainRegisteredRaw', '0', false],
            'web push registered'        => ['isWebPushDomainRegisteredRaw', '1', true],
            'web push created'           => ['isWebPushDomainCreatedRaw', '1', true],
            'site script'                => ['getSiteScriptRaw', '<script></script>', '<script></script>'],
            'web push page script'       => ['getWebPushPageScriptRaw', '<script>p</script>', '<script>p</script>'],
            'service worker'             => ['getWebPushSwContentRaw', 'self.x', 'self.x'],
            'data sync ever started'     => ['wasDataSyncEverStartedRaw', '1', true],
            'backlog queue'              => ['getQueueBacklogDetectedQueueRaw', 'yespo.event.publish', 'yespo.event.publish'],
            'amqp no consumer queue'     => ['getAmqpNoConsumerDetectedQueueRaw', 'q1', 'q1'],
            'amqp backlog queue'         => ['getAmqpBacklogDetectedQueueRaw', 'q2', 'q2'],
            'failure count'              => ['getConnectionFailureCountRaw', '3', 3],
            'failure series start'       => ['getConnectionFailureSinceRaw', ' 2026-10-05 10:00:00 ', '2026-10-05 10:00:00'],
        ];
    }

    /**
     * What the admin shows is read straight from the database, never from the config cache
     *
     * @dataProvider adminStateReaders
     * @param string $method
     * @param string $stored
     * @param mixed $expected
     * @return void
     */
    #[DataProvider('adminStateReaders')]
    public function testTheAdminStateIsReadStraightFromTheDatabase(string $method, string $stored, mixed $expected): void
    {
        $this->mockRawSyncValue($stored);
        $this->scopeConfig->expects($this->never())->method('getValue');
        $this->scopeConfig->expects($this->never())->method('isSetFlag');

        $this->assertSame($expected, $this->config->{$method}());
    }

    /**
     * @return void
     */
    public function testIsPausedOnlyWhenDisabledWithAReason(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(false);
        $this->scopeConfig->method('getValue')->willReturn(Config::DISABLED_REASON_INVALID_KEY);

        $this->assertTrue($this->config->isPaused());
    }

    /**
     * @return void
     */
    public function testIsNotPausedWhenDisabledWithoutAReason(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(false);
        $this->scopeConfig->method('getValue')->willReturn(null);

        $this->assertFalse($this->config->isPaused());
    }

    /**
     * @return void
     */
    public function testIsNotPausedWhenEnabled(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->scopeConfig->method('getValue')->willReturn(Config::DISABLED_REASON_INVALID_KEY);

        $this->assertFalse($this->config->isPaused());
    }

    /**
     * @return void
     */
    public function testAutoCleanConfigCacheIsOnWithoutAStoredRow(): void
    {
        $this->mockRawSyncValue(false);
        $this->assertTrue($this->config->isAutoCleanConfigCacheEnabledRaw());
    }

    /**
     * @return void
     */
    public function testAutoCleanConfigCacheIsOffOnlyWhenStoredAsZero(): void
    {
        $this->mockRawSyncValue('0');
        $this->assertFalse($this->config->isAutoCleanConfigCacheEnabledRaw());
    }

    /**
     * @return void
     */
    public function testIsEnabledRawReadsTheFlagStraightFromTheDatabase(): void
    {
        $this->mockRawSyncValue('1');
        $this->assertTrue($this->config->isEnabledRaw());
    }

    /**
     * @return void
     */
    public function testIsEnabledRawIsFalseForAPausedIntegration(): void
    {
        $this->mockRawSyncValue('0');
        $this->assertFalse($this->config->isEnabledRaw());
    }

    /**
     * @return void
     */
    public function testIsDataSyncEnabledRawReadsFlagStraightFromDb(): void
    {
        $this->mockRawSyncValue('1');
        $this->assertTrue($this->config->isDataSyncEnabledRaw());
    }

    /**
     * @return void
     */
    public function testIsDataSyncEnabledRawFalseWhenRowMissing(): void
    {
        $this->mockRawSyncValue(false);
        $this->assertFalse($this->config->isDataSyncEnabledRaw());
    }

    /**
     * @return void
     */
    public function testGetDataSyncRunIdDefaultsTo1WhenUnset(): void
    {
        $this->mockRawSyncValue(false);
        $this->assertSame(1, $this->config->getDataSyncRunId());
    }

    /**
     * @return void
     */
    public function testIsContactsAllBatchesDispatchedReturnsTrueWhenSet(): void
    {
        $this->mockRawSyncValue('1');
        $this->assertTrue($this->config->isContactsAllBatchesDispatched());
    }

    /**
     * @return void
     */
    public function testIsContactsAllBatchesDispatchedReturnsFalseWhenUnset(): void
    {
        $this->mockRawSyncValue(false);
        $this->assertFalse($this->config->isContactsAllBatchesDispatched());
    }

    /**
     * @return void
     */
    public function testIsContactsImportCompleteReturnsStoredFlag(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->assertTrue($this->config->isContactsImportComplete());
    }

    /**
     * @return void
     */
    public function testIsContactsImportCompleteRawReturnsTrueWhenSetBypassingCache(): void
    {
        $this->mockRawSyncValue('1');
        $this->assertTrue($this->config->isContactsImportCompleteRaw());
    }

    /**
     * @return void
     */
    public function testIsContactsImportCompleteRawReturnsFalseWhenUnset(): void
    {
        $this->mockRawSyncValue(false);
        $this->assertFalse($this->config->isContactsImportCompleteRaw());
    }

    /**
     * @return void
     */
    public function testGetContactsErrorTypeReturnsStoredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(Config::CONTACTS_ERROR_TYPE_INVALID_KEY);
        $this->assertSame(Config::CONTACTS_ERROR_TYPE_INVALID_KEY, $this->config->getContactsErrorType());
    }

    /**
     * @return void
     */
    public function testGetContactsErrorTypeRawReturnsStoredValueBypassingCache(): void
    {
        $this->mockRawSyncValue(Config::CONTACTS_ERROR_TYPE_INVALID_KEY);
        $this->assertSame(Config::CONTACTS_ERROR_TYPE_INVALID_KEY, $this->config->getContactsErrorTypeRaw());
    }

    /**
     * @return void
     */
    public function testGetOrdersRowStateRawReturnsStoredValueBypassingCache(): void
    {
        $this->mockRawSyncValue(Config::DATA_SYNC_STATE_ERROR);
        $this->assertSame(Config::DATA_SYNC_STATE_ERROR, $this->config->getOrdersRowStateRaw());
    }

    /**
     * @return void
     */
    public function testGetOrdersRowStateRawDefaultsToDefaultWhenUnset(): void
    {
        $this->mockRawSyncValue(false);
        $this->assertSame(Config::DATA_SYNC_STATE_DEFAULT, $this->config->getOrdersRowStateRaw());
    }

    /**
     * @return void
     */
    public function testGetOrdersTotalReturnsStoredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('42');
        $this->assertSame(42, $this->config->getOrdersTotal());
    }

    /**
     * @return void
     */
    public function testGetOrdersTotalRawReturnsStoredValueBypassingCache(): void
    {
        $this->mockRawSyncValue('42');
        $this->assertSame(42, $this->config->getOrdersTotalRaw());
    }

    /**
     * @return void
     */
    public function testIsOrdersImportCompleteRawReturnsTrueWhenSetBypassingCache(): void
    {
        $this->mockRawSyncValue('1');
        $this->assertTrue($this->config->isOrdersImportCompleteRaw());
    }

    /**
     * @return void
     */
    public function testIsOrdersImportCompleteRawReturnsFalseWhenUnset(): void
    {
        $this->mockRawSyncValue(false);
        $this->assertFalse($this->config->isOrdersImportCompleteRaw());
    }

    /**
     * @return void
     */
    public function testGetOrdersErrorTypeRawReturnsStoredValueBypassingCache(): void
    {
        $this->mockRawSyncValue(Config::CONTACTS_ERROR_TYPE_HTTP_400);
        $this->assertSame(Config::CONTACTS_ERROR_TYPE_HTTP_400, $this->config->getOrdersErrorTypeRaw());
    }

    /**
     * @return void
     */
    public function testGetContactFieldsMappingReturnsEmptyArrayWhenNotSet(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);
        $this->assertSame([], $this->config->getContactFieldsMapping());
    }

    /**
     * @return void
     */
    public function testGetContactFieldsMappingReturnsEmptyArrayWhenEmptyString(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('');
        $this->assertSame([], $this->config->getContactFieldsMapping());
    }

    /**
     * @return void
     */
    public function testGetContactFieldsMappingReturnsEmptyArrayWhenValueIsInvalidSerializedData(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('not a json string');
        $this->serializer->method('unserialize')->willThrowException(new \InvalidArgumentException('bad json'));
        $this->assertSame([], $this->config->getContactFieldsMapping());
    }

    /**
     * @return void
     */
    public function testGetContactFieldsMappingParsesValidJsonRows(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(
            '{"_1":{"attribute_code":"gender","esputnik_field_id":"12"},'
            . '"_2":{"attribute_code":"dob","esputnik_field_id":"15"}}'
        );
        $this->serializer->method('unserialize')->willReturn([
            '_1' => ['attribute_code' => 'gender', 'esputnik_field_id' => '12'],
            '_2' => ['attribute_code' => 'dob', 'esputnik_field_id' => '15'],
        ]);

        $this->assertSame(
            ['gender' => 12, 'dob' => 15],
            $this->config->getContactFieldsMapping()
        );
    }

    /**
     * @return void
     */
    public function testGetContactFieldsMappingSkipsRowsWithEmptyAttributeOrNonPositiveFieldId(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('{"irrelevant":"raw value, decoding is mocked"}');
        $this->serializer->method('unserialize')->willReturn([
            ['attribute_code' => '', 'esputnik_field_id' => '12'],
            ['attribute_code' => 'gender', 'esputnik_field_id' => '0'],
            ['attribute_code' => 'dob', 'esputnik_field_id' => '15'],
        ]);

        $this->assertSame(['dob' => 15], $this->config->getContactFieldsMapping());
    }

    /**
     * @return void
     */
    public function testGetCustomFieldIdsReturnsUniqueFieldIdsFromMapping(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('irrelevant, decoding is mocked');
        $this->serializer->method('unserialize')->willReturn([
            ['attribute_code' => 'dob', 'esputnik_field_id' => '15'],
            ['attribute_code' => 'gender', 'esputnik_field_id' => '12'],
        ]);

        $this->assertSame([15, 12], $this->config->getCustomFieldIds());
    }

    /**
     * @return void
     */
    public function testGetCustomFieldIdsReturnsEmptyArrayWhenMappingEmpty(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('');
        $this->assertSame([], $this->config->getCustomFieldIds());
    }

    /**
     * @return void
     */
    public function testGetSubscriptionGroupNamesParsesCommaSeparatedTrimmedNames(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('VIP, Newsletter ,Winter Sale');
        $this->assertSame(['VIP', 'Newsletter', 'Winter Sale'], $this->config->getSubscriptionGroupNames());
    }

    /**
     * @return void
     */
    public function testGetSubscriptionGroupNamesFiltersOutEmptyEntries(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('VIP,, ,Newsletter');
        $this->assertSame(['VIP', 'Newsletter'], $this->config->getSubscriptionGroupNames());
    }

    /**
     * @return void
     */
    public function testGetSubscriptionGroupNamesReturnsEmptyArrayWhenValueEmpty(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('');
        $this->assertSame([], $this->config->getSubscriptionGroupNames());
    }

    /**
     * @return void
     */
    public function testGetOrderStatusMappingReturnsBuiltInDefaultsWhenConfigEmpty(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('');

        $this->assertSame([
            'pending'         => Config::ORDER_STATUS_INITIALIZED,
            'pending_payment' => Config::ORDER_STATUS_INITIALIZED,
            'holded'          => Config::ORDER_STATUS_INITIALIZED,
            'payment_review'  => Config::ORDER_STATUS_INITIALIZED,
            'processing'      => Config::ORDER_STATUS_IN_PROGRESS,
            'complete'        => Config::ORDER_STATUS_DELIVERED,
            'closed'          => Config::ORDER_STATUS_DELIVERED,
            'canceled'        => Config::ORDER_STATUS_CANCELLED,
            'fraud'           => Config::ORDER_STATUS_CANCELLED,
        ], $this->config->getOrderStatusMapping());
    }

    /**
     * @return void
     */
    public function testGetOrderStatusMappingReadsANativeArrayAsShippedByConfigXmlDefault(): void
    {
        $this->scopeConfig->method('getValue')->willReturn([
            'pending' => ['magento_status' => 'pending', 'yespo_status' => Config::ORDER_STATUS_INITIALIZED],
        ]);
        $this->serializer->expects($this->never())->method('unserialize');

        $mapping = $this->config->getOrderStatusMapping();

        $this->assertSame(Config::ORDER_STATUS_INITIALIZED, $mapping['pending']);
    }

    /**
     * @return void
     */
    public function testGetOrderStatusMappingParsesSerializedAdminSavedRows(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('json-encoded-rows');
        $this->serializer->method('unserialize')->willReturn([
            ['magento_status' => 'processing', 'yespo_status' => Config::ORDER_STATUS_DELIVERED],
        ]);

        $mapping = $this->config->getOrderStatusMapping();

        $this->assertSame(Config::ORDER_STATUS_DELIVERED, $mapping['processing']);
        $this->assertSame(Config::ORDER_STATUS_INITIALIZED, $mapping['pending']);
    }

    /**
     * @return void
     */
    public function testGetOrderStatusMappingReturnsDefaultsWhenSerializedValueIsInvalid(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('not valid json');
        $this->serializer->method('unserialize')->willThrowException(new \InvalidArgumentException('bad json'));

        $this->assertSame(Config::ORDER_STATUS_INITIALIZED, $this->config->getOrderStatusMapping()['pending']);
    }

    /**
     * @return void
     */
    public function testGetOrderStatusMappingSkipsRowsMissingEitherStatus(): void
    {
        $this->scopeConfig->method('getValue')->willReturn([
            ['magento_status' => 'processing'],
            ['yespo_status' => Config::ORDER_STATUS_CANCELLED],
            'not-even-an-array',
        ]);

        $mapping = $this->config->getOrderStatusMapping();

        $this->assertArrayNotHasKey('processing', $mapping);
        $this->assertSame(Config::ORDER_STATUS_INITIALIZED, $mapping['pending']);
    }

    /**
     * @return void
     */
    public function testGetOrderStatusMappingTreatsAnEmptyYespoStatusAsUnmapped(): void
    {
        $this->scopeConfig->method('getValue')->willReturn([
            ['magento_status' => 'processing', 'yespo_status' => ''],
        ]);

        $this->assertArrayNotHasKey('processing', $this->config->getOrderStatusMapping());
    }

    /**
     * @return void
     */
    public function testGetOrderStatusMappingTreatsAStatusThatIsNotOfferedAsUnmapped(): void
    {
        $this->scopeConfig->method('getValue')->willReturn([
            ['magento_status' => 'pending', 'yespo_status' => 'ABANDONED_SHOPPING_CART'],
            ['magento_status' => 'custom', 'yespo_status' => 'SOMETHING'],
        ]);

        $mapping = $this->config->getOrderStatusMapping();

        $this->assertArrayNotHasKey('pending', $mapping);
        $this->assertArrayNotHasKey('custom', $mapping);
    }

    /**
     * @return void
     */
    public function testGetOrderStatusMappingReadsTheDefaultScopeOnly(): void
    {
        $this->scopeConfig->expects($this->once())->method('getValue')
            ->with('yespo_cdp_orders/sync/order_status_mapping')
            ->willReturn('');

        $this->config->getOrderStatusMapping();
    }

    /**
     * @return void
     */
    public function testGetSiteIdReturnsStoredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('4E75283');
        $this->assertSame('4E75283', $this->config->getSiteId());
    }

    /**
     * @return void
     */
    public function testGetTrackerUrlTrimsTrailingSlash(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('https://tracker.yespo.io/api/v2/');
        $this->assertSame('https://tracker.yespo.io/api/v2', $this->config->getTrackerUrl());
    }

    /**
     * @return void
     */
    public function testIsWebTrackingEnabledReturnsTrueWhenFlagSet(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->assertTrue($this->config->isWebTrackingEnabled());
    }

    /**
     * @return void
     */
    public function testIsWebTrackingEnabledReturnsFalseWhenFlagNotSet(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(false);
        $this->assertFalse($this->config->isWebTrackingEnabled());
    }

    /**
     * @return void
     */
    public function testIsCustomerDataTrackingEnabledReturnsTrueWhenFlagSet(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->assertTrue($this->config->isCustomerDataTrackingEnabled());
    }

    /**
     * @return void
     */
    public function testIsStatusCartTrackingEnabledReturnsTrueWhenFlagSet(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->assertTrue($this->config->isStatusCartTrackingEnabled());
    }

    /**
     * @return void
     */
    public function testIsPurchasedItemsTrackingEnabledReturnsTrueWhenFlagSet(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->assertTrue($this->config->isPurchasedItemsTrackingEnabled());
    }

    /**
     * @return void
     */
    public function testIsCategoryPageTrackingEnabledReturnsTrueWhenFlagSet(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->assertTrue($this->config->isCategoryPageTrackingEnabled());
    }

    /**
     * @return void
     */
    public function testIsSearchRequestTrackingEnabledReturnsFalseWhenFlagNotSet(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(false);
        $this->assertFalse($this->config->isSearchRequestTrackingEnabled());
    }

    /**
     * @return void
     */
    public function testIsAddToWishlistTrackingEnabledReturnsFalseWhenFlagNotSet(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(false);
        $this->assertFalse($this->config->isAddToWishlistTrackingEnabled());
    }

    /**
     * @return void
     */
    public function testRunBatchSizeKeepsTheValueTheImportStartedWith(): void
    {
        $this->mockRawSyncValue('500');
        $this->assertSame(500, $this->config->getContactsRunBatchSize());
        $this->assertTrue($this->config->isContactsRunBatchSizeStored());
    }

    /**
     * @return void
     */
    public function testRunBatchSizeFallsBackToTheSettingWhenNothingIsStored(): void
    {
        $this->mockRawSyncValue(false);
        $this->assertFalse($this->config->isOrdersRunBatchSizeStored());
        $this->assertSame(1000, $this->config->getOrdersRunBatchSize());
    }

    /**
     * @return void
     */
    public function testPausedByConnectionFailureRawNeedsTheIntegrationOffForThatReason(): void
    {
        $this->dbAdapter->method('fetchOne')->willReturnOnConsecutiveCalls('0', 'connection_failure', '0', 'invalid_key', '1');

        $this->assertTrue($this->config->isPausedByConnectionFailureRaw());
        $this->assertFalse($this->config->isPausedByConnectionFailureRaw());
        $this->assertFalse($this->config->isPausedByConnectionFailureRaw());
    }

    /**
     * @return void
     */
    public function testCustomersAreNotSharedWithPerWebsiteAccounts(): void
    {
        $this->scopeConfig->method('getValue')->with('customer/account_share/scope')->willReturn('1');
        $this->dbAdapter->expects($this->never())->method('fetchOne');

        $this->assertFalse($this->config->areCustomersSharedAcrossWebsites());
    }

    /**
     * @return void
     */
    public function testCustomersAreSharedWithGlobalAccountsOnSeveralWebsites(): void
    {
        $this->scopeConfig->method('getValue')->with('customer/account_share/scope')->willReturn('0');
        $this->dbAdapter->expects($this->once())->method('fetchOne')->willReturn('2');

        $this->assertTrue($this->config->areCustomersSharedAcrossWebsites());
    }

    /**
     * @return void
     */
    public function testGlobalAccountsOnASingleWebsiteAreNotShared(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('0');
        $this->mockRawSyncValue('1');

        $this->assertFalse($this->config->areCustomersSharedAcrossWebsites());
    }
}
