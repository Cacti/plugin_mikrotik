<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * The Device and Fleet dashboards arm Cacti's page timer through
 * mikrotik_dash_print_refresh(). Its globals outlive ajax navigation, so the
 * dashboard starts a guard that resets the timer to Cacti's default once the
 * grid has left the screen, if the timer still points at a dashboard.
 */

describe('dashboard page timer', function () {
	$read = function (string $relative): string {
		$contents = file_get_contents(__DIR__ . '/../../' . $relative);

		expect($contents)->not->toBeFalse("Unable to read {$relative}");

		return (string) $contents;
	};

	it('resets Cacti\'s page timer once the dashboard has left the screen', function () use ($read) {
		$js    = $read('js/mikrotik_dashboard.js');
		$start = strpos($js, 'function mikrotikDashGuardPageTimer(grid, gridSelector, match) {');
		$guard = substr($js, (int) $start, (int) strpos($js, "\n}\n", (int) $start) - (int) $start);

		expect($start)->toBeGreaterThan(0);
		expect($guard)->toContain('if ($(gridSelector).length) {');
		expect($guard)->toContain('!match.test(window.refreshPage)');
		expect($guard)->toContain('clearTimeout(window.myRefresh);');
		expect($guard)->toContain("window.refreshPage     = (window.urlPath || '/') + 'logout.php?action=timeout';");
		expect($guard)->toContain('window.setupPageTimeout();');
		expect($guard)->not->toContain('document.');
	});

	it('starts the guard for the Device and Fleet dashboards only', function () use ($read) {
		$js = $read('js/mikrotik_dashboard.js');

		expect($js)->toContain("mikrotikDashGuardPageTimer(grid, '#mikrotik_dashboard', /plugins\/mikrotik\/mikrotik\.php\?action=(dashboard|fleet)\b/);");

		foreach (['includes/dashboard_device.php', 'includes/dashboard_fleet.php'] as $file) {
			expect($read($file))->toContain("' data-session-timeout=\"' . max(60, (int) ini_get('session.gc_maxlifetime')) . '\"'");
		}
	});
});
