<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for the Intropage panel registration (includes/intropage.php)
 * and the Fleet Dashboard's multi-select Site scope.
 */

require_once dirname(__DIR__) . '/support/dashboard_stubs.php';

/**
 * Stub Intropage's registration API for panels with the plugin installed.
 *
 * @return void
 */
function mikrotik_intropage_test_stub_api(): void {
	if (!function_exists('intropage_register_panel')) {
		function intropage_register_panel(array $panel) {
			$GLOBALS['__test_intropage']['registered'][]                = $panel['panel_id'];
			$GLOBALS['__test_intropage']['enabled'][$panel['panel_id']] = $panel['enabled'];

			return in_array($panel['panel_id'], $GLOBALS['__test_intropage']['reject'] ?? [], true) ? ['rejected'] : true;
		}

		function intropage_registration_request_var_types(): array {
			$types = ['integer' => '', 'numeric' => '', 'boolean' => '', 'alphanumeric' => '', 'string' => ''];

			if (!empty($GLOBALS['__test_intropage_numeric_list'])) {
				$types['numeric_list'] = '';
			}

			return $types;
		}

		function get_panel_lines_count(string $height, int $user_id): int {
			$lines = $GLOBALS['__test_intropage_lines'][$user_id] ?? 5;

			return $height === 'double' ? $lines * 2 : ($height === 'triple' ? $lines * 3 : $lines);
		}

		function intropage_update_panel_registration(string $panel_id, array $fields) {
			$GLOBALS['__test_intropage']['updated'][$panel_id] = $fields;

			return true;
		}

		function intropage_get_panel_registrations(string $plugin = ''): array {
			return $GLOBALS['__test_intropage']['existing'] ?? [];
		}

		function intropage_unregister_panel(string $panel_id): bool {
			$GLOBALS['__test_intropage']['unregistered'][] = $panel_id;

			return true;
		}

		function intropage_unregister_plugin_panels(string $plugin): int {
			$GLOBALS['__test_intropage']['plugin_unregistered'][] = $plugin;

			return 0;
		}
	}
}

/**
 * Mock every requested Site as an existing Site.
 *
 * @return void
 */
function mikrotik_intropage_test_known_sites(): void {
	mikrotik_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params) {
		return strpos($sql, 'FROM sites') !== false && strpos($sql, 'WHERE id IN') !== false;
	}, function ($sql, $params) {
		return array_map(function ($id) {
			return ['id' => $id];
		}, $params);
	});
}

if (!function_exists('db_fetch_insert_id')) {
	function db_fetch_insert_id() {
		return $GLOBALS['__test_insert_id'] ?? 0;
	}
}

/**
 * Grant a user the MikroTik Viewer realm (plugin realm 7, auth realm 107).
 *
 * @param int $user_id The user.
 *
 * @return void
 */
function mikrotik_intropage_test_allow(int $user_id): void {
	mikrotik_test_mock_db('db_fetch_cell_prepared', 'FROM plugin_realms', '7');

	$GLOBALS['__test_user_realms'][$user_id] = [107];
}

/**
 * Start a fresh PHP request when optional functions or cached counts would leak
 * from a previous test. Load the same database spies used by the Pest worker.
 *
 * @param string $code Test statements that print one JSON result.
 *
 * @return mixed Decoded result from the probe.
 *
 * @throws RuntimeException If the interpreter exits unsuccessfully.
 * @throws JsonException    If the probe fails to return its result.
 */
function mikrotik_test_fresh_request(string $code) {
	$bootstrap = <<<'PHP'
		require $argv[1];
		require $argv[2];
		$GLOBALS['__test_db_calls']       = [];
		$GLOBALS['__test_intropage']      = [];
		PHP;

	$command = [
		PHP_BINARY, '-r', $bootstrap . $code, '--',
		dirname(__DIR__) . '/bootstrap-unit.php',
		dirname(__DIR__, 2) . '/includes/intropage.php',
	];

	exec(implode(' ', array_map('escapeshellarg', $command)), $output, $status);

	if ($status !== 0) {
		throw new RuntimeException("Test request exited with status $status");
	}

	return json_decode(implode("\n", $output), true, 512, JSON_THROW_ON_ERROR);
}

beforeAll(function () {
	require_once dirname(__DIR__, 2) . '/setup.php';
	require_once dirname(__DIR__, 2) . '/includes/intropage.php';
});

beforeEach(function () {
	mikrotik_test_reset_db_mocks();

	$GLOBALS['__test_intropage']       = [];
	$GLOBALS['__test_panel_results']   = [];
	$GLOBALS['__test_cacti_log']       = [];
	$GLOBALS['__test_db_calls']        = [];
	$GLOBALS['__test_config_options']  = [];
	$GLOBALS['__test_user_realms']     = [];
	$GLOBALS['__test_allowed_devices'] = [];

	mikrotik_allowed_host_ids(true);
});

