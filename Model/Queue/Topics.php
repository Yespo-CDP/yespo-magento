<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Queue;

/**
 * Queue topics of the module.
 */
class Topics
{
    /**
     * @var string[]
     */
    public const ALL = [
        'yespo.contact.sync',
        'yespo.contact.delete',
        'yespo.contact.bulk_batch',
        'yespo.order.sync',
        'yespo.order.bulk_batch',
        'yespo.event.publish',
        'yespo.pending.resync',
    ];
}
