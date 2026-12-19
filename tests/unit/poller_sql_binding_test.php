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

/*
 * The poller writes device-supplied values (SNMP strings, process keys from
 * its own command line) into the database. These tests run the collector
 * functions against stubbed SNMP replies and check that every value reaches
 * db_execute_prepared() as a bound parameter, with only column names in the
 * SQL text.
 */

mikrotik_test_load_functions('poller_mikrotik.php', [
	'autoDiscoverHosts',
	'collect_system',
	'collectHostIndexedOid',
	'collect_health_gauge',
	'mikrotik_gauge_health_column',
	'mikrotik_gauge_scale',
	'mikrotik_gauge_unit_label',
	'mikrotik_dateParse',
	'mikrotik_macParse',
	'mikrotik_splitBaseIndex',
	'mikrotik_version_is_seven_plus',
]);

if (!defined('SNMP_WEBUI')) {
	define('SNMP_WEBUI', 1);
}

if (!function_exists('cacti_snmp_walk')) {
	function cacti_snmp_walk(...$args) {
		return $GLOBALS['__mikrotik_snmp_walks'][$args[2]] ?? [];
	}
}

if (!function_exists('cacti_snmp_get')) {
	function cacti_snmp_get(...$args) {
		return $GLOBALS['__mikrotik_snmp_gets'][$args[2]] ?? '';
	}
}

if (!function_exists('debug')) {
	function debug($message) {
	}
}

if (!function_exists('db_qstr')) {
	function db_qstr($value) {
		return "'" . addslashes((string) $value) . "'";
	}
}

/**
 * @return array<string, mixed> A device row as the poller reads it from host.
 */
function mikrotik_test_host(): array {
	return [
		'id'                   => 8,
		'description'          => 'router',
		'hostname'             => '192.0.2.1',
		'snmp_community'       => 'public',
		'snmp_version'         => 2,
		'snmp_username'        => '',
		'snmp_password'        => '',
		'snmp_auth_protocol'   => '',
		'snmp_priv_passphrase' => '',
		'snmp_priv_protocol'   => '',
		'snmp_context'         => '',
		'snmp_port'            => 161,
		'snmp_timeout'         => 500,
		'max_oids'             => 10,
		'snmp_engine_id'       => '',
	];
}

beforeEach(function () {
	mikrotik_test_reset_db_mocks();

	$GLOBALS['__test_db_calls']       = [];
	$GLOBALS['__mikrotik_snmp_walks'] = [];
	$GLOBALS['__mikrotik_snmp_gets']  = [];
	$GLOBALS['__test_config_options'] = [];
});

describe('autoDiscoverHosts()', function () {
	it('records each RouterOS device and the process lock through bound parameters', function () {
		mikrotik_test_mock_db('db_fetch_assoc', 'FROM host', [
			['id' => 41, 'description' => 'a', 'hostname' => 'a', 'snmp_sysDescr' => 'RouterOS RB4011', 'host_template_id' => 0],
			['id' => 42, 'description' => 'b', 'hostname' => 'b', 'snmp_sysDescr' => 'Linux', 'host_template_id' => 3],
			['id' => 43, 'description' => 'c', 'hostname' => 'c', 'snmp_sysDescr' => 'Linux', 'host_template_id' => 0],
		]);
		mikrotik_test_mock_db('db_fetch_cell', 'host_template', '3');

		autoDiscoverHosts();

		$calls = array_map(function ($call) {
			return [$call['fn'], $call['sql'], $call['params']];
		}, $GLOBALS['__test_db_calls']);

		expect($calls)->toBe([
			['db_execute_prepared', 'REPLACE INTO plugin_mikrotik_processes (pid, taskid) VALUES (?, 0)', [getmypid()]],
			['db_execute_prepared', 'INSERT INTO plugin_mikrotik_system (host_id) VALUES (?) ON DUPLICATE KEY UPDATE host_id=VALUES(host_id)', [41]],
			['db_execute_prepared', 'INSERT INTO plugin_mikrotik_system (host_id) VALUES (?) ON DUPLICATE KEY UPDATE host_id=VALUES(host_id)', [42]],
			['db_execute_prepared', 'DELETE FROM plugin_mikrotik_processes WHERE pid = ?', [getmypid()]],
		]);
	});
});

