<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration\Model\Queue;

use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Queue\RetryQueue;
use Yespo\Cdp\Test\Integration\AbstractYespoIntegrationTestCase;

/**
 * The retry table on the real database.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class RetryQueueTest extends AbstractYespoIntegrationTestCase
{
    /**
     * @var RetryQueue
     */
    private $retryQueue;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->retryQueue = $this->objectManager->get(RetryQueue::class);
        $this->connection()->delete($this->table('yespo_cdp_contact_retry'));
    }

    /**
     * @return void
     */
    private function makeAllDue(): void
    {
        $this->connection()->update(
            $this->table('yespo_cdp_contact_retry'),
            ['next_attempt_at' => '2000-01-01 00:00:00']
        );
    }

    /**
     * @return void
     */
    public function testAFailedMessageIsStoredEncryptedAndComesBackOnceDue(): void
    {
        $this->retryQueue->createFirstFailure('yespo.contact.sync', ['customer_id' => 42], RetryQueue::PROFILE_REALTIME);

        $stored = (string) $this->connection()->fetchOne(
            $this->connection()->select()->from($this->table('yespo_cdp_contact_retry'), ['payload'])
        );
        $this->assertStringNotContainsString('customer_id', $stored, 'payload must be encrypted at rest');
        $this->assertSame([], $this->retryQueue->getDueRows(10), 'not due before its backoff');

        $this->makeAllDue();
        $rows = $this->retryQueue->getDueRows(10);

        $this->assertCount(1, $rows);
        $this->assertSame('yespo.contact.sync', $rows[0]['topic']);
        $this->assertSame(['customer_id' => 42], $rows[0]['payload']);
    }

    /**
     * @return void
     */
    public function testARescheduledRowIsLeasedUntilItsNextAttempt(): void
    {
        $this->retryQueue->createFirstFailure('yespo.order.sync', ['order_id' => 7]);
        $this->makeAllDue();
        $retryId = $this->retryQueue->getDueRows(10)[0]['retry_id'];

        $this->retryQueue->reschedule($retryId);

        $this->assertSame([], $this->retryQueue->getDueRows(10));
    }

    /**
     * @return void
     */
    public function testAttemptsAreCountedUntilExhaustedThenTheRowIsRemoved(): void
    {
        $this->retryQueue->createFirstFailure('yespo.contact.sync', ['customer_id' => 42]);
        $this->makeAllDue();
        $retryId = $this->retryQueue->getDueRows(10)[0]['retry_id'];

        $exhausted = false;
        $attempts  = 0;
        while (!$exhausted && $attempts < 20) {
            $exhausted = $this->retryQueue->recordAttemptFailure($retryId, EventCode::SEND_CONTACT_FAILED, 'HTTP 503');
            $attempts++;
        }

        $this->assertTrue($exhausted);
        $this->assertGreaterThan(1, $attempts);
        $this->assertSame(0, (int) $this->connection()->fetchOne(
            $this->connection()->select()->from($this->table('yespo_cdp_contact_retry'), ['COUNT(*)'])
        ));
    }
}
