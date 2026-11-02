/**
 * Copyright © Yespo CDP. All rights reserved.
 */
define([
    'uiRegistry',
    'Magento_Checkout/js/model/quote',
    'Magento_Checkout/js/checkout-data',
    'Magento_Customer/js/model/customer',
    'Yespo_Cdp/js/tracking',
    'Yespo_Cdp/js/phone'
], function (registry, quote, checkoutData, customer, tracking, phoneNormalizer) {
    'use strict';

    var DEBOUNCE_MS = 1000;
    var settings    = null;
    var lastSent    = '';
    var timer       = null;
    var provider    = null;

    /**
     * Where a guest's name and phone may be, most current first. quote.shippingAddress() is
     * filled before the guest types, without a name.
     *
     * @return {Array<Object>}
     */
    function addressSources() {
        return [
            provider ? provider.get('shippingAddress') : null,
            quote.shippingAddress(),
            quote.billingAddress(),
            checkoutData.getShippingAddressFromData(),
            checkoutData.getBillingAddressFromData()
        ].filter(Boolean);
    }

    /**
     * The first non-empty value the extractor yields, walking the sources most current first.
     *
     * @param {Array<Object>} sources
     * @param {function(Object): string} extract
     * @return {string}
     */
    function firstValue(sources, extract) {
        for (var source of sources) {
            var value = extract(source);
            if (value) {
                return value;
            }
        }
        return '';
    }

    /**
     * Every CustomerData field Yespo's eS.JS docs show that checkout knows for a guest: email, name,
     * phone, city (user_card_id and custom user_tags_* have no Magento source).
     *
     * @return {Object<string, string>}
     */
    function collect() {
        var data    = {};
        var sources = addressSources();

        var fields = {
            user_name: firstValue(sources, function (source) {
                return [source.firstname, source.lastname].filter(Boolean).join(' ').trim();
            }),
            user_city: firstValue(sources, function (source) {
                return source.city ? String(source.city) : '';
            }),
            user_phone: settings.syncPhone ? firstValue(sources, function (source) {
                return source.telephone ? phoneNormalizer(source.telephone, settings.callingCode) : '';
            }) : ''
        };

        if (quote.guestEmail) {
            data.user_email = String(quote.guestEmail);
        }
        Object.keys(fields).forEach(function (key) {
            if (fields[key]) {
                data[key] = fields[key];
            }
        });

        return data;
    }

    /**
     * Sends CustomerData once the guest has a valid email, and again whenever their details change
     * (debounced, so typing a phone doesn't fire an event per keystroke).
     *
     * @return {void}
     */
    function push() {
        if (!settings || customer.isLoggedIn()) {
            return;
        }

        clearTimeout(timer);
        timer = setTimeout(function () {
            var data = collect();
            var key  = JSON.stringify(data);
            if (!data.user_email || key === lastSent) {
                return;
            }
            lastSent = key;
            tracking.deliver('CustomerData', { CustomerData: data }, settings);
        }, DEBOUNCE_MS);
    }

    /**
     * @param {{siteId: string, syncPhone: boolean, callingCode: string}} config
     * @return {void}
     */
    function init(config) {
        settings = config;
        quote.shippingAddress.subscribe(push);
        quote.billingAddress.subscribe(push);
        registry.async('checkoutProvider')(function (checkoutProvider) {
            provider = checkoutProvider;
            provider.on('shippingAddress', push);
            push();
        });
        push();
    }

    init.push = push;

    return init;
});
