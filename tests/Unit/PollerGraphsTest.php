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

/*
 * Unit coverage for the Graph Template 'Test Data Source' gate in the graph
 * automation (poller_graphs.php).
 *
 * poller_graphs.php is a CLI entry point, so it is loaded with
 * MIKROTIK_POLLER_GRAPHS_NO_MAIN defined: the file returns before its poller
 * body runs and only its function definitions remain. Requiring the real file
 * (rather than isolating a copy) means coverage is attributed to
 * poller_graphs.php itself.
 *
 * The gate mirrors Cacti's own create_save_graph(): when a Graph Template has
 * 'Test Data Source' enabled and the data source returns no valid data for a
 * device, the graph must not be created.
 */

if (!function_exists('test_data_sources')) {
	function test_data_sources($graph_template_id, $host_id, $snmp_query_id = 0, $snmp_index = '', $values = array()) {
		$GLOBALS['__mt_tds_calls'][] = array($graph_template_id, $host_id, $snmp_query_id, $snmp_index);

		return $GLOBALS['__mt_tds_return'];
	}
}

if (!defined('MIKROTIK_POLLER_GRAPHS_NO_MAIN')) {
	define('MIKROTIK_POLLER_GRAPHS_NO_MAIN', true);
}

ob_start();
require_once dirname(__DIR__, 2) . '/poller_graphs.php';
ob_get_clean();

beforeEach(function () {
	mikrotik_test_reset_db_mocks();
	$this->originalConfig = $GLOBALS['config'];

	// poller_graphs.php's debug() prints only when the global $debug is set.
	$GLOBALS['debug']           = true;
	$GLOBALS['__mt_tds_calls']  = array();
	$GLOBALS['__mt_tds_return'] = true;
});

afterEach(function () {
	$GLOBALS['config'] = $this->originalConfig;
	$GLOBALS['__test_config_options'] = [];
});

it('passes paths and data-query fields as single command arguments', function ($kind) {
	$directory = sys_get_temp_dir() . '/mikrotik-cli-' . bin2hex(random_bytes(6)) . " space's";
	mkdir($directory . '/cli', 0700, true);
	$binary = $directory . '/php executable';
	symlink(PHP_BINARY, $binary);
	$log = $directory . '/arguments.jsonl';
	$fixture = '<?php file_put_contents(' . var_export($log, true) . ', json_encode($argv) . PHP_EOL, FILE_APPEND);';
	foreach (['add_graphs.php', 'add_device.php', 'poller_reindex_hosts.php'] as $script) {
		file_put_contents($directory . '/cli/' . $script, $fixture);
	}
	$GLOBALS['config']['base_path'] = $directory;
	$GLOBALS['__test_config_options']['path_php_binary'] = $binary;
	mikrotik_test_mock_db('db_fetch_assoc_prepared', 'FROM host_snmp_cache', [
		['field_value' => 'interface with spaces', 'snmp_index' => '7']
	]);
	mikrotik_test_mock_db('db_fetch_assoc_prepared', 'FROM host_graph', [['graph_template_id' => 11]]);
	try {
		ob_start();
		if ($kind === 'query') {
			mikrotik_dq_graphs(9, 3, 11, 5, 'ifName ; label');
		} elseif ($kind === 'template') {
			mikrotik_gt_graph(9, 11);
		} else {
			add_summary_graphs($kind === 'summary-new' ? 0 : 9, 11);
		}
		ob_end_clean();
		$commands = array_map(fn ($line) => json_decode($line, true), file($log, FILE_IGNORE_NEW_LINES));
		expect($commands)->not->toBeEmpty();
		foreach ($commands as $arguments) {
			expect(dirname($arguments[0]))->toBe($directory . '/cli');
		}
		if ($kind === 'query') {
			expect($commands[0])->toContain('--snmp-field=ifName ; label', '--snmp-value=interface with spaces');
		}
	} finally {
		foreach (glob($directory . '/cli/*') as $file) {
			unlink($file);
		}
		foreach (glob($directory . '/*') as $file) {
			if (!is_dir($file)) {
				unlink($file);
			}
		}
		rmdir($directory . '/cli');
		rmdir($directory);
	}
})->with(['template', 'query', 'summary-new', 'summary-existing']);

