<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration\Model\Queue;

use Yespo\Cdp\Cron\CheckQueueBacklog;
use Yespo\Cdp\Model\Notification\QueueBacklogNotification;
use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Test\Integration\AbstractYespoIntegrationTestCase;
use Magento\Framework\App\Config\ReinitableConfigInterface;

/**
 * The cron that watches the database queues.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class BacklogMonitorTest extends AbstractYespoIntegrationTestCase
{
    private const QUEUE = 'yespo.order.sync';

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->setStoredConfig('yespo_cdp/integration/enabled', '1');
        $this->setStoredConfig('yespo_cdp_options/advanced/queue_backlog_threshold', '3');
        $this->setStoredConfig('yespo_cdp_options/advanced/queue_backlog_detected_queue', '');
        $this->connection()->delete($this->table('queue_message'), ['topic_name LIKE ?' => 'yespo.%']);
    }

    /**
     * @return QueueBacklogNotification
     */
    private function noticeOnNextPageLoad(): QueueBacklogNotification
    {
        $this->objectManager->get(ReinitableConfigInterface::class)->reinit();
        return $this->objectManager->create(QueueBacklogNotification::class);
    }

    /**
     * @param int $count
     * @param string $queue
     * @return void
     */
    private function queueMessages(int $count, string $queue = self::QUEUE): void
    {
        $publisher = $this->objectManager->get(Publisher::class);
        for ($i = 1; $i <= $count; $i++) {
            $publisher->publish($queue, ['id' => $i]);
        }
    }

    /**
     * @return void
     */
    public function testAQueueAtTheThresholdRaisesNoNotice(): void
    {
        $this->queueMessages(3);

        $this->objectManager->get(CheckQueueBacklog::class)->execute();

        $this->assertFalse($this->noticeOnNextPageLoad()->isDisplayed());
    }

    /**
     * @return void
     */
    public function testABacklogRaisesTheNoticeUntilTheQueueDrains(): void
    {
        $this->queueMessages(4);

        $this->objectManager->get(CheckQueueBacklog::class)->execute();

        $notice = $this->noticeOnNextPageLoad();
        $this->assertTrue($notice->isDisplayed());
        $this->assertStringContainsString(self::QUEUE, $notice->getText());

        $this->connection()->delete($this->table('queue_message'), ['topic_name = ?' => self::QUEUE]);
        $this->objectManager->get(CheckQueueBacklog::class)->execute();

        $this->assertFalse($this->noticeOnNextPageLoad()->isDisplayed());
    }

    /**
     * @return void
     */
    public function testABacklogOfTrackingEventsRaisesTheNotice(): void
    {
        $this->queueMessages(4, 'yespo.event.publish');

        $this->objectManager->get(CheckQueueBacklog::class)->execute();

        $this->assertStringContainsString('yespo.event.publish', $this->noticeOnNextPageLoad()->getText());
    }
}
