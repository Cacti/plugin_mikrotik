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
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Report line coverage for the lines a branch changes.
 *
 * Whole-file coverage is not a useful gate here: most of the plugin only runs
 * inside a live Cacti, so the repository figure would sit near zero no matter
 * how well a change is tested.  What a reviewer wants to know is whether the
 * lines this branch adds are exercised, which is what this measures.
 *
 * Usage: php tests/bin/patch-coverage.php <clover.xml> <base-ref> [min-percent]
 *
 * Exits 1 if coverage is below the threshold, 2 on bad input.
 */

if ($argc < 3) {
	fwrite(STDERR, "usage: patch-coverage.php <clover.xml> <base-ref> [min-percent]\n");

	exit(2);
}

$clover_path = $argv[1];
$base_ref    = $argv[2];
$minimum     = isset($argv[3]) ? (float) $argv[3] : 100.0;

if (!is_readable($clover_path)) {
	fwrite(STDERR, "cannot read coverage report: $clover_path\n");

	exit(2);
}

/**
 * Line numbers each measured file changed, keyed by repository-relative path.
 *
 * Only added and modified lines count. Deletions have nothing left to cover,
 * and context lines were not part of this change.
 *
 * Paths stay repository-relative so the report can be produced in a container
 * and evaluated on the host, where the absolute paths differ.
 *
 * @param string $base_ref Git ref to diff against.
 *
 * @return array<string, array<int, bool>>
 */
function changed_lines($base_ref) {
	$command = 'git diff --no-ext-diff --unified=0 --no-color --diff-filter=AM ' . escapeshellarg($base_ref) . '...HEAD -- "*.php"';
	$output  = [];
	$status  = 0;

	$last_line = exec($command, $output, $status);

	if ($last_line === false || $status !== 0) {
		fwrite(STDERR, "git diff failed\n");

		exit(2);
	}

	$diff = implode("\n", $output);

	$changed = [];
	$file    = null;

	foreach (explode("\n", $diff) as $line) {
		if (strncmp($line, '+++ b/', 6) === 0) {
			$file           = substr($line, 6);

			if (strncmp($file, 'tests/', 6) === 0) {
				$file = null;

				continue;
			}

			$changed[$file] = [];
		} elseif (strncmp($line, '@@', 2) === 0 && $file !== null) {
			if (preg_match('/\+(\d+)(?:,(\d+))?/', $line, $match)) {
				$start = (int) $match[1];
				$count = isset($match[2]) ? (int) $match[2] : 1;

				for ($i = 0; $i < $count; $i++) {
					$changed[$file][$start + $i] = true;
				}
			}
		}
	}

	return $changed;
}

$changed = changed_lines($base_ref);
$clover  = simplexml_load_file($clover_path);

if ($clover === false) {
	fwrite(STDERR, "cannot parse coverage report: $clover_path\n");

	exit(2);
}

$covered  = 0;
$total    = 0;
$missing  = [];
$measured = [];

foreach ($clover->xpath('//file') as $file) {
	$path     = (string) $file['name'];
	$relative = null;

	foreach (array_keys($changed) as $candidate) {
		if ($path === $candidate || substr($path, -strlen('/' . $candidate)) === '/' . $candidate) {
			$relative = $candidate;

			break;
		}
	}

	if ($relative === null) {
		continue;
	}

	$measured[$relative] = true;

	foreach ($file->line as $line) {
		$number = (int) $line['num'];

		// Only statement lines are measurable; method markers double-count.
		if ((string) $line['type'] !== 'stmt' || !isset($changed[$relative][$number])) {
			continue;
		}

		$total++;

		if ((int) $line['count'] > 0) {
			$covered++;
		} else {
			$missing[] = $relative . ':' . $number;
		}
	}
}

/*
 * Production PHP entry points that cannot safely be loaded into the isolated
 * unit process (CLI/daemon/web entry points that chdir + include auth.php,
 * do pcntl signal handling, or execute at the top level) belong here, each
 * with a one-line justification. Keep the exception explicit: any newly
 * changed production PHP file must either appear in Clover or be added here.
 *
 * Empty by default; add entries per repository as the need arises.
 */
