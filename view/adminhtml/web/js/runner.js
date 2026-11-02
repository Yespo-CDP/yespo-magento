/**
 * Copyright © Yespo CDP. All rights reserved.
 */
define([], function () {
    'use strict';

    return function createRunner(cfg) {
        var steps        = cfg.steps;
        var maxRetries   = cfg.maxRetries;
        var retryDelayMs = cfg.retryDelayMs;
        var setState     = cfg.setState;
        var wait         = cfg.wait;

        /**
         * @typedef {Object} Step
         * @property {string} id
         * @property {function(): Promise<{ok: boolean, message: (string|undefined)}>} attempt
         * @property {(boolean|undefined)} optional
         */

        /**
         * @param {Step} step
         * @return {Promise<{ok: boolean, skipped: boolean}>}
         */
        async function runStep(step) {
            for (var attempt = 1; attempt <= maxRetries; attempt++) {
                setState(step.id, 'loading', null);

                var res = await step.attempt();
                if (res && res.ok) {
                    setState(step.id, 'done', res.message);
                    return { ok: true, skipped: false };
                }

                var retryable = !(res && res.retryable === false);
                if (retryable && attempt < maxRetries) {
                    await wait(retryDelayMs);
                    continue;
                }

                return finishFailedStep(step, res);
            }
        }

        /**
         * @param {Step} step
         * @param {(Object|undefined)} res
         * @return {{ok: boolean, skipped: boolean}}
         */
        function finishFailedStep(step, res) {
            var message = (res && res.message) ? res.message : '';
            var state = res && res.state;

            if (step.optional && !state) {
                setState(step.id, 'skipped', message);
                return { ok: false, skipped: true };
            }
            setState(step.id, state || 'error', message);
            return { ok: false, skipped: false };
        }

        /**
         * @param {number} startIndex
         * @return {Promise<{completed: boolean, blockedIndex: (number|null)}>}
         */
        async function runFrom(startIndex) {
            for (var i = startIndex; i < steps.length; i++) {
                var r = await runStep(steps[i]);
                if (!r.ok && !r.skipped) {
                    return { completed: false, blockedIndex: i };
                }
            }
            return { completed: true, blockedIndex: null };
        }

        return { runFrom: runFrom };
    };
});
