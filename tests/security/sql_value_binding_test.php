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
 * Every value the poller, graph automation and setup hooks put into SQL goes
 * through a bound parameter. The only unprepared calls left are the multi-row
 * INSERT batches, whose values are written with db_qstr() or typed numbers,
 * the interface counter statements, whose SQL holds column names only, the
 * array_to_sql_or() lookups in setup.php, and the list page filters in
 * mikrotik.php and mikrotik_users.php. This test lists the variables and
 * functions each unprepared db_* call is built from and fails on any other.
 */

/**
 * Lists the unprepared db_* calls in a plugin file that are built from
 * variables or function results.
 *
 * @param string $file Plugin file, relative to the plugin root.
 *
 * @return array<int, string> The variables and functions of each call, comma separated.
 */
function mikrotik_test_unprepared_sql(string $file): array {
	$tokens = token_get_all(plugin_test_read_source($file));
	$count  = count($tokens);
	$found  = [];

	for ($i = 0; $i < $count; $i++) {
		if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_STRING || !preg_match('/^db_(execute|fetch_(cell|row|assoc))$/', $tokens[$i][1])) {
			continue;
		}

		$j = $i + 1;

		while (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
			$j++;
		}

		if ($tokens[$j] !== '(') {
			continue;
		}

		$depth = 0;
		$vars  = [];

		for ($k = $j; $k < $count; $k++) {
			if ($tokens[$k] === '(') {
				$depth++;
			} elseif ($tokens[$k] === ')' && --$depth === 0) {
				break;
			} elseif (is_array($tokens[$k]) && $tokens[$k][0] === T_VARIABLE) {
				$vars[$tokens[$k][1]] = true;
			} elseif (is_array($tokens[$k]) && $tokens[$k][0] === T_STRING && ($tokens[$k + 1] ?? '') === '(') {
				$vars[$tokens[$k][1] . '()'] = true;
			}
		}

		if ($vars !== []) {
			$found[] = implode(',', array_keys($vars));
		}
	}

	return $found;
}

describe('SQL values in the poller, graph automation and setup hooks', function () {
	it('leaves only the batch inserts and column-only statements unprepared in poller_mikrotik.php', function () {
		$allowed = ['$sql', '$sql_prefix,$sql_insert,$sql_suffix', 'implode(),$sql', 'implode(),$rekey_array,$sql', 'implode(),$sql2', 'implode(),$names'];

		// The table names come from mikrotik_host_tables().
		$allowed[] = '$table';

		foreach (mikrotik_test_unprepared_sql('poller_mikrotik.php') as $vars) {
			expect($allowed)->toContain($vars);
		}
	});

	it('leaves only the array_to_sql_or() lookups unprepared in setup.php', function () {
		foreach (mikrotik_test_unprepared_sql('setup.php') as $vars) {
			expect(['array_to_sql_or(),$graphs', 'array_to_sql_or(),$all_data_sources'])->toContain($vars);
		}
	});

	it('leaves only the list page filters unprepared in mikrotik.php', function () {
		// The filters are built from validated request variables and db_qstr();
		// mikrotik_allowed_host_clause() emits only integer device ids.
		$allowed = ['$sql', '$sql_where', '$sql_join,$sql_where', '$sql_client,$sql_where', 'mikrotik_allowed_host_clause()'];

		foreach (mikrotik_test_unprepared_sql('mikrotik.php') as $vars) {
			expect($allowed)->toContain($vars);
		}
	});

	it('leaves only the list page filters unprepared in mikrotik_users.php', function () {
		foreach (mikrotik_test_unprepared_sql('mikrotik_users.php') as $vars) {
			expect(['$sql_where', '$sql_query'])->toContain($vars);
		}
	});

	it('has no unprepared SQL built from variables in poller_graphs.php', function () {
		expect(mikrotik_test_unprepared_sql('poller_graphs.php'))->toBe([]);
	});

	it('quotes the RouterOS byte limits in the PPPoE user batch', function () {
		$source = plugin_test_read_source('poller_mikrotik.php');

		expect($source)->toContain("db_qstr(\$user['limitBytesIn'])")
			->and($source)->toContain("db_qstr(\$user['limitBytesOut'])");
	});
});
