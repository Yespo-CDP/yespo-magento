/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */
define([
    'jquery',
    'mage/translate'
], function ($, $t) {
    'use strict';

    var TEXT_LOADING = $t('Refreshing…');
    var TEXT_ERROR    = $t('Could not refresh options.');
    var TEXT_RESULT   = $t('Loaded %1 groups, %2 custom fields. Reload the page to see them in the list.');

    /**
     * @param {Object} config
     * @param {Element} element
     * @return {void}
     */
    return function (config, element) {
        var $el     = $(element);
        var url     = $el.data('refresh-url');
        var formKey = window.FORM_KEY;
        var $btn    = $el.find('#yespo-refresh-options-btn');
        var $status = $el.find('#yespo-refresh-options-status');

        /**
         * @return {void}
         */
        function showError() {
            $btn.prop('disabled', false);
            $status.addClass('yespo-refresh-options__status--error').text(TEXT_ERROR);
        }

        $btn.on('click', function () {
            $btn.prop('disabled', true);
            $status.removeClass('yespo-refresh-options__status--error').text(TEXT_LOADING);

            Promise.resolve(
                $.ajax({ url: url, type: 'POST', dataType: 'json', data: { form_key: formKey } })
            ).then(function (res) {
                $btn.prop('disabled', false);
                if (!res || !res.success) {
                    showError();
                    return;
                }
                $status.removeClass('yespo-refresh-options__status--error').text(
                    TEXT_RESULT.replace('%1', res.groupsCount).replace('%2', res.fieldsCount)
                );
            }, showError);
        });
    };
});