$unmeasured_allowlist = [
	// Schema provisioning relocated from setup.php into a dedicated library;
	// tables are created through api_plugin_db_table_create(), only loaded from
	// plugin_mikrotik_install()/mikrotik_check_upgrade() at install/upgrade
	// time, not exercisable in the isolated unit process, and asserted
	// end-to-end by the lifecycle/wiring tests.
	'includes/database.php',
	// The poller is a CLI entry point with top-level argument handling,
	// Cacti bootstrap, and process exits; it cannot be loaded in the isolated
	// unit process. Pure collector behavior is exercised through
	// mikrotik_test_load_function(), though eval prevents Clover from mapping
	// those executed lines back to this source file.
	'poller_mikrotik.php',
	// Web UI entry points (chdir + include auth.php, top-level execution); not
	// loadable in the isolated unit process. Their pure helpers are covered via
	// mikrotik_test_load_function(); their render output is asserted by the UI.
	'mikrotik.php',
	'mikrotik_users.php',
	// Fleet/Device Dashboard render modules, loaded only by mikrotik.php's
	// dashboard actions. Their pages and card endpoint are exercised end to end
	// by MikrotikE2eTest through the built-in web server, a separate process
	// Clover does not instrument; their pure helpers (formatting, sensors,
	// layout persistence) are asserted by tests/unit/dashboard_test.php.
	'includes/dashboard_common.php',
	'includes/dashboard_device.php',
	'includes/dashboard_fleet.php',
	// Vendored third-party RouterOS API client (Denis Basta et al.); a thin
	// socket/SSL transport whose connect()/read()/write() only exercise live
	// TCP/TLS to a device and cannot run in the isolated unit process.
	'RouterOS/routeros_api.class.php',
	// Script-server data backends for the graph data sources: each is a
	// script-server/CLI entry point (includes cli_check.php and dispatches on
	// $_SERVER['argv'] when not called by the script server) that only reads
	// the plugin_mikrotik_* tables inside a live Cacti, so it cannot run in the
	// isolated unit process.
	'scripts/ss_mikrotik_cpu.php',
	'scripts/ss_mikrotik_disk.php',
	'scripts/ss_mikrotik_health.php',
	'scripts/ss_mikrotik_health_sensors.php',
	'scripts/ss_mikrotik_interfaces.php',
	'scripts/ss_mikrotik_mem.php',
	'scripts/ss_mikrotik_procs.php',
	'scripts/ss_mikrotik_qcount.php',
	'scripts/ss_mikrotik_qtrees.php',
	'scripts/ss_mikrotik_queues.php',
	'scripts/ss_mikrotik_qusers.php',
	'scripts/ss_mikrotik_snmpget.php',
	'scripts/ss_mikrotik_storage.php',
	'scripts/ss_mikrotik_trees.php',
	'scripts/ss_mikrotik_uptime.php',
	'scripts/ss_mikrotik_users.php',
	'scripts/ss_mikrotik_wapcount.php',
	'scripts/ss_mikrotik_wireless_aps.php',
	'scripts/ss_mikrotik_wireless_reg.php',
	'scripts/ss_mikrotik_wrcount.php',
];
$unmeasured            = array_values(array_diff(array_keys($changed), array_keys($measured)));
$unexpected_unmeasured = array_values(array_diff($unmeasured, $unmeasured_allowlist));

if ($unmeasured !== []) {
	print "Changed production PHP files absent from Clover:\n  " . implode("\n  ", $unmeasured) . "\n";
}

if ($unexpected_unmeasured !== []) {
	print "FAIL: changed production PHP files are not measured or allowlisted:\n  "
		. implode("\n  ", $unexpected_unmeasured) . "\n";

	exit(1);
}

if ($total === 0) {
	print "Patch coverage: no measured lines changed.\n";

	exit(0);
}

$percent = ($covered / $total) * 100;

printf("Patch coverage: %.2f%% (%d/%d lines)\n", $percent, $covered, $total);

if ($missing !== []) {
	print "Uncovered changed lines:\n  " . implode("\n  ", $missing) . "\n";
}

if ($percent + 0.005 < $minimum) {
	printf("FAIL: below the %.2f%% minimum.\n", $minimum);

	exit(1);
}

exit(0);
