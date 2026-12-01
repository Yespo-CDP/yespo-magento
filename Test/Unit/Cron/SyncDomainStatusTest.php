<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Cron;

use Yespo\Cdp\Cron\SyncDomainStatus;
use Yespo\Cdp\Model\Setup\DomainStatusSyncService;
use PHPUnit\Framework\TestCase;

class SyncDomainStatusTest extends TestCase
{
    /**
     * @return void
     */
    public function testRunsTheDomainStatusSync(): void
    {
        $service = $this->createMock(DomainStatusSyncService::class);
        $service->expects($this->once())->method('sync');

        (new SyncDomainStatus($service))->execute();
    }
}
