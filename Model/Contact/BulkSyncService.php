<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Contact;

use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Config\StateWriter;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Queue\Sleeper;
use Magento\Customer\Model\ResourceModel\Customer\CollectionFactory as CustomerCollectionFactory;
use Magento\Framework\Exception\LocalizedException;

/**
 * Sends all customers to Yespo in bulk.
 */
class BulkSyncService
{
    private const MAX_POST_ATTEMPTS = 5;
    private const POST_RETRY_BACKOFF_SECONDS = 3;
    private const MAX_RETRY_AFTER_WAIT_SECONDS = 60;

    /**
     * @param ApiClientInterface $apiClient
     * @param Config $config
     * @param CustomerMapper $customerMapper
     * @param CustomerCollectionFactory $customerCollectionFactory
     * @param AddressBatchLoader $addressBatchLoader
     * @param StateWriter $stateWriter
     * @param MonitoringLogger $monitoringLogger
     * @param Sleeper $sleeper
     * @param FailedContactsExtractor $failedContactsExtractor
     */
    public function __construct(
        private readonly ApiClientInterface $apiClient,
        private readonly Config $config,
        private readonly CustomerMapper $customerMapper,
        private readonly CustomerCollectionFactory $customerCollectionFactory,
        private readonly AddressBatchLoader $addressBatchLoader,
        private readonly StateWriter $stateWriter,
        private readonly MonitoringLogger $monitoringLogger,
        private readonly Sleeper $sleeper,
        private readonly FailedContactsExtractor $failedContactsExtractor
    ) {
    }

    /**
     * @param int|null $batchSizeOverride
     * @return array{status: 'not-connected'|'import-running'|'paused'|'sync-disabled'|'empty'|'started'|'failed',
     *     sessionId: string|null, total: int, rejected?: int, stoppedAtPage?: int|null, error: ApiException|null}
     *     `total` is the number of contacts Yespo accepted, `rejected` those it refused inline
     *     (failedContacts); `error` then carries the reasons
     * @throws \InvalidArgumentException|LocalizedException
     */
    public function run(?int $batchSizeOverride = null): array
    {
        $websiteId = $this->config->getConnectedWebsiteId();
        if ($websiteId === null) {
            return ['status' => 'not-connected', 'sessionId' => null, 'total' => 0, 'error' => null];
        }
        $unavailable = $this->unavailableStatus();
        if ($unavailable !== null) {
            return ['status' => $unavailable, 'sessionId' => null, 'total' => 0, 'error' => null];
        }

        $collection = $this->customerCollectionFactory->create();
        $collection->addAttributeToSelect(array_merge(
            $this->customerMapper->getAttributeCodesToSelect($websiteId),
            ['default_billing', 'default_shipping']
        ));
        if (!$this->config->areCustomersSharedAcrossWebsites()) {
            $collection->addFieldToFilter('website_id', $websiteId);
        }
        $collection->setOrder('entity_id', 'ASC');
        $pageSize = $batchSizeOverride !== null ? min($batchSizeOverride, 2000) : $this->config->getContactsBulkBatchSize();
        $collection->setPageSize($pageSize);

        $totalCount = (int) $collection->getSize();
        if ($totalCount === 0) {
            return ['status' => 'empty', 'sessionId' => null, 'total' => 0, 'error' => null];
        }

        $lastSessionId  = '';
        $lastError      = null;
        $stoppedAtPage  = null;
        $syncedCount    = 0;
        $rejectedCount  = 0;

        $customFieldIds = $this->config->getCustomFieldIds();
        $groupNames     = $this->config->getSubscriptionGroupNames();
        $eventKeyForNew = $this->config->getEventKeyForNewContacts();

        for ($page = 1; $page <= $collection->getLastPageNumber(); $page++) {
            $collection->clear();
            $collection->setCurPage($page);

            $defaultAddresses = $this->addressBatchLoader->loadDefaultAddress($collection);

            $contacts = $this->mapContacts($collection, $defaultAddresses);
            if ($contacts === []) {
                continue;
            }

            $payload = $this->buildPayload($contacts, $websiteId, $customFieldIds, $groupNames, $eventKeyForNew);

            $outcome        = $this->sendPage($payload, $page, count($contacts));
            $syncedCount   += $outcome['accepted'];
            $rejectedCount += $outcome['rejected'];
            $lastSessionId  = $outcome['sessionId'] ?? $lastSessionId;
            if ($outcome['stopped']) {
                $lastError     = $outcome['error'];
                $stoppedAtPage = $page;
                break;
            }
            $lastError = $outcome['error'] ?? $lastError;
        }

        if ($lastSessionId === '') {
            return [
                'status'    => 'failed',
                'sessionId' => null,
                'total'     => 0,
                'error'     => $lastError ?? new ApiException('The contact sync could not be started.', true),
            ];
        }

        $this->stateWriter->save('yespo_cdp_contacts/sync/last_bulk_session_id', $lastSessionId);
        $this->stateWriter->save(
            'yespo_cdp_contacts/sync/last_bulk_status',
            $stoppedAtPage !== null ? Config::BULK_SYNC_STATUS_FAILED : Config::BULK_SYNC_STATUS_RUNNING
        );
        $this->monitoringLogger->logInfo(
            EventCode::SEND_CONTACTS_BULK_STARTED,
            $this->monitoringLogger->buildData(['total' => $totalCount, 'sessionId' => $lastSessionId])
        );

        return [
            'status'        => 'started',
            'sessionId'     => $lastSessionId,
            'total'         => $syncedCount,
            'rejected'      => $rejectedCount,
            'stoppedAtPage' => $stoppedAtPage,
            'error'         => $stoppedAtPage !== null || $rejectedCount > 0 ? $lastError : null,
        ];
    }

