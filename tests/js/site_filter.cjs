/*
 * Checks the Fleet Dashboard Site filter rules in js/mikrotik_dashboard.js:
 * the request value of a selection and the All Sites exclusivity applied
 * after each check or uncheck. Exits non-zero on failure.
 */
'use strict';

const path   = require('path');
const assert = require('assert');

const dash = require(path.join(__dirname, '..', '..', 'js/mikrotik_dashboard.js'));

const value     = dash.mikrotikDashSiteValue;
const exclusive = dash.mikrotikDashSiteExclusive;

// Request values: sorted ids, or -1 for All Sites or an empty selection.
assert.strictEqual(value(['7', '0', '3']), '0,3,7');
assert.strictEqual(value(['-1']), '-1');
assert.strictEqual(value(['-1', '3']), '-1');
assert.strictEqual(value([]), '-1');
assert.strictEqual(value(null), '-1');

// Checking All Sites clears every other Site.
assert.deepStrictEqual(exclusive(['0', '3', '-1'], '-1', true), ['-1']);

// Checking another Site clears All Sites.
assert.deepStrictEqual(exclusive(['-1', '3'], '3', true), ['3']);
assert.deepStrictEqual(exclusive(['0', '3'], '3', true), ['0', '3']);

// Unchecking leaves the rest, and an empty selection becomes All Sites.
assert.deepStrictEqual(exclusive(['0'], '3', false), ['0']);
assert.deepStrictEqual(exclusive([], '3', false), ['-1']);
assert.deepStrictEqual(exclusive(null, '-1', false), ['-1']);

console.log('site filter: 11 checks passed');