/**
 * Copyright © Yespo CDP. All rights reserved.
 */
define([
    'jquery',
    'Yespo_Cdp/js/tracking',
    'Yespo_Cdp/js/phone'
], function ($, tracking, phoneNormalizer) {
    'use strict';

    var DEBOUNCE_MS = 1000;
    var EMAIL_RE    = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/;

    var FORMS = [
        {
            selector: '#form-validate, form.form-create-account',
            email: 'input[name="email"]',
            firstname: 'input[name="firstname"]',
            lastname: 'input[name="lastname"]',
            phone: 'input[name="telephone"]'
        },
        {
            selector: '#login-form, form.form-login',
            email: 'input[name="login[username]"]'
        }
    ];

    var timer    = null;
    var lastSent = '';

    /**
     * @param {jQuery} $form
     * @param {Object} form
     * @param {string} key
     * @return {string}
     */
    function value($form, form, key) {
        return form[key] ? $.trim(String($form.find(form[key]).first().val() || '')) : '';
    }

    /**
     * @param {jQuery} $form
     * @param {Object} form
     * @param {{syncPhone: boolean, callingCode: string}} settings
     * @return {Object<string, string>}
     */
    function collect($form, form, settings) {
        var data  = {};
        var email = value($form, form, 'email');
        var name  = [value($form, form, 'firstname'), value($form, form, 'lastname')]
            .filter(Boolean).join(' ');
        var phone = settings.syncPhone ? value($form, form, 'phone') : '';

        if (EMAIL_RE.test(email)) {
            data.user_email = email;
        }
        if (name) {
            data.user_name = name;
        }
        if (phone) {
            data.user_phone = phoneNormalizer(phone, settings.callingCode);
        }

        return data;
    }

    /**
     * @param {jQuery} $form
     * @param {Object} form
     * @param {Object} settings
     * @return {void}
     */
    function push($form, form, settings) {
        clearTimeout(timer);
        timer = setTimeout(function () {
            var data = collect($form, form, settings);
            var key  = JSON.stringify(data);
            if (!data.user_email || key === lastSent) {
                return;
            }
            lastSent = key;
            tracking.deliver('CustomerData', { CustomerData: data }, settings);
        }, DEBOUNCE_MS);
    }

    /**
     * @param {{siteId: string, syncPhone: boolean, callingCode: string}} settings
     * @return {void}
     */
    return function (settings) {
        FORMS.forEach(function (form) {
            var $form = $(form.selector).first();
            if (!$form.length) {
                return;
            }
            var fields = [form.email, form.firstname, form.lastname, form.phone].filter(Boolean).join(', ');
            $form.on('input change', fields, function () {
                push($form, form, settings);
            });
            push($form, form, settings);
        });
    };
});
