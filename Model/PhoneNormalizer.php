<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model;

/**
 * Cleans a phone number: keeps the digits and a leading plus, nothing else is checked or changed.
 */
class PhoneNormalizer
{
    /**
     * Same rule as view/frontend/web/js/phone.js. '' when the value has no digits.
     *
     * @param string $raw
     * @return string
     */
    public function normalize(string $raw): string
    {
        $cleaned = (string) preg_replace('/[^0-9+]+/', '', $raw);
        $digits  = str_replace('+', '', $cleaned);
        if ($digits === '') {
            return '';
        }

        return ($cleaned[0] === '+' ? '+' : '') . $digits;
    }
}
