<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model;

/**
 * Class PhoneNormalizer
 * @package Yespo\Cdp\Model
 */
class PhoneNormalizer
{
    /**
     * @param string $raw
     * @param string $callingCode
     * @return string
     */
    public function normalize(string $raw, string $callingCode = ''): string
    {
        $stripped = (string) preg_replace('/[\s\-().]+/', '', $raw);
        if ($stripped === '') {
            return '';
        }

        if (str_starts_with($stripped, '+')) {
            return $stripped;
        }

        if (str_starts_with($stripped, '00')) {
            return '+' . substr($stripped, 2);
        }

        if ($callingCode !== '') {
            return '+' . $callingCode . ltrim($stripped, '0');
        }

        return $stripped;
    }
}
