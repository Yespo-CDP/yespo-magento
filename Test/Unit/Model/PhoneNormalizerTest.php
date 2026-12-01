<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model;

use Yespo\Cdp\Model\PhoneNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The vectors are shared with Test/Js/phone.test.js: the PHP and the storefront normalizers must agree.
 */
class PhoneNormalizerTest extends TestCase
{
    /**
     * @param string $raw
     * @param string $expected
     * @return void
     */
    #[DataProvider('vectorsProvider')]
    public function testNormalizeMatchesTheSharedVectors(string $raw, string $expected): void
    {
        $this->assertSame($expected, (new PhoneNormalizer())->normalize($raw));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function vectorsProvider(): array
    {
        $vectors = json_decode(
            (string) file_get_contents(__DIR__ . '/../../_files/phone-normalizer-vectors.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $cases = [];
        foreach ($vectors as $vector) {
            $cases[$vector['name']] = [$vector['raw'], $vector['expected']];
        }

        return $cases;
    }
}
