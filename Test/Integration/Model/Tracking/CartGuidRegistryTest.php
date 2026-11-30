<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration\Model\Tracking;

use Yespo\Cdp\Model\Tracking\CartGuidRegistry;
use Yespo\Cdp\Test\Integration\AbstractYespoIntegrationTestCase;

/**
 * The latest cart GUID kept per quote.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class CartGuidRegistryTest extends AbstractYespoIntegrationTestCase
{
    private const GUID_A = '11111111-1111-4111-8111-111111111111';
    private const GUID_B = '22222222-2222-4222-8222-222222222222';

    /**
     * @var CartGuidRegistry
     */
    private $registry;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = $this->objectManager->get(CartGuidRegistry::class);
    }

    /**
     * @return int
     */
    private function createQuote(): int
    {
        $this->connection()->insert($this->table('quote'), ['store_id' => 1]);
        return (int) $this->connection()->fetchOne(
            $this->connection()->select()->from($this->table('quote'), [new \Zend_Db_Expr('MAX(entity_id)')])
        );
    }

    /**
     * @param int $quoteId
     * @return int
     */
    private function rowsOf(int $quoteId): int
    {
        return (int) $this->connection()->fetchOne(
            $this->connection()->select()
                ->from($this->table('yespo_cdp_cart_guid'), ['COUNT(*)'])
                ->where('quote_id = ?', $quoteId)
        );
    }

    /**
     * @return void
     */
    public function testAGuidIsReadBackWithItsQuote(): void
    {
        $quoteId = $this->createQuote();

        $this->registry->save($quoteId, self::GUID_A);

        $this->assertSame(self::GUID_A, $this->registry->get($quoteId));
    }

    /**
     * @return void
     */
    public function testANewGuidReplacesTheOldOneOfTheSameQuote(): void
    {
        $quoteId = $this->createQuote();

        $this->registry->save($quoteId, self::GUID_A);
        $this->registry->save($quoteId, self::GUID_B);

        $this->assertSame(self::GUID_B, $this->registry->get($quoteId));
        $this->assertSame(1, $this->rowsOf($quoteId), 'one row per quote, however many cart states were sent');
    }

    /**
     * @return void
     */
    public function testEveryQuoteKeepsItsOwnGuid(): void
    {
        $first  = $this->createQuote();
        $second = $this->createQuote();

        $this->registry->save($first, self::GUID_A);
        $this->registry->save($second, self::GUID_B);

        $this->assertSame(self::GUID_A, $this->registry->get($first));
        $this->assertSame(self::GUID_B, $this->registry->get($second));
    }

    /**
     * @return void
     */
    public function testAQuoteThatNeverSentAStatusCartHasNoGuid(): void
    {
        $this->assertSame('', $this->registry->get($this->createQuote()));
    }

    /**
     * @return void
     */
    public function testTheGuidIsRemovedWithItsQuote(): void
    {
        $quoteId = $this->createQuote();
        $other   = $this->createQuote();
        $this->registry->save($quoteId, self::GUID_A);
        $this->registry->save($other, self::GUID_B);

        $this->connection()->delete($this->table('quote'), ['entity_id = ?' => $quoteId]);

        $this->assertSame(0, $this->rowsOf($quoteId), 'the foreign key removes the row with the quote');
        $this->assertSame(self::GUID_B, $this->registry->get($other), 'the other quote keeps its GUID');
    }

    /**
     * @return void
     */
    public function testAGuidCannotBeKeptForAQuoteThatDoesNotExist(): void
    {
        $missing = (int) $this->connection()->fetchOne(
            $this->connection()->select()->from($this->table('quote'), [new \Zend_Db_Expr('IFNULL(MAX(entity_id), 0) + 1000')])
        );

        $this->expectException(\Exception::class);
        $this->registry->save($missing, self::GUID_A);
    }
}
