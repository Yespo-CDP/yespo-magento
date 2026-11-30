<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Order;

use Yespo\Cdp\Model\Order\FailedOrdersExtractor;
use PHPUnit\Framework\TestCase;

class FailedOrdersExtractorTest extends TestCase
{
    private FailedOrdersExtractor $extractor;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->extractor = new FailedOrdersExtractor();
    }

    /**
     * @return void
     */
    public function testReturnsEmptyListWhenNothingWasRejected(): void
    {
        $this->assertSame([], $this->extractor->extract([]));
        $this->assertSame([], $this->extractor->extract(['failedOrders' => []]));
        $this->assertSame([], $this->extractor->extract(['failedOrders' => null]));
    }

    /**
     * @return void
     */
    public function testReturnsTheRejectedEntries(): void
    {
        $response = ['failedOrders' => [
            ['order' => ['externalOrderId' => '1'], 'error' => 'Invalid date'],
            'garbage',
            ['order' => ['externalOrderId' => '2'], 'error' => 'Missing currency'],
        ]];

        $this->assertSame([
            ['order' => ['externalOrderId' => '1'], 'error' => 'Invalid date'],
            ['order' => ['externalOrderId' => '2'], 'error' => 'Missing currency'],
        ], $this->extractor->extract($response));
    }

    /**
     * @return void
     */
    public function testWrapsASingleObjectInsteadOfAList(): void
    {
        $entry = ['order' => ['externalOrderId' => '1'], 'error' => 'Invalid date'];

        $this->assertSame([$entry], $this->extractor->extract(['failedOrders' => $entry]));
    }

    /**
     * @return void
     */
    public function testDescribeJoinsUniqueErrorsAndFallsBackToTheEntry(): void
    {
        $description = $this->extractor->describe([
            ['error' => 'Invalid date'],
            ['error' => 'Invalid date'],
            ['order' => ['externalOrderId' => '7']],
        ]);

        $this->assertSame('Invalid date; {"order":{"externalOrderId":"7"}}', $description);
    }

    /**
     * @return void
     */
    public function testDescribeErrorsKeepsOnlyTheErrorTexts(): void
    {
        $result = $this->extractor->describeErrors([
            ['order' => ['email' => 'a@b.c'], 'error' => 'Invalid name'],
            ['order' => ['email' => 'd@e.f'], 'error' => 'Invalid name'],
            ['order' => ['email' => 'g@h.i']],
        ]);

        $this->assertSame('Invalid name; no error text', $result);
    }
}