afterAll(function () {
	unset($GLOBALS['__test_user_realms'], $GLOBALS['__test_allowed_devices']);
});

describe('Fleet Dashboard Site scope', function () {
	it('normalizes Site lists, legacy single values and the all Sites forms', function () {
		expect(mikrotik_fleet_site_list('3,7,0,7'))->toBe([0, 3, 7])
			->and(mikrotik_fleet_site_list([7, '3', 3]))->toBe([3, 7])
			->and(mikrotik_fleet_site_list(5))->toBe([5])
			->and(mikrotik_fleet_site_list(' 4 , x, 1.5, -2,'))->toBe([4])
			->and(mikrotik_fleet_site_list('-1'))->toBe([])
			->and(mikrotik_fleet_site_list('3,-1'))->toBe([])
			->and(mikrotik_fleet_site_list(''))->toBe([])
			->and(mikrotik_fleet_site_list(null))->toBe([])
			->and(mikrotik_fleet_site_list([[1], '2']))->toBe([2])
			->and(mikrotik_fleet_site_value([]))->toBe('-1')
			->and(mikrotik_fleet_site_value([0, 3]))->toBe('0,3');
	});

	it('binds every Site and treats Site 0 as devices without a Site', function () {
		expect(mikrotik_fleet_scope([]))->toBe(['1=1', []])
			->and(mikrotik_fleet_scope([3, 7]))->toBe(['(h.site_id IN (?, ?))', [3, 7]])
			->and(mikrotik_fleet_scope([0]))->toBe(['(NOT EXISTS (SELECT 1 FROM sites AS ns WHERE ns.id = h.site_id))', []])
			->and(mikrotik_fleet_scope([0, 5]))->toBe(['(h.site_id IN (?) OR NOT EXISTS (SELECT 1 FROM sites AS ns WHERE ns.id = h.site_id))', [5]]);
	});

	it('drops Sites that no longer exist but keeps No Site', function () {
		mikrotik_test_mock_db('db_fetch_assoc_prepared', 'FROM sites', [['id' => '7']]);

		expect(mikrotik_fleet_known_sites([0, 3, 7]))->toBe([0, 7])
			->and(mikrotik_fleet_known_sites([0]))->toBe([0]);
	});

	it('offers All Sites first, then No Site, the Sites holding devices and any selected Site', function () {
		mikrotik_test_mock_db('db_fetch_assoc', 'FROM plugin_mikrotik_system', [['id' => '2', 'name' => 'Branch']]);
		mikrotik_test_mock_db('db_fetch_assoc_prepared', 'FROM sites', [['id' => '9', 'name' => 'Empty']]);

		expect(mikrotik_fleet_site_options([2, 9]))->toBe([-1 => 'All Sites', 0 => 'No Site', 2 => 'Branch', 9 => 'Empty']);
	});

	/**
	 * Render the Site filter toolbar for a selection.
	 *
	 * @param array $selected The selected values.
	 *
	 * @return string
	 */
	function mikrotik_intropage_test_site_toolbar(array $selected): string {
		ob_start();
		mikrotik_dash_toolbar([
			['id' => 'site', 'label' => 'Site', 'url' => 'mikrotik.php?action=fleet&site=', 'options' => [-1 => 'All Sites', 0 => 'No Site', 2 => 'Branch', 9 => 'Lab'], 'selected' => $selected, 'multiple' => true, 'all' => 'All Sites'],
		], false, [], [], 0);

		return (string) ob_get_clean();
	}

	it('renders the Site filter as Cacti core\'s select2 count control with All Sites first', function () {
		$html = mikrotik_intropage_test_site_toolbar([0, 9]);

		expect($html)->toContain('<select id="site" class="mikrotikSiteFilter select2-multi-count" multiple')
			->and($html)->toContain('data-select-all-value="-1" data-select-all-text="All Sites"')
			->and($html)->toMatch('#<option value="-1">All Sites</option><option value="0" selected>No Site</option><option value="2">Branch</option><option value="9" selected>Lab</option>#');
	});

	it('selects All Sites for the all Sites scope', function () {
		expect(mikrotik_intropage_test_site_toolbar([-1]))->toContain('<option value="-1" selected>All Sites</option><option value="0">No Site</option>');
	});

	it('falls back to jQuery UI MultiSelect on a Cacti without select2', function () {
		$base = $GLOBALS['config']['base_path'];

		$GLOBALS['config']['base_path'] = __DIR__;

		$html = mikrotik_intropage_test_site_toolbar([-1]);

		$GLOBALS['config']['base_path'] = $base;

		expect($html)->toContain('<select id="site" class="mikrotikSiteFilter multiselect" multiple')
			->and($html)->not->toContain('select2-multi-count');
	});

	it('applies the All Sites rules in the filter script', function () {
		$node = trim((string) shell_exec('command -v node 2>/dev/null'));

		if ($node === '') {
			$this->markTestSkipped('Node.js is not installed');
		}

		exec(escapeshellarg($node) . ' ' . escapeshellarg(dirname(__DIR__) . '/js/site_filter.cjs') . ' 2>&1', $output, $status);

		expect($status)->toBe(0, implode("\n", $output));
	});
});

