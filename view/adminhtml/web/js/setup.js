/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */
define([
    'jquery',
    'mage/translate',
    'Yespo_Cdp/js/runner',
    'Magento_Ui/js/modal/confirm',
    'Magento_Ui/js/modal/alert'
], function ($, $t, createRunner, confirmModal, alertModal) {
    'use strict';

    return function (config, element) {
        var $el = $(element);

        $('#save').hide();

        var urls = {
            apiKey:     $el.data('save-url'),
            domain:     $el.data('domain-url'),
            webpush:    $el.data('webpush-url'),
            disconnect: $el.data('disconnect-url')
        };
        var formKey = window.FORM_KEY;
        var RETRY   = { max: 5, delayMs: 3000 };

        var $connectBtn = $el.find('#esputnik-connect-btn');
        var apiKeyDone   = false;
        var domainDone   = false;
        var webpushDone  = false;
        var sentApiKey   = null;
        var invalidKeyMessage = null;
        var disconnecting     = false;

        /**
         * @return {string}
         */
        function apiKey() {
            return $el.find('#esputnik-api-key').val().trim();
        }

        /**
         * @return {string}
         */
        function websiteId() {
            return $el.find('#esputnik-website-id').val().trim();
        }

        /**
         * @return {boolean}
         */
        function isWebsiteRequired() {
            return $el.find('#esputnik-website-id').is('select');
        }

        /**
         * @param {string} id
         * @param {string} state loading|done|error|skipped|invalid-key
         * @param {(string|jQuery|undefined)} msg
         * @return {void}
         */
        function setState(id, state, msg) {
            var $step = $el.find('#' + id);
            $step.attr('data-state', state);

            var $icon = $step.find('.step-indicator');
            $icon.removeClass('yespo-row__icon--loading yespo-row__icon--success yespo-row__icon--error');
            if (state === 'loading') {
                $icon.addClass('yespo-row__icon--loading').text('');
            } else if (state === 'done') {
                $icon.addClass('yespo-row__icon--success').text('✓');
            } else if (state === 'error' || state === 'skipped' || state === 'invalid-key') {
                $icon.addClass('yespo-row__icon--error').text('!');
            } else {
                $icon.text('');
            }

            var $msg = $step.find('.step-error, .step-success');
            if ((state === 'error' || state === 'skipped' || state === 'loading' || state === 'invalid-key' || state === 'done') && msg) {
                $msg.empty();
                if (msg.jquery) {
                    $msg.append(msg);
                } else {
                    $msg.text(msg);
                }

                $msg.removeClass('step-error step-success yespo-hidden')
                    .addClass(state === 'done' ? 'step-success' : 'step-error');
            } else {
                $msg.addClass('yespo-hidden');
            }

            var showRetryAndSupport = state === 'error' || state === 'skipped';
            $step.find('.step-contact-support').toggle(showRetryAndSupport);
            $step.find('.step-retry').toggle(showRetryAndSupport);
        }

        /**
         * @param {string} url
         * @param {Object} data
         * @return {Promise<{ok: boolean, message: (string|undefined), retryable: (boolean|undefined), invalidKey: boolean, response: (Object|undefined)}>}
         */
        function post(url, data) {
            return Promise.resolve(
                $.ajax({ url: url, type: 'POST', dataType: 'json', data: $.extend({ form_key: formKey }, data) })
            ).then(function (res) {
                if (res && res.success) {
                    return { ok: true, response: res };
                }
                return {
                    ok:         false,
                    message:    (res && res.error) ? res.error : 'api',
                    retryable:  (res && res.retryable === false) ? false : undefined,
                    invalidKey: !!(res && res.invalidKey)
                };
            }, function () {
                return { ok: false, message: 'network', invalidKey: false };
            });
        }

        /**
         * @return {void}
         */
        function showCacheFlushNotice() {
            $el.find('#esputnik-cache-flush-notice').removeClass('yespo-hidden');
        }

        var $formError = $el.find('#esputnik-form-error');

        /**
         * @param {string} msg
         * @return {void}
         */
        function showFormError(msg) {
            $formError.removeClass('is-busy yespo-hidden').text(msg);
        }

        /**
         * @param {string} msg
         * @return {void}
         */
        function showFormBusy(msg) {
            $formError.addClass('is-busy').removeClass('yespo-hidden').text(msg);
        }

        /**
         * @return {void}
         */
        function clearFormError() {
            $formError.addClass('yespo-hidden').removeClass('is-busy').empty();
        }

        /**
         * @param {string} id
         * @param {string} state
         * @param {(string|jQuery|undefined)} msg
         * @return {void}
         */
        function apiKeySetState(id, state, msg) {
            if (state === 'error' || state === 'invalid-key' || state === 'skipped') {
                showFormError((msg && msg.jquery) ? msg.text() : (msg || $t('API key validation failed.')));
                $connectBtn.prop('disabled', false);
                return;
            }
            if (state === 'loading') {
                showFormBusy($t('Validating your API key…'));
            } else {
                clearFormError();
            }
            setState(id, state, msg);
        }

        function wait(ms) {
            return new Promise(function (resolve) {
                setTimeout(resolve, ms);
            });
        }

        function attempt(url, body, useServerError, fallback, successMessage) {
            return function () {
                // Disable integration in progress
                if (disconnecting) {
                    return Promise.resolve({ ok: false, message: '', retryable: false });
                }
                if (invalidKeyMessage !== null) {
                    return Promise.resolve({ ok: false, message: invalidKeyMessage, retryable: false, state: 'invalid-key' });
                }
                return post(url, body()).then(function (r) {
                    if (r.ok) {
                        return { ok: true, message: successMessage ? successMessage(r.response) : undefined };
                    }
                    if (r.invalidKey) {
                        invalidKeyMessage = r.message;
                        return { ok: false, message: r.message, retryable: false, state: 'invalid-key' };
                    }
                    var detail = (useServerError && r.message && r.message !== 'network' && r.message !== 'api')
                        ? r.message
                        : fallback;
                    return { ok: false, message: detail, retryable: r.retryable };
                });
            };
        }

        var runnerCfg = {
            maxRetries:   RETRY.max,
            retryDelayMs: RETRY.delayMs,
            setState:     setState,
            wait:         wait
        };

        var apiKeyRunner = createRunner($.extend({}, runnerCfg, {
            setState: apiKeySetState,
            steps: [{
                id: 'step-api-key',
                attempt: attempt(
                    urls.apiKey,
                    function () { return { api_key: apiKey(), website_id: websiteId() }; },
                    true,
                    $t('API key validation failed.'),
                    function (response) {
                        var orgName = (response && response.orgName) || '';
                        var parts = $t('Connection successfully established %1').split('%1');
                        var $msg = $('<span></span>')
                            .append(document.createTextNode(parts[0] || ''))
                            .append($('<strong></strong>').addClass('yespo-account-name').text(orgName))
                            .append(document.createTextNode(parts[1] || ''));
                        var websiteName = isWebsiteRequired()
                            ? $el.find('#esputnik-website-id option:selected').text()
                            : '';
                        if (websiteName) {
                            $msg.append(document.createTextNode(' - ' + $t('Store: %1').replace('%1', websiteName)));
                        }
                        return $msg;
                    }
                )
            }]
        }));

        var onboardDomainRunner = createRunner($.extend({}, runnerCfg, {
            steps: [{
                id: 'step-domain',
                attempt: attempt(urls.domain, function () { return {}; },
                    false, $t('Unable to install the site script. Please contact support'),
                    function () { return $t('Web tracking is successfully configured.'); })
            }]
        }));

        var onboardWebpushRunner = createRunner($.extend({}, runnerCfg, {
            steps: [{
                id: 'step-webpush',
                attempt: attempt(urls.webpush, function () { return {}; },
                    false, $t('Unable to install the Web push script. Please contact support'),
                    function () {
                        return $t('Web Push is successfully configured. Manage notifications in your Yespo account.');
                    }),
                optional: true
            }]
        }));

        /**
         * @return {void}
         */
        function start() {
            $connectBtn.prop('disabled', true);

            var apiKeyStep = apiKeyDone ? Promise.resolve({ completed: true }) : apiKeyRunner.runFrom(0);

            apiKeyStep.then(function (apiKeyOutcome) {
                apiKeyDone = apiKeyOutcome.completed;
                if (!apiKeyDone) {
                    $connectBtn.prop('disabled', false);
                    return;
                }

                clearFormError();
                $('#yespo-hidden-tabs').remove();
                $el.attr('data-connected', '1');
                $el.find('#esputnik-disconnect-btn').removeClass('yespo-hidden');
                $el.find('.esputnik-setup-form__row').hide();
                $el.find('#esputnik-setup-help').hide();
                $('#yespo-data-sync').removeClass('yespo-hidden');

                $el.find('#esputnik-steps').show();
                $el.find('#step-domain, #step-webpush').removeClass('yespo-hidden');

                var domainStep  = domainDone ? Promise.resolve({ completed: true }) : onboardDomainRunner.runFrom(0);
                var webpushStep = webpushDone ? Promise.resolve({ completed: true }) : onboardWebpushRunner.runFrom(0);

                Promise.all([domainStep, webpushStep]).then(function (results) {
                    domainDone  = results[0].completed;
                    webpushDone = true;

                    if (invalidKeyMessage !== null) {
                        setState('step-api-key', 'invalid-key', invalidKeyMessage);
                        return;
                    }

                    if (domainDone || $el.find('#step-webpush').attr('data-state') === 'done') {
                        showCacheFlushNotice();
                    }
                    if (!domainDone) {
                        $connectBtn.prop('disabled', false).text($t('Try again'));
                    }
                });
            });
        }

        var $retryDomainBtn = $el.find('#esputnik-retry-domain-btn');
        $retryDomainBtn.on('click', function () {
            $retryDomainBtn.prop('disabled', true);
            onboardDomainRunner.runFrom(0).then(function (outcome) {
                domainDone = outcome.completed;
                if (invalidKeyMessage !== null) {
                    setState('step-api-key', 'invalid-key', invalidKeyMessage);
                    return;
                }
                if (domainDone) {
                    showCacheFlushNotice();
                } else {
                    $retryDomainBtn.prop('disabled', false);
                }
            });
        });

        var $retryWebpushBtn = $el.find('#esputnik-retry-webpush-btn');
        $retryWebpushBtn.on('click', function () {
            $retryWebpushBtn.prop('disabled', true);
            onboardWebpushRunner.runFrom(0).then(function () {
                webpushDone = true;
                if (invalidKeyMessage !== null) {
                    setState('step-api-key', 'invalid-key', invalidKeyMessage);
                    return;
                }
                if ($el.find('#step-webpush').attr('data-state') === 'done') {
                    showCacheFlushNotice();
                } else {
                    $retryWebpushBtn.prop('disabled', false);
                }
            });
        });

        var webpushRunner = createRunner($.extend({}, runnerCfg, {
            steps: [{
                id: 'step-webpush-standalone',
                attempt: attempt(urls.webpush, function () { return {}; },
                    false, $t('Unable to install the Web push script. Please contact support'),
                    function () {
                        return $t('Web Push is successfully configured. Manage notifications in your Yespo account.');
                    })
            }]
        }));

        var $webpushBtn = $el.find('#esputnik-connect-webpush-btn');
        $webpushBtn.on('click', function () {
            $webpushBtn.prop('disabled', true);
            webpushRunner.runFrom(0).then(function (outcome) {
                if (outcome.completed) {
                    $webpushBtn.hide();
                    showCacheFlushNotice();
                } else if (invalidKeyMessage !== null) {
                    $webpushBtn.hide();
                    wait(1500).then(function () { window.location.reload(); });
                } else {
                    $webpushBtn.prop('disabled', false).text($t('Try again'));
                }
            });
        });

        var domainRunner = createRunner($.extend({}, runnerCfg, {
            steps: [{
                id: 'step-domain-standalone',
                attempt: attempt(urls.domain, function () { return {}; },
                    false, $t('Unable to install the site script. Please contact support'),
                    function () { return $t('Web tracking is successfully configured.'); })
            }]
        }));

        var $domainBtn = $el.find('#esputnik-connect-domain-btn');
        $domainBtn.on('click', function () {
            $domainBtn.prop('disabled', true);
            domainRunner.runFrom(0).then(function (outcome) {
                if (outcome.completed) {
                    $domainBtn.hide();
                    showCacheFlushNotice();
                } else if (invalidKeyMessage !== null) {
                    $domainBtn.hide();
                    wait(1500).then(function () { window.location.reload(); });
                } else {
                    $domainBtn.prop('disabled', false).text($t('Try again'));
                }
            });
        });

        $connectBtn.on('click', function () {
            var key = apiKey();

            clearFormError();

            if (isWebsiteRequired() && !websiteId()) {
                showFormError($t('Store is required'));
                return;
            }
            if (!key) {
                showFormError($t('API key is required'));
                return;
            }
            if (key !== sentApiKey) {
                apiKeyDone  = false;
                domainDone  = false;
                webpushDone = false;
            }
            sentApiKey = key;
            start();
        });

        $el.find('#esputnik-disconnect-btn').on('click', function () {
            confirmModal({
                title: $t('Disable integration'),
                content: $t('Disable integration? The connection, the stored API key, the plugin configuration, the installed scripts and the service worker will be removed from this store. Data already transferred to Yespo will not be deleted.'),
                buttons: [
                    {
                        text: $t('Cancel'),
                        class: 'action-secondary action-dismiss',
                        click: function (event) {
                            this.closeModal(event);
                        }
                    },
                    {
                        text: $t('Disable integration'),
                        class: 'action-primary action-accept',
                        click: function (event) {
                            this.closeModal(event, true);
                        }
                    }
                ],
                actions: {
                    confirm: function () {
                        disconnecting = true;
                        post(urls.disconnect, {}).then(function (r) {
                            if (r.ok) {
                                window.location.reload();
                                return;
                            }
                            alertModal({
                                title: $t('Disable integration'),
                                content: $('<span></span>').text(
                                    (r.message && r.message !== 'network' && r.message !== 'api')
                                        ? r.message
                                        : $t('Disconnect failed. Please try again later.')
                                ),
                                actions: {
                                    always: function () {
                                        window.location.reload();
                                    }
                                }
                            });
                        });
                    }
                }
            });
        });
    };
});
