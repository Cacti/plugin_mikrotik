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
 * Unit coverage for the Fleet and Device Dashboards' shared logic in
 * includes/dashboard_common.php, the bundled Card API library and the
 * Devices tab drilldown.
 */

if (!function_exists('number_format_i18n')) {
	function number_format_i18n($number, $decimals = 0) {
		return number_format((float) $number, (int) $decimals, '.', ',');
	}
}

if (!function_exists('read_user_setting')) {
	function read_user_setting($name, $default = false, $force = false) {
		return $GLOBALS['__test_user_settings'][$name] ?? $default;
	}
}

if (!function_exists('set_user_setting')) {
	function set_user_setting($name, $value) {
		$GLOBALS['__test_user_settings'][$name] = $value;
	}
}

beforeAll(function () {
	require_once dirname(__DIR__, 2) . '/includes/dashboard_common.php';
});

beforeEach(function () {
	mikrotik_test_reset_db_mocks();
});

describe('value formatting', function () {
	it('formats byte rates as bit rates and byte counts in binary units', function () {
		expect(mikrotik_dash_bits(1250000.0))->toBe('10.00 Mbps')
			->and(mikrotik_dash_bits(100.0))->toBe('800 bps')
			->and(mikrotik_dash_bits(null))->toBe('N/A')
			->and(mikrotik_dash_bytes(1536.0))->toBe('1.50 KB')
			->and(mikrotik_dash_bytes(1073741824.0))->toBe('1.00 GB');
	});

	it('rates utilisation and temperature severities at their thresholds', function () {
		expect(mikrotik_dash_pct_severity(69.9))->toBe('up')
			->and(mikrotik_dash_pct_severity(70.0))->toBe('recovering')
			->and(mikrotik_dash_pct_severity(90.0))->toBe('down')
			->and(mikrotik_dash_pct_severity(null))->toBe('')
			->and(mikrotik_dash_temp_severity(59.0))->toBe('up')
			->and(mikrotik_dash_temp_severity(60.0))->toBe('recovering')
			->and(mikrotik_dash_temp_severity(75.0))->toBe('down');
	});

	it('describes disabled devices before their last polled status', function () {
		expect(mikrotik_dash_device_status(3, 'on')['key'])->toBe('dis')
			->and(mikrotik_dash_device_status(3, '')['severity'])->toBe('up')
			->and(mikrotik_dash_device_status(1, '')['severity'])->toBe('down')
			->and(mikrotik_dash_device_status(0, '')['key'])->toBe('unk');
	});
});

describe('health sensors', function () {
	it('labels RouterOS sensor names readably', function () {
		expect(mikrotik_dash_sensor_label('cpu-temperature'))->toBe('CPU Temperature')
			->and(mikrotik_dash_sensor_label('psu2-state'))->toBe('PSU2 State')
			->and(mikrotik_dash_sensor_label('board-temperature1'))->toBe('Board Temperature1');
	});

	it('categorises sensors by their RouterOS unit', function () {
		expect(mikrotik_dash_sensor_category('C'))->toBe('temperature')
			->and(mikrotik_dash_sensor_category('RPM'))->toBe('fan')
			->and(mikrotik_dash_sensor_category('V'))->toBe('power')
			->and(mikrotik_dash_sensor_category('A'))->toBe('power')
			->and(mikrotik_dash_sensor_category('W'))->toBe('power')
			->and(mikrotik_dash_sensor_category('status'))->toBe('state')
			->and(mikrotik_dash_sensor_category('dBm'))->toBe('');
	});

	it('uses gauge sensors where present, falls back to legacy columns otherwise, and drops readings it cannot show', function () {
		mikrotik_test_mock_db('db_table_exists', 'plugin_mikrotik_health_sensors', true);
		mikrotik_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_mikrotik_health_sensors', [
			['host_id' => 1, 'description' => 'r1', 'name' => 'cpu-temperature', 'value' => '58', 'unit' => 'C'],
			['host_id' => 1, 'description' => 'r1', 'name' => 'fan2-speed', 'value' => null, 'unit' => 'RPM'],
			['host_id' => 1, 'description' => 'r1', 'name' => 'poe-out', 'value' => '3', 'unit' => ''],
		]);
		mikrotik_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_mikrotik_system_health', [
			['host_id' => 1, 'description' => 'r1', 'HlTemperature' => '40'],
			['host_id' => 2, 'description' => 'r2', 'HlTemperature' => '39', 'HlVoltage' => '23.8', 'HlCpuTemperature' => null, 'HlCurrent' => '12', 'HlPowerSupplyState' => '0'],
		]);

		$sensors = mikrotik_dash_sensors('h.id > ?', [0]);
		$names   = array_map(function ($s) {
			return $s['host_id'] . ':' . $s['name'];
		}, $sensors);

		expect($names)->toBe(['1:cpu-temperature', '2:temperature', '2:voltage', '2:psu1-state'])
			->and(cacti_sizeof(mikrotik_dash_sensors_in($sensors, 'state')))->toBe(1)
			->and(mikrotik_dash_sensors_in($sensors, 'power')[0]['value'])->toBe(23.8);
	});
});