    /**
     * @param iterable<\Magento\Customer\Model\Customer> $customers
     * @param array<int, mixed> $defaultAddresses
     * @return list<array<string, mixed>>
     */
    private function mapContacts(iterable $customers, array $defaultAddresses): array
    {
        $contacts = [];
        foreach ($customers as $customer) {
            $contacts[] = $this->customerMapper->map(
                $customer,
                $defaultAddresses[(int) $customer->getId()] ?? null
            );
        }

        return $contacts;
    }

    /**
     * @param list<array<string, mixed>> $contacts
     * @param int $websiteId
     * @param int[] $customFieldIds
     * @param string[] $groupNames
     * @param string $eventKeyForNew
     * @return array<string, mixed>
     */
    private function buildPayload(
        array $contacts,
        int $websiteId,
        array $customFieldIds,
        array $groupNames,
        string $eventKeyForNew
    ): array {
        $payload = [
            'contacts'      => $contacts,
            'dedupeOn'      => 'externalCustomerId',
            'contactFields' => $this->customerMapper->getContactFieldsToUpdate($websiteId),
        ];
        if ($customFieldIds !== []) {
            $payload['customFieldsIDs'] = $customFieldIds;
        }
        if ($groupNames !== []) {
            $payload['groupNames'] = $groupNames;
        }
        if ($eventKeyForNew !== '') {
            $payload['eventKeyForNewContacts'] = $eventKeyForNew;
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @param int $page
     * @param int $count
     * @return array{accepted: int, rejected: int, sessionId: string|null, error: ApiException|null, stopped: bool}
     */
    private function sendPage(array $payload, int $page, int $count): array
    {
        try {
            $response       = $this->postPageWithRetry($payload);
            $failedContacts = $this->failedContactsExtractor->extract($response);
            $sessionId      = (string) ($response['asyncSessionId'] ?? '');

            $accepted = $count - count($failedContacts);
            $error    = null;
            if ($failedContacts !== []) {
                $error = new ApiException(sprintf(
                    'Yespo rejected %d contact(s): %s',
                    count($failedContacts),
                    $this->failedContactsExtractor->describe($failedContacts)
                ), false);
                $this->monitoringLogger->logError(
                    EventCode::SEND_CONTACTS_BULK_FAILED,
                    $error->getMessage(),
                    $this->monitoringLogger->buildData(['page' => $page, 'rejected' => count($failedContacts)])
                );
            }
            if ($accepted > 0) {
                $this->monitoringLogger->logInfo(
                    EventCode::SEND_CONTACTS_BULK_SUCCESS,
                    $this->monitoringLogger->buildData(['page' => $page, 'offset' => $count])
                );
            }

            return [
                'accepted'  => $accepted,
                'rejected'  => count($failedContacts),
                'sessionId' => $sessionId !== '' ? $sessionId : null,
                'error'     => $error,
                'stopped'   => false,
            ];
        } catch (ApiException $e) {
            $this->monitoringLogger->logError(
                EventCode::SEND_CONTACTS_BULK_FAILED,
                $e->getMessage(),
                $this->monitoringLogger->buildData(['page' => $page, 'count' => $count])
            );

            return ['accepted' => 0, 'rejected' => 0, 'sessionId' => null, 'error' => $e, 'stopped' => true];
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     * @throws ApiException
     */
    private function postPageWithRetry(array $payload): array
    {
        for ($attempt = 1;; $attempt++) {
            try {
                $response = $this->apiClient->contactsBulkUpdate($payload);
                if ((string) ($response['asyncSessionId'] ?? '') === '' && $this->failedContactsExtractor->extract($response) === []) {
                    throw new ApiException('Yespo API did not return an asyncSessionId.', true);
                }
                return $response;
            } catch (ApiException $e) {
                if (!$e->isRetryable() || $attempt >= self::MAX_POST_ATTEMPTS) {
                    throw $e;
                }
                $this->sleeper->sleep(max(
                    self::POST_RETRY_BACKOFF_SECONDS,
                    min($e->getRetryAfter(), self::MAX_RETRY_AFTER_WAIT_SECONDS)
                ));
            }
        }
    }

    /**
     * @return 'import-running'|'paused'|'sync-disabled'|null
     */
    private function unavailableStatus(): ?string
    {
        if ($this->config->getDataSyncStateRaw() === Config::DATA_SYNC_STATE_LOADING) {
            return 'import-running';
        }
        if ($this->config->isPausedRaw()) {
            return 'paused';
        }
        return $this->config->isDataSyncEnabledRaw() ? null : 'sync-disabled';
    }
}
