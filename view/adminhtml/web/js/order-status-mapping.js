/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */
define([
    'jquery',
    'mage/translate'
], function ($, $t) {
    'use strict';

    return function (config, element) {
        var saved = config.saved || {};
        var $grid = $(element);
        var FIELD = '[name$="[yespo_status]"]';
        var $messages = $('<div class="messages yespo-status-mapping-messages" aria-live="polite"></div>');
        var saving = false;

        /**
         * @return {Object} Magento status => selected Yespo status
         */
        function getSelection() {
            var selection = {};

            $grid.find(FIELD).each(function () {
                var match = this.name.match(/\[([^\[\]]+)\]\[yespo_status\]$/);

                if (match !== null) {
                    selection[match[1]] = this.value;
                }
            });

            return selection;
        }

        /**
         * @param {boolean} enabled
         * @return {void}
         */
        function toggleSave(enabled) {
            $('#save')
                .prop('disabled', !enabled)
                .toggleClass('disabled', !enabled)
                .removeClass(enabled ? 'ui-state-disabled ui-button-disabled' : '');
        }

        /**
         * @return {boolean}
         */
        function isChanged() {
            return $.map(getSelection(), function (value, code) {
                return value !== (saved[code] || '') ? code : null;
            }).length > 0;
        }

        /**
         * @param {string} type success or error
         * @param {jQuery} $content
         * @return {void}
         */
        function showMessage(type, $content) {
            var $message = $('<div class="message message-' + type + ' ' + type + ' yespo-status-mapping-message"></div>'),
                $close = $('<button type="button" class="yespo-status-mapping-message__close">&times;</button>')
                    .attr('aria-label', $t('Close'));

            $close.on('click', function () {
                $message.remove();
            });
            $messages.empty().append($message.append($('<div></div>').append($content), $close));
        }

        /**
         * @return {void}
         */
        function showFailure() {
            var $retry = $('<button type="button" class="action-secondary yespo-status-mapping-message__retry"></button>')
                .text($t('Try again'))
                .on('click', save);

            showMessage('error', $('<span></span>').append(
                $('<strong></strong>').text($t('Failed to save order status mapping')),
                $('<p></p>').text($t('Please try again')),
                $retry
            ));
        }

        /**
         * @param {Object} mapping
         * @param {boolean} locked
         * @return {void}
         */
        function applySaved(mapping, locked) {
            $grid.find(FIELD).each(function () {
                var match = this.name.match(/\[([^\[\]]+)\]\[yespo_status\]$/),
                    value;

                if (match === null) {
                    return;
                }
                value = mapping[match[1]] || '';
                saved[match[1]] = value;
                this.value = value;
                $(this).closest('td').find('.yespo-status-arrow')
                    .toggleClass('yespo-status-arrow--hidden', !value);

                if (locked && value && this.tagName === 'SELECT') {
                    this.disabled = true;
                }
            });
        }

        /**
         * @return {void}
         */
        function save() {
            if (saving) {
                return;
            }
            saving = true;
            $messages.empty();
            toggleSave(false);

            $.ajax({
                url: config.saveUrl,
                type: 'POST',
                dataType: 'json',
                showLoader: true,
                data: {
                    'form_key': window.FORM_KEY,
                    mapping: getSelection()
                }
            }).done(function (response) {
                if (!response || !response.success) {
                    showFailure();

                    return;
                }
                applySaved(response.mapping || {}, Boolean(response.locked));
                showMessage('success', $('<span></span>').text($t('Mappings updated')));
            }).fail(showFailure).always(function () {
                saving = false;
                toggleSave(isChanged());
            });
        }

        $grid.on('change', 'select' + FIELD, function () {
            $(this).closest('td').find('.yespo-status-arrow')
                .toggleClass('yespo-status-arrow--hidden', !this.value);
            toggleSave(isChanged());
        });

        document.addEventListener('click', function (event) {
            if ($(event.target).closest('#save').length) {
                event.preventDefault();
                event.stopImmediatePropagation();
                save();
            }
        }, true);

        $('#config-edit-form').before($messages);
        $('#save').attr('title', $t('Save')).find('span').text($t('Save'));
        toggleSave(false);
    };
});