describe('collect_system()', function () {
	// collect_system() sets MIBS=All for the process. Child processes started
	// by later tests would inherit it and spend minutes loading every MIB.
	beforeEach(function () {
		$this->mibs = getenv('MIBS');

		$GLOBALS['mikrotikSystem'] = [
			'baseOID'     => '.1.3.6.1.2.1.25.1.',
			'uptime'      => '.1.3.6.1.2.1.25.1.1.0',
			'sysName'     => '.1.3.6.1.2.1.1.5.0',
			'sysLocation' => '.1.3.6.1.2.1.1.6.0',
		];

		$GLOBALS['__mikrotik_snmp_walks'] = [
			'.1.3.6.1.2.1.25.1' => [
				['oid' => '.1.3.6.1.2.1.25.1.1.0', 'value' => '0:1:2:3'],
			],
			'.1.3.6.1.2.1.1' => [
				['oid' => '.1.3.6.1.2.1.1.5.0', 'value' => "rtr'o \"e2e\" \\x"],
				['oid' => '.1.3.6.1.2.1.1.6.0', 'value' => "\"Rack 'B'\""],
			],
			'.1.3.6.1.4.1.14988.1.1.3' => [
				['oid' => '.1.3.6.1.4.1.14988.1.1.3.9.0', 'value' => "fan'on"],
				['oid' => '.1.3.6.1.4.1.14988.1.1.3.10.0', 'value' => '412'],
			],
		];

		$GLOBALS['__mikrotik_snmp_gets'] = [
			'.1.3.6.1.4.1.14988.1.1.4.1.0' => "soft'ware \"id\"",
			'.1.3.6.1.4.1.14988.1.1.4.4.0' => '6.49.10',
		];
	});

	afterEach(function () {
		putenv($this->mibs === false ? 'MIBS' : 'MIBS=' . $this->mibs);
	});

	it('binds the system, software and health values', function () {
		$host = mikrotik_test_host();

		expect(collect_system($host))->toBeTrue();

		$calls = array_map(function ($call) {
			return [$call['fn'], $call['sql'], $call['params']];
		}, $GLOBALS['__test_db_calls']);

		expect($calls)->toBe([
			['db_execute_prepared', 'UPDATE plugin_mikrotik_system SET uptime = ?,sysName = ?,sysLocation = ? WHERE host_id = ?', ['372300', "rtr'o \"e2e\" \\x", "Rack 'B'", 8]],
			['db_execute_prepared', 'UPDATE plugin_mikrotik_system SET softwareId = ? WHERE host_id = ?', ["soft'ware \"id\"", 8]],
			['db_execute_prepared', 'UPDATE plugin_mikrotik_system SET licVersion = ? WHERE host_id = ?', ['6.49.10', 8]],
			['db_execute_prepared', 'UPDATE plugin_mikrotik_system SET firmwareVersion = ? WHERE host_id = ?', ['', 8]],
			['db_execute_prepared', 'UPDATE plugin_mikrotik_system SET firmwareVersionLatest = ? WHERE host_id = ?', ['', 8]],
			['db_execute_prepared', 'UPDATE plugin_mikrotik_system SET serialNumber = ? WHERE host_id = ?', ['', 8]],
			['db_execute_prepared', 'INSERT IGNORE INTO plugin_mikrotik_system_health (host_id) VALUES (?)', [8]],
			['db_execute_prepared', 'UPDATE plugin_mikrotik_system_health SET HlActiveFan = ?,HlTemperature = ? WHERE host_id = ?', ["fan'on", 41.2, 8]],
		]);
	});

	it('reports the device down without writing anything when the host MIB walk fails', function () {
		$GLOBALS['__mikrotik_snmp_walks']['.1.3.6.1.2.1.25.1'] = false;

		$host = mikrotik_test_host();

		expect(collect_system($host))->toBeFalse();
		expect($GLOBALS['__test_db_calls'])->toBe([]);
	});
});

