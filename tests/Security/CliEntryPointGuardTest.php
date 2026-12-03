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
 * The plugin's command line scripts must refuse to run under a web server.
 * Cacti's include/cli_check.php does that (and loads include/global.php), so
 * each top-level script that reads its arguments from $_SERVER['argv'] has to
 * include it before anything else runs.
 */

describe('command line entry points', function () {
	$root    = dirname(__DIR__, 2);
	$scripts = [];

	foreach (array_merge(glob($root . '/*.php'), glob($root . '/scripts/*.php')) as $path) {
		if (strpos((string) file_get_contents($path), "\$_SERVER['argv']") !== false) {
			$scripts[] = substr($path, strlen($root) + 1);
		}
	}

	it('finds the pollers among the scripts that read argv', function () use ($scripts) {
		expect($scripts)->toContain('poller_mikrotik.php')
			->and($scripts)->toContain('poller_graphs.php');
	});

	it('includes cli_check.php before reading argv in every such script', function () use ($scripts) {
		foreach ($scripts as $script) {
			$source = plugin_test_read_source($script);
			$check  = strpos($source, "/include/cli_check.php');");
			$argv   = strpos($source, "\$_SERVER['argv']");

			expect($check)->not->toBeFalse("$script does not include cli_check.php");
			expect($check)->toBeLessThan($argv, "$script reads argv before cli_check.php");
		}
	});

	it('does not load global.php directly in the pollers', function () {
		foreach (['poller_mikrotik.php', 'poller_graphs.php'] as $script) {
			expect(plugin_test_read_source($script))->not->toContain("include('./include/global.php')");
		}
	});
});
