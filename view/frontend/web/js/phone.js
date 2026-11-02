/**
 * Copyright © Yespo CDP. All rights reserved.
 */
define([], function () {
    'use strict';

    /**
     * Same rules as Yespo\Cdp\Model\PhoneNormalizer
     *
     * @param {string} raw
     * @param {string} callingCode
     * @return {string}
     */
    return function normalizePhone(raw, callingCode) {
        var stripped = String(raw || '').replace(/[\s\-().]+/g, '');
        if (stripped === '' || stripped.startsWith('+')) {
            return stripped;
        }
        if (stripped.startsWith('00')) {
            return '+' + stripped.substring(2);
        }
        if (callingCode) {
            return '+' + callingCode + stripped.replace(/^0+/, '');
        }
        return stripped;
    };
});
