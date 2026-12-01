<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Queue;

/**
 * Republishes failed sync messages whose retry time has come.
 */
class RetryContactSyncService
{
    private const BATCH_LIMIT = 100;

    /**
     * @param RetryQueue $retryQueue
     * @param Publisher $publisher
     */
    public function __construct(
        private readonly RetryQueue $retryQueue,
        private readonly Publisher $publisher
    ) {
    }

    /**
     * @return void
     */
    public function run(): void
    {
        foreach ($this->retryQueue->getDueRows(self::BATCH_LIMIT) as $row) {
            $this->retryQueue->reschedule($row['retry_id']);
            $payload = $row['payload'];
            $payload['_retry_id'] = $row['retry_id'];
            $this->publisher->publish($row['topic'], $payload);
        }
    }
}
