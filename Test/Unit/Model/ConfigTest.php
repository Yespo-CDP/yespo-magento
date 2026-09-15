<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * This module is developed for Magento® by Yespo.
 * Magento® is a trademark of Adobe Inc.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model;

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
    public function testGetDefaultCallingCodeReturnsStoredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('380');
        $this->assertSame('380', $this->config->getDefaultCallingCode());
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
    public function testGetAddressTypeReturnsStoredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(Config::ADDRESS_TYPE_SHIPPING);
        $this->assertSame(Config::ADDRESS_TYPE_SHIPPING, $this->config->getAddressType());
    }

    /**
     * @return void
     */
    public function testGetAddressTypeDefaultsToBillingWhenUnset(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('');
        $this->assertSame(Config::ADDRESS_TYPE_BILLING, $this->config->getAddressType());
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
    public function testGetContactDeleteModeDefaultsToGdprWhenUnset(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('');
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
    public function testGetContactRetryMaxAttemptsReturnsValueWhenPositive(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('8');
        $this->assertSame(8, $this->config->getContactRetryMaxAttempts());
    }

    /**
     * @return void
     */
    public function testGetContactRetryMaxAttemptsFallsBackTo5WhenZero(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('0');
        $this->assertSame(5, $this->config->getContactRetryMaxAttempts());
    }

    /**
     * @return void
     */
    public function testGetContactRetryIntervalMinutesReturnsValueWhenPositive(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('10');
        $this->assertSame(10, $this->config->getContactRetryIntervalMinutes());
    }

    /**
     * @return void
     */
    public function testGetContactRetryIntervalMinutesFallsBackTo2WhenZero(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('0');
        $this->assertSame(2, $this->config->getContactRetryIntervalMinutes());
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
    public function testGetContactsTotalReturnsStoredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('42');
        $this->assertSame(42, $this->config->getContactsTotal());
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
    public function testGetContactsErrorTypeReturnsStoredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(Config::CONTACTS_ERROR_TYPE_INVALID_KEY);
        $this->assertSame(Config::CONTACTS_ERROR_TYPE_INVALID_KEY, $this->config->getContactsErrorType());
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

}