describe('mikrotik_gt_graph() Test Data Source gate', function () {
	it('skips the graph when the data source test fails', function () {
		$GLOBALS['__mt_tds_return'] = false;

		ob_start();
		mikrotik_gt_graph(9, 11);
		$out = ob_get_clean();

		expect($GLOBALS['__mt_tds_calls'])->toBe(array(array(11, 9, 0, '')));
		expect($out)->toContain('Skipping Graph Template');
	});
});

describe('mikrotik_dq_graphs() Test Data Source gate', function () {
	it('skips the data query graph when the data source test fails', function () {
		mikrotik_test_mock_db('db_fetch_assoc_prepared', 'host_snmp_cache', array(
			array('field_value' => 'eth0', 'snmp_index' => '7'),
		));

		$GLOBALS['__mt_tds_return'] = false;

		ob_start();
		mikrotik_dq_graphs(9, 3, 11, 5, 'ifName');
		$out = ob_get_clean();

		expect($GLOBALS['__mt_tds_calls'])->toBe(array(array(11, 9, 3, '7')));
		expect($out)->toContain('Skipping Data Query Graph');
	});
});

it('treats a fan reporting 0 RPM as a reported health metric', function () {
	expect(mikrotik_health_value_reported('HlFanSpeed1', '0'))->toBeTrue()
		->and(mikrotik_health_value_reported('HlFanSpeed2', '2400'))->toBeTrue()
		->and(mikrotik_health_value_reported('HlFanSpeed1', null))->toBeFalse()
		->and(mikrotik_health_value_reported('HlFanSpeed1', ''))->toBeFalse()
		->and(mikrotik_health_value_reported('HlFanSpeed1', 'NULL'))->toBeFalse()
		->and(mikrotik_health_value_reported('HlFanSpeed1', 'no fan'))->toBeFalse()
		->and(mikrotik_health_value_reported('HlBoardTemperature', '0'))->toBeFalse()
		->and(mikrotik_health_value_reported('HlBoardTemperature', '41'))->toBeTrue();
});

it('creates the fan graph for a stopped fan but skips unreported health metrics', function () {
	$saved = [$GLOBALS['device_hashes'] ?? null, $GLOBALS['device_query_hashes'] ?? null, $GLOBALS['device_health_hashes'] ?? null];

	$GLOBALS['device_hashes']        = [];
	$GLOBALS['device_query_hashes']  = [];
	$GLOBALS['device_health_hashes'] = [
		'HlFanSpeed1'        => 'fan1-hash',
		'HlFanSpeed2'        => 'fan2-hash',
		'HlBoardTemperature' => 'board-hash',
	];

	$looked_up = [];

	mikrotik_test_mock_db('db_fetch_assoc', 'FROM plugin_mikrotik_system', [
		['host_id' => 9, 'description' => 'router', 'hostname' => '192.0.2.1'],
	]);
	mikrotik_test_mock_db('db_fetch_row_prepared', 'plugin_mikrotik_system_health', [
		'HlFanSpeed1' => '0', 'HlFanSpeed2' => null, 'HlBoardTemperature' => null,
	]);
	mikrotik_test_mock_db('db_fetch_cell_prepared', 'FROM graph_templates WHERE hash', function ($sql, $params) use (&$looked_up) {
		$looked_up[] = $params[0];

		return '';
	});

	try {
		ob_start();
		add_host_based_graphs();
		ob_end_clean();
	} finally {
		[$GLOBALS['device_hashes'], $GLOBALS['device_query_hashes'], $GLOBALS['device_health_hashes']] = $saved;
	}

	expect($looked_up)->toBe(['fan1-hash']);
});
