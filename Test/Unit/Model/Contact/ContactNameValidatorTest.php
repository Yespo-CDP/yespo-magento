<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Contact;

use PHPUnit\Framework\Attributes\DataProvider;
use Yespo\Cdp\Model\Contact\ContactNameValidator;
use PHPUnit\Framework\TestCase;

class ContactNameValidatorTest extends TestCase
{
    /**
     * @return array<string, array{string, bool, string|null}>
     */
    public static function nameProvider(): array
    {
        return [
            'plain'                         => ['Anna', true, 'Anna'],
            'cyrillic apostrophe'           => ["Мар'яна", true, "Мар'яна"],
            'modifier letter apostrophe'    => ['Мар' . "\u{02BC}" . 'яна', true, 'Мар' . "\u{02BC}" . 'яна'],
            'hyphenated'                    => ['Anna-Maria', false, 'Anna-Maria'],
            'short word with a dot'         => ['John Jr.', true, 'John Jr.'],
            'up to three digits'            => ['Anna123', true, 'Anna123'],
            'extra spaces are collapsed'    => ['  Anna   Maria ', true, 'Anna Maria'],
            'four digits'                   => ['Anna1234', true, null],
            'brackets'                      => ['Ivan (Vanya)', true, null],
            'ampersand'                     => ['John & Jane', true, null],
            'apostrophe at the start'       => ["'Anna", true, null],
            'hyphen at the end'             => ['Anna-', true, null],
            'hyphen between spaced words'   => ['Anna - Maria', false, null],
            'dot after a long word'         => ['Johnny.', true, null],
            'no letter'                     => ['123', true, null],
            'empty'                         => ['', true, null],
            'four long first names'         => ['Anna Maria Olena Ivanna', true, null],
            'four long last names'          => ['Anna Maria Olena Ivanna', false, 'Anna Maria Olena Ivanna'],
            'four short first names'        => ['Al Bo Cy Di', true, null],
            'three long and three short'    => ['Anna Maria Olena Al Bo Cy', true, 'Anna Maria Olena Al Bo Cy'],
        ];
    }

    /**
     * @param string $name
     * @param bool $isFirstName
     * @param string|null $expected
     * @return void
     * @dataProvider nameProvider
     */
    #[DataProvider('nameProvider')]
    public function testSanitizeFollowsTheYespoNameRules(string $name, bool $isFirstName, ?string $expected): void
    {
        $this->assertSame($expected, (new ContactNameValidator())->sanitize($name, $isFirstName));
    }

    /**
     * @return void
     */
    public function testSanitizeCutsANameTo40Characters(): void
    {
        $name = str_repeat('Іваненко-', 5) . 'Петренко';

        $result = (new ContactNameValidator())->sanitize($name, false);

        $this->assertSame(40, mb_strlen((string) $result, 'UTF-8'));
    }
}