describe('layout persistence', function () {
	$available = ['overview', 'status', 'dhcp', 'graph_7'];

	it('shows every available card in default order when nothing is saved', function () use ($available) {
		expect(mikrotik_dash_layout_normalize(null, $available))->toBe(['order' => $available, 'expanded' => []]);
	});

	it('drops unknown and duplicate cards and expanded flags for cards not shown', function () use ($available) {
		$layout = mikrotik_dash_layout_normalize(['order' => ['dhcp', 'gone', 'dhcp', 'overview'], 'expanded' => ['dhcp' => true, 'status' => true]], $available);

		expect($layout)->toBe(['order' => ['dhcp', 'overview'], 'expanded' => ['dhcp' => true]]);
	});

	it('appends newly available cards unless the user removed them', function () use ($available) {
		$layout = mikrotik_dash_layout_normalize(['order' => ['status', 'overview'], 'expanded' => [], 'removed' => ['dhcp']], $available);

		expect($layout['order'])->toBe(['status', 'overview', 'graph_7']);
	});

	it('keeps the order and removals of cards from other scopes when saving', function () {
		$GLOBALS['__test_user_settings']['mikrotik_dash_layout'] = json_encode(['order' => ['overview', 'graph_1'], 'expanded' => [], 'removed' => ['graph_9']]);
		test_set_request(['layout' => json_encode(['order' => ['status', 'overview'], 'expanded' => []])]);

		expect(mikrotik_dash_layout_store('mikrotik_dash_layout', ['overview', 'status', 'graph_2']))->toBe('{"ok":true}');

		$stored = json_decode($GLOBALS['__test_user_settings']['mikrotik_dash_layout'], true);

		expect($stored['order'])->toBe(['status', 'graph_1', 'overview'])
			->and($stored['removed'])->toBe(['graph_2', 'graph_9']);
	});

	it('keeps an unavailable card in its saved position with its expanded state', function () {
		$merged = mikrotik_dash_layout_merge(
			['order' => ['status', 'overview'], 'expanded' => [], 'removed' => []],
			['order' => ['overview', 'dhcp', 'status'], 'expanded' => ['dhcp' => true, 'overview' => true], 'removed' => []],
			['overview', 'status']
		);

		expect($merged['order'])->toBe(['status', 'dhcp', 'overview'])
			->and($merged['expanded'])->toBe(['dhcp' => true]);
	});

	it('drops only other scopes\' positions, never their removals, when the layout outgrows its setting', function () {
		$others = array_map(function ($i) {
			return 'graph_' . (100000 + $i);
		}, range(1, 150));

		$GLOBALS['__test_user_settings']['mikrotik_fleet_layout'] = json_encode(['order' => $others, 'expanded' => [], 'removed' => ['wireless']]);
		test_set_request(['layout' => json_encode(['order' => ['overview'], 'expanded' => []])]);

		expect(mikrotik_dash_layout_store('mikrotik_fleet_layout', ['overview', 'status']))->toBe('{"ok":true}');

		$stored = json_decode($GLOBALS['__test_user_settings']['mikrotik_fleet_layout'], true);

		expect($stored['order'])->toBe(['overview'])
			->and($stored['removed'])->toBe(['status', 'wireless']);
	});

	it('refuses to save rather than forget removals that no longer fit', function () {
		$removed = array_map(function ($i) {
			return 'graph_' . (100000 + $i);
		}, range(1, 150));

		$GLOBALS['__test_user_settings']['mikrotik_dash_layout'] = json_encode(['order' => [], 'expanded' => [], 'removed' => $removed]);
		test_set_request(['layout' => json_encode(['order' => ['overview'], 'expanded' => []])]);

		expect(mikrotik_dash_layout_store('mikrotik_dash_layout', ['overview']))->toContain('too many cards');
		expect(json_decode($GLOBALS['__test_user_settings']['mikrotik_dash_layout'], true)['removed'])->toBe($removed);
	});
});

