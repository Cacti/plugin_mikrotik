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
 * The graph automation in poller_graphs.php runs Cacti's CLI tools as an
 * argument list through proc_open(), without a shell, and the collector
 * launchers hand a command line to exec_background().
 * Here the PHP binary is replaced by tests/fixtures/argv-echo.sh, so each
 * command runs for real and the script prints every argument it received
 * on its own line: a value that was split or interpreted shows up as
 * more than one argument, or not at all.
 */

if (!function_exists('test_data_sources')) {
	function test_data_sources($graph_template_id, $host_id, $snmp_query_id = 0, $snmp_index = '', $values = []) {
		$GLOBALS['__mt_tds_calls'][] = [$graph_template_id, $host_id, $snmp_query_id, $snmp_index];

		return $GLOBALS['__mt_tds_return'];
	}
}

if (!defined('MIKROTIK_POLLER_GRAPHS_NO_MAIN')) {
	define('MIKROTIK_POLLER_GRAPHS_NO_MAIN', true);
}

ob_start();
require_once dirname(__DIR__, 2) . '/poller_graphs.php';
require_once dirname(__DIR__, 2) . '/setup.php';
ob_get_clean();

mikrotik_test_load_functions('poller_mikrotik.php', ['process_host', 'process_graphs']);

/**
 * Returns the arguments the fixture printed, in order, from the
 * "Response: " lines execute_automation() prints for a successful command.
 *
 * @param string $output Captured output of an automation call.
 *
 * @return array<int, string>
 */
function mikrotik_test_argv(string $output): array {
	$args = [];

	foreach (explode(PHP_EOL, $output) as $line) {
		if (strncmp($line, 'Response: ', 10) === 0) {
			$args[] = substr($line, 10);
		}
	}

	return $args;
}

beforeEach(function () {
	mikrotik_test_reset_db_mocks();

	$this->base = $GLOBALS['config']['base_path'];

	$GLOBALS['debug']                  = false;
	$GLOBALS['__mt_tds_calls']         = [];
	$GLOBALS['__mt_tds_return']        = true;
	$GLOBALS['__test_exec_background'] = [];

	// Run a private copy so the test does not depend on the checkout keeping
	// the fixture's executable bit; CI resets every file to mode 664.
	$this->argv_echo = sys_get_temp_dir() . '/mikrotik-argv-echo-' . getmypid() . '.sh';
	copy(dirname(__DIR__) . '/fixtures/argv-echo.sh', $this->argv_echo);
	chmod($this->argv_echo, 0700);

	$GLOBALS['__test_config_options'] = [
		'path_php_binary' => $this->argv_echo,
	];

	$this->sentinel = sys_get_temp_dir() . '/mikrotik-shell-' . getmypid();

	if (file_exists($this->sentinel)) {
		unlink($this->sentinel);
	}
});

afterEach(function () {
	if (file_exists($this->argv_echo)) {
		unlink($this->argv_echo);
	}

	$GLOBALS['config']['base_path']   = $this->base;
	$GLOBALS['__test_config_options'] = [];
});

