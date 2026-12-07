/*
 * Replays Cacti's ajax navigation away from the dashboard against
 * mikrotikDashGuardPageTimer() in js/mikrotik_dashboard.js: the guard is armed, Cacti cancels every
 * timer (clearAllTimeouts()), #main is replaced and Cacti re-arms the page timer
 * from the globals, then the observer runs. Exits non-zero on failure.
 */
'use strict';

const path   = require('path');
const assert = require('assert');

const CORE = {seconds: 1440, page: '/cacti/logout.php?action=timeout', logout: true};
const DASH = '/cacti/plugins/mikrotik/mikrotik.php?action=fleet&site=0&header=false';

let state;

const grid = {};

global.window = global;
global.urlPath = '/cacti/';

// body > #cactiContent > #main: page loads empty #main, top-tab loads replace #cactiContent.
const body    = {name: 'body', parent: null};
const content = {name: '#cactiContent', parent: body};
const main    = {name: '#main', parent: content};

global.MutationObserver = function(callback) {
	this.callback   = callback;
	this.observe    = function(target, options) { this.target = target; this.options = options; state.observers.push(this); };
	this.disconnect = function() { state.observers = state.observers.filter((o) => o !== this); };
};

/* A child-list change on node reaches an observer on node, or on an ancestor when it watches the subtree. */
function mutate(node) {
	state.observers.slice().forEach((o) => {
		let reaches = o.target === node;

		for (let n = node.parent; !reaches && n; n = n.parent) {
			reaches = o.target === n && o.options.subtree === true;
		}

		if (reaches) {
			o.callback([]);
		}
	});
}

global.$ = function(arg) {
	if (arg === grid) {
		return {data: (key) => grid[key], closest: () => ({length: state.attached ? 1 : 0})};
	}

	if (arg === 'body') {
		return {length: 1, get: () => body};
	}

	if (arg === '#main') {
		return {length: 1, get: () => main};
	}

	if (arg === '#mikrotik_dashboard') {
		return {length: (state.attached || state.newGrid) ? 1 : 0};
	}

	return {length: 0};
};

const guard = require(path.join(__dirname, '..', '..', 'js/mikrotik_dashboard.js')).mikrotikDashGuardPageTimer;

assert.strictEqual(typeof guard, 'function', 'guard exported');

function scenario(name, opts) {
	state = {attached: true, newGrid: false, armed: 0, cleared: 0, observers: []};

	grid.coreTimer = opts.timer || CORE;

	global.myRefresh       = 1;
	global.clearTimeout    = function() { state.cleared++; };
	global.refreshIsLogout = false;
	global.refreshPage     = DASH;
	global.refreshMSeconds = 30000;

	// Like Cacti's own: arm only when a delay is defined.
	global.setupPageTimeout = function() {
		if (typeof global.refreshMSeconds !== 'undefined') {
			state.armed++;
		}
	};

	guard(grid, '#mikrotik_dashboard', /plugins\/mikrotik\/mikrotik\.php\?action=(dashboard|fleet)\b/);
	assert.strictEqual(state.observers.length, 1, name + ': observer armed');

	// clearAllTimeouts() cancels timers and intervals; the observer is not one.
	state.attached = false;
	opts.navigate(state);
	mutate(opts.topTab ? body : main);

	opts.check(state);
	assert.strictEqual(state.observers.length, 0, name + ': observer released');
}

scenario('stale dashboard timer after navigation', {
	navigate: () => {},
	check: (s) => {
		assert.strictEqual(global.refreshPage, CORE.page);
		assert.strictEqual(global.refreshMSeconds, CORE.seconds * 1000);
		assert.strictEqual(global.refreshIsLogout, true);
		assert.strictEqual(s.cleared, 1);
		assert.strictEqual(s.armed, 1);
	}
});

scenario('top tab replaced #cactiContent, the parent of #main', {
	topTab: true,
	navigate: () => {},
	check: (s) => {
		assert.strictEqual(global.refreshPage, CORE.page);
		assert.strictEqual(s.armed, 1);
	}
});

scenario('next page armed its own timer', {
	navigate: () => { global.refreshPage = '/cacti/plugins/mikrotik/mikrotik.php?action=devices&header=false'; global.refreshMSeconds = 60000; },
	check: (s) => {
		assert.strictEqual(global.refreshPage, '/cacti/plugins/mikrotik/mikrotik.php?action=devices&header=false');
		assert.strictEqual(global.refreshMSeconds, 60000);
		assert.strictEqual(s.armed, 0);
	}
});

scenario('dashboard reloaded by its own refresh', {
	navigate: (s) => { s.newGrid = true; },
	check: (s) => {
		assert.strictEqual(global.refreshPage, DASH);
		assert.strictEqual(s.armed, 0);
	}
});

scenario('session that never times out, including a later re-arm by Cacti', {
	timer: {seconds: 99999999, page: '', logout: false},
	navigate: () => {},
	check: (s) => {
		assert.strictEqual(global.refreshIsLogout, false);
		assert.strictEqual(global.refreshPage, '/cacti/index.php');
		assert.strictEqual(global.refreshMSeconds, undefined);

		// A later ajax load runs applySkin() -> setupPageTimeout() again.
		global.setupPageTimeout();
		assert.strictEqual(s.armed, 0);
	}
});

console.log('page timer guard: 5 scenarios passed');
