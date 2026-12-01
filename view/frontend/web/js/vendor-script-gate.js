/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */
define(['jquery', 'mage/cookies'], function ($) {
    'use strict';

    var SELECTOR = 'script[type="text/plain"][data-yespo-vendor-script]:not([data-yespo-activated])';

    /**
     * @param {boolean} debugEnabled
     * @return {void}
     */
    function debugLog(debugEnabled) {
        if (debugEnabled && typeof console !== 'undefined' && console.debug) {
            console.debug.apply(console, ['[Yespo]'].concat(Array.prototype.slice.call(arguments, 1)));
        }
    }

    /**
     * @param {{restrictionEnabled: boolean, websiteId: (string|number)}} config
     * @return {boolean}
     */
    function isConsentGiven(config) {
        if (!config.restrictionEnabled) {
            return true;
        }

        var raw = $.mage.cookies.get('user_allowed_save_cookie');
        if (!raw) {
            return false;
        }

        try {
            var accepted = JSON.parse(raw);
            return Boolean(accepted && accepted[String(config.websiteId)]);
        } catch (e) {
            return false;
        }
    }

    /**
     * @param {Element} placeholder
     * @return {void}
     */
    function activate(placeholder) {
        placeholder.dataset.yespoActivated = '1';

        var script = document.createElement('script');
        for (var attr of placeholder.attributes) {
            if (attr.name === 'type' || attr.name === 'nonce') {
                continue;
            }
            script.setAttribute(attr.name, attr.value);
        }
        if (placeholder.nonce) {
            script.nonce = placeholder.nonce;
        }
        script.text = placeholder.text;

        placeholder.parentNode.replaceChild(script, placeholder);
    }

    /**
     * @param {{restrictionEnabled: boolean, websiteId: (string|number), debugEnabled: (boolean|undefined)}} config
     * @return {void}
     */
    function run(config) {
        var debugEnabled = config.debugEnabled === true;
        var placeholders = document.querySelectorAll(SELECTOR);

        if (placeholders.length === 0) {
            debugLog(debugEnabled, 'no inert vendor script found on the page');
            return;
        }
        if (!isConsentGiven(config)) {
            debugLog(debugEnabled, 'skipped activation (cookie consent not given)');
            $(document).one('user:allowed:save:cookie', function () {
                run(config);
            });
            return;
        }
        debugLog(debugEnabled, 'activating ' + placeholders.length + ' vendor script(s)');
        for (var placeholder of placeholders) {
            activate(placeholder);
        }
        // eS() is ready: tracking.js sends its queued events
        $(document).trigger('yespo:vendor-script-activated');
    }

    return run;
});
