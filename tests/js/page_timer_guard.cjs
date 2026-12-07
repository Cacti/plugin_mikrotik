/*
 * Replays Cacti's ajax navigation away from the dashboard against
 * mikrotikDashGuardPageTimer() in js/mikrotik_dashboard.js: the guard is armed, Cacti cancels every
 * timer (clearAllTimeouts()), #main is replaced and Cacti re-arms the page timer
 * from the globals, then the observer runs. Exits non-zero on failure.
 */
'use strict';

const fs     = require('fs');
const path   = require('path');
const assert = require('assert');

const src   = fs.readFileSync(path.join(__dirname, '..', '..', 'js/mikrotik_dashboard.js'), 'utf8');
const start = src.indexOf('function mikrotikDashGuardPageTimer(');
const fn    = src.slice(start, src.indexOf('\n}\n', start) + 2);

assert.ok(start >= 0, 'guard function found');
assert.ok(!/document\.|jQuery/.test(fn), 'guard uses $ for DOM access');

const CORE = {seconds: 1440, page: '/cacti/logout.php?action=timeout', logout: true};
const DASH = '/cacti/plugins/mikrotik/mikrotik.php?action=fleet&site=0&header=false';

function scenario(name, opts) {
	const state = {attached: true, newGrid: false, armed: 0, cleared: 0, observers: []};
	const grid  = {coreTimer: opts.timer || CORE};

	const sandbox = {
		window: null,
		MutationObserver: function(cb) {
			this.cb = cb;
			this.observe = function() { state.observers.push(this); };
			this.disconnect = function() { state.observers = state.observers.filter((o) => o !== this); };
		},
		clearTimeout: function() { state.cleared++; },
		$: function(arg) {
			if (arg === grid) {
				return {data: (k) => grid[k], closest: () => ({length: state.attached ? 1 : 0})};
			}
			if (arg === '#main' || arg === 'body') {
				return {length: 1, get: () => ({})};
			}
			if (arg === '#mikrotik_dashboard') {
				return {length: (state.attached || state.newGrid) ? 1 : 0};
			}
			return {length: 0};
		}
	};

	sandbox.window = sandbox;
	sandbox.urlPath = '/cacti/';
	sandbox.myRefresh = 1;
	sandbox.refreshIsLogout = false;
	sandbox.refreshPage = DASH;
	sandbox.refreshMSeconds = 30000;
	sandbox.setupPageTimeout = function() { state.armed++; };

	const run = new Function('window', '$', 'MutationObserver', 'clearTimeout', fn + '; return mikrotikDashGuardPageTimer;');
	const guard = run(sandbox, sandbox.$, sandbox.MutationObserver, sandbox.clearTimeout);

	guard(grid, '#mikrotik_dashboard', /plugins\/mikrotik\/mikrotik\.php\?action=(dashboard|fleet)\b/);
	assert.strictEqual(state.observers.length, 1, name + ': observer armed');

	// clearAllTimeouts() cancels timers and intervals; the observer is not one.
	state.attached = false;
	opts.navigate(state, sandbox);
	state.observers.slice().forEach((o) => o.cb([]));

	opts.check(state, sandbox);
	assert.strictEqual(state.observers.length, 0, name + ': observer released');
}

scenario('stale dashboard timer after navigation', {
	navigate: () => {},
	check: (state, w) => {
		assert.strictEqual(w.refreshPage, CORE.page);
		assert.strictEqual(w.refreshMSeconds, CORE.seconds * 1000);
		assert.strictEqual(w.refreshIsLogout, true);
		assert.strictEqual(state.cleared, 1);
		assert.strictEqual(state.armed, 1);
	}
});

scenario('next page armed its own timer', {
	navigate: (state, w) => { w.refreshPage = '/cacti/plugins/mikrotik/mikrotik.php?action=devices&header=false'; w.refreshMSeconds = 60000; },
	check: (state, w) => {
		assert.strictEqual(w.refreshPage, '/cacti/plugins/mikrotik/mikrotik.php?action=devices&header=false');
		assert.strictEqual(w.refreshMSeconds, 60000);
		assert.strictEqual(state.armed, 0);
	}
});

scenario('dashboard reloaded by its own refresh', {
	navigate: (state) => { state.newGrid = true; },
	check: (state, w) => {
		assert.strictEqual(w.refreshPage, DASH);
		assert.strictEqual(state.armed, 0);
	}
});

scenario('session that never times out', {
	timer: {seconds: 99999999, page: '', logout: false},
	navigate: () => {},
	check: (state, w) => {
		assert.strictEqual(w.refreshIsLogout, false);
		assert.strictEqual(w.refreshPage, '/cacti/index.php');
		assert.strictEqual(state.armed, 0);
	}
});

console.log('page timer guard: 4 scenarios passed');
