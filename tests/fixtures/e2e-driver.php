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
 * Driver for tests/integration/mikrotik_e2e_test.php. It runs inside a real
 * Cacti (the CLI bootstrap, the configured database and this plugin's
 * setup.php), calls one plugin function with the arguments it was given and
 * prints the result as JSON.
 *
 * tests/ ships inside the plugin directory, so this file does nothing unless
 * PHP runs it from the command line with MIKROTIK_E2E=1. It reads no request
 * data.
 */
if (PHP_SAPI !== 'cli' || getenv('MIKROTIK_E2E') !== '1') {
	http_response_code(404);

	exit;
}

$action = $argv[1] ?? '';
$args   = array_slice($argv, 2);

chdir(dirname(__DIR__, 4));

$_SERVER['argv'] = [basename(__FILE__)];

include('./include/cli_check.php');
include_once('./lib/api_automation_tools.php');
include_once('./lib/api_data_source.php');
include_once('./lib/api_device.php');
include_once('./lib/api_graph.php');
include_once('./lib/data_query.php');
include_once('./lib/snmp.php');
include_once('./lib/poller.php');
include_once('./lib/utility.php');
include_once('./plugins/mikrotik/setup.php');

switch ($action) {
	case 'template-by-hash':
		$result = mikrotik_template_by_hash($args[0]);

		break;
	case 'data-query-by-hash':
		$result = mikrotik_data_query_by_hash($args[0]);

		break;
	case 'graphs-url':
		mikrotik_config_arrays();

		$result = mikrotik_graphs_url_by_template_hashs($GLOBALS['interface_hashes'], (int) $args[0], $args[1]);

		break;
	case 'snmp-get':
		$host = db_fetch_row_prepared('SELECT * FROM host WHERE id = ?', [(int) $args[0]]);

		// The poller trims surrounding blanks and double quotes the same way.
		$result = trim(cacti_snmp_get($host['hostname'], $host['snmp_community'], $args[1], $host['snmp_version'],
			$host['snmp_username'], $host['snmp_password'],
			$host['snmp_auth_protocol'], $host['snmp_priv_passphrase'], $host['snmp_priv_protocol'],
			$host['snmp_context'], $host['snmp_port'], $host['snmp_timeout'],
			read_config_option('snmp_retries'), SNMP_WEBUI, $host['snmp_engine_id']), ' "');

		break;
	case 'host-delete':
		$result = mikrotik_host_delete(array_map('intval', $args));

		break;
	case 'remove-device':
		api_device_remove_multi([(int) $args[0]]);

		foreach (['system', 'system_health', 'storage', 'processor', 'trees', 'users', 'queues', 'interfaces', 'credentials'] as $table) {
			db_execute_prepared("DELETE FROM plugin_mikrotik_$table WHERE host_id = ?", [(int) $args[0]]);
		}

		$result = true;

		break;
	default:
		fwrite(STDERR, "unknown action\n");

		exit(2);
}

print json_encode(['result' => $result]) . PHP_EOL;
