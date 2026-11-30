/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 *
 * Run: node app/code/Yespo/Cdp/Test/Js/phone.test.js
 */
'use strict';

const assert = require('node:assert');
const fs     = require('node:fs');
const path   = require('node:path');

let normalizePhone;
global.define = (deps, factory) => {
    normalizePhone = factory();
};
require(path.join(__dirname, '../../view/frontend/web/js/phone.js'));

const vectors = JSON.parse(
    fs.readFileSync(path.join(__dirname, '../_files/phone-normalizer-vectors.json'), 'utf8')
);

let failed = 0;
vectors.forEach((vector) => {
    const actual = normalizePhone(vector.raw);
    try {
        assert.strictEqual(actual, vector.expected);
    } catch (e) {
        failed++;
        console.error(`FAIL ${vector.name}: ${JSON.stringify(vector.raw)} -> `
            + `${JSON.stringify(actual)}, expected ${JSON.stringify(vector.expected)}`);
    }
});

console.log(`${vectors.length - failed}/${vectors.length} passed`);
process.exit(failed === 0 ? 0 : 1);
