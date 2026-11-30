<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Cron;

use Yespo\Cdp\Model\Contact\BulkSessionStatusChecker;

/**
 * Cron job: checks the status of pending Yespo contacts bulk import sessions.
 */
class CheckContactBulkSessions
{
    /**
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
