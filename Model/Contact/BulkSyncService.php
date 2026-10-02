<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Contact;

use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Model\Api\ApiClient;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Queue\Sleeper;
use Magento\Customer\Model\ResourceModel\Customer\CollectionFactory as CustomerCollectionFactory;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;

/**
 * Class BulkSyncService
 * @package Yespo\Cdp\Model\Contact
 */
class BulkSyncService
{
    private const MAX_POST_ATTEMPTS = 5;
    private const POST_RETRY_BACKOFF_SECONDS = 3;

    /**
     * BulkSyncService constructor.
     * @param ApiClient $apiClient
     * @param Config $config
     * @param CustomerMapper $customerMapper
     * @param CustomerCollectionFactory $customerCollectionFactory
     * @param AddressBatchLoader $addressBatchLoader
     * @param WriterInterface $configWriter
     * @param TypeListInterface $cacheTypeList
     * @param MonitoringLogger $monitoringLogger
     * @param Sleeper $sleeper
     */
    public function __construct(
        private readonly ApiClient $apiClient,
        private readonly Config $config,
        private readonly CustomerMapper $customerMapper,
        private readonly CustomerCollectionFactory $customerCollectionFactory,
        private readonly AddressBatchLoader $addressBatchLoader,
        private readonly WriterInterface $configWriter,
        private readonly TypeListInterface $cacheTypeList,
        private readonly MonitoringLogger $monitoringLogger,
        private readonly Sleeper $sleeper
    ) {
    }

    /**
     * @param int|null $batchSizeOverride
     * @return array{status: 'not-connected'|'empty'|'started'|'failed', sessionId: string|null,
     *     total: int, error: ApiException|null}
     * @throws \InvalidArgumentException|\Magento\Framework\Exception\LocalizedException
     */
    public function run(?int $batchSizeOverride = null): array
    {
        $websiteId = $this->config->getConnectedWebsiteId();
        if ($websiteId === null) {
            return ['status' => 'not-connected', 'sessionId' => null, 'total' => 0, 'error' => null];
        }

        $addressAttributeCode = $this->config->getAddressType() === Config::ADDRESS_TYPE_SHIPPING
            ? 'default_shipping'
            : 'default_billing';

        $collection = $this->customerCollectionFactory->create();
        $collection->addAttributeToSelect(['firstname', 'lastname', 'email', $addressAttributeCode]);
        $collection->addFieldToFilter('website_id', $websiteId);
        $pageSize = $batchSizeOverride !== null ? min($batchSizeOverride, 2000) : $this->config->getContactsBulkBatchSize();
        $collection->setPageSize($pageSize);

        $totalCount = (int) $collection->getSize();
        if ($totalCount === 0) {
            return ['status' => 'empty', 'sessionId' => null, 'total' => 0, 'error' => null];
        }

        $lastSessionId  = '';
        $lastPageFailed = null;
        $syncedCount    = 0;

        $customFieldIds = $this->config->getCustomFieldIds();
        $groupNames     = $this->config->getSubscriptionGroupNames();
        $eventKeyForNew = $this->config->getEventKeyForNewContacts();

        for ($page = 1; $page <= $collection->getLastPageNumber(); $page++) {
            $collection->clear();
            $collection->setCurPage($page);

            $defaultAddresses = $this->addressBatchLoader->loadDefaultAddress($collection, $addressAttributeCode);

            $contacts = [];
            foreach ($collection as $customer) {
                $contacts[] = $this->customerMapper->map(
                    $customer,
                    $defaultAddresses[(int) $customer->getId()] ?? null
                );
            }
            if ($contacts === []) {
                continue;
            }

            $payload = ['contacts' => $contacts, 'dedupeOn' => 'externalCustomerId'];
            if ($customFieldIds !== []) {
                $payload['customFieldsIDs'] = $customFieldIds;
            }
            if ($groupNames !== []) {
                $payload['groupNames'] = $groupNames;
            }
            if ($eventKeyForNew !== '') {
                $payload['eventKeyForNewContacts'] = $eventKeyForNew;
            }

            $result = $this->postPageWithRetry($payload, $page, count($contacts));
            if ($result['sessionId'] === null) {
                $lastPageFailed = $result['error'];
                break;
            }

            $lastSessionId  = $result['sessionId'];
            $syncedCount   += count($contacts);
            $lastPageFailed = null;
        }

        if ($lastSessionId === '') {
            return [
                'status'    => 'failed',
                'sessionId' => null,
                'total'     => 0,
                'error'     => $lastPageFailed ?? new ApiException('The contact sync could not be started.', true),
            ];
        }

        $this->configWriter->save(
            'yespo_cdp_contacts/sync/last_bulk_session_id',
            $lastSessionId,
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        );
        $this->configWriter->save(
            'yespo_cdp_contacts/sync/last_bulk_status',
            Config::BULK_SYNC_STATUS_RUNNING,
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        );
        $this->cacheTypeList->cleanType('config');
        $this->monitoringLogger->logInfo(
            EventCode::SEND_CONTACTS_BULK_STARTED,
            $this->monitoringLogger->buildData(['total' => $totalCount, 'sessionId' => $lastSessionId])
        );

        return ['status' => 'started', 'sessionId' => $lastSessionId, 'total' => $syncedCount, 'error' => null];
    }

    /**
     * @param array<string, mixed> $payload
     * @param int $page
     * @param int $count
     * @return array{sessionId: string|null, error: ApiException|null}
     */
    private function postPageWithRetry(array $payload, int $page, int $count): array
    {
        for ($attempt = 1; $attempt <= self::MAX_POST_ATTEMPTS; $attempt++) {
            try {
                $response  = $this->apiClient->contactsBulkUpdate($payload);
                $sessionId = (string) ($response['asyncSessionId'] ?? '');
                if ($sessionId === '') {
                    throw new ApiException('Yespo API did not return an asyncSessionId.', true);
                }
                $this->monitoringLogger->logInfo(
                    EventCode::SEND_CONTACTS_BULK_SUCCESS,
                    $this->monitoringLogger->buildData(['page' => $page, 'offset' => $count])
                );
                return ['sessionId' => $sessionId, 'error' => null];
            } catch (ApiException $e) {
                $isLastAttempt = $attempt >= self::MAX_POST_ATTEMPTS;
                if (!$e->isRetryable() || $isLastAttempt) {
                    $this->monitoringLogger->logError(
                        EventCode::SEND_CONTACTS_BULK_FAILED,
                        $e->getMessage(),
                        $this->monitoringLogger->buildData(['page' => $page, 'count' => $count])
                    );
                    return ['sessionId' => null, 'error' => $e];
                }
                $this->sleeper->sleep(self::POST_RETRY_BACKOFF_SECONDS);
            }
        }
        return ['sessionId' => null, 'error' => null];
    }
}