it('emits the plugin pill modifier the theme stylesheets colour', function () {
	expect(mikrotik_dash_pill('Up', 'up'))->toContain('ccPill--up mikrotikDashPill mikrotikDashPill--up')
		->and(mikrotik_dash_pill('Warn', 'recovering'))->toContain('mikrotikDashPill--warn')
		->and(mikrotik_dash_pill('<b>', ''))->toContain('mikrotikDashPill--unknown">&lt;b&gt;</span>');

	foreach (['classic', 'dark', 'deepness', 'emerald', 'midwinter', 'modern', 'paper-plane', 'paw', 'sunrise'] as $theme) {
		expect(file_get_contents(dirname(__DIR__, 2) . '/css/' . $theme . '.css'))->toContain('.mikrotikDashPill--unknown');
	}
});

it('parses the poller statistics summary', function () {
	expect(mikrotik_dash_parse_stats('Time:4.21 Processes:10 Hosts:3'))->toBe(['Time' => '4.21', 'Processes' => '10', 'Hosts' => '3']);
});

describe('tile drilldown', function () {
	it('renders a plain tile without a URL and a link tile with an escaped URL and tooltip', function () {
		$plain = mikrotik_dash_tile('3', 'Up', 'up');
		$link  = mikrotik_dash_tile('3', 'Up', 'up', '/cacti/x.php?a=1&b="2"', 'List <these>');

		expect($plain)->toBe('<div class="mikrotikFleetTile mikrotikFleetTile--up"><span class="mikrotikFleetTileValue">3</span><span class="mikrotikFleetTileLabel">Up</span></div>')
			->and($link)->toStartWith('<a class="mikrotikFleetTile mikrotikFleetTile--up mikrotikDashTileLink" href="/cacti/x.php?a=1&amp;b=&quot;2&quot;" title="List &lt;these&gt;">')
			->and($link)->toEndWith('</a>');
	});

	it('sets every filter of the list tab so remembered filters cannot hide rows', function () {
		$query = function (string $url): array {
			parse_str((string) parse_url($url, PHP_URL_QUERY), $vars);

			return $vars;
		};

		expect(mikrotik_dash_list_url('devices', ['status' => 3]))->toStartWith('/cacti/plugins/mikrotik/mikrotik.php?')
			->and($query(mikrotik_dash_list_url('devices', ['status' => 3])))->toBe(['action' => 'devices', 'status' => '3', 'filter' => '', 'page' => '1'])
			->and($query(mikrotik_dash_list_url('interfaces', ['device' => 7, 'active' => 'true'])))->toBe(['action' => 'interfaces', 'device' => '7', 'active' => 'true', 'sincereset' => 'false', 'present' => 'true', 'filter' => '', 'page' => '1'])
			->and($query(mikrotik_dash_list_url('users', ['type' => 0])))->toBe(['action' => 'users', 'type' => '0', 'device' => '-1', 'active' => 'true', 'filter' => '', 'page' => '1'])
			->and($query(mikrotik_dash_list_url('dhcp', ['state' => 'static'])))->toBe(['action' => 'dhcp', 'state' => 'static', 'device' => '-1', 'filter' => '', 'page' => '1']);
	});
});

describe('bundled Card API library', function () {
	// Verbatim copies of Cacti core's include/js/cards.js, include/css/cards.css
	// and include/css/card-widgets.css (as of Cacti/cacti#9095), loaded only when
	// the running core does not ship them. Re-sync the files and the hashes together.
	it('is the pinned copy of the core files', function (string $file, string $md5) {
		expect(md5_file(dirname(__DIR__, 2) . '/' . $file))->toBe($md5);
	})->with([
		['js/cards.js', '71819965e1b64fce60c09cd42c799b89'],
		['css/cards.css', 'c4337c8dcb55eb638212de9e6fe7e1f1'],
		['css/card-widgets.css', '7aec8850277a44bf33006c0a76185be7'],
	]);

	it('is loaded only when core does not ship it', function () {
		$source = plugin_test_read_source('includes/dashboard_common.php');

		foreach (['js/cards.js', 'css/cards.css', 'css/card-widgets.css'] as $file) {
			expect($source)->toContain("file_exists(\$config['base_path'] . '/include/" . $file . "')");
		}
	});
});

it('makes the Device Dashboard the first glyph in the Devices tab Actions column', function () {
	$source  = plugin_test_read_source('mikrotik.php');
	$actions = strpos($source, "print \"<td class='nowrap left'>\";");

	expect($actions)->not->toBeFalse();

	$dashboard = strpos($source, 'action=dashboard&device=', $actions);
	$users     = strpos($source, 'action=users&reset=1', $actions);

	expect($dashboard)->not->toBeFalse()
		->and($dashboard)->toBeLessThan($users);
});
