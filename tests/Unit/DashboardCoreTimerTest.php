<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * mikrotik_dash_core_timer() returns the page timer Cacti's footer
 * (include/global_session.php) arms without a page refresh; the dashboard
 * script restores it once the dashboard has left the screen.
 */

if (!function_exists('read_user_setting')) {
	function read_user_setting($name, $default = '', $force = false) {
		return $GLOBALS['__test_user_settings'][$name] ?? $default;
	}
}

require_once dirname(__DIR__, 2) . '/includes/dashboard_common.php';

describe('the timer Cacti arms without a page refresh', function () {
	$reset = function (): void {
		foreach (['auth_cache_enabled', 'guest_user', 'auth_method'] as $name) {
			unset($GLOBALS['__test_config_options'][$name]);
		}

		unset($GLOBALS['__test_user_settings']['user_auto_logout_time'], $_SESSION['cacti_remembers'], $_SESSION['sess_user_id']);
	};

	$logout = function (): string {
		return $GLOBALS['config']['url_path'] . 'logout.php?action=timeout';
	};

	$never = ['seconds' => 99999999, 'page' => '', 'logout' => false];

	beforeEach(fn () => $reset());
	afterEach(fn () => $reset());

	it('logs out after the session lifetime by default', function () use ($logout) {
		expect(mikrotik_dash_core_timer())->toBe(['seconds' => (int) ini_get('session.gc_maxlifetime'), 'page' => $logout(), 'logout' => true]);
	});

	it('applies a console user\'s own auto logout time', function () use ($logout) {
		$GLOBALS['__test_user_settings']['user_auto_logout_time'] = 600;

		expect(mikrotik_dash_core_timer())->toBe(['seconds' => 600, 'page' => $logout(), 'logout' => true]);
	});

	it('never times out a remembered session', function () use ($never) {
		$GLOBALS['__test_config_options']['auth_cache_enabled'] = 'on';
		$_SESSION['cacti_remembers']                 = true;
		$GLOBALS['__test_user_settings']['user_auto_logout_time'] = 600;

		expect(mikrotik_dash_core_timer())->toBe($never);
	});

	it('never times out the guest user or Basic authentication', function () use ($never) {
		$GLOBALS['__test_user_settings']['user_auto_logout_time'] = 600;
		$GLOBALS['__test_config_options']['guest_user']             = 7;
		$_SESSION['sess_user_id']                       = 7;

		expect(mikrotik_dash_core_timer())->toBe($never);

		unset($_SESSION['sess_user_id']);
		$GLOBALS['__test_config_options']['auth_method'] = 2;

		expect(mikrotik_dash_core_timer())->toBe($never);
	});
});