describe('Intropage panel definitions', function () {
	it('defines one panel per Fleet Dashboard card within the registration limits', function () {
		$panels = mikrotik_intropage_panels();
		$ids    = array_column($panels, 'panel_id');

		expect(cacti_sizeof($panels))->toBe(cacti_sizeof(mikrotik_fleet_card_catalog()))
			->and(array_unique($ids))->toBe($ids);

		foreach ($panels as $panel) {
			expect(preg_match('/^[a-z0-9_]{1,50}$/', $panel['panel_id']))->toBe(1)
				->and(is_numeric($panel['panel_id']))->toBeFalse()
				->and(strlen($panel['name']))->toBeLessThanOrEqual(30)
				->and(strlen($panel['description']))->toBeLessThanOrEqual(200)
				->and(strlen($panel['update_func']))->toBeLessThanOrEqual(30)
				->and(function_exists($panel['update_func']))->toBeTrue()
				->and(strlen($panel['width']))->toBeLessThanOrEqual(20)
				->and($panel['level'])->toBe(1)
				->and($panel['height'])->toBe('normal')
				->and($panel['request_vars'])->toBe([['name' => 'site', 'type' => mikrotik_intropage_site_var_type(), 'required' => false, 'default' => '-1']]);
		}

		expect($ids)->toContain('mikrotik_fleet_pppoe')
			->and($ids)->toContain('mikrotik_fleet_health_fans');
	});

	it('uses one Intropage column for every panel but the Devices table', function () {
		$widths = array_column(mikrotik_intropage_panels(), 'width', 'panel_id');

		expect($widths['mikrotik_fleet_devices'])->toBe('half-panel')
			->and(array_unique(array_values(array_diff_key($widths, ['mikrotik_fleet_devices' => true]))))->toBe(['quarter-panel']);
	});

	it('sizes panels to 5 rows without Intropage', function () {
		$value = function_exists('get_panel_lines_count')
			? mikrotik_test_fresh_request('echo json_encode(mikrotik_intropage_lines([\'height\' => \'double\'], 3));')
			: mikrotik_intropage_lines(['height' => 'double'], 3);

		expect($value)->toBe(5);
	});

	it('maps panel ids back to cards', function () {
		expect(mikrotik_intropage_card_key('mikrotik_fleet_top_interfaces'))->toBe('top_interfaces')
			->and(mikrotik_intropage_card_key('mikrotik_fleet_nope'))->toBe('')
			->and(mikrotik_intropage_card_key('apcupsd_fleet_overview'))->toBe('');
	});
});

