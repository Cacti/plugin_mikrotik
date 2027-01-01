#!/usr/bin/env php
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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

chdir(__DIR__);
chdir('../..');
// @codeCoverageIgnoreStart
include('./include/cli_check.php');
// @codeCoverageIgnoreEnd
include_once('./lib/poller.php');
include_once('./lib/snmp.php');
include_once('./lib/ping.php');
include_once('./plugins/mikrotik/RouterOS/routeros_api.class.php');

global $config;

ini_set('memory_limit', '256M');

if ($config['poller_id'] > 1) {
	exit;
}

// process calling arguments
$parms = $_SERVER['argv'];
array_shift($parms);

global $debug, $start, $seed, $key, $forcerun;

$debug          = false;
$forcerun       = false;
$forcediscovery = false;
$mainrun        = false;
$host_id        = '';
$start          = '';
$seed           = '';
$key            = '';

if (cacti_sizeof($parms)) {
	foreach ($parms as $parameter) {
		if (strpos($parameter, '=')) {
			[$arg, $value] = explode('=', $parameter);
		} else {
			$arg   = $parameter;
			$value = '';
		}

		switch ($arg) {
			case '-d':
			case '--debug':
				$debug = true;

				break;
			case '--host-id':
				$host_id = $value;

				break;
			case '--seed':
				$seed = $value;

				break;
			case '--key':
				$key = $value;

				break;
			case '-f':
			case '--force':
				$forcerun = true;

				break;
			case '-fd':
			case '--force-discovery':
				$forcediscovery = true;

				break;
			case '-M':
				$mainrun = true;

				break;
			case '-s':
			case '--start':
				$start = $value;

				break;
			case '-v':
			case '-V':
			case '--version':
				display_version();
				exit;
			case '--help':
			case '-H':
			case '-h':
				display_help();
				exit;
			default:
				print 'ERROR: Invalid Parameter ' . $parameter . "\n\n";
				display_help();
				exit;
		}
	}
}

// Check for mandatory parameters
if (!$mainrun && $host_id == '') {
	print "FATAL: You must specify a Cacti host-id run\n";
	exit;
}

// Do not process if not enabled
if (read_config_option('mikrotik_enabled') == '' || db_fetch_cell("SELECT status FROM plugin_config WHERE directory='mikrotik'") != 1) {
	print "WARNING: The MikroTik Collection is Down!  Exiting\n";
	exit(0);
}

if ($seed == '') {
	$seed = rand();
}

if ($start == '') {
	$start = microtime(true);
}

if ($mainrun) {
	process_hosts();
	getLatestVersion();
} else {
	checkHost((int) $host_id);
}

exit(0);

/**
 * Periodically (at most hourly) checks MikroTik's public RouterOS
 * version feed for the latest stable release and version-check date,
 * caching the result in Cacti settings for display/comparison against
 * devices' installed firmware. Called from this script's main flow on
 * every poller run.
 *
 * @return void
 */
function getLatestVersion(): void {
	$t = intval(read_config_option('mikrotik_latestversioncheck'));

	if ($t == 0 || time() - $t > 3600) {
		// @codeCoverageIgnoreStart
		// Network fetch + config writes; not exercisable in the isolated
		// unit process. Query MikroTik's current RouterOS 7 stable update
		// feed (NEWESTa7.stable, "<version> <epoch>") over HTTPS. The legacy
		// LATEST.6/LATEST.7 files are frozen and no longer reflect releases.
		$latest = file_get_contents('https://upgrade.mikrotik.com/routeros/NEWESTa7.stable');

		if ($latest) {
			$latest = explode(' ', $latest);

			if (isset($latest[1])) {
				$latest_version = $latest[0];
				$latest_date    = $latest[1];

				if ($latest_version != '') {
					set_config_option('mikrotik_latestversion', $latest_version);
					set_config_option('mikrotik_latestversion_date', $latest_date);
				}
			}
		}
		set_config_option('mikrotik_latestversioncheck', time());
		// @codeCoverageIgnoreEnd
	}
}

/**
 * Applies a host's stored SSL and port preferences (from
 * plugin_mikrotik_credentials) to a RouterOS API client: SSL when enabled,
 * and the per-device port when one is set, otherwise the api-ssl port
 * (8729) with SSL and the plaintext api port (8728) without.
 *
 * @param object $api   The RouterosAPI client to configure.
 * @param array  $creds The credentials row; its 'ssl' column is 'on' when
 *                      SSL should be used, and its 'port' column is the
 *                      API port, or 0 for the default.
 *
 * @return void
 */
function mikrotik_api_apply_ssl($api, array $creds): void {
	// @codeCoverageIgnoreStart
	// Behaviour is asserted in PollerParsingTest, but mikrotik_test_load_function()
	// eval()s the isolated function, so the executed lines are not attributed back
	// to this file in the coverage report.
	$api->ssl                   = (isset($creds['ssl']) && $creds['ssl'] == 'on');
	$api->port                  = mikrotik_api_port($creds);
	$api->ssl_allow_self_signed = read_config_option('mikrotik_api_allow_unverified_tls') === 'on';
	// @codeCoverageIgnoreEnd
}

/**
 * Opens a connected RouterOS API session for a host using its stored
 * credentials. Returns a connected RouterosAPI client, or false when the
 * RouterOS API is disabled globally, the host has no stored credentials, or
 * the connection fails (which is logged).
 *
 * A host set to SSL never falls back to the plaintext api port (8728): the
 * administrator chose an encrypted transport, and a failed TLS connection,
 * whether from a device change or from an interrupted handshake, must not
 * send the credentials in cleartext or change that choice. Turning SSL off is
 * left to the host edit form.
 *
 * @param array $host The Cacti host row; needs 'id' and 'hostname'.
 *
 * @return RouterosAPI|false A connected client, or false.
 */
function mikrotik_api_open(array $host) {
	// @codeCoverageIgnoreStart
	if (read_config_option('mikrotik_api_enabled') != 'on') {
		return false;
	}

	$creds = db_fetch_row_prepared('SELECT *
		FROM plugin_mikrotik_credentials
		WHERE host_id = ?',
		[$host['id']]);

	if (!is_array($creds) || !cacti_sizeof($creds)) {
		return false;
	}

	if (!mikrotik_api_password_applies($creds, $host['hostname'])) {
		cacti_log('ERROR: Device[' . $host['id'] . '] RouterOS API: The connection of this device changed. Enter the API password again on its device page.', false, 'MIKROTIK');

		return false;
	}

	$api        = new RouterosAPI();
	$api->debug = false;

	mikrotik_api_apply_ssl($api, $creds);

	if (!$api->connect($host['hostname'], $creds['user'], $creds['password'])) {
		if (!$api->socket_connected) {
			$reason = $api->ssl
				? 'TLS connection failed. Check api-ssl availability, certificate trust and the certificate hostname. SSL remains required.'
				: 'Connection failed. Check device reachability and the API service.';
		} else {
			$reason = 'Login failed or timed out after connecting. Check the API credentials and device response.';
		}

		cacti_log('ERROR: Device[' . $host['id'] . '] RouterOS API: ' . $reason, false, 'MIKROTIK');

		return false;
	}

	return $api;
	// @codeCoverageIgnoreEnd
}

/**
 * Determines whether a scheduled collection task is due to run, based
 * on elapsed time vs. frequency or a forced-run flag. Called from
 * process_hosts()/checkHost() to decide whether autodiscovery/other
 * periodic subtasks should run this cycle.
 *
 * @param float $start     The current run's start time (from
 *                         microtime(true)).
 * @param int|string|null $lastrun   The Unix timestamp of the task's last run.
 * @param int|string|null $frequency The task's configured run frequency in
 *                         seconds; -1 disables the task.
 *
 * @return bool True if the task is due to run, false otherwise.
 *
 * @global bool $forcerun Whether this run was started with '--force',
 *                        in which case the task always runs.
 */
function runCollector(float $start, int|string|null $lastrun, int|string|null $frequency): bool {
	global $forcerun;

	// Settings arrive straight from read_config_option(); an unset last-run is '' or null.
	$lastrun   = (int) $lastrun;
	$frequency = (int) $frequency;

	if ($frequency == -1) {
		return false;
	}

	if (empty($lastrun)) {
		return true;
	}

	if ($start - $lastrun > ($frequency - 55)) {
		return true;
	}

	if ($forcerun) {
		return true;
	} else {
		return false;
	}
}

/**
 * Returns the number of seconds between the previous and the current
 * collection run, which is the divisor that turns the counter deltas
 * collected this run into per-second rates. The configured frequency is
 * only a lower bound on that interval: when the collector runs less often
 * than configured (for example a 1 minute frequency under a 5 minute
 * Cacti poller), dividing by it overstates every rate by the ratio
 * between the two. The frequency is only used when there is no usable
 * previous run time.
 *
 * @param float           $start     The current run's start time.
 * @param int|string|null $lastrun   The previous run's start time.
 * @param int|string|null $frequency The configured collection frequency.
 *
 * @return int The elapsed seconds, at least 1.
 */
function mikrotik_rate_interval(float $start, int|string|null $lastrun, int|string|null $frequency): int {
	// @codeCoverageIgnoreStart
	// Asserted in PollerParsingTest through mikrotik_test_load_function(),
	// whose eval()'d lines are not attributed back to this file.
	$lastrun = (int) $lastrun;

	if ($lastrun > 0 && $start > $lastrun) {
		return max(1, (int) round($start - $lastrun));
	}

	return max(1, (int) $frequency);
	// @codeCoverageIgnoreEnd
}

/**
 * Clears the previous-counter baseline of every present row that was not
 * collected this cycle, for example because its device was down or did
 * not answer. mikrotik_rate_interval() is the time between two collector
 * runs, so a row that missed runs would otherwise have a delta spanning
 * several intervals divided by one, overstating its first rate after the
 * outage. With the baseline cleared, that first sample yields 0 and only
 * re-establishes the baseline, as on a first run. Called from
 * process_hosts() after each collector's rates have been computed.
 *
 * @param string $table    The plugin_mikrotik_* table holding the counters.
 * @param array  $counters The counter column names, without 'prev'.
 * @param int    $since    The database UNIX time at which this cycle's
 *                         collection started; rows last seen before it were
 *                         not collected this cycle.
 *
 * @return void
 */
function mikrotik_rate_reset_stale(string $table, array $counters, int $since): void {
	// @codeCoverageIgnoreStart
	// Asserted in PollerParsingTest through mikrotik_test_load_function(),
	// whose eval()'d lines are not attributed back to this file.
	if (!cacti_sizeof($counters) || $since <= 0) {
		return;
	}

	$set = implode(', ', array_map(function ($counter) {
		return 'prev' . $counter . '=0';
	}, $counters));

	db_execute_prepared("UPDATE $table
		SET $set
		WHERE present=1
		AND last_seen < FROM_UNIXTIME(?)",
		[$since]);
	// @codeCoverageIgnoreEnd
}

/**
 * Prints a debug message to stdout when CLI debug output is enabled,
 * prefixed with the elapsed time since the first debug call. Called
 * throughout this script to report progress during collection.
 *
 * @param string $message The debug message to print.
 *
 * @return void
 *
 * @global bool $debug Whether debug output ('--debug' CLI flag) is
 *                     enabled; when false, this function is a no-op.
 */
function debug(string $message): void {
	global $debug;
	static $timer = 0;

	$mytime = time();

	if ($timer == 0) {
		$elapsed = 0;
		$timer   = $mytime;
	} else {
		$elapsed = $mytime - $timer;
	}

	if ($debug) {
		print 'DEBUG: Elapsed: ' . $elapsed . ', Message: ' . trim($message) . "\n";
		flush();
	}
}

/**
 * Scans every enabled, SNMP-capable Cacti host to detect which ones are
 * MikroTik devices, registering supported hosts for collection. Called
 * from process_hosts() when autodiscovery is due to run.
 *
 * @return bool Always returns true after completing discovery.
 *
 * @global bool  $debug Whether debug output is enabled (declared but
 *                      not directly used here; debug() reads it
 *                      itself).
 * @global float $start Declared but not read here.
 */
