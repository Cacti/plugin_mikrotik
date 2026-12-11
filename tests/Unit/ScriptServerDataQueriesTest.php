<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

// The Wireless APs, Storage and Health Sensors data query backends, isolated
// out of their CLI entry points.
mikrotik_test_load_functions('scripts/ss_mikrotik_wireless_aps.php', ['ss_mikrotik_wireless_aps', 'ss_mikrotik_wireless_aps_getvalue', 'ss_mikrotik_wireless_aps_rows']);
mikrotik_test_load_functions('scripts/ss_mikrotik_storage.php', ['ss_mikrotik_storage', 'ss_mikrotik_storage_getvalue', 'ss_mikrotik_storage_rows']);
mikrotik_test_load_functions('scripts/ss_mikrotik_health_sensors.php', ['ss_mikrotik_health_sensors', 'ss_mikrotik_health_sensors_rows']);

function ss_dq_tables(array $tables) {
	mikrotik_test_mock_db('db_table_exists', function ($table) use ($tables) {
		return in_array($table, $tables, true);
	}, true);
}

function ss_dq_output(callable $call) {
	ob_start();
	$call();

	return ob_get_clean();
}

beforeEach(function () {
	mikrotik_test_reset_db_mocks();
});

test('the new data query backends answer without the plugin tables', function () {
	foreach (['ss_mikrotik_wireless_aps', 'ss_mikrotik_storage', 'ss_mikrotik_health_sensors'] as $function) {
		expect($function(1, 'num_indexes'))->toBe('0')
			->and($function(1, 'get', 'value', '1'))->toBe('U')
			->and($function(1, 'index'))->toBe('');
	}
});

test('wireless access points are indexed by interface index', function () {
	ss_dq_tables(['plugin_mikrotik_wireless_aps']);
	mikrotik_test_mock_db('db_fetch_assoc_prepared', 'plugin_mikrotik_wireless_aps', [
		['apIndex' => 1, 'apSSID' => 'office', 'apBSSID' => 'F4:1E:57:F3:7D:57', 'apBand' => '5ghz-ax'],
		['apIndex' => 2, 'apSSID' => 'guest', 'apBSSID' => 'F4:1E:57:F3:7D:58', 'apBand' => '2ghz-n'],
	]);
	mikrotik_test_mock_db('db_fetch_cell_prepared', '`apClientCount`', '6');
	mikrotik_test_mock_db('db_fetch_cell_prepared', '`apNoiseFloor`', null);

	expect(ss_dq_output(fn () => ss_mikrotik_wireless_aps(1, 'index')))->toBe('1' . PHP_EOL . '2' . PHP_EOL)
		->and(ss_mikrotik_wireless_aps(1, 'num_indexes'))->toBe('2')
		->and(ss_dq_output(fn () => ss_mikrotik_wireless_aps(1, 'query', 'apSSID')))->toBe('1!office' . PHP_EOL . '2!guest' . PHP_EOL)
		->and(ss_dq_output(fn () => ss_mikrotik_wireless_aps(1, 'query', 'apClientCount')))->toBe('')
		->and(ss_mikrotik_wireless_aps(1, 'get', 'apClientCount', '1'))->toBe('6')
		->and(ss_mikrotik_wireless_aps(1, 'get', 'apNoiseFloor', '1'))->toBe('U')
		->and(ss_mikrotik_wireless_aps(1, 'get', 'apSSID', '1'))->toBe('U')
		->and(ss_mikrotik_wireless_aps(1, 'bogus'))->toBe('');
});

test('wireless access points list nothing for a device without any', function () {
	ss_dq_tables(['plugin_mikrotik_wireless_aps']);
	mikrotik_test_mock_db('db_fetch_assoc_prepared', 'plugin_mikrotik_wireless_aps', false);

	expect(ss_mikrotik_wireless_aps(1, 'num_indexes'))->toBe('0');
});