describe('collectHostIndexedOid()', function () {
	it('marks old rows absent through a bound host id and quotes the row index', function () {
		$GLOBALS['__mikrotik_snmp_walks'] = [
			'.1.3.6.1.4.1.14988.1.1.2.2.1.2' => [
				['oid' => '.1.3.6.1.4.1.14988.1.1.2.2.1.2.7', 'value' => "queue'a"],
			],
		];

		$host = mikrotik_test_host();

		collectHostIndexedOid($host, ['name' => '.1.3.6.1.4.1.14988.1.1.2.2.1.2'], 'plugin_mikrotik_trees', 'trees', true);

		expect($GLOBALS['__test_db_calls'][0])->toBe([
			'fn'     => 'db_execute_prepared',
			'sql'    => 'UPDATE plugin_mikrotik_trees SET present=0 WHERE host_id = ?',
			'params' => [8],
		]);
		expect($GLOBALS['__test_db_calls'][1]['sql'])->toContain("VALUES (8, '7', NOW(), 'queue\\'a')");
	});

	it('quotes a row index that carries a quote', function () {
		$GLOBALS['__mikrotik_snmp_walks'] = [
			'.1.3.6.1.4.1.14988.1.1.2.2.1.2' => [
				['oid' => ".1.3.6.1.4.1.14988.1.1.2.2.1.2.7'x", 'value' => 'queue-b'],
			],
		];

		$host = mikrotik_test_host();

		collectHostIndexedOid($host, ['name' => '.1.3.6.1.4.1.14988.1.1.2.2.1.2'], 'plugin_mikrotik_trees', 'trees', true);

		expect($GLOBALS['__test_db_calls'][1]['sql'])->toContain("VALUES (8, '7\\'x', NOW(), 'queue-b')");
	});

	it('keeps the userType filter when marking user rows absent', function () {
		$GLOBALS['__mikrotik_snmp_walks'] = [
			'.1.3.6.1.4.1.14988.1.1.5.1.1.2' => [
				['oid' => '.1.3.6.1.4.1.14988.1.1.5.1.1.2.3', 'value' => 'guest'],
			],
		];

		$host = mikrotik_test_host();

		collectHostIndexedOid($host, ['name' => '.1.3.6.1.4.1.14988.1.1.5.1.1.2'], 'plugin_mikrotik_users', 'users');

		expect($GLOBALS['__test_db_calls'][0])->toBe([
			'fn'     => 'db_execute_prepared',
			'sql'    => 'UPDATE plugin_mikrotik_users SET present=0 WHERE host_id = ? AND userType=0',
			'params' => [8],
		]);
	});
});

describe('collect_health_gauge()', function () {
	it('binds the legacy health columns, keeping text sensors as plain strings', function () {
		mikrotik_test_mock_db('db_table_exists', 'plugin_mikrotik_health_sensors', true);

		$GLOBALS['__mikrotik_snmp_walks'] = [
			'.1.3.6.1.4.1.14988.1.1.3.100.1.2' => [
				['oid' => '.1.3.6.1.4.1.14988.1.1.3.100.1.2.1', 'value' => 'fan1'],
				['oid' => '.1.3.6.1.4.1.14988.1.1.3.100.1.2.2', 'value' => 'voltage'],
			],
			'.1.3.6.1.4.1.14988.1.1.3.100.1.3' => [
				['oid' => '.1.3.6.1.4.1.14988.1.1.3.100.1.3.1', 'value' => '3500'],
				['oid' => '.1.3.6.1.4.1.14988.1.1.3.100.1.3.2', 'value' => '241'],
			],
			'.1.3.6.1.4.1.14988.1.1.3.100.1.4' => [
				['oid' => '.1.3.6.1.4.1.14988.1.1.3.100.1.4.1', 'value' => '2'],
				['oid' => '.1.3.6.1.4.1.14988.1.1.3.100.1.4.2', 'value' => '3'],
			],
		];

		$host = mikrotik_test_host();

		expect(collect_health_gauge($host))->toBeTrue();

		$update = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return strpos($call['sql'], 'UPDATE plugin_mikrotik_system_health') === 0;
		}));

		expect($update)->toHaveCount(1);
		expect($update[0]['fn'])->toBe('db_execute_prepared');
		expect($update[0]['sql'])->toContain('HlFanSpeed1 = ?')
			->and($update[0]['sql'])->toContain('HlVoltage = ?')
			->and($update[0]['sql'])->toEndWith('WHERE host_id = ?');

		$columns = [];

		preg_match_all('/(\w+) = \?/', $update[0]['sql'], $columns);

		$bound = array_combine(array_slice($columns[1], 0, -1), array_slice($update[0]['params'], 0, -1));

		expect($bound['HlFanSpeed1'])->toBe('3500')
			->and($bound['HlVoltage'])->toBe(24.1)
			->and($bound['HlCurrent'])->toBeNull();
		expect(end($update[0]['params']))->toBe(8);
	});
});
