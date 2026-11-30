/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */
define(['require'], function (require) {
    'use strict';

    var MODULE = 'Yespo_Cdp/js/checkout/customer-data';

    /**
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
                if (require.defined(MODULE)) {
                    require(MODULE).push();
                }
            }
        });
    };
});