test('storage entries report their size and used space in bytes', function () {
	ss_dq_tables(['plugin_mikrotik_storage']);
	mikrotik_test_mock_db('db_fetch_assoc_prepared', 'plugin_mikrotik_storage', [
		['storageIndex' => 65536, 'storageDescription' => 'main memory'],
		['storageIndex' => 131072, 'storageDescription' => 'system disk'],
	]);
	mikrotik_test_mock_db('db_fetch_row_prepared', function ($sql, $params) {
		return strpos($sql, '`size`') !== false && $params[1] == '65536';
	}, ['value' => '1048576', 'allocationUnits' => '1024']);
	mikrotik_test_mock_db('db_fetch_row_prepared', function ($sql, $params) {
		return strpos($sql, '`used`') !== false && $params[1] == '131072';
	}, ['value' => null, 'allocationUnits' => '1024']);
	mikrotik_test_mock_db('db_fetch_row_prepared', function ($sql, $params) {
		return $params[1] == 'gone';
	}, false);
	// the plugin stores 0 allocation units until the device reports them
	mikrotik_test_mock_db('db_fetch_row_prepared', function ($sql, $params) {
		return $params[1] == 'new';
	}, ['value' => '1048576', 'allocationUnits' => '0']);

	expect(ss_dq_output(fn () => ss_mikrotik_storage(1, 'index')))->toBe('65536' . PHP_EOL . '131072' . PHP_EOL)
		->and(ss_mikrotik_storage(1, 'num_indexes'))->toBe('2')
		->and(ss_dq_output(fn () => ss_mikrotik_storage(1, 'query', 'storageDescription')))->toContain('131072!system disk')
		->and(ss_dq_output(fn () => ss_mikrotik_storage(1, 'query', 'storageSize')))->toBe('')
		->and(ss_mikrotik_storage(1, 'get', 'storageSize', '65536'))->toBe('1073741824')
		->and(ss_mikrotik_storage(1, 'get', 'storageUsed', '131072'))->toBe('U')
		->and(ss_mikrotik_storage(1, 'get', 'storageUsed', 'gone'))->toBe('U')
		->and(ss_mikrotik_storage(1, 'get', 'storageSize', 'new'))->toBe('U')
		->and(ss_mikrotik_storage(1, 'get', 'description', '65536'))->toBe('U')
		->and(ss_mikrotik_storage(1, 'bogus'))->toBe('');
});

test('health sensors are indexed by name and report their value', function () {
	ss_dq_tables(['plugin_mikrotik_health_sensors']);
	mikrotik_test_mock_db('db_fetch_assoc_prepared', 'plugin_mikrotik_health_sensors', [
		['sensorName' => 'cpu-temperature', 'sensorUnit' => 'C'],
		['sensorName' => 'psu1-voltage', 'sensorUnit' => 'V'],
	]);
	mikrotik_test_mock_db('db_fetch_cell_prepared', function ($sql, $params) {
		return strpos($sql, 'plugin_mikrotik_health_sensors') !== false && $params[1] == 'cpu-temperature';
	}, '48');
	mikrotik_test_mock_db('db_fetch_cell_prepared', function ($sql, $params) {
		return strpos($sql, 'plugin_mikrotik_health_sensors') !== false && $params[1] == 'gone';
	}, false);

	expect(ss_dq_output(fn () => ss_mikrotik_health_sensors(1, 'index')))->toBe('cpu-temperature' . PHP_EOL . 'psu1-voltage' . PHP_EOL)
		->and(ss_mikrotik_health_sensors(1, 'num_indexes'))->toBe('2')
		->and(ss_dq_output(fn () => ss_mikrotik_health_sensors(1, 'query', 'sensorUnit')))->toContain('psu1-voltage!V')
		->and(ss_dq_output(fn () => ss_mikrotik_health_sensors(1, 'query', 'sensorValue')))->toBe('')
		->and(ss_mikrotik_health_sensors(1, 'get', 'sensorValue', 'cpu-temperature'))->toBe('48')
		->and(ss_mikrotik_health_sensors(1, 'get', 'sensorValue', 'gone'))->toBe('U')
		->and(ss_mikrotik_health_sensors(1, 'get', 'sensorUnit', 'cpu-temperature'))->toBe('U')
		->and(ss_mikrotik_health_sensors(1, 'bogus'))->toBe('');
});
