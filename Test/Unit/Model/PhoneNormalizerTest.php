<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model;

use Yespo\Cdp\Model\PhoneNormalizer;
use PHPUnit\Framework\TestCase;

class PhoneNormalizerTest extends TestCase
{
    private PhoneNormalizer $normalizer;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->normalizer = new PhoneNormalizer();
    }

    /**
     * @return void
     */
    public function testNormalizeKeepsAlreadyPrefixedPlusUnchanged(): void
    {
        $this->assertSame('+380501234567', $this->normalizer->normalize('+380501234567', '380'));
    }

    /**
     * @return void
     */
    public function testNormalizeConvertsLeadingDoubleZeroToPlus(): void
    {
        $this->assertSame('+380501234567', $this->normalizer->normalize('00380501234567'));
    }

    /**
     * @return void
     */
    public function testNormalizePrependsCallingCodeWhenNoPrefix(): void
    {
        $this->assertSame('+380501234567', $this->normalizer->normalize('0501234567', '380'));
    }

    /**
     * @return void
     */
    public function testNormalizeStripsLeadingZeroFromLocalNumberBeforePrependingCallingCode(): void
    {
        $this->assertSame('+380501234567', $this->normalizer->normalize('0501234567', '380'));
        $this->assertNotSame('+3800501234567', $this->normalizer->normalize('0501234567', '380'));
    }

    /**
     * @return void
     */
    public function testNormalizeReturnsStrippedNumberUnchangedWhenNoCallingCodeConfigured(): void
    {
        $this->assertSame('501234567', $this->normalizer->normalize('501234567'));
    }

    /**
     * @return void
     */
    public function testNormalizeReturnsEmptyStringForEmptyInput(): void
    {
        $this->assertSame('', $this->normalizer->normalize(''));
    }

    /**
     * @return void
     */
    public function testNormalizeReturnsEmptyStringForWhitespaceOnlyInput(): void
    {
        $this->assertSame('', $this->normalizer->normalize('   '));
    }

    /**
     * @return void
     */
    public function testNormalizeStripsSpacesDashesParensAndDots(): void
    {
        $this->assertSame('+380501234567', $this->normalizer->normalize('+38 (050) 123-45.67'));
    }
}