describe('graph automation commands', function () {
	it('passes a data query field value with shell syntax as one argument', function () {
		$value = "eth0'; touch " . $this->sentinel . ' #';

		mikrotik_test_mock_db('db_fetch_assoc_prepared', 'host_snmp_cache', [
			['field_value' => $value, 'snmp_index' => '7'],
		]);

		ob_start();
		mikrotik_dq_graphs(9, 3, 11, 5, 'if Name');
		$args = mikrotik_test_argv(ob_get_clean());

		expect($args)->toBe([
			'-q',
			$this->base . '/cli/add_graphs.php',
			'--graph-template-id=11',
			'--graph-type=ds',
			'--snmp-query-type-id=5',
			'--host-id=9',
			'--snmp-query-id=3',
			'--snmp-field=if Name',
			'--snmp-value=' . $value,
		]);
		expect(file_exists($this->sentinel))->toBeFalse();
	});

	it('passes a cmd.exe-style breakout in a device-supplied name through verbatim', function () {
		// cacti_escapeshellarg() on Windows escapes '"' as '\"', which cmd.exe ignores
		$value = 'x" & touch ' . $this->sentinel . ' & "%PATH%$(id)`id`';

		mikrotik_test_mock_db('db_fetch_assoc_prepared', 'host_snmp_cache', [
			['field_value' => $value, 'snmp_index' => '7'],
		]);

		ob_start();
		mikrotik_dq_graphs(9, 3, 11, 5, 'userName');
		$args = mikrotik_test_argv(ob_get_clean());

		expect(end($args))->toBe('--snmp-value=' . $value)
			->and(file_exists($this->sentinel))->toBeFalse();
	});

	it('reports a failing command with its exit code', function () {
		$GLOBALS['__test_config_options']['path_php_binary'] = '/bin/false';

		ob_start();
		mikrotik_gt_graph(9, 11);
		$output = ob_get_clean();

		expect($output)->toContain("Error Code:'1'");
	});

	it('reports a PHP binary that cannot be started', function () {
		$GLOBALS['__test_config_options']['path_php_binary'] = '/nonexistent/php';

		ob_start();
		mikrotik_gt_graph(9, 11);
		$output = ob_get_clean();

		expect($output)->toContain("Error Code:'1'")
			->and($output)->toContain('Unable to start /nonexistent/php');
	});

	it('keeps a Cacti path with spaces in one argument', function () {
		$GLOBALS['config']['base_path'] = '/srv/cacti web';

		ob_start();
		mikrotik_gt_graph(9, 11);
		$args = mikrotik_test_argv(ob_get_clean());

		expect($args)->toBe([
			'-q',
			'/srv/cacti web/cli/add_graphs.php',
			'--graph-template-id=11',
			'--graph-type=cg',
			'--host-id=9',
		]);
	});

	it('runs a PHP binary whose path holds a shell metacharacter', function () {
		$dir = sys_get_temp_dir() . '/mikrotik-php&bin-' . getmypid();

		if (!is_dir($dir)) {
			mkdir($dir);
		}

		copy(dirname(__DIR__) . '/fixtures/argv-echo.sh', $dir . '/php');
		chmod($dir . '/php', 0700);

		$GLOBALS['__test_config_options']['path_php_binary'] = $dir . '/php';

		mikrotik_test_mock_db('db_fetch_assoc_prepared', 'host_snmp_cache', [
			['field_value' => 'ether1', 'snmp_index' => '2'],
		]);

		ob_start();
		mikrotik_gt_graph(9, 11);
		mikrotik_dq_graphs(9, 3, 11, 5, 'ifName');
		add_summary_graphs(6, 4);
		$args = mikrotik_test_argv(ob_get_clean());

		unlink($dir . '/php');
		rmdir($dir);

		expect(array_count_values($args)['-q'] ?? 0)->toBe(3)
			->and($args)->toContain($this->base . '/cli/add_graphs.php')
			->and($args)->toContain($this->base . '/cli/poller_reindex_hosts.php');
	});

	it('quotes the CLI path when adding and re-indexing the summary device', function () {
		$GLOBALS['config']['base_path'] = '/srv/cacti web';

		ob_start();
		add_summary_graphs(0, 4);
		$add = mikrotik_test_argv(ob_get_clean());

		ob_start();
		add_summary_graphs(6, 4);
		$reindex = mikrotik_test_argv(ob_get_clean());

		expect($add)->toBe([
			'-q',
			'/srv/cacti web/cli/add_device.php',
			'--description=Summary Device',
			'--ip=summary',
			'--template=4',
			'--version=0',
			'--avail=none',
		]);
		expect($reindex)->toBe([
			'-q',
			'/srv/cacti web/cli/poller_reindex_hosts.php',
			'-id=6',
			'-qid=All',
		]);
	});

	it('adds the summary device data query and template graphs through the quoted CLI path', function () {
		$GLOBALS['config']['base_path'] = '/srv/cacti web';

		mikrotik_test_mock_db('db_fetch_assoc_prepared', 'FROM host_snmp_query', [['snmp_query_id' => 3]]);
		mikrotik_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params) {
			return strpos($sql, 'FROM snmp_query_graph') !== false && strpos($sql, 'snmp_query_id = ?') !== false && $params === [3];
		}, [['graph_template_id' => 11, 'id' => 5]]);
		mikrotik_test_mock_db('db_fetch_cell_prepared', 'sort_field', 'ifName');
		mikrotik_test_mock_db('db_fetch_assoc_prepared', 'host_snmp_cache', [['field_value' => 'ether1', 'snmp_index' => '2']]);
		mikrotik_test_mock_db('db_fetch_assoc_prepared', 'FROM host_graph', [['graph_template_id' => 12]]);

		ob_start();
		add_summary_graphs(6, 4);
		$args = mikrotik_test_argv(ob_get_clean());

		expect($args)->toContain('--snmp-value=ether1')
			->and($args)->toContain('--graph-template-id=12')
			->and(array_count_values($args)['/srv/cacti web/cli/add_graphs.php'])->toBe(2);
	});
});

describe('collector launch commands', function () {
	it('quotes the poller path handed to exec_background() by the poller_bottom hook', function () {
		// The hook include_once()s lib/poller.php from the Cacti root, so give
		// it a root with a space and an empty lib/poller.php.
		$root = sys_get_temp_dir() . '/mikrotik cacti ' . getmypid();

		if (!is_dir($root . '/lib')) {
			mkdir($root . '/lib', 0700, true);
		}

		touch($root . '/lib/poller.php');

		$GLOBALS['config']['base_path'] = $root;

		mikrotik_poller_bottom();

		unlink($root . '/lib/poller.php');
		rmdir($root . '/lib');
		rmdir($root);

		expect($GLOBALS['__test_exec_background'])->toBe([
			[$this->argv_echo, " -q '" . $root . "/plugins/mikrotik/poller_mikrotik.php' -M"],
		]);
	});

	it('quotes the per-device collector and graph automation paths', function () {
		$GLOBALS['config']['base_path'] = '/srv/cacti web';
		$GLOBALS['start']               = 1700000000.5;
		$GLOBALS['forcerun']            = true;

		process_host(9, 77, 88);
		process_graphs();

		expect($GLOBALS['__test_exec_background'][0][1])->toBe(" -q '/srv/cacti web/plugins/mikrotik/poller_mikrotik.php' --host-id=9 --start=1700000000.5 --seed=77 --key=88 --force");
		expect($GLOBALS['__test_exec_background'][1][1])->toBe(" -q '/srv/cacti web/plugins/mikrotik/poller_graphs.php' --force");
	});
});
