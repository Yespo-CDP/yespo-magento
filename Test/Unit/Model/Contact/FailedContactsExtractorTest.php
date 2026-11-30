<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Contact;

use Yespo\Cdp\Model\Contact\FailedContactsExtractor;
use PHPUnit\Framework\TestCase;

class FailedContactsExtractorTest extends TestCase
{
    private FailedContactsExtractor $extractor;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->extractor = new FailedContactsExtractor();
    }

    /**
     * @return void
     */
    public function testNoFailedContactsKeyOrAnEmptyListMeansNothingWasRefused(): void
    {
        $this->assertSame([], $this->extractor->extract([]));
        $this->assertSame([], $this->extractor->extract(['failedContacts' => []]));
        $this->assertSame([], $this->extractor->extract(['failedContacts' => null]));
    }

    /**
     * @return void
     */
    public function testASingleFailureComesAsAnObjectAndIsWrappedIntoAList(): void
    {
        $failed = ['channels' => [['type' => 'email', 'value' => 'a@@b']], 'error' => 'Invalid email address'];

        $this->assertSame([$failed], $this->extractor->extract(['failedContacts' => $failed]));
    }

    /**
     * @return void
     */
    public function testSeveralFailuresComeAsAListAndNonArrayEntriesAreDropped(): void
    {
        $result = $this->extractor->extract(['failedContacts' => [['error' => 'a'], 'junk', ['error' => 'b']]]);

        $this->assertSame([['error' => 'a'], ['error' => 'b']], $result);
    }

    /**
     * @return void
     */
    public function testDescribeListsTheDistinctReasons(): void
    {
        $text = $this->extractor->describe([['error' => 'Invalid phone number'], ['error' => 'Invalid phone number'], ['error' => 'Invalid email address']]);

        $this->assertSame('Invalid phone number; Invalid email address', $text);
    }

    /**
     * @return void
     */
    public function testDescribeFallsBackToTheEntryWhenItHasNoErrorText(): void
    {
        $this->assertSame('{"channels":[]}', $this->extractor->describe([['channels' => []]]));
    }

    /**
     * @return void
     */
    public function testDescribeIsCappedAt1000Characters(): void
    {
        $this->assertSame(1000, mb_strlen($this->extractor->describe([['error' => str_repeat('x', 5000)]])));
    }

    /**
     * @return void
     */
    public function testDescribeErrorsKeepsOnlyTheErrorTexts(): void
    {
        $result = $this->extractor->describeErrors([
            ['channels' => [['type' => 'email', 'value' => 'a@b.c']], 'error' => 'Invalid name'],
            ['channels' => [['type' => 'email', 'value' => 'd@e.f']], 'error' => 'Invalid name'],
            ['channels' => [['type' => 'email', 'value' => 'g@h.i']]],
        ]);

        $this->assertSame('Invalid name; no error text', $result);
    }
}
