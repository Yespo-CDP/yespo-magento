/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */
define(['jquery', 'Magento_Customer/js/customer-data', 'jquery/jquery-storageapi'], function ($, customerData) {
    'use strict';

    var SECTION = 'yespo-identity';
    var debugEnabled = false;

    /**
     * @return {void}
     */
    function debugLog() {
        if (debugEnabled && typeof console !== 'undefined' && console.debug) {
            console.debug.apply(console, ['[Yespo]'].concat(Array.prototype.slice.call(arguments)));
        }
    }

    /**
     *
     * @param {Object} data yespo-identity section data
     * @return {{externalCustomerId: (string|undefined), user_email: (string|undefined), user_phone: (string|undefined), user_es_contact_id: (string|undefined)}}
     */
    function getIdentity(data) {
        var identity = {};
        ['externalCustomerId', 'user_email', 'user_phone'].forEach(function (key) {
            if (data && data[key]) {
                identity[key] = String(data[key]);
            }
        });
        try {
            var contactId = window.localStorage.getItem('esWebPushContactId');
            if (contactId) {
                identity.user_es_contact_id = String(contactId);
            }
        } catch (e) {
            // storage blocked (private mode): send without the contact id
        }
        return identity;
    }

    /**
     * @return {void}
     */
    function removeLegacyContactIdCookie() {
        try {
            if (document.cookie.indexOf('yespo_es_contact_id=') !== -1) {
                document.cookie = 'yespo_es_contact_id=; path=/; max-age=0; SameSite=Lax';
            }
        } catch (e) {}
    }

    /**
     * @param {Object} data
     * @return {boolean}
     */
    function isPending(data) {
        if (!data || data.data_id === undefined) {
            return true;
        }
        try {
            if ($.initNamespaceStorage('mage-cache-storage-section-invalidation').localStorage.get(SECTION)) {
                return true;
            }
        } catch (e) {}
        return customerData.getExpiredSectionNames().includes(SECTION);
    }

    var BARE_EVENTS = new Set(['MainPage', 'NotFound', 'StatusCartPage']);

    /**
     * @param {{event: string, data: (Object|undefined)}} config
     * @param {Object} identity
     * @return {Object|null} null for a bare event
     */
    function buildPayload(config, identity) {
        var event   = config.event;
        var data    = config.data || {};
        var payload = {};

        if (BARE_EVENTS.has(event)) {
            return null;
        }

        if (Object.keys(identity).length > 0) {
            payload.GeneralInfo = identity;
        }

        if (event === 'ProductPage') {
            payload.ProductPage = { productKey: data.productKey, price: data.price, isInStock: data.isInStock };
        } else if (event === 'CategoryPage') {
            payload.CategoryPage = { categoryKey: data.categoryKey };
        } else if (event === 'SearchRequest') {
            payload.SearchRequest = { search: data.query || '', isFound: data.isFound || 0 };
        }

        return payload;
    }

    /**
     * @type {Array<{event: string, payload: (Object|null), config: Object}>}
     */
    var pending = [];

    /**
     * @return {boolean}
     */
    function isSiteScriptActive() {
        return typeof window.eS === 'function';
    }

    /**
     * @param {string} event
     * @param {Object|null} payload null for a bare event
     * @param {Object} config
     * @return {void}
     */
    function emit(event, payload, config) {
        if (payload === null) {
            window.eS('sendEvent', event);
        } else {
            window.eS('sendEvent', event, payload);
        }
    }

    /**
     * @return {void}
     */
    function flush() {
        if (!isSiteScriptActive() || pending.length === 0) {
            return;
        }
        var queued = pending;
        pending = [];
        debugLog('sending ' + queued.length + ' queued event(s)');
        queued.forEach(function (item) {
            try {
                tracking.emit(item.event, item.payload, item.config);
            } catch (e) {
                debugLog('sendEvent threw', item.event, e);
            }
        });
    }

    /**
     * @param {string} event
     * @param {Object|null} payload null for a bare event
     * @param {Object} config
     * @return {void}
     */
    function deliver(event, payload, config) {
        if (!isSiteScriptActive()) {
            debugLog('queued sendEvent until the Yespo script is active', event);
            pending.push({ event: event, payload: payload, config: config || {} });
            return;
        }
        flush();
        tracking.emit(event, payload, config || {});
    }

    $(document).on('yespo:vendor-script-activated', flush);
    removeLegacyContactIdCookie();

    /**
     * @param {{event: string, siteId: (string|undefined), data: (Object|undefined)}} config
     * @param {Object} identity
     * @return {void}
     */
    function send(config, identity) {
        if (!config.event) {
            return;
        }
        var payload = buildPayload(config, identity);
        debugLog('sendEvent', config.event, payload);
        try {
            tracking.deliver(config.event, payload, config);
        } catch (e) {
            debugLog('sendEvent threw', config.event, e);
        }
    }

    var identityPromise = null;

    /**
     * @return {jQuery.Promise}
     */
    function getIdentityPromise() {
        if (identityPromise) {
            return identityPromise;
        }

        var deferred = $.Deferred();
        var section  = customerData.get(SECTION);

        identityPromise = deferred.promise();

        if (!isPending(section())) {
            deferred.resolve(getIdentity(section()));
            return identityPromise;
        }

        var subscription = section.subscribe(function (data) {
            if (deferred.state() === 'pending' && !isPending(data)) {
                subscription.dispose();
                deferred.resolve(getIdentity(data));
            }
        });

        var finish = function () {
            if (deferred.state() === 'pending') {
                subscription.dispose();
                deferred.resolve(getIdentity(section()));
            }
        };

        $.when(customerData.reload([SECTION], false)).always(finish);

        return identityPromise;
    }

    /**
     * @param {Array<{productKey: string, attributes: Object<string, string>}>} variants
     * @param {Object<string, string>} chosen attribute ID => option ID
     * @return {Object|null}
     */
    function findVariant(variants, chosen) {
        for (var variant of variants) {
            var attributes = variant.attributes || {};
            var keys       = Object.keys(attributes);
            var matches    = keys.length > 0 && keys.every(function (attributeId) {
                return chosen[attributeId] === attributes[attributeId];
            });
            if (matches) {
                return variant;
            }
        }
        return null;
    }

    /**
     * @param {jQuery} form
     * @return {Object<string, string>} attribute ID => option ID of the options picked so far
     */
    function readChosen(form) {
        var chosen = {};
        form.find('[name^="super_attribute["]').each(function () {
            var match = /^super_attribute\[(\d+)\]$/.exec(this.name);
            if (match && this.value) {
                chosen[match[1]] = String(this.value);
            }
        });
        return chosen;
    }

    /**
     * @param {{data: Object}} config
     * @return {Object|null} variant already chosen on page load (edit from cart, preselected options)
     */
    function watchVariants(config) {
        var variants = config.data.variants || [];
        var lastKey  = config.data.productKey;

        if (variants.length === 0 || !config.data.parentId) {
            return null;
        }

        var forms = $('form').filter(function () {
            return String($(this).find('input[name="product"]').val()) === String(config.data.parentId);
        });

        forms.on('change', '[name^="super_attribute["]', function () {
            var variant = findVariant(variants, readChosen($(this).closest('form')));
            if (!variant || variant.productKey === lastKey) {
                return;
            }
            lastKey = variant.productKey;

            var variantEvent = { event: 'ProductPage', siteId: config.siteId, data: variant };

            if (config.guest === true) {
                send(variantEvent, getIdentity(null));
                return;
            }

            getIdentityPromise().done(function (identity) {
                send(variantEvent, identity);
            });
        });

        var preselected = forms.length > 0 ? findVariant(variants, readChosen(forms.first())) : null;
        if (preselected) {
            lastKey = preselected.productKey;
        }

        return preselected;
    }

    /**
     * @param {{event: (string|undefined), data: (Object|undefined), guest: (boolean|undefined), debugEnabled: (boolean|undefined)}} config
     * @return {void}
     */
    function tracking(config) {
        if (config.debugEnabled === true) {
            debugEnabled = true;
        }
        if (!config.event) {
            return;
        }

        if (BARE_EVENTS.has(config.event)) {
            send(config, {});
            return;
        }

        if (config.event === 'ProductPage' && config.data) {
            var preselected = watchVariants(config);
            if (preselected) {
                config = $.extend({}, config, { data: preselected });
            }
        }

        if (config.guest === true) {
            send(config, getIdentity(null));
            return;
        }

        getIdentityPromise().done(function (identity) {
            send(config, identity);
        });
    }

    tracking.deliver = deliver;
    tracking.emit    = emit;

    return tracking;
});
