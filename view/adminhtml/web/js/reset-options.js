/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */
define([
    'jquery',
    'mage/translate',
    'Magento_Ui/js/modal/confirm'
], function ($, $t, confirmModal) {
    'use strict';

    var TEXT_TITLE   = $t('Reset to Defaults');
    var TEXT_CONFIRM = $t('Reset all System Settings to their default values? Saved custom values will be lost.');
    var TEXT_LOADING = $t('Resetting…');
    var TEXT_ERROR   = $t('Could not reset System Settings.');

    /**
     * @param {Object} config
     * @param {Element} element
     * @return {void}
     */
    return function (config, element) {
        var $el     = $(element);
        var url     = $el.data('reset-url');
        var $btn    = $el.find('#yespo-reset-options-btn');
        var $status = $el.find('#yespo-reset-options-status');

        /**
         * @param {String} message
         * @return {void}
         */
        function showError(message) {
            $btn.prop('disabled', false);
            $status.addClass('yespo-reset-options__status--error').text(message || TEXT_ERROR);
        }

        /**
         * @return {void}
         */
        function reset() {
            $btn.prop('disabled', true);
            $status.removeClass('yespo-reset-options__status--error').text(TEXT_LOADING);

            Promise.resolve(
                $.ajax({ url: url, type: 'POST', dataType: 'json', data: { form_key: window.FORM_KEY } })
            ).then(function (res) {
                if (!res || !res.success) {
                    showError(res && res.error);
                    return;
                }
                window.location.reload();
            }, function () {
                showError();
            });
        }

        $btn.on('click', function () {
            confirmModal({
                title: TEXT_TITLE,
                content: TEXT_CONFIRM,
                actions: {
                    confirm: reset
                }
            });
        });
    };
});
