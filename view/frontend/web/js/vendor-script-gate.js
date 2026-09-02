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
        placeholder.setAttribute('data-yespo-activated', '1');

        var script = document.createElement('script');
        for (var i = 0; i < placeholder.attributes.length; i++) {
            var attr = placeholder.attributes[i];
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

    return function (config) {
        var debugEnabled = config.debugEnabled === true;
        var placeholders = document.querySelectorAll(SELECTOR);

        if (placeholders.length === 0) {
            debugLog(debugEnabled, 'no inert vendor script found on the page');
            return;
        }
        if (!isConsentGiven(config)) {
            debugLog(debugEnabled, 'skipped activation (cookie consent not given)');
            return;
        }
        debugLog(debugEnabled, 'activating ' + placeholders.length + ' vendor script(s)');
        for (var i = 0; i < placeholders.length; i++) {
            activate(placeholders[i]);
        }
    };
});
