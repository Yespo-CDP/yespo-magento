/**
 * Copyright © Yespo CDP. All rights reserved.
 */
define(['Yespo_Cdp/js/checkout/customer-data'], function (customerData) {
    'use strict';

    /**
     * quote.guestEmail is a plain property, not an observable, so the checkout email field's own
     * change handler is the only place to learn that a guest has entered a valid email.
     *
     * @param {Function} Component
     * @return {Function}
     */
    return function (Component) {
        return Component.extend({
            /**
             * @return {void}
             */
            emailHasChanged: function () {
                this._super();
                customerData.push();
            }
        });
    };
});