describe('Intropage sync', function () {
	it('does nothing while Intropage is absent', function () {
		if (function_exists('intropage_register_panel')) {
			[$calls, $state] = mikrotik_test_fresh_request(<<<'PHP'
				mikrotik_intropage_sync(true);
				echo json_encode([$GLOBALS['__test_db_calls'], $GLOBALS['__test_intropage']]);
				PHP);
		} else {
			mikrotik_intropage_sync(true);
			$calls = $GLOBALS['__test_db_calls'];
			$state = $GLOBALS['__test_intropage'];
		}

		expect($calls)->toBe([])
			->and($state)->toBe([]);
	});

	it('declares the site variable as a string without Intropage', function () {
		$value = function_exists('intropage_registration_request_var_types')
			? mikrotik_test_fresh_request('echo json_encode(mikrotik_intropage_site_var_type());')
			: mikrotik_intropage_site_var_type();

		expect($value)->toBe('string');
	});

	it('declares the site variable as a numeric list only when Intropage supports it', function () {
		mikrotik_intropage_test_stub_api();

		$GLOBALS['__test_intropage_numeric_list'] = false;
		$string                                   = mikrotik_intropage_site_var_type();
		$before                                   = mikrotik_intropage_hash(mikrotik_intropage_panels());

		$GLOBALS['__test_intropage_numeric_list'] = true;
		$list                                     = mikrotik_intropage_site_var_type();
		$after                                    = mikrotik_intropage_hash(mikrotik_intropage_panels());

		$GLOBALS['__test_intropage_numeric_list'] = false;

		expect($string)->toBe('string')
			->and($list)->toBe('numeric_list')
			->and($after)->not->toBe($before);
	});

	it('sizes panels like Intropage panels for each height and user', function () {
		mikrotik_intropage_test_stub_api();

		$GLOBALS['__test_intropage_lines'] = [4 => 10];

		expect(mikrotik_intropage_lines(['height' => 'normal'], 0))->toBe(5)
			->and(mikrotik_intropage_lines([], 0))->toBe(5)
			->and(mikrotik_intropage_lines(['height' => 'double'], 0))->toBe(10)
			->and(mikrotik_intropage_lines(['height' => 'triple'], 0))->toBe(15)
			->and(mikrotik_intropage_lines(['height' => 'double'], 4))->toBe(20);
	});

	it('skips an unchanged, complete registration unless forced', function () {
		mikrotik_intropage_test_stub_api();

		$panels = mikrotik_intropage_panels();

		$GLOBALS['__test_config_options']['mikrotik_intropage_sync'] = mikrotik_intropage_hash($panels);
		$GLOBALS['__test_intropage']['existing']                     = array_map(function ($panel) {
			return ['panel_id' => $panel['panel_id']];
		}, $panels);

		mikrotik_intropage_sync();

		expect($GLOBALS['__test_intropage']['registered'] ?? [])->toBe([]);

		mikrotik_intropage_sync(true);

		expect($GLOBALS['__test_intropage']['registered'])->toBe(array_column($panels, 'panel_id'));
	});

	it('re-registers when a registration is missing and withdraws panels no longer defined', function () {
		mikrotik_intropage_test_stub_api();

		$panels = mikrotik_intropage_panels();

		$GLOBALS['__test_config_options']['mikrotik_intropage_sync'] = mikrotik_intropage_hash($panels);
		$GLOBALS['__test_intropage']['existing']                     = [['panel_id' => 'mikrotik_fleet_overview'], ['panel_id' => 'mikrotik_fleet_retired']];

		mikrotik_intropage_sync();

		expect(cacti_sizeof($GLOBALS['__test_intropage']['registered']))->toBe(cacti_sizeof($panels))
			->and($GLOBALS['__test_intropage']['unregistered'])->toBe(['mikrotik_fleet_retired']);
	});

	it('repairs a registration whose panel ids differ even when the count matches', function () {
		mikrotik_intropage_test_stub_api();

		$panels   = mikrotik_intropage_panels();
		$existing = array_map(function ($panel) {
			return ['panel_id' => $panel['panel_id']];
		}, $panels);

		$existing[0] = ['panel_id' => 'mikrotik_fleet_retired'];

		$GLOBALS['__test_config_options']['mikrotik_intropage_sync'] = mikrotik_intropage_hash($panels);
		$GLOBALS['__test_intropage']['existing']                     = $existing;

		mikrotik_intropage_sync();

		expect(cacti_sizeof($GLOBALS['__test_intropage']['registered']))->toBe(cacti_sizeof($panels))
			->and($GLOBALS['__test_intropage']['unregistered'])->toBe(['mikrotik_fleet_retired']);
	});

	it('updates a panel an administrator disabled in Intropage in place, keeping it disabled', function () {
		mikrotik_intropage_test_stub_api();

		$GLOBALS['__test_intropage']['existing'] = [
			['panel_id' => 'mikrotik_fleet_devices', 'enabled' => '0'],
			['panel_id' => 'mikrotik_fleet_overview', 'enabled' => '1'],
		];

		mikrotik_intropage_sync(true);

		$updated = $GLOBALS['__test_intropage']['updated'];

		expect(array_keys($updated))->toBe(['mikrotik_fleet_devices'])
			->and($updated['mikrotik_fleet_devices'])->not->toHaveKey('enabled')
			->and($updated['mikrotik_fleet_devices'])->not->toHaveKey('panel_id')
			->and($updated['mikrotik_fleet_devices']['level'])->toBe(1)
			->and($GLOBALS['__test_intropage']['registered'])->not->toContain('mikrotik_fleet_devices')
			->and($GLOBALS['__test_intropage']['registered'])->toContain('mikrotik_fleet_overview')
			->and($GLOBALS['__test_intropage']['enabled']['mikrotik_fleet_overview'])->toBeTrue();
	});

	/**
	 * Mock a former system panel: shared row 40 of mikrotik_fleet_overview,
	 * placed by the given users, and the Intropage tables.
	 *
	 * @param array $users The users placing the shared row.
	 *
	 * @return void
	 */
	function mikrotik_intropage_test_shared_row(array $users): void {
		mikrotik_test_mock_db('db_table_exists', 'plugin_intropage_panel_', true);
		mikrotik_test_mock_db('db_column_exists', 'plugin_intropage_panel_data.height', true);
		mikrotik_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params) {
			return strpos($sql, 'AND user_id = 0') !== false && $params === ['mikrotik_fleet_overview'];
		}, [['id' => '40']]);
		mikrotik_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params) {
			return strpos($sql, 'FROM plugin_intropage_panel_dashboard') !== false && $params === ['40'];
		}, array_map(function ($user) {
			return ['user_id' => $user];
		}, $users));
	}

	it('moves the placements of a former system panel to per user rows and deletes the shared row', function () {
		mikrotik_intropage_test_stub_api();
		mikrotik_intropage_test_shared_row(['3', '4']);

		mikrotik_test_mock_db('db_fetch_cell_prepared', function ($sql, $params) {
			return strpos($sql, 'AND user_id = ?') !== false && $params === ['mikrotik_fleet_overview', '3'];
		}, '51');

		$GLOBALS['__test_insert_id'] = 52;

		mikrotik_intropage_sync(true);

		$calls = array_map(function ($call) {
			return [preg_replace('/\s+/', ' ', trim($call['sql'])), $call['params']];
		}, $GLOBALS['__test_db_calls']);

		// Only the placements' panel_id changes, so their position and height stay.
		expect($calls[0])->toBe(['UPDATE IGNORE plugin_intropage_panel_dashboard SET panel_id = ? WHERE panel_id = ? AND user_id = ?', ['51', '40', '3']])
			->and($calls[1][0])->toStartWith('INSERT INTO plugin_intropage_panel_data (panel_id, user_id, data, priority, alarm, refresh_interval, trend_interval, height, last_update)')
			->and($calls[1][1])->toBe(['4', '40'])
			->and($calls[2])->toBe(['UPDATE IGNORE plugin_intropage_panel_dashboard SET panel_id = ? WHERE panel_id = ? AND user_id = ?', [52, '40', '4']])
			->and($calls[3])->toBe(['DELETE FROM plugin_intropage_panel_dashboard WHERE panel_id = ?', ['40']])
			->and($calls[4])->toBe(['DELETE FROM plugin_intropage_panel_render_cache WHERE panel_data_id = ?', ['40']])
			->and($calls[5])->toBe(['DELETE FROM plugin_intropage_panel_data WHERE id = ?', ['40']])
			->and(cacti_sizeof($calls))->toBe(6);
	});

	it('does nothing on a second run once the shared row is gone', function () {
		mikrotik_test_mock_db('db_table_exists', 'plugin_intropage_panel_', true);

		expect(mikrotik_intropage_move_system_rows('mikrotik_fleet_overview'))->toBeTrue()
			->and($GLOBALS['__test_db_calls'])->toBe([]);
	});

	it('copies no height on an Intropage that keeps it on the placement only, and needs no render cache', function () {
		mikrotik_intropage_test_shared_row(['4']);
		mikrotik_test_mock_db('db_column_exists', 'plugin_intropage_panel_data.height', false);
		mikrotik_test_mock_db('db_table_exists', 'plugin_intropage_panel_render_cache', false);

		$GLOBALS['__test_insert_id'] = 60;

		expect(mikrotik_intropage_move_system_rows('mikrotik_fleet_overview'))->toBeTrue();

		$sql = implode("\n", array_column($GLOBALS['__test_db_calls'], 'sql'));

		expect($sql)->toContain('trend_interval, last_update)')
			->and($sql)->not->toContain('height')
			->and($sql)->not->toContain('render_cache')
			->and($sql)->toContain('DELETE FROM plugin_intropage_panel_data');
	});

	it('keeps the shared row and does not record the sync when a placement cannot be moved', function () {
		mikrotik_intropage_test_stub_api();
		mikrotik_intropage_test_shared_row(['4']);

		$GLOBALS['__test_insert_id'] = 0;

		mikrotik_intropage_sync(true);

		$deletes = array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return strpos($call['sql'], 'DELETE') !== false;
		});

		expect($deletes)->toBe([])
			->and(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('Unable to move the dashboard placements of the Intropage panel mikrotik_fleet_overview');
	});

	it('leaves the Intropage tables alone when they do not exist', function () {
		expect(mikrotik_intropage_move_system_rows('mikrotik_fleet_status'))->toBeTrue()
			->and($GLOBALS['__test_db_calls'])->toBe([]);
	});

	it('logs a rejected panel', function () {
		mikrotik_intropage_test_stub_api();

		$GLOBALS['__test_intropage']['reject'] = ['mikrotik_fleet_devices'];

		mikrotik_intropage_sync(true);

		expect(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('Intropage panel mikrotik_fleet_devices: rejected');
	});

	it('withdraws every panel and the sync state on uninstall', function () {
		mikrotik_intropage_test_stub_api();

		mikrotik_intropage_unregister();

		expect($GLOBALS['__test_intropage']['plugin_unregistered'])->toBe(['mikrotik'])
			->and($GLOBALS['__test_db_calls'][0]['params'])->toBe(['mikrotik_intropage_sync']);
	});
});