function autoDiscoverHosts(): bool {
	// @codeCoverageIgnoreStart
	// Exercised through mikrotik_test_load_function() in tests/Unit; Clover
	// cannot map eval()'d lines back to this file.
	global $debug, $start;

	$hosts = db_fetch_assoc("SELECT *
		FROM host
		WHERE snmp_version>0
		AND disabled!='on'
		AND status!=1");

	$template_id = db_fetch_cell('SELECT id
		FROM host_template
		WHERE hash="d364e2b9570f166ab33c8df8bd503887"');

	debug("Starting AutoDiscovery for '" . cacti_sizeof($hosts) . "' Hosts");

	// set a process lock
	db_execute_prepared('REPLACE INTO plugin_mikrotik_processes (pid, taskid) VALUES (?, 0)', [getmypid()]);

	if (cacti_sizeof($hosts)) {
		foreach ($hosts as $host) {
			debug("AutoDiscovery Check for Host '" . $host['description'] . ' [' . $host['hostname'] . "]'");

			if (strpos($host['snmp_sysDescr'], 'RouterOS') !== false && strpos($host['snmp_sysDescr'], 'SwOS') === false) {
				debug("Host '" . $host['description'] . '[' . $host['hostname'] . "]' Supports MikroTik Resources");
				db_execute_prepared('INSERT INTO plugin_mikrotik_system (host_id) VALUES (?) ON DUPLICATE KEY UPDATE host_id=VALUES(host_id)', [$host['id']]);
			} elseif ($host['host_template_id'] == $template_id) {
				debug("Host '" . $host['description'] . '[' . $host['hostname'] . "]' Supports MikroTik Resources");
				db_execute_prepared('INSERT INTO plugin_mikrotik_system (host_id) VALUES (?) ON DUPLICATE KEY UPDATE host_id=VALUES(host_id)', [$host['id']]);
			}
		}
	}

	// remove the process lock
	db_execute_prepared('DELETE FROM plugin_mikrotik_processes WHERE pid = ?', [getmypid()]);
	set_config_option('mikrotik_autodiscovery_lastrun', time());

	return true;
	// @codeCoverageIgnoreEnd
}

/**
 * Master process orchestrating a full MikroTik collection cycle: runs
 * autodiscovery when due, purges stale process locks, checks whether
 * any of the various data-type collectors are due to run at all
 * (exiting early if none are), then launches a background per-host
 * collector process (process_host()) for every discovered MikroTik
 * device, respecting the configured concurrency limit, and waits for
 * all of them to finish before updating per-collector last-run
 * timestamps and launching graph automation. Called from this script's
 * main flow when run with the '-M' (main run) flag.
 *
 * @return void
 *
 * @global float $start The run's start time (from microtime(true)),
 *                      used to decide which sub-collectors are due and
 *                      to compute overall run duration.
 * @global mixed $seed  A random value identifying this run, used to tag
 *                      and track the per-host collector processes it
 *                      launches.
 * @global mixed $key   Reserved/declared for parity with other
 *                      functions in this file; assigned per-host
 *                      during launch.
 */
function process_hosts(): void {
	// @codeCoverageIgnoreStart
	// Runs only inside the CLI poller (see tests/Integration/MikrotikE2eTest.php).
	global $start, $seed, $key;

	print "NOTE: Processing Hosts Begins\n";

	/* All time/dates will be stored in timestamps
	 * Get Autodiscovery Lastrun Information
	 */
	$auto_discovery_lastrun = read_config_option('mikrotik_autodiscovery_lastrun');

	// Get Collection Frequencies (in seconds)
	$auto_discovery_freq = read_config_option('mikrotik_autodiscovery_freq');

	// Set the booleans based upon current times
	if (read_config_option('mikrotik_autodiscovery') == 'on') {
		print "NOTE: Auto Discovery Starting\n";

		if (runCollector($start, $auto_discovery_lastrun, $auto_discovery_freq)) {
			autoDiscoverHosts();
		}

		print "NOTE: Auto Discovery Complete\n";
	}

	// Purge collectors that run longer than 10 minutes
	db_execute('DELETE FROM plugin_mikrotik_processes WHERE (UNIX_TIMESTAMP() - UNIX_TIMESTAMP(started)) > 600');

	// Do not process collectors are still running
	if (db_fetch_cell('SELECT count(*) FROM plugin_mikrotik_processes') > 0) {
		print "WARNING: Another MikroTik Collector is still running!  Exiting\n";
		exit(0);
	}

	$types = ['storage', 'trees', 'users', 'queues', 'interfaces', 'wireless_aps', 'wireless_reg'];
	$run   = false;

	foreach ($types as $t) {
		$lastrun = read_config_option('mikrotik_' . $t . '_lastrun');
		$freq    = read_config_option('mikrotik_' . $t . '_freq');

		if (runCollector($start, $lastrun, $freq)) {
			$run = true;
		}
	}

	if (!$run) {
		print "No collectors scheduled for this run, exiting\n";
		exit;
	}

	/* The hosts to scan will
	 *  1) Not be disabled,
	 *  2) Be linked to the host table
	 *  3) Be up and operational
	 */
	$hosts = db_fetch_assoc("SELECT hm.host_id, h.description, h.hostname
		FROM plugin_mikrotik_system AS hm
		INNER JOIN host AS h
		ON h.id=hm.host_id
		WHERE h.disabled!='on'
		AND h.status!=1");

	// Remove entries from  down and disabled hosts
	db_execute("DELETE FROM plugin_mikrotik_processor
		WHERE host_id IN(SELECT id FROM host AS h WHERE disabled='on' OR h.status=1)");

	$concurrent_processes = read_config_option('mikrotik_concurrent_processes');

	// Database time, so it compares with the last_seen=NOW() the collectors write.
	$collect_start = (int) db_fetch_cell('SELECT UNIX_TIMESTAMP()');

	print "NOTE: Launching Collectors Starting\n";

	$i = 0;

	if (cacti_sizeof($hosts)) {
		foreach ($hosts as $host) {
			while (true) {
				$processes = db_fetch_cell('SELECT COUNT(*) FROM plugin_mikrotik_processes');

				if ($processes < $concurrent_processes) {
					// put a placeholder in place to prevent overloads on slow systems
					$key = rand();
					db_execute_prepared('INSERT INTO plugin_mikrotik_processes (pid, taskid, started) VALUES (?, ?, NOW())', [$key, $seed]);

					print "NOTE: Launching Host Collector For: '" . $host['description'] . '[' . $host['hostname'] . "]'\n";
					process_host($host['host_id'], $seed, $key);
					usleep(10000);

					break;
				} else {
					sleep(1);
				}
			}
		}
	}

	// taking a break cause for slow systems slow
	sleep(5);

	print "NOTE: All Hosts Launched, proceeding to wait for completion\n";

	// wait for all processes to end or max run time
	while (true) {
		$processes_left = db_fetch_cell_prepared('SELECT count(*) FROM plugin_mikrotik_processes WHERE taskid = ?', [$seed]);
		$pl             = db_fetch_cell('SELECT count(*) FROM plugin_mikrotik_processes');

		if ($processes_left == 0) {
			print "NOTE: All Processes Complete, Exiting\n";

			break;
		} else {
			print "NOTE: Waiting on '$processes_left' Processes\n";
			sleep(2);
		}
	}

	print "NOTE: Updating Last Run Statistics\n";

	// Update the last runtimes
	// All time/dates will be stored in timestamps;
	// Get Collector Lastrun Information
	$storage_lastrun      = read_config_option('mikrotik_storage_lastrun');
	$trees_lastrun        = read_config_option('mikrotik_trees_lastrun');
	$users_lastrun        = read_config_option('mikrotik_users_lastrun');
	$queues_lastrun       = read_config_option('mikrotik_queues_lastrun');
	$interfaces_lastrun   = read_config_option('mikrotik_interfaces_lastrun');
	$processor_lastrun    = read_config_option('mikrotik_processor_lastrun');
	$wireless_reg_lastrun = read_config_option('mikrotik_wireless_reg_lastrun');

	// Get Collection Frequencies (in seconds)
	$storage_freq        = read_config_option('mikrotik_storage_freq');
	$processor_freq      = read_config_option('mikrotik_processor_freq');
	$trees_freq          = read_config_option('mikrotik_trees_freq');
	$users_freq          = read_config_option('mikrotik_users_freq');
	$queues_freq         = read_config_option('mikrotik_queues_freq');
	$interfaces_freq     = read_config_option('mikrotik_interfaces_freq');
	$wireless_reg_freq   = read_config_option('mikrotik_wireless_reg_freq');

	// set the collector statistics
	if (runCollector($start, $storage_lastrun, $storage_freq)) {
		set_config_option('mikrotik_storage_lastrun', $start);
	}

	if (runCollector($start, $trees_lastrun, $trees_freq)) {
		set_config_option('mikrotik_trees_lastrun', $start);

		// for users that are active, increment data
		db_execute_prepared('UPDATE plugin_mikrotik_trees
			SET curBytes=IF(prevBytes>0 AND bytes>prevBytes,(bytes-prevBytes)/?,0),
			curPackets=IF(prevPackets>0 AND packets>prevPackets,(packets-prevPackets)/?,0),
			curHCBytes=IF(prevHCBytes>0 AND HCBytes>prevHCBytes,(HCBytes-prevHCBytes)/?,0)
			WHERE present=1',
			array_fill(0, 3, mikrotik_rate_interval($start, $trees_lastrun, $trees_freq)));

		// for users that are active, store previous data
		db_execute('UPDATE plugin_mikrotik_trees
			SET prevBytes=bytes,
			prevPackets=packets,
			prevHCBytes=HCBytes
			WHERE present=1');

		mikrotik_rate_reset_stale('plugin_mikrotik_trees', ['Bytes', 'Packets', 'HCBytes'], $collect_start);

		// for users that are inactive, clear information
		db_execute('UPDATE plugin_mikrotik_trees
			SET bytes=0, packets=0, HCBytes=0,
			curBytes=0, curPackets=0, curHCBytes=0,
			prevBytes=0, prevPackets=0, prevHCBytes=0
			WHERE present=0');
	}

	if (runCollector($start, $users_lastrun, $users_freq)) {
		set_config_option('mikrotik_users_lastrun', $start);

		// for users that are active, increment data
		db_execute_prepared('UPDATE plugin_mikrotik_users
			SET curBytesIn=IF(prevBytesIn>0 AND bytesIn>prevBytesIn,(bytesIn-prevBytesIn)/?,0),
			curBytesOut=IF(prevBytesOut>0 AND bytesOut>prevBytesOut,(bytesOut-prevBytesOut)/?,0),
			curPacketsIn=IF(prevPacketsIn>0 AND packetsIn>prevPacketsIn,(packetsIn-prevPacketsIn)/?,0),
			curPacketsOut=IF(prevPacketsOut>0 AND packetsOut>prevPacketsOut,(packetsOut-prevPacketsOut)/?,0)
			WHERE present=1',
			array_fill(0, 4, mikrotik_rate_interval($start, $users_lastrun, $users_freq)));

		// for users that are active, store previous data
		db_execute('UPDATE plugin_mikrotik_users
			SET prevBytesIn=bytesIn,
			prevBytesOut=bytesOut,
			prevPacketsIn=packetsIn,
			prevPacketsOut=packetsOut
			WHERE present=1');

		mikrotik_rate_reset_stale('plugin_mikrotik_users', ['BytesIn', 'BytesOut', 'PacketsIn', 'PacketsOut'], $collect_start);

		// for users that are inactive, clear information
		db_execute('UPDATE plugin_mikrotik_users
			SET bytesIn=0, bytesOut=0, packetsIn=0, packetsOut=0,
			curBytesIn=0, curBytesOut=0, curPacketsIn=0, curPacketsOut=0,
			prevBytesIn=0, prevBytesOut=0, prevPacketsIn=0, prevPacketsOut=0,
			connectTime=0
			WHERE present=0 AND userType=0');
	}

	if (runCollector($start, $wireless_reg_lastrun, $wireless_reg_freq)) {
		set_config_option('mikrotik_wireless_reg_lastrun', $start);

		// for users that are active, increment data
		db_execute_prepared('UPDATE plugin_mikrotik_wireless_registrations
			SET curTxBytes=IF(prevTxBytes>0 AND TxBytes>prevTxBytes,(TxBytes-prevTxBytes)/?,0),
			curRxBytes=IF(prevRxBytes>0 AND RxBytes>prevRxBytes,(RxBytes-prevRxBytes)/?,0),
			curTxPackets=IF(prevTxPackets>0 AND TxPackets>prevTxPackets,(TxPackets-prevTxPackets)/?,0),
			curRxPackets=IF(prevRxPackets>0 AND RxPackets>prevRxPackets,(RxPackets-prevRxPackets)/?,0)
			WHERE present=1',
			array_fill(0, 4, mikrotik_rate_interval($start, $wireless_reg_lastrun, $wireless_reg_freq)));

		// for users that are active, store previous data
		db_execute('UPDATE plugin_mikrotik_wireless_registrations
			SET prevTxBytes=TxBytes,
			prevRxBytes=RxBytes,
			prevTxPackets=TxPackets,
			prevRxPackets=RxPackets
			WHERE present=1');

		mikrotik_rate_reset_stale('plugin_mikrotik_wireless_registrations', ['TxBytes', 'RxBytes', 'TxPackets', 'RxPackets'], $collect_start);

		// for users that are inactive, clear information
		db_execute('UPDATE plugin_mikrotik_wireless_registrations
			SET TxBytes=0, TxPackets=0, RxBytes=0, RxPackets=0,
			curTxBytes=0, curTxPackets=0, curRxBytes=0, curRxPackets=0,
			prevTxBytes=0, prevTxPackets=0, prevRxBytes=0, prevRxPackets=0,
			Uptime=0
			WHERE present=0');
	}

	if (runCollector($start, $processor_lastrun, $processor_freq)) {
		set_config_option('mikrotik_processor_lastrun', $start);
	}

	if (runCollector($start, $interfaces_lastrun, $interfaces_freq)) {
		global $mikrotikInterfaces;

		set_config_option('mikrotik_interfaces_lastrun', $start);

		$interval = mikrotik_rate_interval($start, $interfaces_lastrun, $interfaces_freq);
		$sql      = '';
		$params   = [];

		foreach ($mikrotikInterfaces as $key => $oid) {
			if ($key == 'index') {
				continue;
			}

			if ($key == 'name') {
				continue;
			}

			$sql .= (strlen($sql) ? ',' : '') . 'cur' . $key . '=IF(prev' . $key . '>0 AND ' . $key . '>prev' . $key . ',(' . $key . '-prev' . $key . ')/?,0)';
			$params[] = $interval;
		}

		// for users that are active, increment data
		db_execute_prepared("UPDATE plugin_mikrotik_interfaces SET $sql WHERE present=1", $params);

		$sql = '';

		foreach ($mikrotikInterfaces as $key => $oid) {
			if ($key == 'index') {
				continue;
			}

			if ($key == 'name') {
				continue;
			}

			$sql .= (strlen($sql) ? ',' : '') . 'prev' . $key . '=' . $key;
		}

		// for users that are active, store previous data
		db_execute("UPDATE plugin_mikrotik_interfaces SET $sql WHERE present=1");

		mikrotik_rate_reset_stale('plugin_mikrotik_interfaces', array_values(array_diff(array_keys($mikrotikInterfaces), ['index', 'name'])), $collect_start);

		$sql = '';

		foreach ($mikrotikInterfaces as $key => $oid) {
			if ($key == 'index') {
				continue;
			}

			if ($key == 'name') {
				continue;
			}

			$sql .= (strlen($sql) ? ',' : '') . $key . '=0, cur' . $key . '=0, prev' . $key . '=0';
		}

		// for users that are inactive, clear information
		db_execute("UPDATE plugin_mikrotik_interfaces SET $sql WHERE present=0");
	}

	if (runCollector($start, $queues_lastrun, $queues_freq)) {
		set_config_option('mikrotik_queues_lastrun', $start);

		// for users that are active, increment data
		db_execute_prepared('UPDATE plugin_mikrotik_queues
			SET curBytesIn=IF(prevBytesIn>0 AND bytesIn>prevBytesIn,(bytesIn-prevBytesIn)/?,0),
			curBytesOut=IF(prevBytesOut>0 AND bytesOut>prevBytesOut,(bytesOut-prevBytesOut)/?,0),
			curPacketsIn=IF(prevPacketsIn>0 AND packetsIn>prevPacketsIn,(packetsIn-prevPacketsIn)/?,0),
			curPacketsOut=IF(prevPacketsOut>0 AND packetsOut>prevPacketsOut,(packetsOut-prevPacketsOut)/?,0),
			curQueuesIn=IF(prevQueuesIn>0 AND queuesIn>prevQueuesIn,(queuesIn-prevQueuesIn)/?,0),
			curQueuesOut=IF(prevQueuesOut>0 AND queuesOut>prevQueuesOut,(queuesOut-prevQueuesOut)/?,0),
			curDroppedIn=IF(prevDroppedIn>0 AND droppedIn>prevDroppedIn,(droppedIn-prevDroppedIn)/?,0),
			curDroppedOut=IF(prevDroppedOut>0 AND droppedOut>prevDroppedOut,(droppedOut-prevDroppedOut)/?,0)
			WHERE present=1',
			array_fill(0, 8, mikrotik_rate_interval($start, $queues_lastrun, $queues_freq)));

		// for users that are active, store previous data
		db_execute('UPDATE plugin_mikrotik_queues
			SET prevBytesIn=bytesIn,
			prevBytesOut=bytesOut,
			prevPacketsIn=packetsIn,
			prevPacketsOut=packetsOut,
			prevQueuesIn=QueuesIn,
			prevQueuesOut=QueuesOut,
			prevDroppedIn=DroppedIn,
			prevDroppedOut=DroppedOut
			WHERE present=1');

		mikrotik_rate_reset_stale('plugin_mikrotik_queues', ['BytesIn', 'BytesOut', 'PacketsIn', 'PacketsOut', 'QueuesIn', 'QueuesOut', 'DroppedIn', 'DroppedOut'], $collect_start);

		// for users that are inactive, clear information
		db_execute('UPDATE plugin_mikrotik_queues
			SET bytesIn=0, bytesOut=0, packetsIn=0, packetsOut=0, queuesIn=0, queuesOut=0, droppedIn=0, droppedOut=0,
			curBytesIn=0, curBytesOut=0, curPacketsIn=0, curPacketsOut=0, curQueuesIn=0, curQueuesOut=0, curDroppedIn=0, curDroppedOut=0,
			prevBytesIn=0, prevBytesOut=0, prevPacketsIn=0, prevPacketsOut=0, prevQueuesIn=0, prevQueuesOut=0, prevDroppedIn=0, prevDroppedOut=0
			WHERE present=0');
	}

	if (read_config_option('mikrotik_autopurge') == 'on') {
		print "NOTE: Auto Purging Hosts\n";

		$dead_hosts = db_fetch_assoc('SELECT host_id FROM plugin_mikrotik_system AS hr
			LEFT JOIN host AS h
			ON h.id=hr.host_id
			WHERE h.id IS NULL');

		if (cacti_sizeof($dead_hosts)) {
			foreach ($dead_hosts as $host) {
				db_execute_prepared('DELETE FROM plugin_mikrotik_processor WHERE host_id = ?', [$host['host_id']]);
				db_execute_prepared('DELETE FROM plugin_mikrotik_system WHERE host_id = ?', [$host['host_id']]);
				db_execute_prepared('DELETE FROM plugin_mikrotik_trees WHERE host_id = ?', [$host['host_id']]);
				db_execute_prepared('DELETE FROM plugin_mikrotik_users WHERE host_id = ?', [$host['host_id']]);
				db_execute_prepared('DELETE FROM plugin_mikrotik_queues WHERE host_id = ?', [$host['host_id']]);
				print "Purging Host with ID '" . $host['host_id'] . "'\n";
			}
		}
	}

	print "NOTE: Updating Summary Statistics for Each Host\n";

	// update some statistics in system
	$stats = db_fetch_assoc('SELECT h.id AS host_id,
		h.status AS host_status,
		AVG(`load`) AS cpuPercent,
		COUNT(`load`) AS numCpus
		FROM host AS h
		INNER JOIN plugin_mikrotik_system AS hrs
		ON h.id=hrs.host_id
		LEFT JOIN plugin_mikrotik_processor AS hrp
		ON hrp.host_id=hrs.host_id
		GROUP BY h.id, h.status');

	if (cacti_sizeof($stats)) {
		$sql_insert = '';

		$sql_prefix = 'INSERT INTO plugin_mikrotik_system
			(host_id, host_status, cpuPercent, numCpus) VALUES ';

		$sql_suffix = ' ON DUPLICATE KEY UPDATE
			host_status=VALUES(host_status),
			cpuPercent=VALUES(cpuPercent),
			numCpus=VALUES(numCpus)';

		$j = 0;

		foreach ($stats as $s) {
			$sql_insert .= (strlen($sql_insert) ? ', ' : '') . '(' .
				$s['host_id'] . ', ' .
				$s['host_status'] . ', ' .
				(!empty($s['cpuPercent']) ? $s['cpuPercent'] : '0') . ', ' .
				(!empty($s['numCpus']) ? $s['numCpus'] : '0') . ')';

			$j++;

			if (($j % 200) == 0) {
				db_execute($sql_prefix . $sql_insert . $sql_suffix);
				$sql_insert = '';
			}
		}

		if (strlen($sql_insert)) {
			db_execute($sql_prefix . $sql_insert . $sql_suffix);
		}
	}

	// update the memory information
	db_execute('INSERT INTO plugin_mikrotik_system
		(host_id, memSize, memUsed, diskSize, diskUsed)
		SELECT host_id,
		SUM(CASE WHEN description="main memory" THEN size * allocationUnits ELSE 0 END) AS memSize,
		SUM(CASE WHEN description="main memory" THEN (used / size) * 100 ELSE 0 END) AS memUsed,
		SUM(CASE WHEN description="system disk" THEN size * allocationUnits ELSE 0 END) AS diskSize,
		SUM(CASE WHEN description="system disk" THEN (used / size) * 100 ELSE 0 END) AS diskUsed
		FROM plugin_mikrotik_storage
		WHERE description IN("main memory", "system disk")
		GROUP BY host_id
		ON DUPLICATE KEY UPDATE
			memSize=VALUES(memSize),
			memUsed=VALUES(memUsed),
			diskSize=VALUES(diskSize),
			diskUsed=VALUES(diskUsed)');

	// update the user information
	db_execute('INSERT INTO plugin_mikrotik_system
		(host_id, users)
		SELECT host_id,
		COUNT(name) AS users
		FROM plugin_mikrotik_users
		WHERE present=1
		GROUP BY host_id
		ON DUPLICATE KEY UPDATE
			users=VALUES(users)');

	// update the maxProcesses information
	db_execute('UPDATE plugin_mikrotik_system SET maxProcesses=processes WHERE processes>maxProcesses');

	print "NOTE: Detecting Host Types Based Upon Host Types Table\n";

	// for hosts that are down, clear information
	db_execute('UPDATE plugin_mikrotik_system
		SET users=0, cpuPercent=0, processes=0, memUsed=0, diskUsed=0, uptime=0, sysUptime=0
		WHERE host_status IN (0,1)');

	// Clear tables when disabled
	if ($storage_freq == -1) {
		db_execute('TRUNCATE plugin_mikrotik_storage');
	} else {
		db_execute('DELETE FROM plugin_mikrotik_storage WHERE host_id NOT IN (SELECT id FROM host)');
	}

	if ($processor_freq == -1) {
		db_execute('TRUNCATE plugin_mikrotik_processor');
	} else {
		db_execute('DELETE FROM plugin_mikrotik_processor WHERE host_id NOT IN (SELECT id FROM host)');
	}

	if ($trees_freq == -1) {
		db_execute('TRUNCATE plugin_mikrotik_trees');
	} else {
		db_execute('DELETE FROM plugin_mikrotik_trees WHERE host_id NOT IN (SELECT id FROM host)');
	}

	if ($users_freq == -1) {
		db_execute('TRUNCATE plugin_mikrotik_users');
	} else {
		db_execute('DELETE FROM plugin_mikrotik_users WHERE host_id NOT IN (SELECT id FROM host)');
	}

	if ($queues_freq == -1) {
		db_execute('TRUNCATE plugin_mikrotik_queues');
	} else {
		db_execute('DELETE FROM plugin_mikrotik_queues WHERE host_id NOT IN (SELECT id FROM host)');
	}

	if ($interfaces_freq == -1) {
		db_execute('TRUNCATE plugin_mikrotik_interfaces');
	} else {
		db_execute('DELETE FROM plugin_mikrotik_interfaces WHERE host_id NOT IN (SELECT id FROM host)');
	}

	// prune old tables of orphan hosts
	db_execute('DELETE FROM plugin_mikrotik_system WHERE host_id NOT IN (SELECT id FROM host)');
	db_execute('DELETE FROM plugin_mikrotik_system_health WHERE host_id NOT IN (SELECT id FROM host)');

	// take time and log performance data
	$end = microtime(true);

	$interfaces = db_fetch_cell('SELECT count(*) FROM plugin_mikrotik_interfaces WHERE present=1');
	$queues     = db_fetch_cell('SELECT count(*) FROM plugin_mikrotik_queues WHERE present=1');
	$users      = db_fetch_cell('SELECT count(*) FROM plugin_mikrotik_users WHERE present=1');
	$trees      = db_fetch_cell('SELECT count(*) FROM plugin_mikrotik_trees WHERE present=1');
	$waps       = db_fetch_cell('SELECT count(*) FROM plugin_mikrotik_wireless_aps WHERE present=1');
	$wreg       = db_fetch_cell('SELECT count(*) FROM plugin_mikrotik_wireless_registrations WHERE present=1');

	$cacti_stats = sprintf(
		'Time:%0.2f Processes:%s Hosts:%s Interfaces:%s Queues:%s Users:%s Trees:%s Waps:%s Wreg:%s',
		$end - $start,
		$concurrent_processes,
		cacti_sizeof($hosts),
		$interfaces,
		$queues,
		$users,
		$trees,
		$waps,
		$wreg
	);

	// log to the database
	set_config_option('stats_mikrotik', $cacti_stats);

	// log to the logfile
	cacti_log('MIKROTIK STATS: ' . $cacti_stats , true, 'SYSTEM');
	print "NOTE: MikroTik Polling Completed, $cacti_stats\n";

	// launch the graph creation process
	process_graphs();
	// @codeCoverageIgnoreEnd
}

/**
 * Launches a background poller_mikrotik.php worker process to collect
 * data for a single host. Called from process_hosts() for each
 * discovered MikroTik device, respecting the configured concurrency
 * limit.
 *
 * @param int   $host_id The host id to collect data for.
 * @param mixed $seed    The current run's seed value, used to tag the
 *                       launched process.
 * @param mixed $key     The placeholder process-lock key to pass
 *                       through so the worker can remove it once it
 *                       registers its own lock.
 *
 * @return void
 *
 * @global array $config   Cacti global configuration array; used to
 *                         resolve the PHP binary and this plugin's
 *                         poller script path.
 * @global bool  $debug    Whether debug output is enabled, propagated
 *                         to the worker via '--debug'.
 * @global float $start    The current run's start time, propagated to
 *                         the worker via '--start'.
 * @global bool  $forcerun Whether this run was forced, propagated to
 *                         the worker via '--force'.
 */
function process_host(int $host_id, $seed, $key): void {
	// @codeCoverageIgnoreStart
	// Exercised through mikrotik_test_load_function() in tests/Unit; Clover
	// cannot map eval()'d lines back to this file.
	global $config, $debug, $start, $forcerun;

	exec_background(read_config_option('path_php_binary'),' -q ' .
		cacti_escapeshellarg($config['base_path'] . '/plugins/mikrotik/poller_mikrotik.php') .
		' --host-id=' . $host_id .
		' --start=' . $start .
		' --seed=' . $seed .
		' --key=' . $key .
		($forcerun ? ' --force' : '') .
		($debug ? ' --debug' : ''));
	// @codeCoverageIgnoreEnd
}

/**
 * Launches a background poller_graphs.php process to run graph
 * automation once all per-host data collection has completed. Called
 * from process_hosts() at the end of a collection cycle.
 *
 * @return void
 *
 * @global array $config   Cacti global configuration array; used to
 *                         resolve the PHP binary and poller_graphs.php
 *                         path.
 * @global bool  $debug    Whether debug output is enabled, propagated
 *                         via '--debug'.
 * @global float $start    Reserved/declared for parity with
 *                         process_host(); not used directly here.
 * @global bool  $forcerun Whether this run was forced, propagated via
 *                         '--force'.
 */
function process_graphs(): void {
	// @codeCoverageIgnoreStart
	// Exercised through mikrotik_test_load_function() in tests/Unit; Clover
	// cannot map eval()'d lines back to this file.
	global $config, $debug, $start, $forcerun;

	exec_background(read_config_option('path_php_binary'),' -q ' .
		cacti_escapeshellarg($config['base_path'] . '/plugins/mikrotik/poller_graphs.php') .
		($forcerun ? ' --force' : '') .
		($debug ? ' --debug' : ''));
	// @codeCoverageIgnoreEnd
}

/**
 * Runs the full set of per-host MikroTik collectors for a single device
 * (system info, users, storage, trees, queues, interfaces, wireless
 * APs/registrations, processor, and DNS/DHCP/list details), each only
 * when its own configured collection interval is due, skipping
 * everything beyond system info if the device is detected as down.
 * Called from this script's main flow when run with a specific
 * '--host-id' (i.e. as a per-host worker launched by process_host()).
 *
 * @param int $host_id The host id to collect data for.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to load
 *                       the MikroTik SNMP MIB when supported.
 * @global float $start  The current run's start time, used to decide
 *                       which sub-collectors are due.
 * @global mixed $seed   The current run's seed value, used to register
 *                       this worker's process lock.
 * @global mixed $key    The placeholder process-lock key from the
 *                       launching process_host() call, removed once
 *                       this worker registers its own lock.
 */
function checkHost(int $host_id): void {
	// @codeCoverageIgnoreStart
	// Runs only inside the CLI poller (see tests/Integration/MikrotikE2eTest.php).
	global $config, $start, $seed, $key;

	// All time/dates will be stored in timestamps;
	// Get Collector Lastrun Information
	$storage_lastrun      = read_config_option('mikrotik_storage_lastrun');
	$trees_lastrun        = read_config_option('mikrotik_trees_lastrun');
	$users_lastrun        = read_config_option('mikrotik_users_lastrun');
	$queues_lastrun       = read_config_option('mikrotik_queues_lastrun');
	$interfaces_lastrun   = read_config_option('mikrotik_interfaces_lastrun');
	$list_lastrun         = read_config_option('mikrotik_list_lastrun');
	$processor_lastrun    = read_config_option('mikrotik_processor_lastrun');
	$wireless_aps_lastrun = read_config_option('mikrotik_wireless_aps_lastrun');
	$wireless_reg_lastrun = read_config_option('mikrotik_wireless_reg_lastrun');

	// Get Collection Frequencies (in seconds)
	$storage_freq       = read_config_option('mikrotik_storage_freq');
	$trees_freq         = read_config_option('mikrotik_trees_freq');
	$users_freq         = read_config_option('mikrotik_users_freq');
	$queues_freq        = read_config_option('mikrotik_queues_freq');
	$interfaces_freq    = read_config_option('mikrotik_interfaces_freq');
	$list_freq          = read_config_option('mikrotik_dns_dhcp_list_freq');
	$processor_freq     = read_config_option('mikrotik_processor_freq');
	$wireless_aps_freq  = read_config_option('mikrotik_wireless_aps_freq');
	$wireless_reg_freq  = read_config_option('mikrotik_wireless_reg_freq');

	// remove the key process and insert the set a process lock
	if (!empty($key)) {
		db_execute_prepared('DELETE FROM plugin_mikrotik_processes WHERE pid = ?', [$key]);
	}
	db_execute_prepared('REPLACE INTO plugin_mikrotik_processes (pid, taskid) VALUES (?, ?)', [getmypid(), $seed]);

	// obtain host information
	$host = db_fetch_row_prepared('SELECT * FROM host WHERE id = ?', [$host_id]);

	if (!is_array($host)) {
		db_execute_prepared('DELETE FROM plugin_mikrotik_processes WHERE pid = ?', [getmypid()]);
		return;
	}

	if (function_exists('snmp_read_mib')) {
		debug('Function snmp_read_mib() EXISTS!');
		// @codeCoverageIgnoreEnd
		// @codeCoverageIgnoreStart
		// MIB name resolution only; not exercisable in the isolated unit
		// process. RouterOS 7 is the current default series.
		snmp_read_mib($config['base_path'] . '/plugins/mikrotik/mikrotik-7.mib');
		// @codeCoverageIgnoreEnd
	} else {
		putenv('MIBS=all');
	}

	$system_up = collect_system($host);

	if (!$system_up) {
		cacti_log('MikroTik System: ' . $host['id'] . ' Is down and will not be interrogated');
	} else {
		if (runCollector($start, $users_lastrun, $users_freq)) {
			// @codeCoverageIgnoreStart
			// The API method falls back to SNMP when the device has no working API access.
			if (read_config_option('mikrotik_users_method') != 'api' || !collect_users_api($host)) {
				collect_users($host);
			}
			// @codeCoverageIgnoreEnd

			$time_to_live   = read_config_option('mikrotik_user_exclusion_ttl');
			$user_exclusion = read_config_option('mikrotik_user_exclusion');

			if (empty($time_to_live)) {
				$time_to_live = 3600;

				set_config_option('mikrotik_user_exclusion_ttl', $time_to_live);
			}

			if ($user_exclusion != '') {
				// Remove old records
				db_execute_prepared('DELETE FROM plugin_mikrotik_users
					WHERE userType = 0
					AND name RLIKE ?
					AND present = 0
					AND host_id = ?
					AND last_seen < FROM_UNIXTIME(UNIX_TIMESTAMP() - ?)',
					[$user_exclusion, $host['id'], $time_to_live]);
			} else {
				// Remove old records
				db_execute_prepared('DELETE FROM plugin_mikrotik_users
					WHERE userType = 0
					AND present = 0
					AND host_id = ?
					AND last_seen < FROM_UNIXTIME(UNIX_TIMESTAMP() - ?)',
					[$host['id'], $time_to_live]);
			}
		}

		if (runCollector($start, $trees_lastrun, $trees_freq)) {
			collect_trees($host);
		}

		if (runCollector($start, $queues_lastrun, $queues_freq)) {
			collect_queues($host);
			// @codeCoverageIgnoreStart
			mikrotik_queue_renames($host);
			// @codeCoverageIgnoreEnd
			collect_pppoe_users_api($host);
		}

		if (runCollector($start, $interfaces_lastrun, $interfaces_freq)) {
			collect_interfaces($host);
		}

		if (runCollector($start, $list_lastrun, $list_freq)) {
			set_config_option('mikrotik_list_lasrun', $start);

			collect_dhcp_details($host);
			collect_dns_details($host);
			collect_list_details($host);

			// @codeCoverageIgnoreStart
			prune_wireless_registrations($host);
			// @codeCoverageIgnoreEnd
		}

		if (runCollector($start, $processor_lastrun, $processor_freq)) {
			collect_processor($host);
		}

		if (runCollector($start, $storage_lastrun, $storage_freq)) {
			collect_storage($host);
		}

		// @codeCoverageIgnoreStart
		// RouterOS v7 moved wireless onto the WifiWave2 (/interface/wifi)
		// driver, which no longer populates the legacy wireless SNMP tables
		// (mtxrWlApTable/mtxrWlRtabTable). For v7+ devices collect the AP and
		// registration data through the RouterOS API instead, falling back to
		// SNMP when the API is unavailable; pre-v7 devices keep using SNMP.
		$routeros_version = db_fetch_cell_prepared('SELECT licVersion
			FROM plugin_mikrotik_system
			WHERE host_id = ?',
			[$host['id']]);

		$use_wireless_api = mikrotik_version_is_seven_plus($routeros_version);

		if (runCollector($start, $wireless_aps_lastrun, $wireless_aps_freq)) {
			if (!$use_wireless_api || !collect_wireless_aps_api($host)) {
				collect_wireless_aps($host);
			}
		}

		if (runCollector($start, $wireless_reg_lastrun, $wireless_reg_freq)) {
			if (!$use_wireless_api || !collect_wireless_reg_api($host)) {
				collect_wireless_reg($host);
				mikrotik_resolve_wireless_client_names($host);
			}
		}
		// @codeCoverageIgnoreEnd

		if (!function_exists('snmp_read_mib')) {
			putenv('MIBS=');
		}
	}

	// @codeCoverageIgnoreStart
	// remove the process lock
	db_execute_prepared('DELETE FROM plugin_mikrotik_processes WHERE pid = ?', [getmypid()]);
	// @codeCoverageIgnoreEnd
}

/**
 * Queries a device's Host Resources System group, MIB-II system group,
 * and MikroTik-specific system/health OIDs via SNMP, maps the returned
 * values to their plugin_mikrotik_system/plugin_mikrotik_system_health
 * columns (parsing/normalizing date, uptime, and health metric scaling
 * along the way), and updates the device's rows with the collected
 * values. Called from checkHost() for every device, on every run, to
 * determine whether the device is reachable before running other
 * collectors.
 *
 * @param array $host Reference, the Cacti host row to collect data
 *                    for, providing SNMP connection settings.
 *
 * @return bool True if the device responded and was successfully
 *              collected, false if the initial SNMP walk failed
 *              (device considered down).
 *
 * @global array $mikrotikSystem Map of OID => plugin_mikrotik_system
 *                               column name, used to translate SNMP
 *                               results into database columns.
 * @global array $config         Cacti global configuration array
 *                               (declared but not directly used
 *                               here).
 */
function collect_system(array &$host): bool {
	// @codeCoverageIgnoreStart
	// Exercised through mikrotik_test_load_function() in tests/Unit; Clover
	// cannot map eval()'d lines back to this file.
	global $mikrotikSystem, $config;

	if (cacti_sizeof($host)) {
		// Collect system mib information first
		debug("Polling System from '" . $host['description'] . '[' . $host['hostname'] . "]'");
		$hostMib   = cacti_snmp_walk($host['hostname'], $host['snmp_community'], '.1.3.6.1.2.1.25.1', $host['snmp_version'],
			$host['snmp_username'], $host['snmp_password'],
			$host['snmp_auth_protocol'], $host['snmp_priv_passphrase'], $host['snmp_priv_protocol'],
			$host['snmp_context'], $host['snmp_port'], $host['snmp_timeout'],
			read_config_option('snmp_retries'), $host['max_oids'], SNMP_WEBUI, $host['snmp_engine_id']);

		if ($hostMib == false) {
			return false;
		}

		$systemMib = cacti_snmp_walk($host['hostname'], $host['snmp_community'], '.1.3.6.1.2.1.1', $host['snmp_version'],
			$host['snmp_username'], $host['snmp_password'],
			$host['snmp_auth_protocol'], $host['snmp_priv_passphrase'], $host['snmp_priv_protocol'],
			$host['snmp_context'], $host['snmp_port'], $host['snmp_timeout'],
			read_config_option('snmp_retries'), $host['max_oids'], SNMP_WEBUI, $host['snmp_engine_id']);

		$hostMib = array_merge($hostMib, $systemMib);

		$set_string = '';
		$params     = [];

		// Locate the values names
		if (cacti_sizeof($hostMib)) {
			foreach ($hostMib as $mib) {
				// do some cleanup
				if (substr($mib['oid'], 0, 1) != '.') {
					$mib['oid'] = '.' . trim($mib['oid']);
				}

				if (substr($mib['value'], 0, 4) == 'OID:') {
					$mib['value'] = str_replace('OID:', '', $mib['value']);
				}

				$key = array_search($mib['oid'], $mikrotikSystem, true);

				if ($key == 'date') {
					$mib['value'] = mikrotik_dateParse($mib['value']);
				} elseif ($key == 'uptime') {
					[$days, $hours, $minutes, $seconds] = explode(':', $mib['value']);
					$mib['value']                       = (((int) $days * 86400) + ((int) $hours * 3600) + ((int) $minutes * 60) + (int) $seconds) * 100;
				}

				if (!empty($key)) {
					$set_string .= (strlen($set_string) ? ',' : '') . $key . ' = ?';
					$params[] = trim($mib['value'], ' "');
				}
			}
		}

		// Update the values
		if (strlen($set_string)) {
			$params[] = $host['id'];

			db_execute_prepared("UPDATE plugin_mikrotik_system SET $set_string WHERE host_id = ?", $params);
		}

		// system mibs
		$tikInfoOIDs = [
			'softwareId'            => '.1.3.6.1.4.1.14988.1.1.4.1.0',
			'licVersion'            => '.1.3.6.1.4.1.14988.1.1.4.4.0',
			'firmwareVersion'       => '.1.3.6.1.4.1.14988.1.1.7.4.0',
			'firmwareVersionLatest' => '.1.3.6.1.4.1.14988.1.1.7.7.0',
			'serialNumber'          => '.1.3.6.1.4.1.14988.1.1.7.3.0'
		];

		foreach ($tikInfoOIDs as $key => $oid) {
			$tikInfoData[$key] = cacti_snmp_get($host['hostname'], $host['snmp_community'], $oid, $host['snmp_version'],
				$host['snmp_username'], $host['snmp_password'],
				$host['snmp_auth_protocol'], $host['snmp_priv_passphrase'], $host['snmp_priv_protocol'],
				$host['snmp_context'], $host['snmp_port'], $host['snmp_timeout'],
				read_config_option('snmp_retries'), SNMP_WEBUI, $host['snmp_engine_id']);

			db_execute_prepared("UPDATE plugin_mikrotik_system SET $key = ? WHERE host_id = ?", [$tikInfoData[$key], $host['id']]);
		}

		// Load the MikroTik MIB to get good values
		putenv('MIBS=All');

		// health oids
		//
		// RouterOS 7 reports health through the dynamic mtxrGaugeTable
		// (mtxrHealth.100), keyed by sensor name so a device can expose any
		// number of temperature/fan/voltage/current/power sensors. The fixed
		// mtxrHealth.1..18 scalars below are mostly empty on v7 hardware, so
		// for v7+ collect the gauge table (storing every sensor and overlaying
		// the well-known single-instance ones onto the legacy health columns)
		// and only fall back to the fixed scalars when the gauge table is
		// unavailable; pre-7.x devices keep using the fixed scalars.
		// @codeCoverageIgnoreEnd
		// @codeCoverageIgnoreStart
		if (mikrotik_version_is_seven_plus($tikInfoData['licVersion'] ?? '') && collect_health_gauge($host)) {
			return true;
		}
		// @codeCoverageIgnoreEnd
		// @codeCoverageIgnoreStart

		$tikHealthOIDs = [
			'HlCoreVoltage'            => '.1.3.6.1.4.1.14988.1.1.3.1.0',
			'HlThreeDotThreeVoltage'   => '.1.3.6.1.4.1.14988.1.1.3.2.0',
			'HlFiveVoltage'            => '.1.3.6.1.4.1.14988.1.1.3.3.0',
			'HlTwelveVoltage'          => '.1.3.6.1.4.1.14988.1.1.3.4.0',
			'HlSensorTemperature'      => '.1.3.6.1.4.1.14988.1.1.3.5.0',
			'HlCpuTemperature'         => '.1.3.6.1.4.1.14988.1.1.3.6.0',
			'HlBoardTemperature'       => '.1.3.6.1.4.1.14988.1.1.3.7.0',
			'HlVoltage'                => '.1.3.6.1.4.1.14988.1.1.3.8.0',
			'HlActiveFan'              => '.1.3.6.1.4.1.14988.1.1.3.9.0',
			'HlTemperature'            => '.1.3.6.1.4.1.14988.1.1.3.10.0',
			'HlProcessorTemperature'   => '.1.3.6.1.4.1.14988.1.1.3.11.0',
			'HlPower'                  => '.1.3.6.1.4.1.14988.1.1.3.12.0',
			'HlCurrent'                => '.1.3.6.1.4.1.14988.1.1.3.13.0',
			'HlProcessorFrequency'     => '.1.3.6.1.4.1.14988.1.1.3.14.0',
			'HlPowerSupplyState'       => '.1.3.6.1.4.1.14988.1.1.3.15.0',
			'HlBackupPowerSupplyState' => '.1.3.6.1.4.1.14988.1.1.3.16.0',
			'HlFanSpeed1'              => '.1.3.6.1.4.1.14988.1.1.3.17.0',
			'HlFanSpeed2'              => '.1.3.6.1.4.1.14988.1.1.3.18.0'
		];

		$healthMibs = cacti_snmp_walk($host['hostname'], $host['snmp_community'], '.1.3.6.1.4.1.14988.1.1.3', $host['snmp_version'],
			$host['snmp_username'], $host['snmp_password'],
			$host['snmp_auth_protocol'], $host['snmp_priv_passphrase'], $host['snmp_priv_protocol'],
			$host['snmp_context'], $host['snmp_port'], $host['snmp_timeout'],
			read_config_option('snmp_retries'), $host['max_oids'], SNMP_WEBUI, $host['snmp_engine_id']);

		$set_string = '';
		$params     = [];

		// Locate the values names
		if (cacti_sizeof($healthMibs)) {
			foreach ($healthMibs as $mib) {
				// do some cleanup
				if (substr($mib['oid'], 0, 1) != '.') {
					$mib['oid'] = '.' . trim($mib['oid']);
				}

				if (substr($mib['value'], 0, 4) == 'OID:') {
					$mib['value'] = str_replace('OID:', '', $mib['value']);
				}

				$key = array_search($mib['oid'], $tikHealthOIDs, true);

				// Attempt to Compensate for missing MikroTik MIB
				if ($key == 'HlCoreVoltage') {
					if ($mib['value'] > 150) {
						$mib['value'] /= 10;
					}
				} elseif ($key == 'HlThreeDotThreeVoltage') {
					if ($mib['value'] > 10) {
						$mib['value'] /= 10;
					}
				} elseif ($key == 'HlFiveVoltage') {
					if ($mib['value'] > 10) {
						$mib['value'] /= 10;
					}
				} elseif ($key == 'HlTwelveVoltage') {
					if ($mib['value'] > 40) {
						$mib['value'] /= 10;
					}
				} elseif ($key == 'HlSensorTemperature') {
					if ($mib['value'] > 100) {
						$mib['value'] /= 10;
					}
				} elseif ($key == 'HlCpuTemperature') {
					if ($mib['value'] > 100) {
						$mib['value'] /= 10;
					}
				} elseif ($key == 'HlBoardTemperature') {
					if ($mib['value'] > 100) {
						$mib['value'] /= 10;
					}
				} elseif ($key == 'HlVoltage') {
					if ($mib['value'] > 150) {
						$mib['value'] /= 10;
					}
				} elseif ($key == 'HlTemperature') {
					if ($mib['value'] > 100) {
						$mib['value'] /= 10;
					}
				} elseif ($key == 'HlProcessorTemperature') {
					if ($mib['value'] > 100) {
						$mib['value'] /= 10;
					}
				} elseif ($key == 'HlPower') {
					if ($mib['value'] > 100) {
						$mib['value'] /= 10;
					}
				} elseif ($key == 'HlCurrent') {
					if ($mib['value'] > 100) {
						$mib['value'] /= 10;
					}
				}

				if (!empty($key)) {
					$set_string .= (strlen($set_string) ? ',' : '') . $key . ' = ?';
					$params[] = is_numeric($mib['value']) ? $mib['value'] : trim($mib['value'], ' "');
				}
			}
		}

		// Update the values
		if (strlen($set_string)) {
			$params[] = $host['id'];

			db_execute_prepared('INSERT IGNORE INTO plugin_mikrotik_system_health (host_id) VALUES (?)', [$host['id']]);
			db_execute_prepared("UPDATE plugin_mikrotik_system_health SET $set_string WHERE host_id = ?", $params);
		}

		return true;
	}

	return false;
	// @codeCoverageIgnoreEnd
}

/**
 * Maps a mtxrGaugeUnit enum value (from the RouterOS 7 mtxrGaugeTable) to
 * a short human-readable unit label. Called from collect_health_gauge().
 *
 * @param int $unit The mtxrGaugeUnit enum value
 *                  (1=celsius, 2=rpm, 3=dV, 4=dA, 5=dW, 6=status).
 *
 * @return string The unit label ('C', 'RPM', 'V', 'A', 'W', 'status'), or
 *                '' when the enum value is unknown.
 */
function mikrotik_gauge_unit_label(int $unit): string {
	// @codeCoverageIgnoreStart
	switch ($unit) {
		case 1:  return 'C';
		case 2:  return 'RPM';
		case 3:  return 'V';
		case 4:  return 'A';
		case 5:  return 'W';
		case 6:  return 'status';
		default: return '';
	}
	// @codeCoverageIgnoreEnd
}

/**
 * Scales a raw mtxrGaugeValue to its real-world value based on the
 * mtxrGaugeUnit enum: the dV/dA/dW units (3/4/5) are deci-units and are
 * divided by 10, while celsius/rpm/status are whole units. Called from
 * collect_health_gauge().
 *
 * @param int $rawValue The raw mtxrGaugeValue reading.
 * @param int $unit     The mtxrGaugeUnit enum value.
 *
 * @return float The scaled sensor value.
 */
function mikrotik_gauge_scale(int $rawValue, int $unit): float {
	// @codeCoverageIgnoreStart
	if ($unit === 3 || $unit === 4 || $unit === 5) {
		return $rawValue / 10;
	}

	return (float) $rawValue;
	// @codeCoverageIgnoreEnd
}

/**
 * Maps a well-known single-instance mtxrGaugeTable sensor name to the
 * legacy plugin_mikrotik_system_health column it corresponds to, so the
 * existing per-column health graph pipeline keeps working on RouterOS 7
 * devices. Returns null for names with no fixed-column equivalent (e.g.
 * additional/duplicate sensors on multi-sensor hardware), which are still
 * stored in plugin_mikrotik_health_sensors. Called from
 * collect_health_gauge().
 *
 * @param string $name The mtxrGaugeName sensor name (e.g. 'cpu-temperature').
 *
 * @return string|null The legacy health column name, or null.
 */
function mikrotik_gauge_health_column(string $name): ?string {
	// @codeCoverageIgnoreStart
	$map = [
		'cpu-temperature'    => 'HlCpuTemperature',
		'board-temperature'  => 'HlBoardTemperature',
		'board-temperature1' => 'HlBoardTemperature',
		'temperature'        => 'HlTemperature',
		'sensor-temperature' => 'HlSensorTemperature',
		'cpu-frequency'      => 'HlProcessorFrequency',
		'core-voltage'       => 'HlCoreVoltage',
		'3.3-voltage'        => 'HlThreeDotThreeVoltage',
		'5-voltage'          => 'HlFiveVoltage',
		'12-voltage'         => 'HlTwelveVoltage',
		'voltage'            => 'HlVoltage',
		'psu1-voltage'       => 'HlVoltage',
		'current'            => 'HlCurrent',
		'psu1-current'       => 'HlCurrent',
		'power-consumption'  => 'HlPower',
		'power'              => 'HlPower',
		'fan1-speed'         => 'HlFanSpeed1',
		'fan2-speed'         => 'HlFanSpeed2',
		'fan1'               => 'HlFanSpeed1',
		'fan2'               => 'HlFanSpeed2',
		'psu1-state'         => 'HlPowerSupplyState',
		'psu2-state'         => 'HlBackupPowerSupplyState',
	];

	return $map[strtolower($name)] ?? null;
	// @codeCoverageIgnoreEnd
}

/**
 * Collects a RouterOS 7 device's health sensors from the dynamic
 * mtxrGaugeTable (mtxrHealth.100: name/value/unit columns) via SNMP.
 * Stores every discovered sensor (name, scaled value, unit) in
 * plugin_mikrotik_health_sensors so multi-sensor hardware (multiple
 * temperatures, fans, or PSUs) is represented fully, and overlays the
 * well-known single-instance sensors onto the legacy
 * plugin_mikrotik_system_health columns so the existing health graphs
 * keep working. Called from collect_system() for RouterOS 7+ devices.
 *
 * @param array $host Reference, the Cacti host row to collect data for.
 *
 * @return bool True when the gauge table returned at least one sensor,
 *              false when it is empty (so the caller can fall back to the
 *              legacy fixed health scalars).
 */
function collect_health_gauge(array &$host): bool {
	// @codeCoverageIgnoreStart
	// Live SNMP collection (device I/O); not runnable in the isolated unit
	// process.

	// On a fresh upgrade the sensor table may not exist yet (it is created when
	// an admin first loads a plugin page); fall back to the legacy scalars until
	// then rather than failing the queries below and skipping the fallback.
	if (!db_table_exists('plugin_mikrotik_health_sensors')) {
		return false;
	}

	$walk = function (string $oid) use ($host) {
		$result = cacti_snmp_walk($host['hostname'], $host['snmp_community'], $oid, $host['snmp_version'],
			$host['snmp_username'], $host['snmp_password'],
			$host['snmp_auth_protocol'], $host['snmp_priv_passphrase'], $host['snmp_priv_protocol'],
			$host['snmp_context'], $host['snmp_port'], $host['snmp_timeout'],
			read_config_option('snmp_retries'), $host['max_oids'], SNMP_WEBUI, $host['snmp_engine_id']);

		return is_array($result) ? $result : [];
	};

	$names = $walk('.1.3.6.1.4.1.14988.1.1.3.100.1.2');

	if (!cacti_sizeof($names)) {
		return false;
	}

	$values = $walk('.1.3.6.1.4.1.14988.1.1.3.100.1.3');
	$units  = $walk('.1.3.6.1.4.1.14988.1.1.3.100.1.4');

	$lastIndex = function (string $oid): string {
		$parts = explode('.', trim($oid, '.'));

		return end($parts);
	};

	$valueByIdx = [];
	foreach ($values as $mib) {
		$valueByIdx[$lastIndex($mib['oid'])] = $mib['value'];
	}

	$unitByIdx = [];
	foreach ($units as $mib) {
		$unitByIdx[$lastIndex($mib['oid'])] = $mib['value'];
	}

	db_execute_prepared('UPDATE plugin_mikrotik_health_sensors
		SET present = 0
		WHERE host_id = ?',
		[$host['id']]);

	$varchar_columns = ['HlFanSpeed1', 'HlFanSpeed2', 'HlActiveFan'];

	$sql     = [];
	$overlay = [];

	foreach ($names as $mib) {
		$idx  = $lastIndex($mib['oid']);
		$name = trim($mib['value'], ' "');

		if ($name === '') {
			continue;
		}

		// A missing/non-numeric value is stored as NULL (unknown) rather than a
		// misleading 0, and is not overlaid onto the legacy health columns.
		$hasValue  = isset($valueByIdx[$idx]) && is_numeric($valueByIdx[$idx]);
		$rawValue  = $hasValue ? (int) $valueByIdx[$idx] : null;
		$unit      = (int) ($unitByIdx[$idx] ?? 0);
		$scaled    = $hasValue ? mikrotik_gauge_scale($rawValue, $unit) : null;
		$unitLabel = mikrotik_gauge_unit_label($unit);

		$sql[] = '(' .
			$host['id'] . ',' .
			db_qstr($name) . ',' .
			($scaled === null ? 'NULL' : $scaled) . ',' .
			($rawValue === null ? 'NULL' : $rawValue) . ',' .
			db_qstr($unitLabel) . ')';

		$column = mikrotik_gauge_health_column($name);

		// The first sensor that maps to a given legacy column wins (e.g. a
		// multi-rail 'voltage'/'psu1-voltage' pair maps to HlVoltage once).
		if ($column !== null && $scaled !== null && !isset($overlay[$column])) {
			$overlay[$column] = in_array($column, $varchar_columns, true) ? (string) $scaled : $scaled;
		}
	}

	if (cacti_sizeof($sql)) {
		db_execute('INSERT INTO plugin_mikrotik_health_sensors
			(`host_id`, `name`, `value`, `rawValue`, `unit`)
			VALUES ' . implode(', ', $sql) . '
			ON DUPLICATE KEY UPDATE
				value=VALUES(value), rawValue=VALUES(rawValue), unit=VALUES(unit),
				present=1, last_seen=NOW()');
	}

	db_execute_prepared('DELETE FROM plugin_mikrotik_health_sensors
		WHERE host_id = ?
		AND present = 0',
		[$host['id']]);

	// Overlay the well-known single-instance sensors onto the legacy health
	// columns, and NULL every overlay-managed column not seen this cycle so a
	// sensor that disappears stops flatlining on its last value.
	$managed_columns = [
		'HlCpuTemperature', 'HlBoardTemperature', 'HlTemperature', 'HlSensorTemperature',
		'HlProcessorFrequency', 'HlCoreVoltage', 'HlThreeDotThreeVoltage', 'HlFiveVoltage',
		'HlTwelveVoltage', 'HlVoltage', 'HlCurrent', 'HlPower', 'HlFanSpeed1', 'HlFanSpeed2',
		'HlPowerSupplyState', 'HlBackupPowerSupplyState',
	];

	$set_string = '';
	$params     = [];

	foreach ($managed_columns as $column) {
		$set_string .= (strlen($set_string) ? ',' : '') . $column . ' = ?';
		$params[] = $overlay[$column] ?? null;
	}

	if (strlen($set_string)) {
		$params[] = $host['id'];

		db_execute_prepared('INSERT IGNORE INTO plugin_mikrotik_system_health (host_id) VALUES (?)', [$host['id']]);
		db_execute_prepared("UPDATE plugin_mikrotik_system_health SET $set_string WHERE host_id = ?", $params);
	}

	return true;
	// @codeCoverageIgnoreEnd
}

/**
 * Parses a Host Resources hrSystemDate-style comma-separated date/time
 * string (dropping any sub-second fraction) into a normalized date/time
 * string, falling back to the current time if the value can't be
 * parsed. Called from collect_system() to normalize the system date
 * field.
 *
 * @param string $value The raw date/time string returned by the device.
 *
 * @return string The normalized date/time string.
 */
function mikrotik_dateParse(string $value): string {
	$value = explode(',', $value);

	if (isset($value[1]) && strpos($value[1], '.')) {
		$value[1] = substr($value[1], 0, (int) strpos($value[1], '.'));
	}

	$date1 = trim($value[0] . ' ' . ($value[1] ?? ''));

	if (strtotime($date1) === false) {
		$value = date('Y-m-d H:i:s');
	} else {
		$value = $date1;
	}

	return $value;
}

/**
 * Normalizes a MAC address value returned via SNMP into a colon-
 * separated hex string, passing already-hex-formatted values through
 * unchanged. Called from collect result-processing code when a
 * collected field represents a MAC address.
 *
 * @param string $value The raw MAC address value (either already
 *                      hex-formatted, or raw binary octets).
 *
 * @return string The MAC address as a colon-separated hex string.
 */
function mikrotik_macParse(string $value): string {
	if (is_hexadecimal($value)) {
		return $value;
	} else {
		$newval = '';

		for ($i = 0; $i < strlen($value); $i++) {
			$newval .= (strlen($newval) ? ':' : '') . bin2hex($value[$i]);
		}

		return ($newval);
	}
}

/**
 * Splits a table entry's full OID into its base table OID and trailing
 * index portion, supporting multi-component (compound) indexes of a
 * given depth. Called from collectHostIndexedOid() while processing
 * walked table rows.
 *
 * @param string $oid   The full OID (base + index) to split.
 * @param int    $depth The number of trailing dot-separated components
 *                      that make up the index (1 for a simple scalar
 *                      index, more for compound indexes).
 *
 * @return array A two-element [base, index] array, or an empty array if
 *               no index portion could be extracted.
 */
function mikrotik_splitBaseIndex(string $oid, int $depth = 1): array {
	$oid        = strrev($oid);
	$parts      = explode('.', $oid);
	$index      = '';

	for ($i = 0; $i < $depth; $i++) {
		$index .= ($i > 0 ? '.' : '') . $parts[$i];
		unset($parts[$i]);
	}

	$base  = strrev(implode('.', $parts));
	$index = strrev($index);

	if ($index != '') {
		return [$base, $index];
	} else {
		return [];
	}
}

/**
 * Generic MikroTik indexed-table collector: walks every OID column
 * defined in a table's SNMP tree map for a device, reassembles the
 * per-index rows (supporting compound indexes via $depth), and
 * bulk-upserts the resulting rows into the target table, either
 * marking rows no longer present as absent (default) or deleting them
 * outright when $preserve is false. Called from collect_trees(),
 * collect_users(), collect_queues(), collect_interfaces(),
 * collect_processor(), collect_storage(), collect_wireless_aps(), and
 * collect_wireless_reg() for each MikroTik table type.
 *
 * @param array  $host     Reference, the Cacti host row to collect data
 *                         for, providing SNMP connection settings.
 * @param array  $tree     Map of column name => OID defining the
 *                         table's SNMP structure to walk.
 * @param string $table    The plugin_mikrotik_* database table to
 *                         upsert the collected rows into.
 * @param string $name     A display name for this table, used in
 *                         debug/log messages.
 * @param bool   $preserve Whether to keep rows no longer seen (marking
 *                         them absent) rather than deleting them.
 * @param int    $depth    The number of trailing OID components making
 *                         up each row's index, passed through to
 *                         mikrotik_splitBaseIndex().
 *
 * @return void
 */
function collectHostIndexedOid(array &$host, array $tree, string $table, string $name, bool $preserve = false, int $depth = 1): void {
	// @codeCoverageIgnoreStart
	// Exercised through mikrotik_test_load_function() in tests/Unit; Clover
	// cannot map eval()'d lines back to this file.
	static $types;

	debug("Beginning Processing for '" . $host['description'] . '[' . $host['hostname'] . "]', Table '$name'");

	if (cacti_sizeof($host)) {
		debug("Polling $name from '" . $host['description'] . '[' . $host['hostname'] . "]'");
		$treeMib   = [];
		$goodVals  = [];

		foreach ($tree as $mname => $oid) {
			if ($name == 'processor') {
				// collect
			} elseif ($mname == 'mac') {
				// collect
			} elseif ($mname == 'apBSSID') {
				// collect
			} elseif ($mname == 'date') {
				// collect
			} elseif ($mname != 'baseOID') {
				// collect
			} else {
				continue;
			}

			$walk = cacti_snmp_walk($host['hostname'], $host['snmp_community'], $oid, $host['snmp_version'],
				$host['snmp_username'], $host['snmp_password'],
				$host['snmp_auth_protocol'], $host['snmp_priv_passphrase'], $host['snmp_priv_protocol'],
				$host['snmp_context'], $host['snmp_port'], $host['snmp_timeout'],
				read_config_option('snmp_retries'), $host['max_oids'], SNMP_WEBUI, $host['snmp_engine_id']);

			if (cacti_sizeof($walk)) {
				$goodVals[$mname] = true;
			} else {
				$goodVals[$mname] = false;
			}

			if (($mname == 'index' || $mname == 'name' || $mname == 'apSSID' || $mname == 'Strength') && !cacti_sizeof($walk)) {
				debug('No Index Information for OID: ' . $oid . ' on ' . $host['description'] . ' returning');

				return;
			}

			if ($goodVals[$mname]) {
				$treeMib = array_merge($treeMib, $walk);
			}

			debug('Polled: ' . $host['description'] . ', OID: ' . $oid . ', Size: ' . cacti_sizeof($walk));
		}

		// Retain the last complete snapshot when a required walk fails above.
		if ($name == 'users') {
			db_execute_prepared("UPDATE $table SET present=0 WHERE host_id = ? AND userType=0", [$host['id']]);
		} else {
			db_execute_prepared("UPDATE $table SET present=0 WHERE host_id = ?", [$host['id']]);
		}

		$set_string = '';
		$values     = '';
		$sql_suffix = '';
		$sql_prefix = "INSERT INTO $table";

		if (cacti_sizeof($tree)) {
			foreach ($tree as $mname => $oid) {
				if ($mname != 'baseOID' && $mname != 'index') {
					if ($goodVals[$mname] == true) {
						$values .= (strlen($values) ? '`, `' : '`') . $mname;
						$sql_suffix .= (!strlen($sql_suffix) ? ' ON DUPLICATE KEY UPDATE `index`=VALUES(`index`), `' : ', `') . $mname . '`=VALUES(`' . $mname . '`)';
					}
				}
			}
		}

		$sql_prefix .= ' (`host_id`, `index`, ' . ($preserve ? '`last_seen`, ' : '') . $values . '`) VALUES ';
		$sql_suffix .= ', present=1' . ($preserve ? ', last_seen=NOW()' : '');

		// Locate the values names
		$prevIndex    = '';
		$new_array    = [];

		if (cacti_sizeof($treeMib)) {
			foreach ($treeMib as $mib) {
				// do some cleanup
				if (substr($mib['oid'], 0, 1) != '.') {
					$mib['oid'] = '.' . $mib['oid'];
				}

				if (substr($mib['value'], 0, 4) == 'OID:') {
					$mib['value'] = trim(str_replace('OID:', '', $mib['value']));
				}

				$splitIndex = mikrotik_splitBaseIndex($mib['oid'], $depth);

				if (cacti_sizeof($splitIndex)) {
					if ($name == 'wireless_registrations') {
						$parts = explode('.', $splitIndex[1]);
						$index = '';

						for ($i = 0; $i < 6; $i++) {
							$index .= ($i > 0 ? ':' : '') . substr('0' . dechex((int) $parts[$i]), -2);
						}
					} else {
						$index = $splitIndex[1];
					}

					$oid   = $splitIndex[0];
					$key   = array_search($oid, $tree, true);

					if (!empty($key) && $goodVals[$key] == true) {
						if ($key == 'type') {
							if ($mib['value'] == '.1.3.6.1.2.1.25.2.1.1') {
								$new_array[$index][$key] = 11;
							} elseif ($mib['value'] == '.1.3.6.1.2.1.25.2.1.4') {
								$new_array[$index][$key] = 14;
							}
						} elseif ($key == 'name') {
							$new_array[$index][$key] = str_replace('<', '', str_replace('>', '', $mib['value']));
						} elseif ($key == 'date') {
							$new_array[$index][$key] = mikrotik_dateParse($mib['value']);
						} elseif ($key == 'mac') {
							$new_array[$index][$key] = mikrotik_macParse($mib['value']);
						} elseif ($key != 'index') {
							$new_array[$index][$key] = $mib['value'];
						}

						if (!empty($key) && $key != 'index') {
							debug("Key:'" . $key . "', Orig:'" . $mib['oid'] . "', Val:'" . (isset($new_array[$index]) ? $new_array[$index][$key] : '(Index not defined)') . "', Index:'" . $index . "', Base:'" . $oid . "'");
						}
					}
				} else {
					print "WARNING: Error parsing OID value\n";
				}
			}
		}

		// dump the output to the database
		$sql_insert = '';

		if (cacti_sizeof($new_array)) {
			foreach ($new_array as $index => $item) {
				$sql_insert .= (strlen($sql_insert) ? '), (' : '(') . $host['id'] . ', ' . db_qstr($index) . ', ' . ($preserve ? 'NOW(), ' : '');
				$i = 0;

				foreach ($tree as $mname => $oid) {
					if ($mname != 'baseOID' && $mname != 'index') {
						if ($goodVals[$mname] == true) {
							$sql_insert .= ($i > 0 ? ', ' : '') . (isset($item[$mname]) && $item[$mname] != '' ? db_qstr($item[$mname]) : "''");
							$i++;
						}
					}
				}
			}
			$sql_insert .= ')';
		}

		// print $sql_prefix . $sql_insert . $sql_suffix . "\n";

		if (strlen($sql_insert)) {
			db_execute($sql_prefix . $sql_insert . $sql_suffix);
		}

		if (!$preserve) {
			db_execute_prepared("DELETE FROM $table
				WHERE host_id = ?
				AND present = 0",
				[$host['id']]);
		}
	}
	// @codeCoverageIgnoreEnd
}

/**
 * Collects a device's queue tree (trees) table via
 * collectHostIndexedOid(). Called from checkHost() when this
 * collector's interval is due.
 *
 * @param array $host Reference, the Cacti host row to collect data for.
 *
 * @return void
 *
 * @global array $mikrotikTrees The trees SNMP tree map (column => OID).
 */
function collect_trees(array &$host): void {
	global $mikrotikTrees;
	collectHostIndexedOid($host, $mikrotikTrees, 'plugin_mikrotik_trees', 'trees', true);
}

/**
 * Collects a device's PPP/hotspot user (users) table via
 * collectHostIndexedOid(). Called from checkHost() when this
 * collector's interval is due.
 *
 * @param array $host Reference, the Cacti host row to collect data for.
 *
 * @return void
 *
 * @global array $mikrotikUsers The users SNMP tree map (column => OID).
 */
function collect_users(array &$host): void {
	global $mikrotikUsers;
	collectHostIndexedOid($host, $mikrotikUsers, 'plugin_mikrotik_users', 'users', true);
}

/**
 * Converts a RouterOS API duration into whole seconds. Accepts the
 * suffix form ('1w2d3h4m5s', '5m30s', '500ms'), the clock form with an
 * optional week/day prefix ('1d02:03:04', '00:05:00'), and the
 * 'none'/'never'/empty values RouterOS uses for unset timers (0).
 * Sub-second parts are dropped. Unrecognized values return 0.
 *
 * @param string $value The RouterOS duration string.
 *
 * @return int The duration in seconds.
 */
function mikrotik_api_duration_seconds(string $value): int {
	// @codeCoverageIgnoreStart
	$value = trim($value);

	if ($value === '' || $value === 'none' || $value === 'never') {
		return 0;
	}

	if (preg_match('/^(?:(\d+)w)?(?:(\d+)d)?(\d+):(\d+):(\d+)(?:\.\d+)?$/', $value, $m)) {
		return (int) $m[1] * 604800 + (int) $m[2] * 86400 + (int) $m[3] * 3600 + (int) $m[4] * 60 + (int) $m[5];
	}

	if (preg_match('/^(?:(\d+)w)?(?:(\d+)d)?(?:(\d+)h)?(?:(\d+)m(?!s))?(?:(\d+)s)?(?:\d+ms)?$/', $value, $m)) {
		return (int) ($m[1] ?? 0) * 604800 + (int) ($m[2] ?? 0) * 86400 + (int) ($m[3] ?? 0) * 3600 + (int) ($m[4] ?? 0) * 60 + (int) ($m[5] ?? 0);
	}

	return 0;
	// @codeCoverageIgnoreEnd
}

/**
 * Validates a RouterOS API counter value as an unsigned 64-bit decimal
 * and returns it as a string, so counters above PHP_INT_MAX keep their
 * full value through to the unsigned BIGINT columns. Returns '0' when
 * the property is missing, not a plain number, or out of range.
 *
 * @param string $value The raw counter value.
 *
 * @return string The counter as a decimal string.
 */
function mikrotik_api_counter(string $value): string {
	// @codeCoverageIgnoreStart
	if (!ctype_digit($value)) {
		return '0';
	}

	$value = ltrim($value, '0');

	if ($value === '') {
		return '0';
	}

	if (strlen($value) > 20 || (strlen($value) == 20 && strcmp($value, '18446744073709551615') > 0)) {
		return '0';
	}

	return $value;
	// @codeCoverageIgnoreEnd
}

/**
 * Maps the RouterOS API '/ip/hotspot/active/print' rows onto
 * plugin_mikrotik_users columns so they match what the SNMP
 * mtxrHotspotActiveUserTable walk stores. The row index and the server
 * id come from the RouterOS internal '.id' values, which are the same
 * numbers the SNMP agent uses as the table index and the
 * mtxrHotspotActiveUserServerID value, so switching between SNMP and the
 * API keeps the same (host_id, name, serverID, userType) keys. The API
 * omits empty properties, so every one defaults to 0 or ''.
 * advertStatus has no API equivalent and is not returned.
 *
 * @param array $active  The parsed '/ip/hotspot/active/print' rows.
 * @param array $servers The parsed '/ip/hotspot/print' rows.
 *
 * @return array A list of column => value rows.
 */
function mikrotik_hotspot_api_users(array $active, array $servers): array {
	// @codeCoverageIgnoreStart
	$serverIds = [];

	foreach ($servers as $server) {
		if (is_array($server) && isset($server['name'])) {
			$serverIds[$server['name']] = mikrotik_wifi_index($server['.id'] ?? '');
		}
	}

	$users = [];

	foreach ($active as $row) {
		if (!is_array($row)) {
			continue;
		}

		$index = mikrotik_wifi_index($row['.id'] ?? '');
		$name  = str_replace(['<', '>'], '', $row['user'] ?? '');

		if ($index === 0 || $name === '') {
			continue;
		}

		$users[] = [
			'index'           => $index,
			'serverID'        => $serverIds[$row['server'] ?? ''] ?? 0,
			'name'            => $name,
			'domain'          => $row['domain'] ?? '',
			'ip'              => $row['address'] ?? '',
			'mac'             => $row['mac-address'] ?? '',
			'connectTime'     => mikrotik_api_duration_seconds($row['uptime'] ?? ''),
			'validTillTime'   => mikrotik_api_duration_seconds($row['session-time-left'] ?? ''),
			'idleStartTime'   => mikrotik_api_duration_seconds($row['idle-time'] ?? ''),
			'idleTimeout'     => mikrotik_api_duration_seconds($row['idle-timeout'] ?? ''),
			'pingTimeout'     => mikrotik_api_duration_seconds($row['keepalive-timeout'] ?? ''),
			'bytesIn'         => mikrotik_api_counter($row['bytes-in'] ?? ''),
			'bytesOut'        => mikrotik_api_counter($row['bytes-out'] ?? ''),
			'packetsIn'       => mikrotik_api_counter($row['packets-in'] ?? ''),
			'packetsOut'      => mikrotik_api_counter($row['packets-out'] ?? ''),
			'limitBytesIn'    => mikrotik_api_counter($row['limit-bytes-in'] ?? ''),
			'limitBytesOut'   => mikrotik_api_counter($row['limit-bytes-out'] ?? ''),
			'radius'          => (($row['radius'] ?? '') === 'true') ? 1 : 0,
			'blockedByAdvert' => (($row['blocked'] ?? '') === 'true') ? 1 : 0,
		];
	}

	return $users;
	// @codeCoverageIgnoreEnd
}

/**
 * Collects a device's HotSpot active users through the RouterOS API
 * ('/ip/hotspot/active/print') instead of walking the SNMP
 * mtxrHotspotActiveUserTable. The API returns every active user in one
 * reply, where the SNMP walk needs one bulk walk per column, which is far
 * slower and heavier on routers with many users. Works on RouterOS 6.x
 * and 7.x. Mirrors the preserve semantics of collect_users(): rows are
 * flagged present/absent and the parent process computes the rates and
 * clears inactive rows. Called from checkHost() when the HotSpot Users
 * Collection Method setting is 'api'.
 *
 * @param array $host Reference, the Cacti host row to collect data for,
 *                    providing its stored RouterOS API credentials.
 *
 * @return bool True when the API collection ran, false when the API was
 *              unavailable or the command failed (so the caller can fall
 *              back to SNMP).
 */
function collect_users_api(array &$host): bool {
	// @codeCoverageIgnoreStart
	// Live RouterOS API collection (device I/O and database writes); the row
	// mapping is covered through mikrotik_hotspot_api_users().
	$start = microtime(true);

	$api = mikrotik_api_open($host);

	if ($api === false) {
		debug('RouterOS API unavailable for Device[' . $host['id'] . '], collecting HotSpot users with SNMP');

		return false;
	}

	$servers = mikrotik_api_query($api, "/ip/hotspot/print\n=.proplist=.id,name");
	$active  = mikrotik_api_query($api, "/ip/hotspot/active/print\n=.proplist=.id,server,user,domain,address,mac-address,uptime,session-time-left,idle-time,idle-timeout,keepalive-timeout,bytes-in,bytes-out,packets-in,packets-out,limit-bytes-in,limit-bytes-out,radius,blocked");

	$api->disconnect();

	if ($servers === null || $active === null) {
		cacti_log('WARNING: Device[' . $host['id'] . '] RouterOS API HotSpot query failed, collecting HotSpot users with SNMP', false, 'MIKROTIK');

		return false;
	}

	$users = mikrotik_hotspot_api_users($active, $servers);

	$end = microtime(true);

	cacti_log('MIKROTIK RouterOS API STATS: Device[' . $host['id'] . '], API Returned ' . cacti_sizeof($users) . ' HotSpot Users in ' . round($end - $start, 2) . ' seconds.', false, 'SYSTEM');

	db_execute_prepared('UPDATE plugin_mikrotik_users
		SET present = 0
		WHERE host_id = ?
		AND userType = 0',
		[$host['id']]);

	$columns = [
		'index', 'serverID', 'name', 'domain', 'ip', 'mac',
		'connectTime', 'validTillTime', 'idleStartTime', 'idleTimeout', 'pingTimeout',
		'bytesIn', 'bytesOut', 'packetsIn', 'packetsOut',
		'limitBytesIn', 'limitBytesOut', 'radius', 'blockedByAdvert'
	];

	$tuple = '(?, ' . implode(', ', array_fill(0, cacti_sizeof($columns), '?')) . ', 0, NOW(), 1)';

	foreach (array_chunk($users, 500) as $chunk) {
		$tuples = [];
		$params = [];

		foreach ($chunk as $user) {
			$tuples[] = $tuple;
			$params[] = $host['id'];

			foreach ($columns as $column) {
				$params[] = $user[$column];
			}
		}

		db_execute_prepared('INSERT INTO plugin_mikrotik_users
			(`host_id`, `' . implode('`, `', $columns) . '`, `userType`, `last_seen`, `present`)
			VALUES ' . implode(', ', $tuples) . '
			ON DUPLICATE KEY UPDATE
				`index`=VALUES(`index`), `domain`=VALUES(`domain`), `ip`=VALUES(`ip`), `mac`=VALUES(`mac`),
				`connectTime`=VALUES(`connectTime`), `validTillTime`=VALUES(`validTillTime`),
				`idleStartTime`=VALUES(`idleStartTime`), `idleTimeout`=VALUES(`idleTimeout`),
				`pingTimeout`=VALUES(`pingTimeout`),
				`bytesIn`=VALUES(`bytesIn`), `bytesOut`=VALUES(`bytesOut`),
				`packetsIn`=VALUES(`packetsIn`), `packetsOut`=VALUES(`packetsOut`),
				`limitBytesIn`=VALUES(`limitBytesIn`), `limitBytesOut`=VALUES(`limitBytesOut`),
				`radius`=VALUES(`radius`), `blockedByAdvert`=VALUES(`blockedByAdvert`),
				`present`=1, `last_seen`=NOW()',
			$params);
	}

	return true;
	// @codeCoverageIgnoreEnd
}

/**
 * Collects a device's firewall address-list entries via the RouterOS
 * API (not SNMP), upserting them into plugin_mikrotik_lists and
 * marking/purging entries no longer present, or purging all entries if
 * the API call indicates the address-list feature isn't available.
 * Called from collect_dhcp_details()-style API collectors when this
 * collector's interval is due and the RouterOS API is enabled with
 * valid credentials.
 *
 * @param array $host Reference, the Cacti host row to collect data for,
 *                    providing its stored RouterOS API credentials.
 *
 * @return void
 */
function collect_list_details(array &$host): void {
	$rows = [];

	// @codeCoverageIgnoreStart
	// Live RouterOS API collection (device I/O and response processing); not
	// runnable in the isolated unit process.
	$start = microtime(true);

	$api = mikrotik_api_open($host);

	if ($api !== false) {
		$read = mikrotik_api_fetch($api, '/ip/firewall/address-list/print', $host, 'Address List');

		if ($read === null) {
			return;
		}

		$noServer = isset($read[0]) && $read[0] == '!trap';

		$array = $api->parseResponse($read);

		$end = microtime(true);

		$sql   = [];
		$sql2  = [];
		$list  = [];

		if ($noServer === false && cacti_sizeof($array) > 0) {
			cacti_log('MIKROTIK RouterOS API STATS: Device[' . $host['id'] . '], API Returned ' . cacti_sizeof($array) . ' Address List Entries in ' . round($end - $start,2) . ' seconds.', false, 'SYSTEM');
		}

		if (cacti_sizeof($array) && $noServer === false) {
			foreach ($array as $row) {
				$list['host_id']  = $host['id'];
				$list['dynamic']  = $row['dynamic'] ?? '0';
				$list['disabled'] = $row['disabled'] ?? '0';
				$list['list']     = $row['list'] ?? 'N/A';
				$list['address']  = $row['address'] ?? '';
				$list['created']  = isset($row['creation-time']) ? date('Y-m-d H:i:s', (int) strtotime(str_replace('/', ' ', $row['creation-time']))) : date('Y-m-d H:i:s');
				$list['timeout']  = isset($row['timeout']) ? mikrotik_parse_ttl($row['timeout']) : '-1';

				$sql[] = '(' .
					$list['host_id'] . ',' .
					db_qstr($list['dynamic']) . ',' .
					db_qstr($list['disabled']) . ',' .
					db_qstr($list['list']) . ',' .
					db_qstr($list['address']) . ',' .
					db_qstr($list['created']) . ',' .
					db_qstr($list['timeout']) . ', 1)';
			}
		}

		if (cacti_sizeof($sql)) {
			db_execute_prepared('UPDATE plugin_mikrotik_lists
				SET present = 0
				WHERE host_id = ?',
				[$host['id']]);

			db_execute('INSERT INTO plugin_mikrotik_lists
				(`host_id`, `dynamic`, `disabled`, `list`, `address`, `created`, `timeout`, `present`)
				VALUES ' . implode(', ', $sql) . '
				ON DUPLICATE KEY UPDATE
					dynamic=VALUES(dynamic),
					disabled=VALUES(disabled),
					timeout=VALUES(timeout),
					created=VALUES(created),
					present=1');

			db_execute_prepared('UPDATE plugin_mikrotik_lists
				SET timeout= 0
				WHERE present = 0
				AND host_id = ?',
				[$host['id']]);
		}

		if ($noServer === true) {
			db_execute_prepared('DELETE FROM plugin_mikrotik_lists WHERE host_id = ?', [$host['id']]);
		} else {
			$retention = read_config_option('mikrotik_list_retention');

			if ($retention > 0) {
				db_execute_prepared('DELETE FROM plugin_mikrotik_lists
					WHERE UNIX_TIMESTAMP(last_updated) < UNIX_TIMESTAMP() - ?
					AND host_id = ?',
					[$retention, $host['id']]);
			}
		}

		$api->disconnect();
	}
	// @codeCoverageIgnoreEnd
}

/**
 * Removes a device's wireless registrations that have not been seen for
 * longer than the 'Wireless Registration Retention' setting, together
 * with the Graphs and Data Sources created for those registrations
 * (matched by device, the registration's MAC address snmp_index, and the
 * wireless registration graph templates). Called from checkHost() with
 * the DHCP/DNS/Address List collectors, which prune their own history.
 *
 * @param array $host The Cacti host row being collected.
 *
 * @return void
 *
 * @global array $wireless_reg_hashes The wireless registration graph
 *                                    template hashes.
 */
function prune_wireless_registrations(array $host): void {
	// @codeCoverageIgnoreStart
	// Live database/graph API maintenance; not runnable in the isolated unit process.
	global $config, $wireless_reg_hashes;

	$retention = (int) read_config_option('mikrotik_wireless_reg_retention');

	if ($retention <= 0) {
		return;
	}

	$macs = array_rekey(db_fetch_assoc_prepared('SELECT `index`
		FROM plugin_mikrotik_wireless_registrations
		WHERE host_id = ?
		AND UNIX_TIMESTAMP(last_seen) < UNIX_TIMESTAMP() - ?',
		[$host['id'], $retention]), 'index', 'index');

	if (!cacti_sizeof($macs)) {
		return;
	}

	$mac_params  = array_values($macs);
	$mac_holders = implode(',', array_fill(0, cacti_count($mac_params), '?'));

	if (cacti_sizeof($wireless_reg_hashes)) {
		include_once($config['base_path'] . '/lib/api_graph.php');
		include_once($config['base_path'] . '/lib/api_data_source.php');

		$hash_holders = implode(',', array_fill(0, cacti_count($wireless_reg_hashes), '?'));

		$graphs = db_fetch_assoc_prepared("SELECT gl.id, gl.snmp_query_id
			FROM graph_local AS gl
			INNER JOIN graph_templates AS gt
			ON gl.graph_template_id = gt.id
			WHERE gl.host_id = ?
			AND gt.hash IN ($hash_holders)
			AND gl.snmp_index IN ($mac_holders)",
			array_merge([$host['id']], array_values($wireless_reg_hashes), $mac_params));

		if (cacti_sizeof($graphs)) {
			$graph_ids = array_column($graphs, 'id');
			$query_ids = array_values(array_unique(array_column($graphs, 'snmp_query_id')));
			$q_holders = implode(',', array_fill(0, cacti_count($query_ids), '?'));

			$data_sources = array_column(db_fetch_assoc_prepared("SELECT id
				FROM data_local
				WHERE host_id = ?
				AND snmp_query_id IN ($q_holders)
				AND snmp_index IN ($mac_holders)",
				array_merge([$host['id']], $query_ids, $mac_params)), 'id');

			if (cacti_sizeof($data_sources)) {
				api_data_source_remove_multi($data_sources);
				api_plugin_hook_function('data_source_remove', $data_sources);
			}

			api_graph_remove_multi($graph_ids);
			api_plugin_hook_function('graphs_remove', $graph_ids);

			cacti_log('MIKROTIK: Device[' . $host['id'] . '] removed ' . cacti_sizeof($graph_ids) . ' Graph(s) and ' . cacti_sizeof($data_sources) . ' Data Source(s) for expired Wireless Registrations', false, 'SYSTEM');
		}
	}

	db_execute_prepared("DELETE FROM plugin_mikrotik_wireless_registrations
		WHERE host_id = ?
		AND `index` IN ($mac_holders)",
		array_merge([$host['id']], $mac_params));
	// @codeCoverageIgnoreEnd
}

/**
 * Collects a device's DNS cache/static entries via the RouterOS API
 * (not SNMP), upserting them into their plugin_mikrotik_dns table and
 * marking/purging entries no longer present. Called from checkHost()
 * when this collector's interval is due and the RouterOS API is
 * enabled with valid credentials.
 *
 * @param array $host Reference, the Cacti host row to collect data for,
 *                    providing its stored RouterOS API credentials.
 *
 * @return void
 */
function collect_dns_details(array &$host): void {
	$rows = [];

	// @codeCoverageIgnoreStart
	// Live RouterOS API collection (device I/O and response processing); not
	// runnable in the isolated unit process.
	$start = microtime(true);

	$api = mikrotik_api_open($host);

	if ($api !== false) {
		$read = mikrotik_api_fetch($api, '/ip/dns/cache/print', $host, 'DNS Cache');

		if ($read === null) {
			return;
		}

		$noServer = isset($read[0]) && $read[0] == '!trap';

		$array = $api->parseResponse($read);

		$end = microtime(true);

		$sql  = [];
		$sql2 = [];
		$dns  = [];

		if ($noServer === false && cacti_sizeof($array) > 0) {
			cacti_log('MIKROTIK RouterOS API STATS: Device[' . $host['id'] . '], API Returned ' . cacti_sizeof($array) . ' DNS Cache Entries in ' . round($end - $start,2) . ' seconds.', false, 'SYSTEM');
		}

		if (cacti_sizeof($array) && $noServer === false) {
			foreach ($array as $row) {
				if (isset($row['type']) && $row['type'] != '-1') {
					$dns['host_id'] = $host['id'];
					$dns['type']    = $row['type'] ?? '-1';
					$dns['data']    = $row['data'] ?? '-';
					$dns['name']    = $row['name'] ?? '';
					$dns['ttl']     = isset($row['ttl']) ? mikrotik_parse_ttl($row['ttl']) : '0';
					$dns['static']  = $row['static'] ?? 'false';

					$sql[] = '(' .
						$dns['host_id'] . ',' .
						db_qstr($dns['type']) . ',' .
						db_qstr($dns['data']) . ',' .
						db_qstr($dns['name']) . ',' .
						db_qstr($dns['ttl']) . ',' .
						db_qstr($dns['static']) . ', 1)';
				}
			}
		}

		if (cacti_sizeof($sql)) {
			db_execute_prepared('UPDATE plugin_mikrotik_dns
				SET present = 0
				WHERE host_id = ?',
				[$host['id']]);

			db_execute('INSERT INTO plugin_mikrotik_dns
				(`host_id`, `type`, `data`, `name`, `ttl`, `static`, `present`)
				VALUES ' . implode(', ', $sql) . '
				ON DUPLICATE KEY UPDATE
					ttl=VALUES(ttl),
					static=VALUES(static),
					present=1');

			db_execute_prepared('UPDATE plugin_mikrotik_dns
				SET ttl= 0
				WHERE present = 0
				AND host_id = ?',
				[$host['id']]);

			db_execute_prepared('DELETE FROM plugin_mikrotik_dns
				WHERE host_id = ?
				AND type = "-1"',
				[$host['id']]);
		}

		if ($noServer === true) {
			db_execute_prepared('DELETE FROM plugin_mikrotik_dns
				WHERE host_id = ?', [$host['id']]);
		} else {
			$retention = read_config_option('mikrotik_dns_retention');

			if ($retention > 0) {
				db_execute_prepared('DELETE FROM plugin_mikrotik_dns
					WHERE UNIX_TIMESTAMP(last_updated) < UNIX_TIMESTAMP() - ?
					AND host_id = ?',
					[$retention, $host['id']]);
			}
		}

		$api->disconnect();
	}
	// @codeCoverageIgnoreEnd
}

/**
 * Parses a RouterOS-formatted TTL/duration string (e.g. '1d02h03m04s')
 * into a total number of seconds. Called from collect_list_details()
 * and other RouterOS API collectors to normalize timeout/lease values.
 *
 * @param string $ttl The RouterOS duration string to parse.
 *
 * @return int The total duration in seconds.
 */
function mikrotik_parse_ttl(string $ttl): int {
	$time = 0;

	if (strpos($ttl, 'd') !== false) {
		$parts  = explode('d', $ttl);
		$time  += (int) $parts[0] * 86400;
		$ttl    = $parts[1];
	}

	if (strpos($ttl, 'h') !== false) {
		$parts  = explode('h', $ttl);
		$time  += (int) $parts[0] * 3600;
		$ttl    = $parts[1];
	}

	if (strpos($ttl, 'm') !== false) {
		$parts  = explode('m', $ttl);
		$time  += (int) $parts[0] * 60;
		$ttl    = $parts[1];
	}

	if (strpos($ttl, 's') !== false) {
		$parts  = explode('s', $ttl);
		$time  += (int) $parts[0];
		$ttl    = $parts[1];
	}

	return $time;
}

/**
 * Collects a device's DHCP lease details via the RouterOS API (not
 * SNMP), upserting them into plugin_mikrotik_dhcp and marking/purging
 * leases no longer present. Called from checkHost() when this
 * collector's interval is due and the RouterOS API is enabled with
 * valid credentials.
 *
 * @param array $host Reference, the Cacti host row to collect data for,
 *                    providing its stored RouterOS API credentials.
 *
 * @return void
 */
function collect_dhcp_details(array &$host): void {
	$rows = [];

	$rekey_array = [
		'host_id', 'address', 'mac_address', 'client_id', 'address_lists',
		'server', 'dhcp_option', 'status', 'expires_after',
		'last_seen', 'active_address', 'active_mac_address', 'active_client_id',
		'active_server', 'hostname', 'radius', 'dynamic', 'blocked',
		'disabled', 'present', 'last_updated'
	];

	// Put the queues into an array
	$entries = array_rekey(
		db_fetch_assoc_prepared('SELECT *
			FROM plugin_mikrotik_dhcp
			WHERE host_id = ?',
			[$host['id']]),
		'mac_address', $rekey_array);

	// @codeCoverageIgnoreStart
	// Live RouterOS API collection (device I/O and response processing); not
	// runnable in the isolated unit process.
	$start = microtime(true);

	$api = mikrotik_api_open($host);

	if ($api !== false) {
		$read = mikrotik_api_fetch($api, '/ip/dhcp-server/lease/print', $host, 'DHCP Lease');

		if ($read === null) {
			return;
		}

		$noServer = isset($read[0]) && $read[0] == '!trap';

		$array = $api->parseResponse($read);

		$end = microtime(true);

		$sql  = [];
		$sql2 = [];

		if ($noServer === false && cacti_sizeof($array) > 0) {
			cacti_log('MIKROTIK RouterOS API STATS: Device[' . $host['id'] . '], API Returned ' . cacti_sizeof($array) . ' DHCP Leases in ' . round($end - $start,2) . ' seconds.', false, 'SYSTEM');
		}

		if (cacti_sizeof($array) && $noServer === false) {
			foreach ($array as $row) {
				$mac_address = $row['mac-address'] ?? '-99';

				if (isset($entries[$mac_address]) && $mac_address != 99) {
					$dhcp = $entries[$mac_address];
				}

				if (isset($row['mac-address']) && isset($row['host-name'])) {
					if ($row['mac-address'] != '' && $row['host-name'] != '') {
						$sql2[] = '(' . db_qstr($row['mac-address']) . ', ' . db_qstr($row['host-name']) . ')';
					}
				}

				$dhcp['host_id']            = $host['id'];
				$dhcp['address']            = $row['address'] ?? 'N/A';
				$dhcp['mac_address']        = $row['mac-address'] ?? 'N/A';
				$dhcp['client_id']          = $row['client-id'] ?? '';
				$dhcp['address_lists']      = $row['address-lists'] ?? 'N/A';
				$dhcp['server']             = $row['server'] ?? 'N/A';
				$dhcp['dhcp_option']        = $row['dhcp-option'] ?? 'N/A';
				$dhcp['status']             = $row['status'] ?? 'N/A';
				$dhcp['expires_after']      = isset($row['expires-after']) ? uptimeToSeconds($row['expires-after']) : 0;
				$dhcp['last_seen']          = isset($row['last-seen']) ? uptimeToSeconds($row['last-seen']) : 0;
				$dhcp['active_address']     = $row['active-address'] ?? '';
				$dhcp['active_mac_address'] = $row['active-mac-address'] ?? '';
				$dhcp['active_client_id']   = $row['active-client-id'] ?? '';
				$dhcp['active_server']      = $row['active-server'] ?? '';
				$dhcp['hostname']           = $row['host-name'] ?? '';
				$dhcp['radius']             = isset($row['radius']) ? ($row['radius'] == 'true' ? 1 : 0) : 0;
				$dhcp['dynamic']            = isset($row['dynamic']) ? ($row['dynamic'] == 'true' ? 1 : 0) : 0;
				$dhcp['blocked']            = isset($row['blocked']) ? ($row['blocked'] == 'true' ? 1 : 0) : 0;
				$dhcp['disabled']           = isset($row['disabled']) ? ($row['disabled'] == 'true' ? 1 : 0) : 0;

				$sql[] = '(' .
					$dhcp['host_id'] . ',' .
					db_qstr($dhcp['address']) . ',' .
					db_qstr($dhcp['mac_address']) . ',' .
					db_qstr($dhcp['client_id']) . ',' .
					db_qstr($dhcp['address_lists']) . ',' .
					db_qstr($dhcp['server']) . ',' .
					db_qstr($dhcp['dhcp_option']) . ',' .
					db_qstr($dhcp['status']) . ',' .
					$dhcp['expires_after'] . ',' .
					$dhcp['last_seen'] . ',' .
					db_qstr($dhcp['active_address']) . ',' .
					db_qstr($dhcp['active_mac_address']) . ',' .
					db_qstr($dhcp['active_client_id']) . ',' .
					db_qstr($dhcp['active_server']) . ',' .
					db_qstr($dhcp['hostname']) . ',' .
					$dhcp['radius'] . ',' .
					$dhcp['dynamic'] . ',' .
					$dhcp['blocked'] . ',' .
					$dhcp['disabled'] . ',' .
					'1' . ',' .
					'NOW()' . ')';
			}
		}

		if (cacti_sizeof($sql)) {
			db_execute('INSERT INTO plugin_mikrotik_dhcp
				(`' . implode('`,`', $rekey_array) . '`)
				VALUES ' . implode(', ', $sql) . '
				ON DUPLICATE KEY UPDATE address=VALUES(address),
				mac_address=VALUES(mac_address), client_id=VALUES(client_id),
				address_lists=VALUES(address_lists), dhcp_option=VALUES(dhcp_option),
				status=VALUES(status), expires_after=VALUES(expires_after),
				last_seen=VALUES(last_seen), active_address=VALUES(active_address),
				active_mac_address=VALUES(active_mac_address), active_client_id=VALUES(active_client_id),
				hostname=VALUES(hostname), radius=VALUES(radius),
				dynamic=VALUES(dynamic), blocked=VALUES(blocked),
				disabled=VALUES(disabled), present=VALUES(present), last_updated=VALUES(last_updated)');
		}

		if (cacti_sizeof($sql2)) {
			db_execute('REPLACE INTO plugin_mikrotik_mac2hostname
				(mac_address, hostname)
				VALUES ' . implode(', ', $sql2));
		}

		if ($noServer === true) {
			db_execute_prepared('DELETE FROM plugin_mikrotik_dhcp WHERE host_id = ?', [$host['id']]);
		} else {
			$retention = read_config_option('mikrotik_dhcp_retention');

			if ($retention > 0) {
				db_execute_prepared('DELETE FROM plugin_mikrotik_dhcp
					WHERE UNIX_TIMESTAMP(last_updated) < UNIX_TIMESTAMP() - ?
					AND host_id = ?',
					[$retention, $host['id']]);
			}
		}

		$api->disconnect();
	}
	// @codeCoverageIgnoreEnd
}

/**
 * Collects PPPoE user session details via the RouterOS API (not SNMP),
 * upserting them into plugin_mikrotik_users and marking sessions no
 * longer present as absent. Called from checkHost() when this
 * collector's interval is due and the RouterOS API is enabled with
 * valid credentials.
 *
 * @param array $host Reference, the Cacti host row to collect data for,
 *                    providing its stored RouterOS API credentials.
 *
 * @return void
 */
function collect_pppoe_users_api(array &$host): void {
	$rows = [];

	$rekey_array = [
		'host_id', 'name', 'index', 'userType', 'serverID', 'domain',
		'bytesIn', 'bytesOut', 'packetsIn', 'packetsOut',
		'curBytesIn', 'curBytesOut', 'curPacketsIn', 'curPacketsOut',
		'prevBytesIn', 'prevBytesOut', 'prevPacketsIn', 'prevPacketsOut',
		'present', 'last_seen'
	];

	// Put the queues into an array
	$users = array_rekey(db_fetch_assoc_prepared("SELECT
		host_id, '0' AS `index`, '1' AS userType, '0' AS serverID, SUBSTRING(name, 7) AS name, '' AS domain,
		BytesIn AS bytesIn, BytesOut AS bytesOut, PacketsIn as packetsIn, PacketsOut AS packetsOut,
		curBytesIn, curBytesOut, curPacketsIn, curPacketsOut,
		prevBytesIn, prevBytesOut, prevPacketsIn, prevPacketsOut, present, last_seen
		FROM plugin_mikrotik_queues
		WHERE host_id = ?
		AND name LIKE 'PPPOE-%'", [$host['id']]),
		'name', $rekey_array);

	// @codeCoverageIgnoreStart
	// Live RouterOS API collection (device I/O and response processing); not
	// runnable in the isolated unit process.
	$start = microtime(true);

	$api = mikrotik_api_open($host);

	if ($api !== false) {
		$read = mikrotik_api_fetch($api, '/ppp/active/getall', $host, 'PPPoE User');

		if ($read === null) {
			return;
		}

		$array = $api->parseResponse($read);

		$end = microtime(true);

		$sql   = [];

		cacti_log('MIKROTIK RouterOS API STATS: Device[' . $host['id'] . '], API Returned ' . cacti_sizeof($array) . ' PPPoe Users in ' . round($end - $start,2) . ' seconds.', false, 'SYSTEM');

		if (cacti_sizeof($array)) {
			foreach ($array as $row) {
				if (!isset($row['name'])) {
					continue;
				}
				$name = $row['name'];

				if (isset($users[$name])) {
					$user = $users[$name];

					$user['mac']           = $row['caller-id'];
					$user['ip']            = $row['address'];
					$user['connectTime']   = uptimeToSeconds($row['uptime']);
					$user['host_id']       = $host['id'];
					$user['radius']        = ($row['radius'] == 'true' ? 1 : 0);
					$user['limitBytesIn']  = $row['limit-bytes-in'];
					$user['limitBytesOut'] = $row['limit-bytes-out'];
					$user['userType']      = 1;

					$sql[] = '(' .
						$user['host_id'] . ',' .
						$user['index'] . ',' .
						$user['userType'] . ',' .
						$user['serverID'] . ',' .
						db_qstr($user['name']) . ',' .
						db_qstr($user['domain']) . ',' .
						db_qstr($user['mac']) . ',' .
						db_qstr($user['ip']) . ',' .
						$user['connectTime'] . ',' .
						$user['bytesIn'] . ',' .
						$user['bytesOut'] . ',' .
						$user['packetsIn'] . ',' .
						$user['packetsOut'] . ',' .
						$user['curBytesIn'] . ',' .
						$user['curBytesOut'] . ',' .
						$user['curPacketsIn'] . ',' .
						$user['curPacketsOut'] . ',' .
						$user['prevBytesIn'] . ',' .
						$user['prevBytesOut'] . ',' .
						$user['prevPacketsIn'] . ',' .
						$user['prevPacketsOut'] . ',' .
						db_qstr($user['limitBytesIn']) . ',' .
						db_qstr($user['limitBytesOut']) . ',' .
						$user['radius'] . ',' .
						$user['present'] . ',' .
						db_qstr($user['last_seen']) . ')';
				}
			}

			if (cacti_sizeof($sql)) {
				db_execute('INSERT INTO plugin_mikrotik_users
					(host_id, `index`, userType, serverID, name, domain, mac, ip, connectTime,
					bytesIn, bytesOut, packetsIn, packetsOut,
					curBytesIn, curBytesOut, curPacketsIn, curPacketsOut,
					prevBytesIn, prevBytesOut, prevPacketsIn, prevPacketsOut,
					limitBytesIn, limitBytesOut, radius, present, last_seen)
					VALUES ' . implode(', ', $sql) . '
					ON DUPLICATE KEY UPDATE connectTime=VALUES(connectTime),
					bytesIn=VALUES(bytesIn), bytesOut=VALUES(bytesOut),
					packetsIn=VALUES(packetsIn), packetsOut=VALUES(packetsOut),
					curBytesIn=VALUES(curBytesIn), curBytesOut=VALUES(curBytesOut),
					curPacketsIn=VALUES(curPacketsIn), curPacketsOut=VALUES(curPacketsOut),
					prevBytesIn=VALUES(prevBytesIn), prevBytesOut=VALUES(prevBytesOut),
					prevPacketsIn=VALUES(prevPacketsIn), prevPacketsOut=VALUES(prevPacketsOut),
					limitBytesIn=VALUES(limitBytesIn), limitBytesOut=VALUES(limitBytesOut),
					radius=VALUES(radius), present=VALUES(present), last_seen=VALUES(last_seen)');
			}
		}

		$idle_users = db_fetch_assoc_prepared('SELECT name
			FROM plugin_mikrotik_users
			WHERE last_seen < FROM_UNIXTIME(UNIX_TIMESTAMP() - ?)
			AND present=1
			AND host_id = ?',
			[read_config_option('mikrotik_queues_freq'), $host['id']]);

		db_execute_prepared('UPDATE IGNORE plugin_mikrotik_users SET
			bytesIn=0, bytesOut=0, packetsIn=0, packetsOut=0, connectTime=0,
			curBytesIn=0, curBytesOut=0, curPacketsIn=0, curPacketsOut=0,
			prevBytesIn=0, prevBytesOut=0, prevPacketsIn=0, prevPacketsOut=0, present=0
			WHERE host_id = ?
			AND userType = 1
			AND last_seen < FROM_UNIXTIME(UNIX_TIMESTAMP() - ?)',
			[$host['id'], read_config_option('mikrotik_queues_freq')]);

		$api->disconnect();
	}
	// @codeCoverageIgnoreEnd
}

/**
 * Parses a RouterOS-formatted uptime string (e.g. '1w2d3h4m5s' or
 * 'never') into a total number of seconds by successively splitting
 * off the w/d/h/m/s suffix-delimited components; only this
 * suffix-based format is recognized (a colon-formatted time portion,
 * e.g. '03:04:05', is not parsed). Called from RouterOS API
 * collectors (e.g. collect_pppoe_users_api()) to normalize session/
 * device uptime values.
 *
 * @param string $value The RouterOS uptime string to parse.
 *
 * @return int The total uptime in seconds (0 for 'never').
 */
function uptimeToSeconds(string $value): int {
	$uptime = 0;

	// handle 'never'
	if ($value == 'never') {
		return 0;
	}

	// remove weeks first
	$parts = explode('w', $value);

	if (cacti_sizeof($parts) == 2) {
		$uptime += (int) $parts[0] * 86400 * 7;
		$value   = $parts[1];
	} else {
		$value   = $parts[0];
	}

	// remove days
	$parts = explode('d', $value);

	if (cacti_sizeof($parts) == 2) {
		$uptime += (int) $parts[0] * 86400;
		$value   = $parts[1];
	} else {
		$value   = $parts[0];
	}

	// remove hours
	$parts = explode('h', $value);

	if (cacti_sizeof($parts) == 2) {
		$uptime += (int) $parts[0] * 3600;
		$value   = $parts[1];
	} else {
		$value   = $parts[0];
	}

	// remove minutes
	$parts = explode('m', $value);

	if (cacti_sizeof($parts) == 2) {
		$uptime += (int) $parts[0] * 60;
		$value   = $parts[1];
	} else {
		$value   = $parts[0];
	}

	// remove seconds
	$parts = explode('s', $value);

	if (cacti_sizeof($parts) == 2) {
		$uptime += (int) $parts[0];
	}

	return $uptime;
}

/**
 * Collects a device's simple queues table via collectHostIndexedOid().
 * Called from checkHost() when this collector's interval is due.
 *
 * @param array $host Reference, the Cacti host row to collect data for.
 *
 * @return void
 *
 * @global array $mikrotikQueueSimpleEntry The simple-queue SNMP tree
 *                                        map (column => OID).
 */
function collect_queues(array &$host): void {
	global $mikrotikQueueSimpleEntry;
	collectHostIndexedOid($host, $mikrotikQueueSimpleEntry, 'plugin_mikrotik_queues', 'queues', true);
}

/**
 * Follows simple queues that were renamed on the device. The queue table
 * and the Simple Queue data query are keyed by name, so a rename makes the
 * collector add a row for the new name and mark the old one absent, which
 * left the queue's existing Graphs on an index that no longer returns data
 * (issue #82). RouterOS keeps the queue's SNMP index across a rename, so a
 * present row and a recently seen absent row of the same device that share
 * an index are
 * the same queue. For each such pair this carries the old counters over (so
 * the next rate is continuous), drops the stale row, and moves the queue's
 * Data Sources and Graphs, host_snmp_cache rows and poller items from the
 * old index to the new one, keeping their ids and RRD history. When Graphs
 * already exist for the new name they are left alone.
 *
 * @param array $host The Cacti host row being collected.
 *
 * @return void
 */
function mikrotik_queue_renames(array $host): void {
	// @codeCoverageIgnoreStart
	// Asserted in PollerParsingTest through mikrotik_test_load_function(),
	// whose eval()'d lines are not attributed back to this file.
	global $config;

	// A rename shows up on the first collection after it, so the absent row
	// must have been seen within about two collection intervals. An older
	// absent row is a deleted queue whose index RouterOS has since reused,
	// and must not hand its Data Sources and RRD history to the new queue.
	$window = 2 * max(60, (int) read_config_option('mikrotik_queues_freq'), (int) read_config_option('poller_interval'));

	$renames = db_fetch_assoc_prepared('SELECT o.name AS old_name, n.name AS new_name
		FROM plugin_mikrotik_queues AS n
		INNER JOIN plugin_mikrotik_queues AS o
		ON o.host_id = n.host_id
		AND o.`index` = n.`index`
		AND o.name != n.name
		WHERE n.host_id = ?
		AND n.present = 1
		AND o.present = 0
		AND o.last_seen >= FROM_UNIXTIME(UNIX_TIMESTAMP() - ?)',
		[$host['id'], $window]);

	if (!cacti_sizeof($renames)) {
		return;
	}

	$query_id = mikrotik_data_query_by_hash('b11acd180dad8a955f88fb84237b0350');

	foreach ($renames as $rename) {
		db_execute_prepared('UPDATE plugin_mikrotik_queues AS n
			INNER JOIN plugin_mikrotik_queues AS o
			ON o.host_id = n.host_id
			AND o.name = ?
			SET n.prevBytesIn = o.bytesIn, n.prevBytesOut = o.bytesOut,
				n.prevPacketsIn = o.packetsIn, n.prevPacketsOut = o.packetsOut,
				n.prevQueuesIn = o.queuesIn, n.prevQueuesOut = o.queuesOut,
				n.prevDroppedIn = o.droppedIn, n.prevDroppedOut = o.droppedOut
			WHERE n.host_id = ?
			AND n.name = ?',
			[$rename['old_name'], $host['id'], $rename['new_name']]);

		db_execute_prepared('DELETE FROM plugin_mikrotik_queues
			WHERE host_id = ?
			AND name = ?',
			[$host['id'], $rename['old_name']]);

		cacti_log('MIKROTIK: Device[' . $host['id'] . '] Simple Queue renamed from \'' . $rename['old_name'] . '\' to \'' . $rename['new_name'] . '\'', false, 'MIKROTIK');

		if (empty($query_id)) {
			continue;
		}

		// The data query index is the queue name with spaces as underscores.
		$old_index = str_replace(' ', '_', $rename['old_name']);
		$new_index = str_replace(' ', '_', $rename['new_name']);

		$local_data_ids = array_column(db_fetch_assoc_prepared('SELECT id
			FROM data_local
			WHERE host_id = ?
			AND snmp_query_id = ?
			AND snmp_index = ?',
			[$host['id'], $query_id, $old_index]), 'id');

		if (!cacti_sizeof($local_data_ids)) {
			continue;
		}

		$existing = db_fetch_cell_prepared('SELECT COUNT(*)
			FROM data_local
			WHERE host_id = ?
			AND snmp_query_id = ?
			AND snmp_index = ?',
			[$host['id'], $query_id, $new_index]);

		if ($existing > 0) {
			cacti_log('MIKROTIK: Device[' . $host['id'] . '] Simple Queue \'' . $rename['new_name'] . '\' already has Data Sources, leaving those of \'' . $rename['old_name'] . '\' in place', false, 'MIKROTIK');

			continue;
		}

		foreach (['data_local', 'graph_local'] as $table) {
			db_execute_prepared("UPDATE $table
				SET snmp_index = ?
				WHERE host_id = ?
				AND snmp_query_id = ?
				AND snmp_index = ?",
				[$new_index, $host['id'], $query_id, $old_index]);
		}

		// Reindex finds a Data Source by its saved index type and value, so a
		// source keyed by the queue name must carry the new name, or a later
		// queue reusing the old name would take it over.
		db_execute_prepared('UPDATE data_input_data AS value_data
			INNER JOIN data_input_fields AS value_field
			ON value_field.id = value_data.data_input_field_id
			AND value_field.type_code = ?
			INNER JOIN data_input_data AS type_data
			ON type_data.data_template_data_id = value_data.data_template_data_id
			INNER JOIN data_input_fields AS type_field
			ON type_field.id = type_data.data_input_field_id
			AND type_field.type_code = ?
			INNER JOIN data_template_data AS dtd
			ON dtd.id = value_data.data_template_data_id
			SET value_data.value = IF(value_data.value = ?, ?, ?)
			WHERE dtd.local_data_id IN (' . implode(', ', array_fill(0, cacti_sizeof($local_data_ids), '?')) . ')
			AND type_data.value = ?
			AND value_data.value IN (?, ?)',
			array_merge(
				['index_value', 'index_type', $rename['old_name'], $rename['new_name'], $new_index],
				$local_data_ids,
				['qsName', $rename['old_name'], $old_index]
			));

		db_execute_prepared('DELETE FROM host_snmp_cache
			WHERE host_id = ?
			AND snmp_query_id = ?
			AND snmp_index = ?',
			[$host['id'], $query_id, $new_index]);

		db_execute_prepared('UPDATE host_snmp_cache
			SET snmp_index = ?, field_value = IF(field_name = ?, ?, field_value)
			WHERE host_id = ?
			AND snmp_query_id = ?
			AND snmp_index = ?',
			[$new_index, 'qsName', $rename['new_name'], $host['id'], $query_id, $old_index]);

		if (!function_exists('update_poller_cache_from_query')) {
			include_once($config['base_path'] . '/lib/utility.php');
		}

		if (!function_exists('update_graph_title_cache_from_query')) {
			include_once($config['base_path'] . '/lib/variables.php');
		}

		update_poller_cache_from_query($host['id'], $query_id, $local_data_ids);
		update_data_source_title_cache_from_query($query_id, $new_index);
		update_graph_title_cache_from_query($query_id, $new_index);
	}
	// @codeCoverageIgnoreEnd
}

/**
 * Collects a device's interfaces table via collectHostIndexedOid().
 * Called from checkHost() when this collector's interval is due.
 *
 * @param array $host Reference, the Cacti host row to collect data for.
 *
 * @return void
 *
 * @global array $mikrotikInterfaces The interfaces SNMP tree map
 *                                  (column => OID).
 */
function collect_interfaces(array &$host): void {
	// @codeCoverageIgnoreStart
	// Asserted in InterfaceIfMibFallbackTest through mikrotik_test_load_function(),
	// whose eval()'d lines are not attributed back to this file.
	global $mikrotikInterfaces;

	$since = (int) db_fetch_cell('SELECT UNIX_TIMESTAMP()');

	$before = db_fetch_assoc_prepared('SELECT `index`, name, RxBytes, TxBytes, RxPackets, TxPackets, UNIX_TIMESTAMP(last_seen) AS last_seen
		FROM plugin_mikrotik_interfaces
		WHERE host_id = ?
		AND present = 1',
		[$host['id']]);

	collectHostIndexedOid($host, $mikrotikInterfaces, 'plugin_mikrotik_interfaces', 'interfaces', true);

	$names   = [];
	$written = [];

	mikrotik_interfaces_ifmib_fallback($host, $since, $names, $written);

	// Put back the IF-MIB interfaces the fallback could not write, whether a
	// whole walk failed or one interface was missing from a walk. SNMPv1 has
	// no Counter64, so IF-MIB never supplied these rows; without ifName the
	// rows that depend on IF-MIB cannot be told apart either.
	if ((int) $host['snmp_version'] !== 1 && cacti_sizeof($names)) {
		mikrotik_interfaces_restore($host, is_array($before) ? $before : [], $since, $names, $written);
	}
	// @codeCoverageIgnoreEnd
}

/**
 * Chooses the interfaces to put back after an IF-MIB counter walk failed:
 * those present before this cycle whose counters came from IF-MIB. That is an
 * interface the MikroTik table did not report but IF-MIB still lists under the
 * same ifIndex and name (PPPoE, VLAN, bridge), or one the MikroTik table
 * reported with zero byte counters after it had traffic (CHR virtio). A
 * physical interface that was removed or renamed is not in IF-MIB under its
 * old name, so it stays absent.
 *
 * @param array $before  Rows (index, name, counters, last_seen) present before this cycle.
 * @param array $after   name => row with fresh (seen this cycle), RxBytes, TxBytes.
 * @param array $names   ifIndex => ifName from this cycle's IF-MIB walk.
 * @param array $written The ifIndexes the IF-MIB fallback wrote this cycle.
 *
 * @return array<int, array<string, mixed>> The rows to restore as they were.
 */
function mikrotik_interface_restore_rows(array $before, array $after, array $names, array $written = []): array {
	// @codeCoverageIgnoreStart
	// Asserted in InterfaceIfMibFallbackTest through mikrotik_test_load_function(),
	// whose eval()'d lines are not attributed back to this file.
	$restore = [];

	foreach ($before as $row) {
		$now = $after[$row['name']] ?? null;

		if ($now === null || in_array((int) ($row['index'] ?? -1), $written, true)) {
			continue;
		}

		$ifname    = mikrotik_interface_ifname((string) ($names[(string) ($row['index'] ?? '')] ?? ''));
		$unreported = empty($now['fresh']) && $ifname !== '' && $ifname === (string) $row['name'];
		$zeroed     = (string) $now['RxBytes'] === '0' && (string) $now['TxBytes'] === '0'
			&& ((string) $row['RxBytes'] !== '0' || (string) $row['TxBytes'] !== '0');

		if ($unreported || $zeroed) {
			$restore[] = $row;
		}
	}

	return $restore;
	// @codeCoverageIgnoreEnd
}

/**
 * Puts back the interfaces whose counters come from IF-MIB after an IF-MIB
 * walk failed (see mikrotik_interface_restore_rows()): present, with their
 * previous counters and last_seen. The old last_seen lets the parent's stale
 * baseline reset run, so the next rate is not computed over a missed interval.
 *
 * @param array $host   The Cacti host row.
 * @param array $before The rows present before this cycle.
 * @param int   $since  Database UNIX time taken before this cycle's collection.
 * @param array $names   ifIndex => ifName from this cycle's IF-MIB walk.
 * @param array $written The ifIndexes the IF-MIB fallback wrote this cycle.
 *
 * @return void
 */
function mikrotik_interfaces_restore(array $host, array $before, int $since, array $names, array $written = []): void {
	// @codeCoverageIgnoreStart
	// Asserted in InterfaceIfMibFallbackTest through mikrotik_test_load_function(),
	// whose eval()'d lines are not attributed back to this file.
	if (!cacti_sizeof($before)) {
		return;
	}

	$after = array_rekey(db_fetch_assoc_prepared('SELECT name, RxBytes, TxBytes, last_seen >= FROM_UNIXTIME(?) AS fresh
		FROM plugin_mikrotik_interfaces
		WHERE host_id = ?',
		[$since, $host['id']]), 'name', ['fresh', 'RxBytes', 'TxBytes']);

	foreach (mikrotik_interface_restore_rows($before, $after, $names, $written) as $row) {
		db_execute_prepared('UPDATE plugin_mikrotik_interfaces
			SET RxBytes = ?, TxBytes = ?, RxPackets = ?, TxPackets = ?, present = 1, last_seen = FROM_UNIXTIME(?)
			WHERE host_id = ?
			AND name = ?',
			[$row['RxBytes'], $row['TxBytes'], $row['RxPackets'], $row['TxPackets'], (int) $row['last_seen'], $host['id'], $row['name']]);
	}
	// @codeCoverageIgnoreEnd
}

/**
 * The name an interface is stored under, from its IF-MIB ifName: RouterOS
 * dynamic names such as <pppoe-alice> lose their brackets. Rows are keyed by
 * (host_id, name) in a 40 character column, so a longer name keeps its first
 * 31 characters plus '~' and 8 hex digits of its hash: two long names that
 * share a prefix stay distinct, and a session keeps its row across reconnects.
 *
 * @param string $ifname The raw ifName value.
 *
 * @return string
 */
function mikrotik_interface_ifname(string $ifname): string {
	// @codeCoverageIgnoreStart
	// Asserted in InterfaceIfMibFallbackTest through mikrotik_test_load_function(),
	// whose eval()'d lines are not attributed back to this file.
	$name = str_replace(['<', '>'], '', trim($ifname, " \t\n\r\0\x0B\""));

	if (mb_strlen($name) <= 40) {
		return $name;
	}

	return mb_substr($name, 0, 31) . '~' . substr(md5($name), 0, 8);
	// @codeCoverageIgnoreEnd
}

/**
 * Standard IF-MIB columns used when the MikroTik interface statistics table
 * has no counters for an interface. Keyed by plugin_mikrotik_interfaces
 * column. Packets are unicast packets, the only per-direction packet
 * counter that IF-MIB keeps in a single column.
 *
 * @return array<string, string>
 */
function mikrotik_interface_ifmib_oids(): array {
	// @codeCoverageIgnoreStart
	// Asserted in InterfaceIfMibFallbackTest through mikrotik_test_load_function(),
	// whose eval()'d lines are not attributed back to this file.
	return [
		'name'      => '.1.3.6.1.2.1.31.1.1.1.1',
		'RxBytes'   => '.1.3.6.1.2.1.31.1.1.1.6',
		'RxPackets' => '.1.3.6.1.2.1.31.1.1.1.7',
		'TxBytes'   => '.1.3.6.1.2.1.31.1.1.1.10',
		'TxPackets' => '.1.3.6.1.2.1.31.1.1.1.11',
	];
	// @codeCoverageIgnoreEnd
}

/**
 * Chooses the interfaces whose counters must come from IF-MIB.
 *
 * mtxrInterfaceStatsTable only carries Ethernet statistics: virtual NICs (for
 * example virtio on CHR, issue #58) report zero for every byte counter, and
 * dynamic or virtual interfaces such as PPPoE sessions, VLANs and bridges are
 * not in the table at all (issue #60). Both cases graph as a flat zero. An
 * interface keeps its MikroTik counters whenever either byte counter is
 * non-zero, so physical ports are unchanged.
 *
 * @param array $ifmib    Column => [ifIndex => value] from the IF-MIB walks.
 * @param array $existing ifIndex => row with name, RxBytes and TxBytes, from
 *                        this cycle's MikroTik table collection.
 *
 * @return array<int, array<string, string>> ifIndex => name, RxBytes,
 *                                           TxBytes, RxPackets, TxPackets.
 */
function mikrotik_interface_fallback_rows(array $ifmib, array $existing): array {
	// @codeCoverageIgnoreStart
	// Asserted in InterfaceIfMibFallbackTest through mikrotik_test_load_function(),
	// whose eval()'d lines are not attributed back to this file.
	$rows = [];

	if (empty($ifmib['name']) || !is_array($ifmib['name'])) {
		return $rows;
	}

	foreach ($ifmib['name'] as $index => $ifname) {
		$index = trim((string) $index);

		if (!ctype_digit($index)) {
			continue;
		}

		if (isset($existing[$index])) {
			$row = $existing[$index];

			if ((string) ($row['RxBytes'] ?? '0') !== '0' || (string) ($row['TxBytes'] ?? '0') !== '0') {
				continue;
			}

			$name = (string) ($row['name'] ?? '');
		} else {
			$name = '';
		}

		if ($name === '') {
			$name = mikrotik_interface_ifname((string) $ifname);
		}

		if ($name === '') {
			continue;
		}

		$row = ['name' => mb_substr($name, 0, 40)];

		// A counter the walk did not return must not be stored as 0: that
		// would reset its rate baseline (see mikrotik_interfaces_ifmib_fallback())
		foreach (['RxBytes', 'TxBytes', 'RxPackets', 'TxPackets'] as $column) {
			$value = trim((string) ($ifmib[$column][$index] ?? ''));

			if (!ctype_digit($value)) {
				continue 2;
			}

			$row[$column] = $value;
		}

		$rows[(int) $index] = $row;
	}

	return $rows;
	// @codeCoverageIgnoreEnd
}

/**
 * Walks one IF-MIB column of a device.
 *
 * @param array  $host The Cacti host row.
 * @param string $oid  The column OID.
 *
 * @return array<string, string> ifIndex => value.
 */
function mikrotik_ifmib_walk(array $host, string $oid): array {
	// @codeCoverageIgnoreStart
	// Asserted in InterfaceIfMibFallbackTest through mikrotik_test_load_function(),
	// whose eval()'d lines are not attributed back to this file.
	$values = [];

	$walk = cacti_snmp_walk($host['hostname'], $host['snmp_community'], $oid, $host['snmp_version'],
		$host['snmp_username'], $host['snmp_password'],
		$host['snmp_auth_protocol'], $host['snmp_priv_passphrase'], $host['snmp_priv_protocol'],
		$host['snmp_context'], $host['snmp_port'], $host['snmp_timeout'],
		read_config_option('snmp_retries'), $host['max_oids'], SNMP_WEBUI, $host['snmp_engine_id']);

	if (cacti_sizeof($walk)) {
		foreach ($walk as $mib) {
			$split = mikrotik_splitBaseIndex((string) $mib['oid']);

			if (cacti_sizeof($split)) {
				$values[$split[1]] = (string) $mib['value'];
			}
		}
	}

	return $values;
	// @codeCoverageIgnoreEnd
}

/**
 * Fills in interface counters from IF-MIB where the MikroTik interface
 * statistics table has none (see mikrotik_interface_fallback_rows()), then
 * marks interfaces that neither table reported this cycle as absent.
 *
 * Interfaces are keyed by name, so a PPPoE session that reconnects under a new
 * ifIndex updates its existing row: the row takes the new index, and its rate
 * baselines are cleared because they belong to the previous session.
 *
 * @param array $host  The Cacti host row.
 * @param int   $since Database UNIX time taken before this cycle's
 *                     collection started.
 * @param array $names   Set to this cycle's ifIndex => ifName walk, empty when it failed.
 * @param array $written Set to the ifIndexes written from IF-MIB this cycle.
 *
 * @return bool False when an IF-MIB walk returned nothing and nothing was written.
 */
function mikrotik_interfaces_ifmib_fallback(array $host, int $since, array &$names = [], array &$written = []): bool {
	// @codeCoverageIgnoreStart
	// Asserted in InterfaceIfMibFallbackTest through mikrotik_test_load_function(),
	// whose eval()'d lines are not attributed back to this file.
	$ifmib = [];

	foreach (mikrotik_interface_ifmib_oids() as $column => $oid) {
		$ifmib[$column] = mikrotik_ifmib_walk($host, $oid);

		if ($column == 'name') {
			$names = $ifmib[$column];
		}

		// No IF-MIB names or a failed counter walk (SNMPv1 has no Counter64):
		// keep the MikroTik data rather than store a missing counter as 0
		if (!cacti_sizeof($ifmib[$column])) {
			debug('IF-MIB ' . $column . ' walk returned nothing on ' . $host['description'] . ', skipping the IF-MIB fallback');

			return false;
		}
	}

	$existing = array_rekey(db_fetch_assoc_prepared('SELECT `index`, name, RxBytes, TxBytes
		FROM plugin_mikrotik_interfaces
		WHERE host_id = ?
		AND present = 1
		AND last_seen >= FROM_UNIXTIME(?)',
		[$host['id'], $since]), 'index', ['name', 'RxBytes', 'TxBytes']);

	$rows    = mikrotik_interface_fallback_rows($ifmib, $existing);
	$written = array_keys($rows);

	debug('IF-MIB fallback supplies counters for ' . cacti_sizeof($rows) . ' interfaces on ' . $host['description']);

	foreach (array_chunk($rows, 500, true) as $chunk) {
		$values = [];
		$params = [];

		foreach ($chunk as $index => $row) {
			$values[] = '(?, ?, ?, ?, ?, ?, ?, 1, NOW())';

			array_push($params, $host['id'], $index, $row['name'], $row['RxBytes'], $row['TxBytes'], $row['RxPackets'], $row['TxPackets']);
		}

		// The prev* resets read the old `index`, so they come before it changes
		db_execute_prepared('INSERT INTO plugin_mikrotik_interfaces
			(host_id, `index`, name, RxBytes, TxBytes, RxPackets, TxPackets, present, last_seen)
			VALUES ' . implode(', ', $values) . '
			ON DUPLICATE KEY UPDATE
			prevRxBytes=IF(`index`=VALUES(`index`), prevRxBytes, 0),
			prevTxBytes=IF(`index`=VALUES(`index`), prevTxBytes, 0),
			prevRxPackets=IF(`index`=VALUES(`index`), prevRxPackets, 0),
			prevTxPackets=IF(`index`=VALUES(`index`), prevTxPackets, 0),
			`index`=VALUES(`index`),
			RxBytes=VALUES(RxBytes), TxBytes=VALUES(TxBytes),
			RxPackets=VALUES(RxPackets), TxPackets=VALUES(TxPackets),
			present=1, last_seen=NOW()',
			$params);
	}

	// Interfaces that neither table reported this cycle are gone
	db_execute_prepared('UPDATE plugin_mikrotik_interfaces
		SET present = 0
		WHERE host_id = ?
		AND present = 1
		AND last_seen < FROM_UNIXTIME(?)',
		[$host['id'], $since]);

	return true;
	// @codeCoverageIgnoreEnd
}

/**
 * Collects a device's processor table via collectHostIndexedOid().
 * Called from checkHost() when this collector's interval is due.
 *
 * @param array $host Reference, the Cacti host row to collect data for.
 *
 * @return void
 *
 * @global array $mikrotikProcessor The processor SNMP tree map (column
 *                                 => OID).
 */
function collect_processor(array &$host): void {
	global $mikrotikProcessor;
	collectHostIndexedOid($host, $mikrotikProcessor, 'plugin_mikrotik_processor', 'processor');
}

/**
 * Collects a device's storage table via collectHostIndexedOid(). Called
 * from checkHost() when this collector's interval is due.
 *
 * @param array $host Reference, the Cacti host row to collect data for.
 *
 * @return void
 *
 * @global array $mikrotikStorage The storage SNMP tree map (column =>
 *                                OID).
 */
function collect_storage(array &$host): void {
	global $mikrotikStorage;
	collectHostIndexedOid($host, $mikrotikStorage, 'plugin_mikrotik_storage', 'storage');
}

/**
 * Collects a device's wireless access-point table via
 * collectHostIndexedOid(). Called from checkHost() when this
 * collector's interval is due.
 *
 * @param array $host Reference, the Cacti host row to collect data for.
 *
 * @return void
 *
 * @global array $mikrotikWirelessAps The wireless AP SNMP tree map
 *                                   (column => OID).
 */
function collect_wireless_aps(array &$host): void {
	// @codeCoverageIgnoreStart
	global $mikrotikWirelessAps;
	collectHostIndexedOid($host, $mikrotikWirelessAps, 'plugin_mikrotik_wireless_aps', 'wireless_aps', false);
	// @codeCoverageIgnoreEnd
}

/**
 * Collects a device's wireless client registrations table (using a
 * 7-component compound index) via collectHostIndexedOid(). Called from
 * checkHost() when this collector's interval is due.
 *
 * @param array $host Reference, the Cacti host row to collect data for.
 *
 * @return void
 *
 * @global array $mikrotikWirelessRegistrations The wireless
 *                                              registration SNMP tree
 *                                              map (column => OID).
 */
function collect_wireless_reg(array &$host): void {
	// @codeCoverageIgnoreStart
	global $mikrotikWirelessRegistrations;
	collectHostIndexedOid($host, $mikrotikWirelessRegistrations, 'plugin_mikrotik_wireless_registrations', 'wireless_registrations', true, 7);
	// @codeCoverageIgnoreEnd
}

/**
 * Determines whether a RouterOS version string represents a major
 * version of 7 or newer. Used to decide whether wireless AP and
 * registration data should be collected through the RouterOS API
 * (WifiWave2 '/interface/wifi' driver) rather than the legacy wireless
 * SNMP tables, which v7 no longer populates.
 *
 * @param string|null $version The RouterOS version string (e.g. '7.25.1').
 *
 * @return bool True when the major version is 7 or greater.
 */
function mikrotik_version_is_seven_plus(?string $version): bool {
	// @codeCoverageIgnoreStart
	return ((int) $version) >= 7;
	// @codeCoverageIgnoreEnd
}

/**
 * Splits a RouterOS 'tx,rx' counter pair (as returned for the wifi
 * registration-table 'bytes' and 'packets' properties) into two
 * integers, defaulting either component to 0 when missing or
 * non-numeric. Called from collect_wireless_reg_api().
 *
 * @param string $value The comma-separated counter pair (e.g. '123,456').
 *
 * @return array A two-element [tx, rx] array of integers.
 */
function mikrotik_api_counter_pair(string $value): array {
	// @codeCoverageIgnoreStart
	$parts = explode(',', $value);

	$tx = (isset($parts[0]) && is_numeric($parts[0])) ? (int) $parts[0] : 0;
	$rx = (isset($parts[1]) && is_numeric($parts[1])) ? (int) $parts[1] : 0;

	return [$tx, $rx];
	// @codeCoverageIgnoreEnd
}

/**
 * Clamps a value into the range storable by an unsigned 32-bit integer
 * column (0..4294967295). Called from collect_wireless_reg_api() to keep
 * RouterOS bit-rate values within the wireless registration table's
 * TxRate/RxRate column bounds.
 *
 * @param int|string $value The raw value to clamp.
 *
 * @return int The clamped unsigned 32-bit value.
 */
function mikrotik_api_clamp_uint32($value): int {
	// @codeCoverageIgnoreStart
	$value = (int) $value;

	if ($value < 0) {
		return 0;
	}

	if ($value > 4294967295) {
		return 4294967295;
	}

	return $value;
	// @codeCoverageIgnoreEnd
}

/**
 * Converts a RouterOS uptime string (e.g. '4d16h56m23s') into a
 * colon-delimited 'days:hours:minutes:seconds' string, which is the
 * format the wireless registration view parses for display. Called from
 * collect_wireless_reg_api().
 *
 * @param string $value The RouterOS uptime string.
 *
 * @return string The uptime formatted as 'd:h:m:s'.
 */
function mikrotik_api_uptime_dhms(string $value): string {
	// @codeCoverageIgnoreStart
	$seconds = uptimeToSeconds($value);

	$days = intdiv($seconds, 86400);
	$seconds %= 86400;

	$hours = intdiv($seconds, 3600);
	$seconds %= 3600;

	$minutes = intdiv($seconds, 60);
	$seconds %= 60;

	return $days . ':' . $hours . ':' . $minutes . ':' . $seconds;
	// @codeCoverageIgnoreEnd
}

/**
 * Reports whether a RouterOS API reply ended before RouterOS finished it,
 * which RouterosAPI::read() marks with '!fatal' when the connection closes
 * or the read times out. A cut-off reply is not the full list, so the
 * caller keeps the data it already has: this logs the failure and closes
 * the connection, and the caller returns without writing.
 *
 * @param object $api  The RouterosAPI client the reply came from.
 * @param array  $read The unparsed reply.
 * @param array  $host The Cacti host row being collected.
 * @param string $what What was being collected, for the log.
 *
 * @return bool True when the reply was cut off.
 */
function mikrotik_api_reply_lost($api, array $read, array $host, string $what): bool {
	// @codeCoverageIgnoreStart
	// Loaded through mikrotik_test_load_function(), whose eval() Clover cannot
	// map; tests/Unit/PollerParsingTest.php covers both outcomes.
	if (!in_array('!fatal', $read, true)) {
		return false;
	}

	cacti_log('WARNING: Device[' . $host['id'] . '] RouterOS API ' . $what . ' reply ended early, keeping the previous data', false, 'MIKROTIK');

	$api->disconnect();

	return true;
	// @codeCoverageIgnoreEnd
}

/**
 * Runs a RouterOS API command and returns its unparsed reply, or null when
 * the reply was cut off (see mikrotik_api_reply_lost(), which logs it and
 * closes the connection). Callers return on null so a partial list never
 * replaces the stored one.
 *
 * @param object $api     A connected RouterosAPI client.
 * @param string $command The API command to run.
 * @param array  $host    The Cacti host row being collected.
 * @param string $what    What is being collected, for the log.
 *
 * @return array|null The unparsed reply, or null when it was cut off.
 */
function mikrotik_api_fetch($api, string $command, array $host, string $what): ?array {
	// @codeCoverageIgnoreStart
	// Loaded through mikrotik_test_load_function(), whose eval() Clover cannot
	// map; tests/Unit/PollerParsingTest.php covers both outcomes.
	$api->write($command);

	$read = $api->read(false);

	if (mikrotik_api_reply_lost($api, $read, $host, $what)) {
		return null;
	}

	return $read;
	// @codeCoverageIgnoreEnd
}

/**
 * Runs a RouterOS API command and returns its parsed response, or null
 * when the device reports a command error. parseResponse() files the
 * '!trap'/'!fatal' error sentences under their own keys, so a failed
 * command (e.g. an '/interface/wifi/...' call on a device without the
 * WifiWave2 package) would otherwise be iterated as data rows. Callers
 * treat null as a failed command and fall back without writing data.
 *
 * @param object $api     A connected RouterosAPI client.
 * @param string $command The API command to run.
 *
 * @return array|null The parsed rows, or null on a command error.
 */
function mikrotik_api_query($api, string $command): ?array {
	// @codeCoverageIgnoreStart
	$api->write($command);

	$read = $api->read(false);

	if (is_array($read)) {
		foreach ($read as $sentence) {
			if ($sentence === '!trap' || $sentence === '!fatal') {
				return null;
			}
		}
	}

	return $api->parseResponse($read);
	// @codeCoverageIgnoreEnd
}

/**
 * Runs a WifiWave2 API sub-command against whichever interface menu the
 * device exposes: the modern '/interface/wifi' path (RouterOS 7.13+) and,
 * when that command is not recognized, the older '/interface/wifiwave2'
 * path used by the wifiwave2 package on RouterOS 7.1-7.12. Returns the
 * parsed rows from the first menu that answers, or null when neither
 * does (so the caller can fall back to SNMP).
 *
 * @param object $api        A connected RouterosAPI client.
 * @param string $subcommand The sub-command, e.g. '/print' or
 *                           '/registration-table/print'.
 *
 * @return array|null The parsed rows, or null when no menu answers.
 */
function mikrotik_api_wifi_query($api, string $subcommand): ?array {
	// @codeCoverageIgnoreStart
	$result = mikrotik_api_query($api, '/interface/wifi' . $subcommand);

	if ($result === null) {
		$result = mikrotik_api_query($api, '/interface/wifiwave2' . $subcommand);
	}

	return $result;
	// @codeCoverageIgnoreEnd
}

/**
 * Derives a stable, unique unsigned-integer index for a WifiWave2
 * interface from its RouterOS internal id ('.id', e.g. '*A'), which is
 * stable for the interface's lifetime and unique per device, so distinct
 * interfaces never collide on the wireless AP table's
 * (host_id, index, apSSID) primary key. Returns 0 when no usable id is
 * present so the caller can skip the row.
 *
 * @param string $dotId The RouterOS '.id' value.
 *
 * @return int The derived index, or 0 when the id is missing/invalid.
 */
function mikrotik_wifi_index(string $dotId): int {
	// @codeCoverageIgnoreStart
	$dotId = ltrim(trim($dotId), '*');

	if ($dotId === '' || !ctype_xdigit($dotId)) {
		return 0;
	}

	// Keep the value within the unsigned 32-bit index column deterministically.
	return (int) (hexdec($dotId) % 4294967296);
	// @codeCoverageIgnoreEnd
}

/**
 * Collects a device's wireless access-point table through the RouterOS
 * API ('/interface/wifi/print'), deriving per-AP client counts from the
 * registration table. Used for RouterOS v7+ (WifiWave2) devices in place
 * of the legacy wireless SNMP tables. Mirrors the non-preserve semantics
 * of collect_wireless_aps(): absent APs are removed after collection.
 *
 * @param array $host Reference, the Cacti host row to collect data for,
 *                    providing its stored RouterOS API credentials.
 *
 * @return bool True when the API collection ran, false when the API (or
 *              the WifiWave2 command) was unavailable (so the caller can
 *              fall back to SNMP).
 */
function collect_wireless_aps_api(array &$host): bool {
	// @codeCoverageIgnoreStart
	// Live RouterOS API collection (device I/O and response processing); not
	// runnable in the isolated unit process.
	$start = microtime(true);

	$api = mikrotik_api_open($host);

	if ($api === false) {
		return false;
	}

	// Fetch both tables up front. A command error (e.g. a v7 device still on
	// the legacy wireless package, or with no wifi) returns null, so we fall
	// back to SNMP without having touched the database. Try the modern
	// /interface/wifi menu first, then the older /interface/wifiwave2 menu.
	$regs  = mikrotik_api_wifi_query($api, '/registration-table/print');
	$array = mikrotik_api_wifi_query($api, '/print');

	if ($regs === null || $array === null) {
		$api->disconnect();

		return false;
	}

	$end = microtime(true);

	cacti_log('MIKROTIK RouterOS API STATS: Device[' . $host['id'] . '], API Returned ' . cacti_sizeof($array) . ' Wireless Access Points in ' . round($end - $start,2) . ' seconds.', false, 'SYSTEM');

	// Per-interface client counts are derived from the registration table.
	$clients     = [];
	$authClients = [];

	foreach ($regs as $reg) {
		$iface = $reg['interface'] ?? '';

		if ($iface == '') {
			continue;
		}

		$clients[$iface] = ($clients[$iface] ?? 0) + 1;

		if (isset($reg['authorized']) && $reg['authorized'] == 'true') {
			$authClients[$iface] = ($authClients[$iface] ?? 0) + 1;
		}
	}

	db_execute_prepared('UPDATE plugin_mikrotik_wireless_aps
		SET present = 0
		WHERE host_id = ?',
		[$host['id']]);

	$sql = [];

	foreach ($array as $row) {
		// Use the stable RouterOS .id so distinct interfaces never collide on
		// the (host_id, index, apSSID) primary key.
		$index = mikrotik_wifi_index($row['.id'] ?? '');

		if ($index === 0) {
			continue;
		}

		$name  = $row['name'] ?? ($row['default-name'] ?? '');
		$ssid  = $row['configuration.ssid'] ?? ($row['ssid'] ?? '');
		$bssid = $row['mac-address'] ?? ($row['radio-mac'] ?? '');
		$band  = $row['channel.band'] ?? ($row['channel'] ?? '');
		$freq  = (isset($row['channel.frequency']) && is_numeric($row['channel.frequency'])) ? (int) $row['channel.frequency'] : 0;

		$sql[] = '(' .
			$host['id'] . ',' .
			$index . ',' .
			db_qstr($ssid) . ',' .
			db_qstr($bssid) . ',' .
			(int) ($clients[$name] ?? 0) . ',' .
			$freq . ',' .
			db_qstr($band) . ',' .
			(int) ($authClients[$name] ?? 0) . ',NULL,NULL)';
	}

	// The wifi API reports neither noise floor nor CCQ, so store them as NULL
	// (graphed as U) rather than keep a stale SNMP reading or default to 0.
	if (cacti_sizeof($sql)) {
		db_execute('INSERT INTO plugin_mikrotik_wireless_aps
			(`host_id`, `index`, `apSSID`, `apBSSID`, `apClientCount`, `apFreq`, `apBand`, `apAuthClientCount`, `apNoiseFloor`, `apOverallTxCCQ`)
			VALUES ' . implode(', ', $sql) . '
			ON DUPLICATE KEY UPDATE
				apBSSID=VALUES(apBSSID), apClientCount=VALUES(apClientCount),
				apFreq=VALUES(apFreq), apBand=VALUES(apBand),
				apAuthClientCount=VALUES(apAuthClientCount),
				apNoiseFloor=VALUES(apNoiseFloor), apOverallTxCCQ=VALUES(apOverallTxCCQ),
				present=1, last_seen=NOW()');
	}

	db_execute_prepared('DELETE FROM plugin_mikrotik_wireless_aps
		WHERE host_id = ?
		AND present = 0',
		[$host['id']]);

	$api->disconnect();

	return true;
	// @codeCoverageIgnoreEnd
}

/**
 * Collects a device's wireless client registrations through the RouterOS
 * API ('/interface/wifi/registration-table/print'). Used for RouterOS
 * v7+ (WifiWave2) devices in place of the legacy wireless SNMP tables.
 * Mirrors the preserve semantics of collect_wireless_reg(): rows are
 * flagged present/absent and the parent process handles rate/delta
 * post-processing and the clearing of inactive rows.
 *
 * @param array $host Reference, the Cacti host row to collect data for,
 *                    providing its stored RouterOS API credentials.
 *
 * @return bool True when the API collection ran, false when the API was
 *              unavailable (so the caller can fall back to SNMP).
 */
function collect_wireless_reg_api(array &$host): bool {
	// @codeCoverageIgnoreStart
	// Live RouterOS API collection (device I/O and response processing); not
	// runnable in the isolated unit process.
	$start = microtime(true);

	$api = mikrotik_api_open($host);

	if ($api === false) {
		return false;
	}

	$array = mikrotik_api_wifi_query($api, '/registration-table/print');

	// A command error (e.g. a v7 device without the WifiWave2 package) returns
	// null; fall back to SNMP without marking existing registrations absent.
	if ($array === null) {
		$api->disconnect();

		return false;
	}

	$end = microtime(true);

	cacti_log('MIKROTIK RouterOS API STATS: Device[' . $host['id'] . '], API Returned ' . cacti_sizeof($array) . ' Wireless Registrations in ' . round($end - $start,2) . ' seconds.', false, 'SYSTEM');

	db_execute_prepared('UPDATE plugin_mikrotik_wireless_registrations
		SET present = 0
		WHERE host_id = ?',
		[$host['id']]);

	$sql       = [];
	$names     = [];
	$addresses = [];

	if (cacti_sizeof($array)) {
		foreach ($array as $row) {
			if (!isset($row['mac-address']) || $row['mac-address'] == '') {
				continue;
			}

			// Store the MAC verbatim so it joins the DHCP-populated
			// plugin_mikrotik_mac2hostname table for the client name lookup.
			$index = $row['mac-address'];

			// Routers running the DHCP server report the client's lease
			// details in the registration table; access points do not.
			if (($row['dhcp-hostname'] ?? '') != '') {
				$names[] = '(' . db_qstr($index) . ', ' . db_qstr(substr($row['dhcp-hostname'], 0, 64)) . ')';
			}

			if (($row['dhcp-address'] ?? '') != '') {
				$addresses[strtoupper($index)] = $row['dhcp-address'];
			}

			[$txBytes, $rxBytes]     = mikrotik_api_counter_pair($row['bytes'] ?? '');
			[$txPackets, $rxPackets] = mikrotik_api_counter_pair($row['packets'] ?? '');

			$sql[] = '(' .
				$host['id'] . ',' .
				db_qstr($index) . ',' .
				$txBytes . ',' .
				$rxBytes . ',' .
				$txPackets . ',' .
				$rxPackets . ',' .
				(int) ($row['signal'] ?? 0) . ',' .
				mikrotik_api_clamp_uint32($row['tx-rate'] ?? 0) . ',' .
				mikrotik_api_clamp_uint32($row['rx-rate'] ?? 0) . ',' .
				db_qstr(mikrotik_api_uptime_dhms($row['uptime'] ?? '')) . ')';
		}
	}

	if (cacti_sizeof($sql)) {
		// The API does not report SNR or per-chain strengths: store NULL, also
		// over values a previous SNMP collection left, so graphs show U not 0.
		db_execute('INSERT INTO plugin_mikrotik_wireless_registrations
			(`host_id`, `index`, `TxBytes`, `RxBytes`, `TxPackets`, `RxPackets`,
			`Strength`, `TxRate`, `RxRate`, `Uptime`)
			VALUES ' . implode(', ', $sql) . '
			ON DUPLICATE KEY UPDATE
				TxBytes=VALUES(TxBytes), RxBytes=VALUES(RxBytes),
				TxPackets=VALUES(TxPackets), RxPackets=VALUES(RxPackets),
				Strength=VALUES(Strength), TxRate=VALUES(TxRate), RxRate=VALUES(RxRate),
				Uptime=VALUES(Uptime), SignalToNoise=NULL,
				TxStrengthCh0=NULL, RxStrengthCh0=NULL, TxStrengthCh1=NULL, RxStrengthChl=NULL,
				TxStrengthCh2=NULL, RxStrengthCh2=NULL, TxStrength=NULL,
				present=1, last_seen=NOW()');
	}

	if (cacti_sizeof($names)) {
		db_execute('REPLACE INTO plugin_mikrotik_mac2hostname
			(mac_address, hostname)
			VALUES ' . implode(', ', $names));
	}

	$api->disconnect();

	mikrotik_resolve_wireless_client_names($host, $addresses);

	return true;
	// @codeCoverageIgnoreEnd
}

/**
 * Normalizes a reverse-DNS answer into a display hostname, rejecting the
 * failure sentinels returned by gethostbyaddr()/get_dns_from_ip() (the
 * IP itself, 'ERROR', 'timed_out', false) and anything that is not a
 * plausible hostname. Called from mikrotik_reverse_dns().
 *
 * @param mixed  $name The raw lookup result.
 * @param string $ip   The IP address that was looked up.
 *
 * @return string The lower-cased hostname (max 64 chars), or '' when unusable.
 */
function mikrotik_clean_dns_name($name, string $ip): string {
	// @codeCoverageIgnoreStart
	// Unit-tested through tests/Unit/PollerParsingTest.php, which loads it in
	// isolation (eval), so its coverage is not attributed to this file.
	if (!is_string($name)) {
		return '';
	}

	$name = strtolower(rtrim(trim($name), '.'));

	if ($name === '' || $name === strtolower($ip) || $name === 'error' || $name === 'timed_out') {
		return '';
	}

	if (filter_var($name, FILTER_VALIDATE_IP) !== false || !preg_match('/^[a-z0-9_]([a-z0-9_.-]*[a-z0-9_])?$/', $name)) {
		return '';
	}

	return substr($name, 0, 64);
	// @codeCoverageIgnoreEnd
}

/**
 * Resolves an IPv4 address to a hostname through reverse DNS, using the
 * DNS servers configured in Cacti's settings (with their timeout) when
 * present, otherwise the system resolver.
 *
 * @param string $ip The IPv4 address to look up.
 *
 * @return string The hostname, or '' when it does not resolve.
 */
function mikrotik_reverse_dns(string $ip): string {
	// @codeCoverageIgnoreStart
	if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
		return '';
	}

	$timeout = (int) read_config_option('settings_dns_timeout');
	$timeout = $timeout > 0 ? $timeout : 500;
	$servers = array_filter([
		trim((string) read_config_option('settings_dns_primary')),
		trim((string) read_config_option('settings_dns_secondary')),
	]);

	if (cacti_sizeof($servers) && function_exists('get_dns_from_ip')) {
		foreach ($servers as $server) {
			$name = mikrotik_clean_dns_name(get_dns_from_ip($ip, $server, $timeout), $ip);

			if ($name !== '') {
				return $name;
			}
		}

		return '';
	}

	return mikrotik_clean_dns_name(@gethostbyaddr($ip), $ip);
	// @codeCoverageIgnoreEnd
}

/**
 * Fills in client names for a device's present wireless registrations
 * that have no plugin_mikrotik_mac2hostname entry (no DHCP host-name from
 * any device, e.g. clients of an access point or clients that send no
 * host-name). The client's IP comes from the registration table's
 * 'dhcp-address' (routers) or a currently bound, enabled DHCP lease seen
 * in the latest collection, and the name from the DNS cache collected
 * from the same device that supplied that address, falling back to
 * reverse DNS. Resolved names are cached in plugin_mikrotik_mac2hostname
 * with source 1 (DNS), so DHCP-provided names (source 0) always take
 * precedence in the UI regardless of write order.
 *
 * @param array $host      The Cacti host row being collected.
 * @param array $addresses Optional map of upper-cased MAC => IP address
 *                         already known from this device's registration
 *                         table.
 *
 * @return void
 */
function mikrotik_resolve_wireless_client_names(array $host, array $addresses = []): void {
	// @codeCoverageIgnoreStart
	// The source column arrives with the 3.5 schema upgrade; until it has run,
	// skip the fallback rather than cache names that would outrank DHCP ones.
	if (!db_column_exists('plugin_mikrotik_mac2hostname', 'source')) {
		return;
	}

	$clients = db_fetch_assoc_prepared('SELECT mtwr.`index` AS mac
		FROM plugin_mikrotik_wireless_registrations AS mtwr
		LEFT JOIN plugin_mikrotik_mac2hostname AS m2h
		ON m2h.mac_address = mtwr.`index`
		AND m2h.hostname != \'\'
		WHERE mtwr.host_id = ?
		AND mtwr.present = 1
		AND m2h.mac_address IS NULL',
		[$host['id']]);

	$names = [];

	foreach ($clients as $client) {
		$mac = strtoupper($client['mac']);

		if (isset($addresses[$mac])) {
			$ip      = $addresses[$mac];
			$host_id = $host['id'];
		} else {
			$lease = db_fetch_row_prepared('SELECT host_id, address
				FROM plugin_mikrotik_dhcp
				WHERE mac_address = ?
				AND status = \'bound\'
				AND disabled = 0
				AND present = 1
				ORDER BY last_updated DESC
				LIMIT 1',
				[$mac]);

			if (!cacti_sizeof($lease)) {
				continue;
			}

			$ip      = $lease['address'];
			$host_id = $lease['host_id'];
		}

		if (filter_var((string) $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
			continue;
		}

		$name = (string) db_fetch_cell_prepared('SELECT name
			FROM plugin_mikrotik_dns
			WHERE host_id = ?
			AND type = \'A\'
			AND data = ?
			AND present = 1
			ORDER BY last_updated DESC
			LIMIT 1',
			[$host_id, $ip]);

		if ($name === '') {
			$name = mikrotik_reverse_dns($ip);
		}

		if ($name !== '') {
			debug("Resolved wireless client '$mac' ($ip) to '$name'");

			$names[] = '(' . db_qstr($mac) . ', ' . db_qstr(substr($name, 0, 64)) . ', 1)';
		}
	}

	if (cacti_sizeof($names)) {
		// IGNORE keeps an identical DHCP-sourced pair at source 0.
		db_execute('INSERT IGNORE INTO plugin_mikrotik_mac2hostname
			(mac_address, hostname, source)
			VALUES ' . implode(', ', $names));
	}
	// @codeCoverageIgnoreEnd
}

/**
 * Prints this poller script's version and copyright banner, loading the
 * plugin's version info from setup.php if not already available.
 * Called from display_help() and when invoked with '--version'/'-v'.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to
 *                       locate and include setup.php.
 */
function display_version(): void {
	global $config;

	if (!function_exists('plugin_mikrotik_version')) {
		include_once($config['base_path'] . '/plugins/mikrotik/setup.php');
	}

	$info = plugin_mikrotik_version();
	print 'MikroTik Poller Process, Version ' . $info['version'] . ', ' . COPYRIGHT_YEARS . "\n";
}

/**
 * Prints the version banner followed by this script's command-line
 * usage summary. Called when invoked with '--help'/'-h' or with
 * invalid/missing arguments.
 *
 * @return void
 */
function display_help(): void {
	display_version();

	print "\nThe main MikroTik poller process script for Cacti.\n\n";
	print "usage: \n";
	print "master process: poller_mikrotik.php [-M] [-f] [-fd] [-d]\n";
	print "child  process: poller_mikrotik.php --host-id=N [--seed=N] [-f] [-d]\n\n";
}
