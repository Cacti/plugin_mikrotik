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
 * Fleet Dashboard: a high-level overview across every MikroTik device (or the
 * devices of one Cacti Site), on the same draggable card grid as the Device
 * Dashboard. Device rows carry the drilldown glyph into the Device Dashboard.
 * Cards for optional collectors (DHCP, PPPoE, HotSpot, Simple Queues, Queue
 * Trees, Wireless) and for each health category appear only when that data
 * is collected.
 */

include_once(__DIR__ . '/dashboard_common.php');

/**
 * Resolve the Site the Fleet Dashboard is scoped to. A valid 'site' request
 * variable wins and is remembered; otherwise the remembered Site is used.
 *
 * @return int The site id, 0 for devices without a Site, or -1 for all.
 */
function mikrotik_fleet_resolve_site(): int {
	$valid = function (int $site): bool {
		if ($site === -1 || $site === 0) {
			return true;
		}

		return $site > 0 && (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM sites WHERE id = ?', [$site]) > 0;
	};

	if (isset_request_var('site')) {
		$candidate = (string) get_nfilter_request_var('site');

		if (preg_match('/^-?[0-9]+$/', $candidate) && $valid((int) $candidate)) {
			if ((int) read_user_setting('mikrotik_fleet_site', -1) !== (int) $candidate) {
				set_user_setting('mikrotik_fleet_site', (int) $candidate);
			}

			return (int) $candidate;
		}
	}

	$stored = (int) read_user_setting('mikrotik_fleet_site', -1);

	return $valid($stored) ? $stored : -1;
}

/**
 * The host condition (over alias 'h') and bound values for a Site scope.
 *
 * @param int $site The site id, 0 for no Site, or -1 for all.
 *
 * @return array{0: string, 1: array}
 */
function mikrotik_fleet_scope(int $site): array {
	if ($site < 0) {
		return ['1=1', []];
	}

	return ['h.site_id = ?', [$site]];
}

/**
 * The Site picker options: All Sites, each Site holding MikroTik devices, and
 * "No Site" when some devices are not assigned to one.
 *
 * @return array<int, string>
 */
function mikrotik_fleet_site_options(): array {
	$options = [-1 => __('All Sites', 'mikrotik')];

	$rows = db_fetch_assoc('SELECT DISTINCT h.site_id, s.name
		FROM plugin_mikrotik_system AS ms
		INNER JOIN host AS h
		ON h.id = ms.host_id
		LEFT JOIN sites AS s
		ON s.id = h.site_id
		ORDER BY s.name');

	$unassigned = false;

	foreach ((is_array($rows) ? $rows : []) as $row) {
		if ((int) $row['site_id'] > 0 && $row['name'] !== null) {
			$options[(int) $row['site_id']] = (string) $row['name'];
		} else {
			$unassigned = true;
		}
	}

	if ($unassigned) {
		$options[0] = __('No Site', 'mikrotik');
	}

	return $options;
}

/**
 * The scoped devices with their latest system readings and per-device rollups
 * (interface throughput, DHCP leases, PPPoE sessions). Memoized per Site.
 *
 * @param int $site The Site scope.
 *
 * @return array<int, array<string, mixed>>
 */
function mikrotik_fleet_devices(int $site): array {
	static $cache = [];

	if (!array_key_exists($site, $cache)) {
		[$where, $params] = mikrotik_fleet_scope($site);

		$rows = db_fetch_assoc_prepared("SELECT ms.host_id, h.description, h.hostname, h.status, h.disabled,
			h.site_id, h.availability, h.cur_time, COALESCE(s.name, '') AS site_name,
			ms.uptime, ms.cpuPercent, ms.numCpus, ms.memUsed, ms.diskUsed, ms.memSize, ms.diskSize,
			ms.licVersion, ms.firmwareVersion, ms.firmwareVersionLatest, ms.sysDescr, ms.users,
			COALESCE(i.rx, 0) AS rx, COALESCE(i.tx, 0) AS tx, COALESCE(i.ifaces, 0) AS ifaces,
			COALESCE(d.leases, 0) AS leases, COALESCE(p.pppoe, 0) AS pppoe
			FROM plugin_mikrotik_system AS ms
			INNER JOIN host AS h
			ON h.id = ms.host_id
			LEFT JOIN sites AS s
			ON s.id = h.site_id
			LEFT JOIN (
				SELECT host_id, SUM(curRxBytes) AS rx, SUM(curTxBytes) AS tx, COUNT(*) AS ifaces
				FROM plugin_mikrotik_interfaces
				WHERE present = 1
				GROUP BY host_id
			) AS i
			ON i.host_id = ms.host_id
			LEFT JOIN (
				SELECT host_id, COUNT(*) AS leases
				FROM plugin_mikrotik_dhcp
				GROUP BY host_id
			) AS d
			ON d.host_id = ms.host_id
			LEFT JOIN (
				SELECT host_id, COUNT(*) AS pppoe
				FROM plugin_mikrotik_users
				WHERE userType = 1
				AND present = 1
				GROUP BY host_id
			) AS p
			ON p.host_id = ms.host_id
			WHERE $where
			ORDER BY h.description",
			$params);

		$cache[$site] = is_array($rows) ? $rows : [];
	}

	return $cache[$site];
}

/**
 * Availability counts and resource rollups across the scoped devices.
 *
 * @param int $site The Site scope.
 *
 * @return array<string, mixed>
 */
function mikrotik_fleet_stats(int $site): array {
	static $cache = [];

	if (array_key_exists($site, $cache)) {
		return $cache[$site];
	}

	$stats = [
		'total'        => 0,
		'up'           => 0,
		'down'         => 0,
		'rec'          => 0,
		'unk'          => 0,
		'dis'          => 0,
		'sites'        => [],
		'reporting'    => 0,
		'cpu'          => [],
		'mem'          => [],
		'disk'         => [],
		'availability' => [],
		'ping'         => [],
	];

	foreach (mikrotik_fleet_devices($site) as $device) {
		$status = mikrotik_dash_device_status($device['status'], $device['disabled']);

		$stats['total']++;
		$stats[$status['key']]++;
		$stats['sites'][(int) $device['site_id']] = true;

		if ($status['key'] === 'dis') {
			continue;
		}

		$stats['availability'][] = (float) $device['availability'];
		$stats['ping'][]         = (float) $device['cur_time'];

		if ($status['key'] === 'up' || $status['key'] === 'rec') {
			$stats['reporting']++;
			$stats['cpu'][]  = (float) $device['cpuPercent'];
			$stats['mem'][]  = (float) $device['memUsed'];
			$stats['disk'][] = (float) $device['diskUsed'];
		}
	}

	$cache[$site] = $stats;

	return $stats;
}

/**
 * The min, average and max of a list of readings (nulls when empty).
 *
 * @param float[] $values The readings.
 *
 * @return array{min: ?float, avg: ?float, max: ?float}
 */
function mikrotik_fleet_range(array $values): array {
	if (!cacti_sizeof($values)) {
		return ['min' => null, 'avg' => null, 'max' => null];
	}

	return ['min' => (float) min($values), 'avg' => array_sum($values) / cacti_sizeof($values), 'max' => (float) max($values)];
}

/**
 * Whether a plugin table holds any row for the scoped devices, with an
 * optional constant extra condition over the table alias 't'. Memoized.
 *
 * @param string $table The plugin table.
 * @param int    $site  The Site scope.
 * @param string $extra An optional constant condition.
 *
 * @return bool
 */
function mikrotik_fleet_has_rows(string $table, int $site, string $extra = ''): bool {
	static $cache = [];

	$key = $table . '|' . $site . '|' . $extra;

	if (!array_key_exists($key, $cache)) {
		[$where, $params] = mikrotik_fleet_scope($site);

		$cache[$key] = (bool) db_fetch_cell_prepared("SELECT 1
			FROM $table AS t
			INNER JOIN plugin_mikrotik_system AS ms
			ON ms.host_id = t.host_id
			INNER JOIN host AS h
			ON h.id = t.host_id
			WHERE $where" . ($extra !== '' ? " AND $extra" : '') . '
			LIMIT 1',
			$params);
	}

	return $cache[$key];
}

/**
 * The scoped health sensors. Memoized per Site.
 *
 * @param int $site The Site scope.
 *
 * @return array
 */
function mikrotik_fleet_sensors(int $site): array {
	static $cache = [];

	if (!array_key_exists($site, $cache)) {
		[$where, $params] = mikrotik_fleet_scope($site);

		$cache[$site] = mikrotik_dash_sensors($where, $params);
	}

	return $cache[$site];
}

/**
 * The Fleet Dashboard card registry for a Site: title, column span (out of 8)
 * and whether the card clips with a "show more" control. Optional-collector
 * cards are listed only while their collector is enabled and has collected
 * data; health cards only when the scoped devices report that category.
 *
 * @param int $site The Site scope.
 *
 * @return array<string, array{title: string, span: int, expandable: bool}>
 */
function mikrotik_fleet_card_meta(int $site): array {
	$meta = [
		'overview'  => ['title' => __('Fleet Overview', 'mikrotik'),      'span' => 4, 'expandable' => false],
		'status'    => ['title' => __('Status Distribution', 'mikrotik'), 'span' => 4, 'expandable' => false],
		'resources' => ['title' => __('Fleet Resources', 'mikrotik'),     'span' => 4, 'expandable' => false],
		'gauges'    => ['title' => __('Fleet Gauges', 'mikrotik'),        'span' => 4, 'expandable' => false],
	];

	if (mikrotik_dash_collector_enabled('mikrotik_interfaces_freq') && mikrotik_fleet_has_rows('plugin_mikrotik_interfaces', $site)) {
		$meta['traffic']        = ['title' => __('Fleet Traffic', 'mikrotik'),            'span' => 4, 'expandable' => false];
		$meta['top_interfaces'] = ['title' => __('Busiest Interfaces', 'mikrotik'),       'span' => 4, 'expandable' => true];
	}

	if (mikrotik_dash_collector_enabled('mikrotik_dns_dhcp_list_freq') && mikrotik_fleet_has_rows('plugin_mikrotik_dhcp', $site)) {
		$meta['dhcp']         = ['title' => __('DHCP Addresses', 'mikrotik'),             'span' => 4, 'expandable' => false];
		$meta['dhcp_servers'] = ['title' => __('DHCP Servers', 'mikrotik'),               'span' => 4, 'expandable' => true];
	}

	if (mikrotik_dash_collector_enabled('mikrotik_queues_freq') && mikrotik_fleet_has_rows('plugin_mikrotik_users', $site, 't.userType = 1')) {
		$meta['pppoe'] = ['title' => __('PPPoE Clients', 'mikrotik'), 'span' => 4, 'expandable' => true];
	}

	if (mikrotik_dash_collector_enabled('mikrotik_users_freq') && mikrotik_fleet_has_rows('plugin_mikrotik_users', $site, 't.userType = 0')) {
		$meta['hotspot'] = ['title' => __('HotSpot Users', 'mikrotik'), 'span' => 4, 'expandable' => true];
	}

	if (mikrotik_dash_collector_enabled('mikrotik_queues_freq') && mikrotik_fleet_has_rows('plugin_mikrotik_queues', $site)) {
		$meta['queues'] = ['title' => __('Simple Queues', 'mikrotik'), 'span' => 4, 'expandable' => true];
	}

	if (mikrotik_dash_collector_enabled('mikrotik_trees_freq') && mikrotik_fleet_has_rows('plugin_mikrotik_trees', $site)) {
		$meta['trees'] = ['title' => __('Queue Trees', 'mikrotik'), 'span' => 4, 'expandable' => true];
	}

	if (mikrotik_fleet_has_rows('plugin_mikrotik_wireless_aps', $site) || mikrotik_fleet_has_rows('plugin_mikrotik_wireless_registrations', $site)) {
		$meta['wireless'] = ['title' => __('Wireless', 'mikrotik'), 'span' => 4, 'expandable' => true];
	}

	$sensors = mikrotik_fleet_sensors($site);

	if (cacti_sizeof(mikrotik_dash_sensors_in($sensors, 'temperature'))) {
		$meta['health_temp'] = ['title' => __('Fleet Temperatures', 'mikrotik'), 'span' => 4, 'expandable' => true];
	}

	if (cacti_sizeof(mikrotik_dash_sensors_in($sensors, 'power')) || cacti_sizeof(mikrotik_dash_sensors_in($sensors, 'state'))) {
		$meta['health_power'] = ['title' => __('Fleet Power Supplies', 'mikrotik'), 'span' => 4, 'expandable' => true];
	}

	if (cacti_sizeof(mikrotik_dash_sensors_in($sensors, 'fan'))) {
		$meta['health_fans'] = ['title' => __('Fleet Fans', 'mikrotik'), 'span' => 4, 'expandable' => true];
	}

	$meta['firmware'] = ['title' => __('RouterOS Versions', 'mikrotik'), 'span' => 4, 'expandable' => true];
	$meta['polling']  = ['title' => __('Polling Status', 'mikrotik'),    'span' => 4, 'expandable' => true];
	$meta['devices']  = ['title' => __('Devices', 'mikrotik'),           'span' => 8, 'expandable' => true];

	return $meta;
}

/**
 * Render the Fleet Overview tiles.
 *
 * @param int $site The Site scope.
 *
 * @return string
 */
function mikrotik_fleet_body_overview(int $site): string {
	$stats = mikrotik_fleet_stats($site);

	if ($stats['total'] === 0) {
		return mikrotik_dash_empty(__('No MikroTik devices have been discovered for this scope yet.', 'mikrotik'));
	}

	$upgrades = 0;
	$latest   = (string) read_config_option('mikrotik_latestversion');

	foreach (mikrotik_fleet_devices($site) as $device) {
		if ($latest !== '' && (string) $device['licVersion'] !== '' && version_compare((string) $device['licVersion'], $latest, '<')) {
			$upgrades++;
		}
	}

	return mikrotik_dash_tiles([
		mikrotik_dash_tile(number_format_i18n($stats['total'], 0), __('Devices', 'mikrotik')),
		mikrotik_dash_tile(number_format_i18n($stats['up'], 0), __('Up', 'mikrotik'), $stats['up'] > 0 ? 'up' : ''),
		mikrotik_dash_tile(number_format_i18n($stats['down'], 0), __('Down', 'mikrotik'), $stats['down'] > 0 ? 'down' : ''),
		mikrotik_dash_tile(number_format_i18n($stats['rec'], 0), __('Recovering', 'mikrotik'), $stats['rec'] > 0 ? 'rec' : ''),
		mikrotik_dash_tile(number_format_i18n($stats['dis'], 0), __('Disabled', 'mikrotik')),
		mikrotik_dash_tile(number_format_i18n(cacti_sizeof($stats['sites']), 0), __('Sites', 'mikrotik')),
		mikrotik_dash_tile(number_format_i18n($upgrades, 0), __('RouterOS Behind', 'mikrotik'), $upgrades > 0 ? 'rec' : ''),
	]);
}

/**
 * Render the Status Distribution bar.
 *
 * @param int $site The Site scope.
 *
 * @return string
 */
function mikrotik_fleet_body_status(int $site): string {
	$stats = mikrotik_fleet_stats($site);

	$html = mikrotik_dash_stack([
		['count' => $stats['up'],   'class' => 'up',   'label' => __('Up', 'mikrotik')],
		['count' => $stats['down'], 'class' => 'down', 'label' => __('Down', 'mikrotik')],
		['count' => $stats['rec'],  'class' => 'rec',  'label' => __('Recovering', 'mikrotik')],
		['count' => $stats['unk'],  'class' => 'unk',  'label' => __('Unknown', 'mikrotik')],
		['count' => $stats['dis'],  'class' => 'dis',  'label' => __('Disabled', 'mikrotik')],
	]);

	if ($html === '') {
		return mikrotik_dash_empty(__('No MikroTik devices have been discovered for this scope yet.', 'mikrotik'));
	}

	$availability = mikrotik_fleet_range($stats['availability']);
	$ping         = mikrotik_fleet_range($stats['ping']);

	return $html . '<p class="mikrotikDashNote">'
		. html_escape(__('Average availability %s, average response %s.', mikrotik_dash_value($availability['avg'], '%'), mikrotik_dash_value($ping['avg'], ' ms'), 'mikrotik'))
		. '</p>';
}

/**
 * Render the min/avg/max CPU, memory and disk bullets.
 *
 * @param int $site The Site scope.
 *
 * @return string
 */
function mikrotik_fleet_body_resources(int $site): string {
	$stats = mikrotik_fleet_stats($site);

	if ($stats['reporting'] === 0) {
		return mikrotik_dash_empty(__('No reachable devices are reporting resources yet.', 'mikrotik'));
	}

	$html = '';

	foreach (['cpu' => __('CPU', 'mikrotik'), 'mem' => __('Memory Used', 'mikrotik'), 'disk' => __('Disk Used', 'mikrotik')] as $key => $label) {
		$range = mikrotik_fleet_range($stats[$key]);
		$html .= mikrotik_dash_bullet($label, null, $range['min'], $range['avg'], $range['max'], 100.0, '%', mikrotik_dash_pct_severity($range['max']));
	}

	return $html . '<p class="mikrotikDashNote">' . html_escape(__('Across %s reachable devices, from the latest poll.', number_format_i18n($stats['reporting'], 0), 'mikrotik')) . '</p>';
}

/**
 * Render the average CPU, memory and disk gauges.
 *
 * @param int $site The Site scope.
 *
 * @return string
 */
function mikrotik_fleet_body_gauges(int $site): string {
	$stats = mikrotik_fleet_stats($site);

	if ($stats['reporting'] === 0) {
		return mikrotik_dash_empty(__('No reachable devices are reporting resources yet.', 'mikrotik'));
	}

	$html = '<div class="mikrotikGaugeGrid">';

	foreach (['cpu' => __('Avg CPU', 'mikrotik'), 'mem' => __('Avg Memory', 'mikrotik'), 'disk' => __('Avg Disk', 'mikrotik')] as $key => $label) {
		$range = mikrotik_fleet_range($stats[$key]);
		$sub   = __('min %s · max %s', mikrotik_dash_value($range['min'], '%'), mikrotik_dash_value($range['max'], '%'), 'mikrotik');

		$html .= mikrotik_dash_gauge_cell($label, mikrotik_dash_gauge($range['avg'], $range['min'], $range['max'], 100.0, mikrotik_dash_pct_severity($range['avg']), mikrotik_dash_value($range['avg'], '%'), $sub));
	}

	return $html . '</div>';
}

/**
 * Render the fleet interface throughput tiles.
 *
 * @param int $site The Site scope.
 *
 * @return string
 */
function mikrotik_fleet_body_traffic(int $site): string {
	[$where, $params] = mikrotik_fleet_scope($site);

	$row = db_fetch_row_prepared("SELECT COUNT(*) AS ifaces,
		SUM(CASE WHEN i.curRxBytes > 0 OR i.curTxBytes > 0 THEN 1 ELSE 0 END) AS active,
		SUM(i.curRxBytes) AS rx, SUM(i.curTxBytes) AS tx,
		SUM(i.RxBytes) AS rx_total, SUM(i.TxBytes) AS tx_total,
		SUM(i.curRxDrop + i.curTxDrop) AS drops
		FROM plugin_mikrotik_interfaces AS i
		INNER JOIN plugin_mikrotik_system AS ms
		ON ms.host_id = i.host_id
		INNER JOIN host AS h
		ON h.id = i.host_id
		WHERE i.present = 1
		AND $where",
		$params);

	if (!is_array($row) || (int) ($row['ifaces'] ?? 0) === 0) {
		return mikrotik_dash_empty(__('No interfaces have been collected for this scope yet.', 'mikrotik'));
	}

	$rx = (float) $row['rx'];
	$tx = (float) $row['tx'];

	return mikrotik_dash_tiles([
		mikrotik_dash_tile(mikrotik_dash_bits($rx), __('Inbound', 'mikrotik')),
		mikrotik_dash_tile(mikrotik_dash_bits($tx), __('Outbound', 'mikrotik')),
		mikrotik_dash_tile(mikrotik_dash_bits($rx + $tx), __('Total', 'mikrotik')),
		mikrotik_dash_tile(number_format_i18n((int) $row['ifaces'], 0), __('Interfaces', 'mikrotik')),
		mikrotik_dash_tile(number_format_i18n((int) $row['active'], 0), __('Passing Traffic', 'mikrotik'), (int) $row['active'] > 0 ? 'up' : ''),
		mikrotik_dash_tile(mikrotik_dash_bytes((float) $row['rx_total']), __('Received', 'mikrotik')),
		mikrotik_dash_tile(mikrotik_dash_bytes((float) $row['tx_total']), __('Sent', 'mikrotik')),
		mikrotik_dash_tile(number_format_i18n((float) $row['drops'], 0) . '/s', __('Drops', 'mikrotik'), (float) $row['drops'] > 0 ? 'rec' : ''),
	]) . '<p class="mikrotikDashNote">' . __esc('Summed across every monitored interface; bridge, VLAN and tunnel interfaces can count the same traffic more than once.', 'mikrotik') . '</p>';
}

/**
 * Render a "top N by rate" table.
 *
 * @param array  $rows    Rows with host_id, description, name, rin, rout.
 * @param string $label   The object column heading.
 * @param string $empty   The empty-state message.
 * @param array  $columns Extra columns: heading => row key (text).
 *
 * @return string
 */
function mikrotik_fleet_rate_table(array $rows, string $label, string $empty, array $columns = []): string {
	if (!cacti_sizeof($rows)) {
		return mikrotik_dash_empty($empty);
	}

	$html = '<table class="mikrotikDashTable"><thead><tr><th></th>'
		. mikrotik_dash_th(__('Device', 'mikrotik'))
		. mikrotik_dash_th($label);

	foreach (array_keys($columns) as $heading) {
		$html .= mikrotik_dash_th($heading);
	}

	$html .= mikrotik_dash_th(__('In', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('Out', 'mikrotik'), true, 'right')
		. '</tr></thead><tbody>';

	foreach ($rows as $row) {
		$html .= '<tr><td>' . mikrotik_dash_glyph((int) $row['host_id']) . '</td>'
			. '<td>' . html_escape((string) $row['description']) . '</td>'
			. '<td>' . html_escape((string) $row['name']) . '</td>';

		foreach ($columns as $key) {
			$html .= '<td>' . html_escape((string) ($row[$key] ?? '')) . '</td>';
		}

		$html .= mikrotik_dash_num_td(mikrotik_dash_bits((float) $row['rin']), (float) $row['rin'])
			. mikrotik_dash_num_td(mikrotik_dash_bits((float) $row['rout']), (float) $row['rout'])
			. '</tr>';
	}

	return $html . '</tbody></table>';
}

/**
 * Render the busiest interfaces across the scope.
 *
 * @param int $site The Site scope.
 *
 * @return string
 */
function mikrotik_fleet_body_top_interfaces(int $site): string {
	[$where, $params] = mikrotik_fleet_scope($site);

	$rows = db_fetch_assoc_prepared("SELECT i.host_id, h.description, i.name, i.curRxBytes AS rin, i.curTxBytes AS rout
		FROM plugin_mikrotik_interfaces AS i
		INNER JOIN plugin_mikrotik_system AS ms
		ON ms.host_id = i.host_id
		INNER JOIN host AS h
		ON h.id = i.host_id
		WHERE i.present = 1
		AND (i.curRxBytes > 0 OR i.curTxBytes > 0)
		AND $where
		ORDER BY (i.curRxBytes + i.curTxBytes) DESC
		LIMIT 15",
		$params);

	return mikrotik_fleet_rate_table(is_array($rows) ? $rows : [], __('Interface', 'mikrotik'), __('No interfaces are passing traffic.', 'mikrotik'));
}

/**
 * The window, in seconds, within which a bound DHCP lease counts as active:
 * three DNS/DHCP collection cycles, and at least ten minutes.
 *
 * @return int
 */
function mikrotik_dash_dhcp_window(): int {
	return max(600, 3 * (int) read_config_option('mikrotik_dns_dhcp_list_freq'));
}

/**
 * Render the DHCP address tiles and distributions.
 *
 * @param int $site The Site scope.
 *
 * @return string
 */
function mikrotik_fleet_body_dhcp(int $site): string {
	[$where, $params] = mikrotik_fleet_scope($site);

	$row = db_fetch_row_prepared("SELECT COUNT(*) AS total,
		SUM(CASE WHEN d.dynamic = 0 THEN 1 ELSE 0 END) AS static_leases,
		SUM(CASE WHEN d.dynamic = 1 THEN 1 ELSE 0 END) AS dynamic_leases,
		SUM(CASE WHEN d.status = 'bound' AND d.last_updated >= NOW() - INTERVAL ? SECOND THEN 1 ELSE 0 END) AS active,
		SUM(CASE WHEN d.blocked = 1 OR d.disabled = 1 THEN 1 ELSE 0 END) AS blocked,
		COUNT(DISTINCT d.host_id, d.server) AS servers
		FROM plugin_mikrotik_dhcp AS d
		INNER JOIN plugin_mikrotik_system AS ms
		ON ms.host_id = d.host_id
		INNER JOIN host AS h
		ON h.id = d.host_id
		WHERE $where",
		array_merge([mikrotik_dash_dhcp_window()], $params));

	return mikrotik_dash_dhcp_summary(is_array($row) ? $row : []);
}

/**
 * Render a DHCP summary row (shared by the Fleet and Device dashboards):
 * total, active, static (listed first) and dynamic addresses.
 *
 * @param array $row The summary row.
 *
 * @return string
 */
function mikrotik_dash_dhcp_summary(array $row): string {
	$total = (int) ($row['total'] ?? 0);

	if ($total === 0) {
		return mikrotik_dash_empty(__('No DHCP leases have been collected for this scope yet.', 'mikrotik'));
	}

	$active  = (int) $row['active'];
	$static  = (int) $row['static_leases'];
	$dynamic = (int) $row['dynamic_leases'];

	return mikrotik_dash_tiles([
		mikrotik_dash_tile(number_format_i18n($total, 0), __('Total Addresses', 'mikrotik')),
		mikrotik_dash_tile(number_format_i18n($active, 0), __('Active', 'mikrotik'), $active > 0 ? 'up' : ''),
		mikrotik_dash_tile(number_format_i18n($static, 0), __('Static', 'mikrotik')),
		mikrotik_dash_tile(number_format_i18n($dynamic, 0), __('Dynamic', 'mikrotik')),
		mikrotik_dash_tile(number_format_i18n((int) $row['blocked'], 0), __('Blocked / Disabled', 'mikrotik'), (int) $row['blocked'] > 0 ? 'rec' : ''),
		mikrotik_dash_tile(number_format_i18n((int) $row['servers'], 0), __('Servers', 'mikrotik')),
	])
		. '<div class="mikrotikDashSection">' . __esc('Lease Type', 'mikrotik') . '</div>'
		. mikrotik_dash_stack([
			['count' => $static,  'class' => 'a', 'label' => __('Static', 'mikrotik')],
			['count' => $dynamic, 'class' => 'b', 'label' => __('Dynamic', 'mikrotik')],
		])
		. '<div class="mikrotikDashSection">' . __esc('Lease Activity', 'mikrotik') . '</div>'
		. mikrotik_dash_stack([
			['count' => $active,                     'class' => 'up',  'label' => __('Active', 'mikrotik')],
			['count' => max(0, $total - $active),    'class' => 'dis', 'label' => __('Inactive', 'mikrotik')],
		]);
}

/**
 * Render the per-server DHCP lease breakdown.
 *
 * @param int $site The Site scope.
 *
 * @return string
 */
function mikrotik_fleet_body_dhcp_servers(int $site): string {
	[$where, $params] = mikrotik_fleet_scope($site);

	$rows = db_fetch_assoc_prepared("SELECT d.host_id, h.description, d.server, COUNT(*) AS total,
		SUM(CASE WHEN d.status = 'bound' AND d.last_updated >= NOW() - INTERVAL ? SECOND THEN 1 ELSE 0 END) AS active,
		SUM(CASE WHEN d.dynamic = 0 THEN 1 ELSE 0 END) AS static_leases,
		SUM(CASE WHEN d.dynamic = 1 THEN 1 ELSE 0 END) AS dynamic_leases
		FROM plugin_mikrotik_dhcp AS d
		INNER JOIN plugin_mikrotik_system AS ms
		ON ms.host_id = d.host_id
		INNER JOIN host AS h
		ON h.id = d.host_id
		WHERE $where
		GROUP BY d.host_id, h.description, d.server
		ORDER BY total DESC, h.description, d.server",
		array_merge([mikrotik_dash_dhcp_window()], $params));

	if (!cacti_sizeof($rows)) {
		return mikrotik_dash_empty(__('No DHCP leases have been collected for this scope yet.', 'mikrotik'));
	}

	$html = '<table class="mikrotikDashTable"><thead><tr><th></th>'
		. mikrotik_dash_th(__('Device', 'mikrotik'))
		. mikrotik_dash_th(__('Server', 'mikrotik'))
		. mikrotik_dash_th(__('Total', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('Active', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('Static', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('Dynamic', 'mikrotik'), true, 'right')
		. '</tr></thead><tbody>';

	foreach ($rows as $row) {
		$html .= '<tr><td>' . mikrotik_dash_glyph((int) $row['host_id']) . '</td>'
			. '<td>' . html_escape((string) $row['description']) . '</td>'
			. '<td>' . html_escape((string) $row['server']) . '</td>'
			. mikrotik_dash_num_td(number_format_i18n((int) $row['total'], 0), (int) $row['total'])
			. mikrotik_dash_num_td(number_format_i18n((int) $row['active'], 0), (int) $row['active'])
			. mikrotik_dash_num_td(number_format_i18n((int) $row['static_leases'], 0), (int) $row['static_leases'])
			. mikrotik_dash_num_td(number_format_i18n((int) $row['dynamic_leases'], 0), (int) $row['dynamic_leases'])
			. '</tr>';
	}

	return $html . '</tbody></table>';
}

/**
 * Render a PPPoE (userType 1) or HotSpot (userType 0) user summary and the
 * busiest sessions.
 *
 * @param int $site      The Site scope.
 * @param int $user_type 1 for PPPoE, 0 for HotSpot.
 *
 * @return string
 */
function mikrotik_fleet_body_users(int $site, int $user_type): string {
	[$where, $params] = mikrotik_fleet_scope($site);

	$summary = db_fetch_row_prepared("SELECT COUNT(*) AS sessions, COUNT(DISTINCT u.host_id) AS devices,
		SUM(u.curBytesIn) AS rin, SUM(u.curBytesOut) AS rout, SUM(u.bytesIn) AS total_in, SUM(u.bytesOut) AS total_out
		FROM plugin_mikrotik_users AS u
		INNER JOIN plugin_mikrotik_system AS ms
		ON ms.host_id = u.host_id
		INNER JOIN host AS h
		ON h.id = u.host_id
		WHERE u.present = 1
		AND u.userType = ?
		AND $where",
		array_merge([$user_type], $params));

	$sessions = (int) ($summary['sessions'] ?? 0);

	if ($sessions === 0) {
		return mikrotik_dash_empty($user_type === 1 ? __('No PPPoE clients are connected in this scope.', 'mikrotik') : __('No HotSpot users are connected in this scope.', 'mikrotik'));
	}

	$rows = db_fetch_assoc_prepared("SELECT u.host_id, h.description, u.name, u.ip, u.connectTime,
		u.curBytesIn AS rin, u.curBytesOut AS rout
		FROM plugin_mikrotik_users AS u
		INNER JOIN plugin_mikrotik_system AS ms
		ON ms.host_id = u.host_id
		INNER JOIN host AS h
		ON h.id = u.host_id
		WHERE u.present = 1
		AND u.userType = ?
		AND $where
		ORDER BY (u.curBytesIn + u.curBytesOut) DESC, u.name
		LIMIT 15",
		array_merge([$user_type], $params));

	$rows = is_array($rows) ? $rows : [];

	foreach ($rows as &$row) {
		$row['uptime'] = mikrotik_dash_duration($row['connectTime']);
	}

	unset($row);

	return mikrotik_dash_tiles([
		mikrotik_dash_tile(number_format_i18n($sessions, 0), $user_type === 1 ? __('Connected Clients', 'mikrotik') : __('Connected Users', 'mikrotik'), 'up'),
		mikrotik_dash_tile(number_format_i18n((int) $summary['devices'], 0), __('Devices', 'mikrotik')),
		mikrotik_dash_tile(mikrotik_dash_bits((float) $summary['rin']), __('Inbound', 'mikrotik')),
		mikrotik_dash_tile(mikrotik_dash_bits((float) $summary['rout']), __('Outbound', 'mikrotik')),
		mikrotik_dash_tile(mikrotik_dash_bytes((float) $summary['total_in']), __('Received', 'mikrotik')),
		mikrotik_dash_tile(mikrotik_dash_bytes((float) $summary['total_out']), __('Sent', 'mikrotik')),
	])
		. '<div class="mikrotikDashSection">' . __esc('Busiest Sessions', 'mikrotik') . '</div>'
		. mikrotik_fleet_rate_table($rows, __('User', 'mikrotik'), __('No sessions are passing traffic.', 'mikrotik'), [__('Address', 'mikrotik') => 'ip', __('Uptime', 'mikrotik') => 'uptime']);
}

/**
 * Render the Simple Queue summary and the busiest queues.
 *
 * @param int $site The Site scope.
 *
 * @return string
 */
function mikrotik_fleet_body_queues(int $site): string {
	[$where, $params] = mikrotik_fleet_scope($site);

	$summary = db_fetch_row_prepared("SELECT COUNT(*) AS queues,
		SUM(CASE WHEN q.curBytesIn > 0 OR q.curBytesOut > 0 THEN 1 ELSE 0 END) AS active,
		SUM(q.curBytesIn) AS rin, SUM(q.curBytesOut) AS rout,
		SUM(q.curDroppedIn + q.curDroppedOut) AS drops
		FROM plugin_mikrotik_queues AS q
		INNER JOIN plugin_mikrotik_system AS ms
		ON ms.host_id = q.host_id
		INNER JOIN host AS h
		ON h.id = q.host_id
		WHERE q.present = 1
		AND $where",
		$params);

	if ((int) ($summary['queues'] ?? 0) === 0) {
		return mikrotik_dash_empty(__('No Simple Queues have been collected for this scope yet.', 'mikrotik'));
	}

	$rows = db_fetch_assoc_prepared("SELECT q.host_id, h.description, q.name, q.srcAddr, q.curBytesIn AS rin, q.curBytesOut AS rout
		FROM plugin_mikrotik_queues AS q
		INNER JOIN plugin_mikrotik_system AS ms
		ON ms.host_id = q.host_id
		INNER JOIN host AS h
		ON h.id = q.host_id
		WHERE q.present = 1
		AND (q.curBytesIn > 0 OR q.curBytesOut > 0)
		AND $where
		ORDER BY (q.curBytesIn + q.curBytesOut) DESC
		LIMIT 15",
		$params);

	return mikrotik_dash_tiles([
		mikrotik_dash_tile(number_format_i18n((int) $summary['queues'], 0), __('Queues', 'mikrotik')),
		mikrotik_dash_tile(number_format_i18n((int) $summary['active'], 0), __('Passing Traffic', 'mikrotik'), (int) $summary['active'] > 0 ? 'up' : ''),
		mikrotik_dash_tile(mikrotik_dash_bits((float) $summary['rin']), __('Inbound', 'mikrotik')),
		mikrotik_dash_tile(mikrotik_dash_bits((float) $summary['rout']), __('Outbound', 'mikrotik')),
		mikrotik_dash_tile(number_format_i18n((float) $summary['drops'], 0) . '/s', __('Drops', 'mikrotik'), (float) $summary['drops'] > 0 ? 'rec' : ''),
	])
		. '<div class="mikrotikDashSection">' . __esc('Busiest Queues', 'mikrotik') . '</div>'
		. mikrotik_fleet_rate_table(is_array($rows) ? $rows : [], __('Queue', 'mikrotik'), __('No queues are passing traffic.', 'mikrotik'), [__('Target', 'mikrotik') => 'srcAddr']);
}

/**
 * Render the Queue Tree summary and the busiest trees.
 *
 * @param int $site The Site scope.
 *
 * @return string
 */
function mikrotik_fleet_body_trees(int $site): string {
	[$where, $params] = mikrotik_fleet_scope($site);

	$summary = db_fetch_row_prepared("SELECT COUNT(*) AS trees,
		SUM(CASE WHEN t.curBytes > 0 THEN 1 ELSE 0 END) AS active,
		SUM(t.curBytes) AS rate, SUM(t.bytes) AS total
		FROM plugin_mikrotik_trees AS t
		INNER JOIN plugin_mikrotik_system AS ms
		ON ms.host_id = t.host_id
		INNER JOIN host AS h
		ON h.id = t.host_id
		WHERE t.present = 1
		AND $where",
		$params);

	if ((int) ($summary['trees'] ?? 0) === 0) {
		return mikrotik_dash_empty(__('No Queue Trees have been collected for this scope yet.', 'mikrotik'));
	}

	$rows = db_fetch_assoc_prepared("SELECT t.host_id, h.description, t.name, t.flow, t.curBytes AS rate
		FROM plugin_mikrotik_trees AS t
		INNER JOIN plugin_mikrotik_system AS ms
		ON ms.host_id = t.host_id
		INNER JOIN host AS h
		ON h.id = t.host_id
		WHERE t.present = 1
		AND t.curBytes > 0
		AND $where
		ORDER BY t.curBytes DESC
		LIMIT 15",
		$params);

	$html = mikrotik_dash_tiles([
		mikrotik_dash_tile(number_format_i18n((int) $summary['trees'], 0), __('Queue Trees', 'mikrotik')),
		mikrotik_dash_tile(number_format_i18n((int) $summary['active'], 0), __('Passing Traffic', 'mikrotik'), (int) $summary['active'] > 0 ? 'up' : ''),
		mikrotik_dash_tile(mikrotik_dash_bits((float) $summary['rate']), __('Throughput', 'mikrotik')),
		mikrotik_dash_tile(mikrotik_dash_bytes((float) $summary['total']), __('Total Bytes', 'mikrotik')),
	]) . '<div class="mikrotikDashSection">' . __esc('Busiest Queue Trees', 'mikrotik') . '</div>';

	if (!cacti_sizeof($rows)) {
		return $html . mikrotik_dash_empty(__('No Queue Trees are passing traffic.', 'mikrotik'));
	}

	$html .= '<table class="mikrotikDashTable"><thead><tr><th></th>'
		. mikrotik_dash_th(__('Device', 'mikrotik'))
		. mikrotik_dash_th(__('Queue Tree', 'mikrotik'))
		. mikrotik_dash_th(__('Flow', 'mikrotik'))
		. mikrotik_dash_th(__('Rate', 'mikrotik'), true, 'right')
		. '</tr></thead><tbody>';

	foreach ($rows as $row) {
		$html .= '<tr><td>' . mikrotik_dash_glyph((int) $row['host_id']) . '</td>'
			. '<td>' . html_escape((string) $row['description']) . '</td>'
			. '<td>' . html_escape((string) $row['name']) . '</td>'
			. '<td>' . html_escape((string) $row['flow']) . '</td>'
			. mikrotik_dash_num_td(mikrotik_dash_bits((float) $row['rate']), (float) $row['rate'])
			. '</tr>';
	}

	return $html . '</tbody></table>';
}

/**
 * Render the wireless access point and client summary.
 *
 * @param int $site The Site scope.
 *
 * @return string
 */
function mikrotik_fleet_body_wireless(int $site): string {
	[$where, $params] = mikrotik_fleet_scope($site);

	$aps = db_fetch_assoc_prepared("SELECT a.host_id, h.description, a.apSSID, a.apBand, a.apClientCount, a.apNoiseFloor, a.apOverallTxCCQ
		FROM plugin_mikrotik_wireless_aps AS a
		INNER JOIN plugin_mikrotik_system AS ms
		ON ms.host_id = a.host_id
		INNER JOIN host AS h
		ON h.id = a.host_id
		WHERE a.present = 1
		AND $where
		ORDER BY a.apClientCount DESC, h.description",
		$params);

	$regs = db_fetch_row_prepared("SELECT COUNT(*) AS clients, AVG(r.Strength) AS strength, AVG(r.SignalToNoise) AS snr,
		MIN(r.Strength) AS weakest
		FROM plugin_mikrotik_wireless_registrations AS r
		INNER JOIN plugin_mikrotik_system AS ms
		ON ms.host_id = r.host_id
		INNER JOIN host AS h
		ON h.id = r.host_id
		WHERE r.present = 1
		AND $where",
		$params);

	$clients = (int) ($regs['clients'] ?? 0);

	if (!cacti_sizeof($aps) && $clients === 0) {
		return mikrotik_dash_empty(__('No wireless data has been collected for this scope yet.', 'mikrotik'));
	}

	$num = function ($value, string $unit): string {
		return $value !== null && is_numeric($value) ? mikrotik_dash_value((float) $value, $unit) : __('N/A', 'mikrotik');
	};

	$html = mikrotik_dash_tiles([
		mikrotik_dash_tile(number_format_i18n(cacti_sizeof($aps), 0), __('Access Points', 'mikrotik')),
		mikrotik_dash_tile(number_format_i18n($clients, 0), __('Clients', 'mikrotik'), $clients > 0 ? 'up' : ''),
		mikrotik_dash_tile($num($regs['strength'] ?? null, ' dBm'), __('Avg Signal', 'mikrotik')),
		mikrotik_dash_tile($num($regs['weakest'] ?? null, ' dBm'), __('Weakest Signal', 'mikrotik')),
		mikrotik_dash_tile($num($regs['snr'] ?? null, ' dB'), __('Avg SNR', 'mikrotik')),
	]);

	if (!cacti_sizeof($aps)) {
		return $html;
	}

	$html .= '<div class="mikrotikDashSection">' . __esc('Access Points', 'mikrotik') . '</div>'
		. '<table class="mikrotikDashTable"><thead><tr><th></th>'
		. mikrotik_dash_th(__('Device', 'mikrotik'))
		. mikrotik_dash_th(__('SSID', 'mikrotik'))
		. mikrotik_dash_th(__('Band', 'mikrotik'))
		. mikrotik_dash_th(__('Clients', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('Noise Floor', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('CCQ', 'mikrotik'), true, 'right')
		. '</tr></thead><tbody>';

	foreach ($aps as $ap) {
		$html .= '<tr><td>' . mikrotik_dash_glyph((int) $ap['host_id']) . '</td>'
			. '<td>' . html_escape((string) $ap['description']) . '</td>'
			. '<td>' . html_escape((string) $ap['apSSID']) . '</td>'
			. '<td>' . html_escape((string) $ap['apBand']) . '</td>'
			. mikrotik_dash_num_td(number_format_i18n((int) $ap['apClientCount'], 0), (int) $ap['apClientCount'])
			. mikrotik_dash_num_td($num($ap['apNoiseFloor'], ' dBm'), $ap['apNoiseFloor'])
			. mikrotik_dash_num_td($num($ap['apOverallTxCCQ'], '%'), $ap['apOverallTxCCQ'])
			. '</tr>';
	}

	return $html . '</tbody></table>';
}

/**
 * Group sensors by label into min/avg/max ranges.
 *
 * @param array $sensors Sensors of one category.
 *
 * @return array<string, array{min: ?float, avg: ?float, max: ?float, count: int, unit: string}>
 */
function mikrotik_fleet_sensor_ranges(array $sensors): array {
	$values = [];
	$units  = [];

	foreach ($sensors as $sensor) {
		$values[$sensor['label']][] = $sensor['value'];
		$units[$sensor['label']]    = $sensor['unit'];
	}

	ksort($values, SORT_NATURAL | SORT_FLAG_CASE);

	$ranges = [];

	foreach ($values as $label => $list) {
		$ranges[$label] = mikrotik_fleet_range($list) + ['count' => cacti_sizeof($list), 'unit' => $units[$label]];
	}

	return $ranges;
}

/**
 * Render the fleet health cards: temperatures, power supplies and fans.
 *
 * @param int    $site     The Site scope.
 * @param string $category 'temperature', 'power' or 'fan'.
 *
 * @return string
 */
function mikrotik_fleet_body_health(int $site, string $category): string {
	$sensors = mikrotik_fleet_sensors($site);
	$list    = mikrotik_dash_sensors_in($sensors, $category);
	$html    = '';

	if ($category === 'power') {
		$states = mikrotik_dash_sensors_in($sensors, 'state');
		$failed = [];
		$watts  = 0.0;
		$wcount = 0;

		foreach ($states as $state) {
			if ((int) $state['value'] === 0) {
				$failed[] = $state;
			}
		}

		foreach ($list as $sensor) {
			if (strtoupper($sensor['unit']) === 'W') {
				$watts += $sensor['value'];
				$wcount++;
			}
		}

		$tiles = [];

		if (cacti_sizeof($states)) {
			$tiles[] = mikrotik_dash_tile(number_format_i18n(cacti_sizeof($states) - cacti_sizeof($failed), 0), __('PSUs OK', 'mikrotik'), 'up');
			$tiles[] = mikrotik_dash_tile(number_format_i18n(cacti_sizeof($failed), 0), __('PSUs Failed', 'mikrotik'), cacti_sizeof($failed) ? 'down' : '');
		}

		if ($wcount > 0) {
			$tiles[] = mikrotik_dash_tile(mikrotik_dash_value($watts, ' W'), __('Total Power', 'mikrotik'));
		}

		$html .= cacti_sizeof($tiles) ? mikrotik_dash_tiles($tiles) : '';

		foreach ($failed as $state) {
			$html .= '<p class="mikrotikDashNote">' . mikrotik_dash_glyph($state['host_id']) . ' '
				. html_escape(__('%s: %s has failed', $state['description'], $state['label'], 'mikrotik')) . '</p>';
		}
	} elseif ($category === 'fan') {
		$stopped = 0;

		foreach ($list as $sensor) {
			if ($sensor['value'] <= 0) {
				$stopped++;
			}
		}

		$html .= mikrotik_dash_tiles([
			mikrotik_dash_tile(number_format_i18n(cacti_sizeof($list), 0), __('Fans Reporting', 'mikrotik')),
			mikrotik_dash_tile(number_format_i18n($stopped, 0), __('Stopped', 'mikrotik'), $stopped > 0 ? 'rec' : ''),
		]);
	}

	$is_temp = $category === 'temperature';

	foreach (mikrotik_fleet_sensor_ranges($list) as $label => $range) {
		$unit  = $range['unit'] === 'C' ? '°C' : ' ' . $range['unit'];
		$scale = $is_temp ? max(100.0, (float) $range['max'] * 1.1) : max(1.0, (float) $range['max'] * 1.25);
		$sev   = $is_temp ? mikrotik_dash_temp_severity($range['max']) : '';

		$html .= mikrotik_dash_bullet($label . ' (' . number_format_i18n($range['count'], 0) . ')', null, $range['min'], $range['avg'], $range['max'], $scale, $unit, $sev);
	}

	if ($category === 'temperature' && cacti_sizeof($list)) {
		usort($list, function ($a, $b) {
			return $b['value'] <=> $a['value'];
		});

		$html .= '<div class="mikrotikDashSection">' . __esc('Hottest Sensors', 'mikrotik') . '</div>'
			. '<table class="mikrotikDashTable"><thead><tr><th></th>'
			. mikrotik_dash_th(__('Device', 'mikrotik'))
			. mikrotik_dash_th(__('Sensor', 'mikrotik'))
			. mikrotik_dash_th(__('Temperature', 'mikrotik'), true, 'right')
			. '</tr></thead><tbody>';

		foreach (array_slice($list, 0, 10) as $sensor) {
			$html .= '<tr><td>' . mikrotik_dash_glyph($sensor['host_id']) . '</td>'
				. '<td>' . html_escape($sensor['description']) . '</td>'
				. '<td>' . html_escape($sensor['label']) . '</td>'
				. mikrotik_dash_num_td(mikrotik_dash_value($sensor['value'], '°C'), $sensor['value'])
				. '</tr>';
		}

		$html .= '</tbody></table>';
	}

	return $html !== '' ? $html : mikrotik_dash_empty(__('No health readings are available for this scope.', 'mikrotik'));
}

/**
 * Render the RouterOS version distribution and pending upgrades.
 *
 * @param int $site The Site scope.
 *
 * @return string
 */
function mikrotik_fleet_body_firmware(int $site): string {
	$devices = mikrotik_fleet_devices($site);

	if (!cacti_sizeof($devices)) {
		return mikrotik_dash_empty(__('No MikroTik devices have been discovered for this scope yet.', 'mikrotik'));
	}

	$latest   = (string) read_config_option('mikrotik_latestversion');
	$versions = [];
	$behind   = 0;
	$boot     = 0;

	foreach ($devices as $device) {
		$version = trim((string) $device['licVersion']);
		$version = $version !== '' ? $version : __('Unknown', 'mikrotik');

		$versions[$version] = ($versions[$version] ?? 0) + 1;

		if ($latest !== '' && trim((string) $device['licVersion']) !== '' && version_compare((string) $device['licVersion'], $latest, '<')) {
			$behind++;
		}

		if ((string) $device['firmwareVersionLatest'] !== '' && (string) $device['firmwareVersionLatest'] !== (string) $device['firmwareVersion']) {
			$boot++;
		}
	}

	uksort($versions, function ($a, $b) {
		return version_compare((string) $b, (string) $a);
	});

	$html = mikrotik_dash_tiles([
		mikrotik_dash_tile($latest !== '' ? $latest : __('N/A', 'mikrotik'), __('Latest RouterOS', 'mikrotik')),
		mikrotik_dash_tile(number_format_i18n(cacti_sizeof($devices) - $behind, 0), __('Current', 'mikrotik'), 'up'),
		mikrotik_dash_tile(number_format_i18n($behind, 0), __('Behind', 'mikrotik'), $behind > 0 ? 'rec' : ''),
		mikrotik_dash_tile(number_format_i18n($boot, 0), __('RouterBOOT Upgrades', 'mikrotik'), $boot > 0 ? 'rec' : ''),
	]);

	$html .= '<table class="mikrotikDashTable"><thead><tr>'
		. mikrotik_dash_th(__('RouterOS Version', 'mikrotik'))
		. mikrotik_dash_th(__('Devices', 'mikrotik'), true, 'right')
		. '</tr></thead><tbody>';

	foreach ($versions as $version => $count) {
		$html .= '<tr><td>' . html_escape((string) $version) . '</td>'
			. mikrotik_dash_num_td(number_format_i18n($count, 0), $count, mikrotik_dash_meter($count / cacti_sizeof($devices) * 100))
			. '</tr>';
	}

	return $html . '</tbody></table>';
}

/**
 * The schedule status of each collector: frequency, last run and whether it
 * is overdue (no run within two cycles).
 *
 * @return array<string, array{label: string, freq: int, lastrun: int, severity: string, state: string}>
 */
function mikrotik_dash_collector_status(): array {
	global $mikrotik_frequencies;

	$status = [];
	$now    = time();

	foreach (mikrotik_dash_collectors() as $key => $collector) {
		$freq    = (int) read_config_option($collector['freq']);
		$lastrun = $collector['lastrun'] !== '' ? (int) read_config_option($collector['lastrun']) : 0;

		if ($freq === -1 || ($key === 'autodiscovery' && read_config_option('mikrotik_autodiscovery') !== 'on')) {
			$severity = '';
			$state    = __('Disabled', 'mikrotik');
		} elseif ($collector['lastrun'] === '') {
			$severity = 'up';
			$state    = __('Scheduled', 'mikrotik');
		} elseif ($lastrun <= 0) {
			$severity = 'recovering';
			$state    = __('Not Run Yet', 'mikrotik');
		} elseif ($freq > 0 && $now - $lastrun > 2 * $freq + 300) {
			$severity = 'down';
			$state    = __('Overdue', 'mikrotik');
		} else {
			$severity = 'up';
			$state    = __('OK', 'mikrotik');
		}

		$status[$key] = [
			'label'    => $collector['label'],
			'freq'     => $freq,
			'freq_txt' => is_array($mikrotik_frequencies) && isset($mikrotik_frequencies[$freq]) ? (string) $mikrotik_frequencies[$freq] : mikrotik_dash_duration($freq),
			'lastrun'  => $lastrun,
			'severity' => $severity,
			'state'    => $state,
		];
	}

	return $status;
}

/**
 * Render the Polling Status card: the last poller summary, the collector
 * processes and each collector's schedule.
 *
 * @param int $site The Site scope.
 *
 * @return string
 */
function mikrotik_fleet_body_polling(int $site): string {
	$stats   = mikrotik_dash_parse_stats((string) read_config_option('stats_mikrotik'));
	$running = (int) db_fetch_cell('SELECT COUNT(*) FROM plugin_mikrotik_processes');
	$enabled = read_config_option('mikrotik_enabled')     === 'on';
	$api     = read_config_option('mikrotik_api_enabled') === 'on';
	$fleet   = mikrotik_fleet_stats($site);
	$ping    = mikrotik_fleet_range($fleet['ping']);

	$html = mikrotik_dash_tiles([
		mikrotik_dash_tile($enabled ? __('Enabled', 'mikrotik') : __('Disabled', 'mikrotik'), __('Poller', 'mikrotik'), $enabled ? 'up' : 'down'),
		mikrotik_dash_tile($api ? __('Enabled', 'mikrotik') : __('Disabled', 'mikrotik'), __('RouterOS API', 'mikrotik'), $api ? 'up' : ''),
		mikrotik_dash_tile(isset($stats['Time']) ? mikrotik_dash_value((float) $stats['Time'], ' s') : __('N/A', 'mikrotik'), __('Last Run Time', 'mikrotik')),
		mikrotik_dash_tile($stats['Hosts'] ?? __('N/A', 'mikrotik'), __('Hosts Polled', 'mikrotik')),
		mikrotik_dash_tile($stats['Processes'] ?? __('N/A', 'mikrotik'), __('Max Collectors', 'mikrotik')),
		mikrotik_dash_tile(number_format_i18n($running, 0), __('Running Now', 'mikrotik')),
		mikrotik_dash_tile(mikrotik_dash_value($ping['avg'], ' ms'), __('Avg Response', 'mikrotik')),
		mikrotik_dash_tile(mikrotik_dash_value($ping['max'], ' ms'), __('Slowest Response', 'mikrotik')),
	]);

	$html .= '<table class="mikrotikDashTable"><thead><tr>'
		. mikrotik_dash_th(__('Collector', 'mikrotik'))
		. mikrotik_dash_th(__('Frequency', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('Last Run', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('State', 'mikrotik'), false, 'center')
		. '</tr></thead><tbody>';

	foreach (mikrotik_dash_collector_status() as $collector) {
		$ago = $collector['lastrun'] > 0 ? __('%s ago', mikrotik_dash_duration(time() - $collector['lastrun']), 'mikrotik') : __('N/A', 'mikrotik');

		$html .= '<tr><td>' . html_escape($collector['label']) . '</td>'
			. mikrotik_dash_num_td($collector['freq'] === -1 ? __('Disabled', 'mikrotik') : $collector['freq_txt'], $collector['freq'])
			. mikrotik_dash_num_td($ago, $collector['lastrun'])
			. '<td class="mikrotikDashCenter">' . mikrotik_dash_pill($collector['state'], $collector['severity']) . '</td>'
			. '</tr>';
	}

	$html .= '</tbody></table>';

	$checked = (int) read_config_option('mikrotik_latestversioncheck');

	if ($checked > 0) {
		$html .= '<p class="mikrotikDashNote">' . html_escape(__('Latest RouterOS version last checked %s ago.', mikrotik_dash_duration(time() - $checked), 'mikrotik')) . '</p>';
	}

	return $html;
}

/**
 * Render the scoped Devices table: availability, RouterOS, uptime, resource
 * meters, throughput and client counts, with the Device Dashboard drilldown.
 *
 * @param int $site The Site scope.
 *
 * @return string
 */
function mikrotik_fleet_body_devices(int $site): string {
	$devices = mikrotik_fleet_devices($site);

	if (!cacti_sizeof($devices)) {
		return mikrotik_dash_empty(__('No MikroTik devices have been discovered for this scope yet.', 'mikrotik'));
	}

	$html = '<table class="mikrotikDashTable"><thead><tr><th></th>'
		. mikrotik_dash_th(__('Device', 'mikrotik'))
		. mikrotik_dash_th(__('Site', 'mikrotik'))
		. mikrotik_dash_th(__('Status', 'mikrotik'), false, 'center')
		. mikrotik_dash_th(__('RouterOS', 'mikrotik'))
		. mikrotik_dash_th(__('Uptime', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('CPU', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('Memory', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('Disk', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('In', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('Out', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('DHCP', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('PPPoE', 'mikrotik'), true, 'right')
		. '</tr></thead><tbody>';

	foreach ($devices as $device) {
		$status  = mikrotik_dash_device_status($device['status'], $device['disabled']);
		$live    = $status['key'] === 'up' || $status['key'] === 'rec';
		$pct     = function (string $column) use ($device, $live): string {
			return $live ? mikrotik_dash_num_td(mikrotik_dash_value((float) $device[$column], '%'), (float) $device[$column], mikrotik_dash_meter((float) $device[$column])) : mikrotik_dash_num_td(__('N/A', 'mikrotik'), null);
		};
		$seconds = (int) $device['uptime'] / 100;

		$html .= '<tr><td>' . mikrotik_dash_glyph((int) $device['host_id']) . '</td>'
			. '<td><a href="' . html_escape(mikrotik_dash_device_url((int) $device['host_id'])) . '">' . html_escape((string) $device['description']) . '</a></td>'
			. '<td>' . html_escape((string) $device['site_name']) . '</td>'
			. '<td class="mikrotikDashCenter">' . mikrotik_dash_pill($status['label'], $status['severity']) . '</td>'
			. '<td>' . html_escape((string) $device['licVersion']) . '</td>'
			. mikrotik_dash_num_td($live ? mikrotik_dash_duration($seconds) : __('N/A', 'mikrotik'), $live ? $seconds : null)
			. $pct('cpuPercent') . $pct('memUsed') . $pct('diskUsed')
			. mikrotik_dash_num_td(mikrotik_dash_bits((float) $device['rx']), (float) $device['rx'])
			. mikrotik_dash_num_td(mikrotik_dash_bits((float) $device['tx']), (float) $device['tx'])
			. mikrotik_dash_num_td(number_format_i18n((int) $device['leases'], 0), (int) $device['leases'])
			. mikrotik_dash_num_td(number_format_i18n((int) $device['pppoe'], 0), (int) $device['pppoe'])
			. '</tr>';
	}

	return $html . '</tbody></table>';
}

/**
 * Render the inner body of a Fleet Dashboard card.
 *
 * @param string $key  The card identifier.
 * @param int    $site The Site scope.
 *
 * @return string
 */
function mikrotik_fleet_card_body(string $key, int $site): string {
	switch ($key) {
		case 'overview':
			return mikrotik_fleet_body_overview($site);
		case 'status':
			return mikrotik_fleet_body_status($site);
		case 'resources':
			return mikrotik_fleet_body_resources($site);
		case 'gauges':
			return mikrotik_fleet_body_gauges($site);
		case 'traffic':
			return mikrotik_fleet_body_traffic($site);
		case 'top_interfaces':
			return mikrotik_fleet_body_top_interfaces($site);
		case 'dhcp':
			return mikrotik_fleet_body_dhcp($site);
		case 'dhcp_servers':
			return mikrotik_fleet_body_dhcp_servers($site);
		case 'pppoe':
			return mikrotik_fleet_body_users($site, 1);
		case 'hotspot':
			return mikrotik_fleet_body_users($site, 0);
		case 'queues':
			return mikrotik_fleet_body_queues($site);
		case 'trees':
			return mikrotik_fleet_body_trees($site);
		case 'wireless':
			return mikrotik_fleet_body_wireless($site);
		case 'health_temp':
			return mikrotik_fleet_body_health($site, 'temperature');
		case 'health_power':
			return mikrotik_fleet_body_health($site, 'power');
		case 'health_fans':
			return mikrotik_fleet_body_health($site, 'fan');
		case 'firmware':
			return mikrotik_fleet_body_firmware($site);
		case 'polling':
			return mikrotik_fleet_body_polling($site);
		case 'devices':
			return mikrotik_fleet_body_devices($site);
	}

	return '';
}

/**
 * The header severity accent of a Fleet Dashboard card.
 *
 * @param string $key  The card identifier.
 * @param int    $site The Site scope.
 *
 * @return string 'up', 'recovering', 'down' or ''.
 */
function mikrotik_fleet_card_state(string $key, int $site): string {
	switch ($key) {
		case 'overview':
		case 'status':
		case 'devices':
			$stats = mikrotik_fleet_stats($site);

			return $stats['down'] > 0 ? 'down' : ($stats['rec'] > 0 ? 'recovering' : ($stats['up'] > 0 ? 'up' : ''));
		case 'resources':
		case 'gauges':
			$stats = mikrotik_fleet_stats($site);

			return mikrotik_dash_pct_severity(mikrotik_fleet_range($stats['cpu'])['max']);
		case 'health_temp':
			$max = null;

			foreach (mikrotik_dash_sensors_in(mikrotik_fleet_sensors($site), 'temperature') as $sensor) {
				$max = $max === null ? $sensor['value'] : max($max, $sensor['value']);
			}

			return mikrotik_dash_temp_severity($max);
		case 'health_power':
			foreach (mikrotik_dash_sensors_in(mikrotik_fleet_sensors($site), 'state') as $sensor) {
				if ((int) $sensor['value'] === 0) {
					return 'down';
				}
			}

			return '';
		case 'health_fans':
			foreach (mikrotik_dash_sensors_in(mikrotik_fleet_sensors($site), 'fan') as $sensor) {
				if ($sensor['value'] <= 0) {
					return 'recovering';
				}
			}

			return '';
		case 'polling':
			if (read_config_option('mikrotik_enabled') !== 'on') {
				return 'down';
			}

			foreach (mikrotik_dash_collector_status() as $collector) {
				if ($collector['severity'] === 'down') {
					return 'recovering';
				}
			}

			return 'up';
	}

	return '';
}

/**
 * Render a complete Fleet Dashboard card.
 *
 * @param string $key      The card identifier.
 * @param int    $site     The Site scope.
 * @param bool   $expanded Whether the card opens expanded.
 *
 * @return string '' for an unknown key.
 */
function mikrotik_fleet_render_card(string $key, int $site, bool $expanded = false): string {
	$meta = mikrotik_fleet_card_meta($site);

	if (!isset($meta[$key])) {
		return '';
	}

	return mikrotik_dash_card_chrome($key, $meta[$key]['title'], $meta[$key]['span'], $meta[$key]['expandable'], $expanded, mikrotik_fleet_card_state($key, $site), mikrotik_fleet_card_body($key, $site));
}

/**
 * AJAX: render one Fleet Dashboard card.
 *
 * @return string A JSON document with the card key and HTML.
 */
function mikrotik_fleet_card_ajax(): string {
	if (!mikrotik_dash_valid_post()) {
		return mikrotik_dash_json(['error' => __('Invalid request. Please try again.', 'mikrotik')]);
	}

	$site = mikrotik_fleet_resolve_site();
	$key  = isset_request_var('card') ? (string) get_nfilter_request_var('card') : '';

	if (!isset(mikrotik_fleet_card_meta($site)[$key])) {
		return mikrotik_dash_json(['error' => __('Unknown card.', 'mikrotik')]);
	}

	$expanded = isset_request_var('expanded') && get_nfilter_request_var('expanded') === '1';

	return mikrotik_dash_json(['card' => $key, 'html' => mikrotik_fleet_render_card($key, $site, $expanded)]);
}

/**
 * AJAX: persist the posted Fleet Dashboard layout for the current user.
 *
 * @return string A JSON status document.
 */
function mikrotik_fleet_layout_save(): string {
	if (!mikrotik_dash_valid_post()) {
		return mikrotik_dash_json(['error' => __('Invalid request. Please try again.', 'mikrotik')]);
	}

	$site = mikrotik_fleet_resolve_site();

	return mikrotik_dash_layout_store('mikrotik_fleet_layout', array_keys(mikrotik_fleet_card_meta($site)));
}

/**
 * Render the Fleet Dashboard page. Called from mikrotik.php for action=fleet.
 *
 * @return void
 */
function mikrotik_fleet_dashboard(): void {
	global $config;

	$site      = mikrotik_fleet_resolve_site();
	$meta      = mikrotik_fleet_card_meta($site);
	$available = array_keys($meta);
	$layout    = mikrotik_dash_layout_normalize(json_decode((string) read_user_setting('mikrotik_fleet_layout', '', true), true), $available);
	$absent    = array_values(array_diff($available, $layout['order']));
	$refresh   = (int) read_user_setting('mikrotik_fleet_refresh', 0);
	$page      = $config['url_path'] . 'plugins/mikrotik/mikrotik.php?action=fleet&site=' . $site . '&header=false';

	mikrotik_dash_print_css();
	mikrotik_dash_print_scripts();
	mikrotik_dash_print_refresh($refresh, $page);

	mikrotik_dash_toolbar([
		[
			'id'       => 'mikrotik_dashboard_site',
			'label'    => __('Site', 'mikrotik'),
			'url'      => 'mikrotik.php?action=fleet&site=',
			'options'  => mikrotik_fleet_site_options(),
			'selected' => $site,
		],
	], false, $absent, $meta, $refresh);

	print '<div id="mikrotik_dashboard" class="ccGrid"'
		. ' data-card-action="fleet_card" data-layout-action="fleet_layout" data-refresh-action="fleet_refresh"'
		. ' data-scope-param="site" data-scope="' . $site . '"'
		. ' data-refresh-page="' . html_escape($page) . '"'
		. ' data-core-timer="' . html_escape((string) json_encode(mikrotik_dash_core_timer())) . '"'
		. ' data-reload="' . html_escape('mikrotik.php?action=fleet&site=' . $site) . '">';

	foreach ($layout['order'] as $key) {
		print mikrotik_fleet_render_card($key, $site, !empty($layout['expanded'][$key]));
	}

	print '</div>';

	mikrotik_dash_print_init($meta, $available);
}
