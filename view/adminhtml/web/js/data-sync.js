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

    var STATE_DEFAULT = 'default';
    var STATE_LOADING = 'loading';
    var STATE_SUCCESS = 'success';
    var STATE_ERROR   = 'error';
    var ERROR_INVALID_KEY = 'invalid_key';

    var TEXT_ERROR_BATCH = $t(
        'Unable to load contacts and orders. Try again. If the problem persists, contact support.'
    );
    var TEXT_ERROR_ORDERS = $t(
        'Unable to load orders. Try again. If the problem persists, contact support.'
    );
    var TEXT_ERROR_INVALID_KEY = $t(
        'Invalid API key. Disable integration and try again using a valid API key with Full access permissions. The configuration will restart, but any data already transferred will not be lost.'
    );
    var TEXT_SUCCESS = $t('Data is successfully synchronized.');
    var TEXT_DISABLE_CONFIRM_IN_PROGRESS = $t(
        'Disable data synchronization? Ongoing data synchronization will stop immediately. The current export will be paused after the active batch finishes. When you enable synchronization again, only new and updated data will be transferred. Data already transferred to Yespo will not be deleted.'
    );
    var TEXT_DISABLE_CONFIRM_COMPLETED = $t(
        'Disable data synchronization? Ongoing synchronization will stop. Changes made while synchronization is disabled will not be sent to Yespo. When you enable synchronization again, a new full export of contacts and orders will occur. Data already transferred to Yespo will not be deleted.'
    );

    /**
     * @param {Object} config
     * @param {Element} element
     * @return {void}
     */
    return function (config, element) {
        var $el       = $(element);
        var urls      = {
            enable:  $el.data('enable-url'),
            disable: $el.data('disable-url'),
            status:  $el.data('status-url'),
            retry:   $el.data('retry-url')
        };
        var formKey     = window.FORM_KEY;
        var pollTimer   = null;
        var pollWanted  = false;
        var lastSnapshot = {};

        var $icon            = $el.find('#data-sync-icon');
        var $flag            = $el.find('#data-sync-flag');
        var $error           = $el.find('#data-sync-error');
        var $success         = $el.find('#data-sync-success');
        var $contactSupport  = $el.find('#data-sync-contact-support');
        var $retryBtn        = $el.find('#data-sync-retry-btn');
        var $toggleBtn       = $el.find('#data-sync-toggle-btn');
        var $statsTable      = $el.find('#data-sync-stats');
        var $contactsRowIcon = $el.find('#contacts-row-icon');
        var $ordersRowIcon   = $el.find('#orders-row-icon');

        /**
         * @param {string} url
         * @return {Promise<(Object|null)>}
         */
        function post(url) {
            return Promise.resolve(
                $.ajax({ url: url, type: 'POST', dataType: 'json', data: { form_key: formKey } })
            ).then(function (res) {
                return res && typeof res === 'object' ? res : null;
            }, function () {
                return null;
            });
        }

        /**
         * @param {jQuery} $iconEl
         * @param {string} state
         * @return {void}
         */
        function renderIcon($iconEl, state) {
            $iconEl.removeClass(
                'yespo-row__icon--success yespo-row__icon--error yespo-row__icon--loading yespo-hidden'
            );
            switch (state) {
                case STATE_SUCCESS:
                    $iconEl.addClass('yespo-row__icon--success').html('&#10003;');
                    break;
                case STATE_ERROR:
                    $iconEl.addClass('yespo-row__icon--error').html('!');
                    break;
                case STATE_LOADING:
                    $iconEl.addClass('yespo-row__icon--loading').html('');
                    break;
                default:
                    $iconEl.addClass('yespo-hidden').html('');
            }
        }

        /**
         * @param {Object} snapshot
         * @return {void}
         */
        function render(snapshot) {
            lastSnapshot = snapshot;
            $el.data(
                'import-complete',
                snapshot.importComplete === true && snapshot.ordersImportComplete === true
            );

            $flag
                .removeClass('yespo-flag--enabled yespo-flag--disabled')
                .addClass(snapshot.dataSyncEnabled ? 'yespo-flag--enabled' : 'yespo-flag--disabled')
                .text(snapshot.dataSyncEnabled ? $t('Enabled') : $t('Disabled'));

            $toggleBtn.text(snapshot.dataSyncEnabled ? $t('Disable') : $t('Enable'));
            $toggleBtn.prop('disabled', false);

            if (!snapshot.dataSyncEnabled) {
                renderIcon($icon, STATE_DEFAULT);
                $error.addClass('yespo-hidden').text('');
                $success.addClass('yespo-hidden').text('');
                $contactSupport.addClass('yespo-hidden');
                $retryBtn.addClass('yespo-hidden');
            } else {
                renderIcon($icon, snapshot.sectionState);
                if (snapshot.sectionState === STATE_ERROR) {
                    var isInvalidKey = snapshot.errorType === ERROR_INVALID_KEY || snapshot.ordersErrorType === ERROR_INVALID_KEY;
                    var errorText = TEXT_ERROR_BATCH;
                    if (isInvalidKey) {
                        errorText = TEXT_ERROR_INVALID_KEY;
                    } else if (snapshot.ordersRowState === STATE_ERROR) {
                        errorText = TEXT_ERROR_ORDERS;
                    }
                    $error.text(errorText).removeClass('yespo-hidden');
                    $success.addClass('yespo-hidden').text('');
                    $contactSupport.removeClass('yespo-hidden');
                    $retryBtn.toggleClass('yespo-hidden', isInvalidKey);
                } else if (snapshot.sectionState === STATE_SUCCESS) {
                    $error.addClass('yespo-hidden').text('');
                    $success.text(TEXT_SUCCESS).removeClass('yespo-hidden');
                    $contactSupport.addClass('yespo-hidden');
                    $retryBtn.addClass('yespo-hidden');
                } else {
                    $error.addClass('yespo-hidden').text('');
                    $success.addClass('yespo-hidden').text('');
                    $contactSupport.addClass('yespo-hidden');
                    $retryBtn.addClass('yespo-hidden');
                }
            }

            $statsTable.toggleClass('yespo-hidden', !snapshot.dataSyncEnabled);
            renderIcon($contactsRowIcon, snapshot.contactsRowState);
            $el.find('#contacts-total').text(snapshot.total);
            $el.find('#contacts-synchronized').text(snapshot.synchronized);
            $el.find('#contacts-success').text(snapshot.successCount);
            $el.find('#contacts-failed').text(snapshot.failed);

            renderIcon($ordersRowIcon, snapshot.ordersRowState);
            $el.find('#orders-total').text(snapshot.ordersTotal);
            $el.find('#orders-synchronized').text(snapshot.ordersSynchronized);
            $el.find('#orders-success').text(snapshot.ordersSuccessCount);
            $el.find('#orders-failed').text(snapshot.ordersFailed);
        }

        /**
         * @return {void}
         */
        function clearPollTimer() {
            if (pollTimer !== null) {
                clearInterval(pollTimer);
                pollTimer = null;
            }
        }

        /**
         * @return {void}
         */
        function stopPolling() {
            pollWanted = false;
            clearPollTimer();
        }

        /**
         * @return {void}
         */
        function schedulePolling() {
            clearPollTimer();
            if (pollWanted && !document.hidden) {
                pollTimer = setInterval(poll, 3000);
            }
        }

        /**
         * @return {void}
         */
        function poll() {
            post(urls.status).then(function (snapshot) {
                if (snapshot === null) {
                    return;
                }
                render(snapshot);
                if (snapshot.sectionState !== STATE_LOADING) {
                    stopPolling();
                }
            });
        }

        /**
         * @return {void}
         */
        function startPolling() {
            pollWanted = true;
            schedulePolling();
        }

        $(document).on('visibilitychange', function () {
            if (!pollWanted) {
                return;
            }
            if (!document.hidden) {
                poll();
            }
            schedulePolling();
        });

        $toggleBtn.on('click', function () {
            var currentlyEnabled = $flag.hasClass('yespo-flag--enabled');

            if (currentlyEnabled) {
                var importComplete = $el.data('import-complete') === true;
                var confirmText = importComplete ? TEXT_DISABLE_CONFIRM_COMPLETED : TEXT_DISABLE_CONFIRM_IN_PROGRESS;

                confirmModal({
                    title: $t('Disable data synchronization'),
                    content: confirmText,
                    buttons: [
                        {
                            text: $t('Cancel'),
                            class: 'action-secondary action-dismiss',
                            click: function (event) {
                                this.closeModal(event);
                            }
                        },
                        {
                            text: $t('Disable'),
                            class: 'action-primary action-accept',
                            click: function (event) {
                                this.closeModal(event, true);
                            }
                        }
                    ],
                    actions: {
                        confirm: function () {
                            $toggleBtn.prop('disabled', true);
                            post(urls.disable).then(function (snapshot) {
                                if (snapshot === null) {
                                    render(lastSnapshot);
                                    return;
                                }
                                stopPolling();
                                render(snapshot);
                            });
                        }
                    }
                });
                return;
            }

            $toggleBtn.prop('disabled', true);
            post(urls.enable).then(function (snapshot) {
                if (snapshot === null) {
                    $toggleBtn.prop('disabled', false);
                    $error.text(TEXT_ERROR_BATCH).removeClass('yespo-hidden');
                    return;
                }
                if (!snapshot.success) {
                    $toggleBtn.prop('disabled', false);
                    // failure after the switch: the response carries the saved error state
                    if (snapshot.sectionState !== undefined) {
                        render(snapshot);
                    }
                    $error.text(snapshot.error || TEXT_ERROR_BATCH).removeClass('yespo-hidden');
                    return;
                }
                render(snapshot);
                $toggleBtn.prop('disabled', false);
                if (snapshot.sectionState === STATE_LOADING) {
                    startPolling();
                }
            });
        });

        $retryBtn.on('click', function () {
            renderIcon($icon, STATE_LOADING);
            $error.addClass('yespo-hidden').text('');
            $success.addClass('yespo-hidden').text('');
            $contactSupport.addClass('yespo-hidden');
            $retryBtn.addClass('yespo-hidden');

            post(urls.retry).then(function (snapshot) {
                if (snapshot === null) {
                    render(lastSnapshot);
                    return;
                }
                if (!snapshot.success) {
                    // failed retry: shows the error icon and "Try again" again
                    if (snapshot.sectionState !== undefined) {
                        render(snapshot);
                    }
                    $error.text(
                        snapshot.error
                        || (snapshot.ordersRowState === STATE_ERROR ? TEXT_ERROR_ORDERS : TEXT_ERROR_BATCH)
                    ).removeClass('yespo-hidden');
                    return;
                }
                render(snapshot);
                startPolling();
            });
        });

        var initial = $el.data('initial') || {};
        render(initial);
        if (initial.sectionState === STATE_LOADING) {
            startPolling();
        }
    };
});
