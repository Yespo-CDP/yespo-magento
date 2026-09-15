<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Cron;

use Yespo\Cdp\Model\Contact\BulkSessionStatusChecker;

/**
 * Class CheckContactBulkSessions
 * @package Yespo\Cdp\Cron
 */
class CheckContactBulkSessions
{
    /**
     * CheckContactBulkSessions constructor.
     * @param BulkSessionStatusChecker $bulkSessionStatusChecker
     */
    public function __construct(
        private readonly BulkSessionStatusChecker $bulkSessionStatusChecker
    ) {
    }

    /**
     * @return void
     */
    public function execute(): void
    {
        $this->bulkSessionStatusChecker->run();
    }
}
