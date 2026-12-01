/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */
define([], function () {
    'use strict';

    /**
     * Keeps the digits and a leading plus, nothing else is checked or changed.
     * Same rule as Model/PhoneNormalizer.php. '' when the value has no digits.
     *
     * @param {string} raw
     * @return {string}
     */
    return function normalizePhone(raw) {
        var cleaned = String(raw || '').replace(/[^0-9+]+/g, '');
        var digits  = cleaned.replace(/\+/g, '');

        if (digits === '') {
            return '';
        }

        return (cleaned.charAt(0) === '+' ? '+' : '') + digits;
    };
});