describe('Intropage panel rendering', function () {
	it('maps card severities to alarms', function () {
		expect(mikrotik_intropage_alarm('down'))->toBe('red')
			->and(mikrotik_intropage_alarm('crit'))->toBe('red')
			->and(mikrotik_intropage_alarm('recovering'))->toBe('yellow')
			->and(mikrotik_intropage_alarm('warn'))->toBe('yellow')
			->and(mikrotik_intropage_alarm('up'))->toBe('green')
			->and(mikrotik_intropage_alarm('ok'))->toBe('green')
			->and(mikrotik_intropage_alarm(''))->toBe('grey')
			->and(mikrotik_intropage_alarm('unknown'))->toBe('grey');
	});

	it('links the scoped panel stylesheet under the Cacti URL path with the plugin version', function () {
		mikrotik_test_mock_db('db_fetch_cell_prepared', 'FROM plugin_config', '3.6');

		expect(mikrotik_intropage_css_link())->toBe("<link rel='stylesheet' href='/cacti/plugins/mikrotik/css/intropage.css?v=3.6'>");
	});

	it('falls back when the HTML would not fit the panel data column', function () {
		expect(mikrotik_intropage_fit('small', 'fallback'))->toBe('small')
			->and(mikrotik_intropage_fit(str_repeat('x', 60000), 'fallback'))->toBe('fallback')
			->and(mikrotik_intropage_fit('12345', 'fallback', 5))->toBe('fallback');
	});

	it('renders the card body with its alarm for the requested Sites and saves it', function () {
		mikrotik_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params) {
			return strpos($sql, 'FROM plugin_mikrotik_system AS ms') !== false && $params === [11, 12];
		}, [
			['host_id' => 1, 'description' => 'r1', 'status' => 3, 'disabled' => '', 'site_id' => 11, 'availability' => 100, 'cur_time' => 1, 'cpuPercent' => 5, 'memUsed' => 5, 'diskUsed' => 5, 'licVersion' => '7.16'],
			['host_id' => 2, 'description' => 'r2', 'status' => 1, 'disabled' => '', 'site_id' => 12, 'availability' => 50, 'cur_time' => 1, 'cpuPercent' => 0, 'memUsed' => 0, 'diskUsed' => 0, 'licVersion' => '7.16'],
		]);

		mikrotik_intropage_test_known_sites();
		mikrotik_intropage_test_allow(5);
		mikrotik_intropage_update(['id' => 42, 'panel_id' => 'mikrotik_fleet_overview', 'vars' => ['site' => [12, 11]]], 5);

		$saved = $GLOBALS['__test_panel_results'][0];

		expect($saved['user_id'])->toBe(5)
			->and($saved['panel']['id'])->toBe(42)
			->and($saved['panel']['alarm'])->toBe('red')
			->and(substr_count($saved['panel']['data'], '<link '))->toBe(1)
			->and($saved['panel']['data'])->toStartWith("<link rel='stylesheet' href='/cacti/plugins/mikrotik/css/intropage.css?v=")
			->and($saved['panel']['data'])->toContain('mikrotikFleetTiles')
			->and($saved['panel']['data'])->not->toContain('ccCardHeader');
	});

	it('scopes a panel from a comma separated site string', function () {
		mikrotik_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params) {
			return strpos($sql, 'FROM plugin_mikrotik_system AS ms') !== false && $params === [15, 16];
		}, [
			['host_id' => 1, 'description' => 'r1', 'status' => 3, 'disabled' => '', 'site_id' => 15, 'availability' => 100, 'cur_time' => 1, 'cpuPercent' => 5, 'memUsed' => 5, 'diskUsed' => 5, 'licVersion' => '7.16'],
		]);

		mikrotik_intropage_test_known_sites();
		mikrotik_intropage_test_allow(5);
		mikrotik_intropage_update(['id' => 7, 'panel_id' => 'mikrotik_fleet_overview', 'vars' => ['site' => '16,15']], 5);

		expect($GLOBALS['__test_panel_results'][0]['panel']['alarm'])->toBe('green');
	});

	it('falls back to all Sites when only deleted Sites remain in the panel filter', function () {
		// The panel keeps the rendering user's device permissions in either case
		$GLOBALS['__test_allowed_devices'] = [5 => [['id' => 1]]];

		mikrotik_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params) {
			return strpos($sql, 'FROM plugin_mikrotik_system AS ms') !== false && strpos($sql, 'WHERE h.id IN (1)') !== false && $params === [];
		}, [
			['host_id' => 1, 'description' => 'r1', 'status' => 1, 'disabled' => '', 'site_id' => 0, 'availability' => 0, 'cur_time' => 1, 'cpuPercent' => 0, 'memUsed' => 0, 'diskUsed' => 0, 'licVersion' => '7.16'],
		]);

		mikrotik_intropage_test_allow(5);
		mikrotik_intropage_update(['id' => 8, 'panel_id' => 'mikrotik_fleet_overview', 'vars' => ['site' => [998, 999]]], 5);

		expect($GLOBALS['__test_panel_results'][0]['panel']['alarm'])->toBe('red');
	});

	it('shows a not in use notice for an optional card without data', function () {
		$result = mikrotik_intropage_render('pppoe', [13]);

		expect($result['alarm'])->toBe('grey')
			->and(substr_count($result['data'], '<link '))->toBe(1)
			->and($result['data'])->toContain('Not in use');
	});

	it('shows a permission notice to a user without the MikroTik Viewer realm', function () {
		mikrotik_intropage_test_allow(5);

		mikrotik_intropage_update(['id' => 9, 'panel_id' => 'mikrotik_fleet_devices'], 6);
		mikrotik_intropage_update(['id' => 10, 'panel_id' => 'mikrotik_fleet_devices'], 0);

		foreach ($GLOBALS['__test_panel_results'] as $saved) {
			expect($saved['panel']['alarm'])->toBe('grey')
				->and($saved['panel']['data'])->toContain('You do not have permission to view the MikroTik Fleet Dashboard.')
				->and($saved['panel']['data'])->not->toContain('<table');
		}

		expect(cacti_sizeof($GLOBALS['__test_panel_results']))->toBe(2);
	});

	it('denies every user when the MikroTik Viewer realm is not registered', function () {
		$GLOBALS['__test_user_realms'][5] = [107];

		expect(mikrotik_intropage_realm_allowed(5))->toBeFalse();

		mikrotik_intropage_test_allow(5);

		expect(mikrotik_intropage_realm_allowed(5))->toBeTrue()
			->and(mikrotik_intropage_realm_allowed(6))->toBeFalse();
	});

	it('shows a notice for an unknown panel', function () {
		mikrotik_intropage_test_allow(5);
		mikrotik_intropage_update(['id' => 1, 'panel_id' => 'mikrotik_fleet_gone'], 5);

		expect($GLOBALS['__test_panel_results'][0]['panel']['alarm'])->toBe('grey')
			->and($GLOBALS['__test_panel_results'][0]['panel']['data'])->toContain('no longer available');
	});

	it('replaces a Devices table too large for the panel with the fleet overview and a link', function () {
		$devices = [];

		for ($i = 1; $i <= 400; $i++) {
			$devices[] = ['host_id' => $i, 'description' => 'router-' . $i, 'site_name' => 'Lab', 'status' => 3, 'disabled' => '', 'site_id' => 14, 'availability' => 100, 'cur_time' => 1, 'uptime' => 100, 'cpuPercent' => 5, 'memUsed' => 5, 'diskUsed' => 5, 'licVersion' => '7.16', 'rx' => 1, 'tx' => 1, 'leases' => 0, 'pppoe' => 0];
		}

		mikrotik_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params) {
			return strpos($sql, 'FROM plugin_mikrotik_system AS ms') !== false && $params === [14];
		}, $devices);

		$result = mikrotik_intropage_render('devices', [14], 1000);

		expect(strlen($result['data']))->toBeLessThan(60000)
			->and(substr_count($result['data'], '<link '))->toBe(1)
			->and($result['data'])->toContain('mikrotikFleetTiles')
			->and($result['data'])->toContain('mikrotik.php?action=fleet&amp;site=14')
			->and($result['data'])->not->toContain('router-1<')
			->and($result['alarm'])->toBe('green');
	});

	it('fits a table card to a normal panel and links the rows left out', function () {
		$devices = [];

		for ($i = 1; $i <= 8; $i++) {
			$devices[] = ['host_id' => $i, 'description' => 'edge-' . $i, 'site_name' => '', 'status' => 3, 'disabled' => '', 'site_id' => 0, 'availability' => 100, 'cur_time' => 1, 'uptime' => 100, 'cpuPercent' => 5, 'memUsed' => 5, 'diskUsed' => 5, 'licVersion' => '7.16', 'rx' => 1, 'tx' => 1, 'leases' => 0, 'pppoe' => 0];
		}

		mikrotik_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params) {
			return strpos($sql, 'FROM plugin_mikrotik_system AS ms') !== false && strpos($sql, 'NOT EXISTS') !== false;
		}, $devices);

		$normal = mikrotik_intropage_render('devices', [0], 5)['data'];

		// The header, three devices and the "+N more" line make the 5 rows.
		expect(substr_count($normal, '<tr'))->toBe(4)
			->and(mikrotik_fleet_cut())->toBe(5)
			->and($normal)->toContain('edge-3<')
			->and($normal)->not->toContain('edge-4<')
			->and($normal)->toMatch('#<p class="mikrotikDashNote"><a href="/cacti/plugins/mikrotik/mikrotik.php\\?action=fleet&amp;site=0">[^<]*more</a></p></div>$#');

		$double = mikrotik_intropage_render('devices', [0], 10)['data'];

		expect(substr_count($double, '<tr'))->toBe(9)
			->and(mikrotik_fleet_cut())->toBe(0)
			->and($double)->not->toContain('more</a>');
	});

	it('drops the secondary table of a card whose summary fills a normal panel', function () {
		$GLOBALS['__test_config_options']['mikrotik_latestversioncheck'] = time() - 60;

		$normal = mikrotik_intropage_render('polling', [18], 5)['data'];

		expect($normal)->toContain('mikrotikFleetTiles')
			->and($normal)->not->toContain('<table')
			->and($normal)->not->toContain('last checked')
			->and(mikrotik_fleet_cut())->toBe(cacti_sizeof(mikrotik_dash_collectors()) + 1)
			->and($normal)->toContain('more</a>');
	});

	it('leaves the Fleet Dashboard card bodies unlimited', function () {
		$devices = [];

		for ($i = 1; $i <= 30; $i++) {
			$devices[] = ['host_id' => $i, 'description' => 'core-' . $i, 'site_name' => '', 'status' => 3, 'disabled' => '', 'site_id' => 19, 'availability' => 100, 'cur_time' => 1, 'uptime' => 100, 'cpuPercent' => 5, 'memUsed' => 5, 'diskUsed' => 5, 'licVersion' => '7.16', 'rx' => 1, 'tx' => 1, 'leases' => 0, 'pppoe' => 0];
		}

		mikrotik_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params) {
			return strpos($sql, 'FROM plugin_mikrotik_system AS ms') !== false && $params === [19];
		}, $devices);

		mikrotik_fleet_cut(0, true);

		$body = mikrotik_fleet_card_body('devices', [19]);
		$dhcp = mikrotik_dash_dhcp_summary(['total' => 4, 'active' => 2, 'static_leases' => 1, 'dynamic_leases' => 3, 'blocked' => 0, 'servers' => 1]);

		expect(substr_count($body, '<tr'))->toBe(31)
			->and(substr_count($dhcp, 'mikrotikDashSection'))->toBe(2)
			->and(mikrotik_fleet_cut())->toBe(0)
			->and(mikrotik_fleet_body_polling([19]))->toContain('<table');
	});

	it('links the DHCP tiles to the matching DHCP tab state and notes the Site scope on fleet tiles', function () {
		$row  = ['total' => 4, 'active' => 2, 'static_leases' => 1, 'dynamic_leases' => 3, 'blocked' => 1, 'servers' => 1];
		$html = mikrotik_dash_dhcp_summary($row, null, ['device' => 9]);

		expect(substr_count($html, 'mikrotikDashTileLink'))->toBe(5)
			->and($html)->toContain('action=dhcp&amp;state=active&amp;device=9&amp;filter=&amp;page=1')
			->and($html)->toContain('state=blocked&amp;device=9')
			->and($html)->toContain('<div class="mikrotikFleetTile"><span class="mikrotikFleetTileValue">1</span><span class="mikrotikFleetTileLabel">Servers</span></div>')
			->and(mikrotik_fleet_tile_title('List', []))->toBe('List')
			->and(mikrotik_fleet_tile_title('List', [19]))->toContain('no Site filter');
	});

	it('drops the DHCP sections that do not fit and keeps them in a taller panel', function () {
		$row = ['total' => 4, 'active' => 2, 'static_leases' => 1, 'dynamic_leases' => 3, 'blocked' => 0, 'servers' => 1];

		mikrotik_fleet_cut(0, true);

		expect(substr_count(mikrotik_dash_dhcp_summary($row, 5), 'mikrotikDashSection'))->toBe(0)
			->and(mikrotik_fleet_cut())->toBe(2)
			->and(substr_count(mikrotik_dash_dhcp_summary($row, 7), 'mikrotikDashSection'))->toBe(2);
	});

	it('fits the Wireless card to the panel rows', function () {
		$aps = [];

		for ($i = 1; $i <= 4; $i++) {
			$aps[] = ['host_id' => $i, 'description' => 'ap-' . $i, 'apSSID' => 'ssid-' . $i, 'apBand' => '5ghz', 'apClientCount' => $i, 'apNoiseFloor' => -100, 'apOverallTxCCQ' => 90];
		}

		mikrotik_test_mock_db('db_fetch_cell_prepared', 'FROM plugin_mikrotik_wireless_aps', '1');
		mikrotik_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params) {
			return strpos($sql, 'FROM plugin_mikrotik_wireless_aps') !== false && $params === [20];
		}, $aps);
		mikrotik_test_mock_db('db_fetch_row_prepared', 'FROM plugin_mikrotik_wireless_registrations', ['clients' => 3, 'strength' => -60, 'snr' => 30, 'weakest' => -70]);

		$normal = mikrotik_intropage_render('wireless', [20], 5)['data'];

		expect($normal)->toContain('mikrotikFleetTiles')
			->and($normal)->not->toContain('ssid-1')
			->and(mikrotik_fleet_cut())->toBe(4)
			->and($normal)->toContain('more</a>');

		$double = mikrotik_intropage_render('wireless', [20], 10)['data'];

		expect(substr_count($double, '<tr'))->toBe(5)
			->and(mikrotik_fleet_cut())->toBe(0)
			->and($double)->not->toContain('more</a>');
	});
});
