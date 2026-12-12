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
 * Device Dashboard: the per-device drilldown opened from the Devices tab, the
 * Fleet Dashboard and the Device picker. A draggable grid of cards bringing
 * together the device's identity, resource gauges, processors and storage,
 * interfaces, DHCP leases (static first), PPPoE/HotSpot clients, Simple Queues,
 * Queue Trees, wireless, the health readings it really reports, its polling
 * state and its device-level Cacti graphs.
 */

include_once(__DIR__ . '/dashboard_fleet.php');

/**
 * Whether a host is a discovered MikroTik device.
 *
 * @param int $host_id The host id.
 *
 * @return bool
 */
function mikrotik_dash_device_exists(int $host_id): bool {
	if ($host_id <= 0 || !mikrotik_host_allowed($host_id)) {
		return false;
	}

	return (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_mikrotik_system WHERE host_id = ?', [$host_id]) > 0;
}

/**
 * Resolve the device the Device Dashboard shows: a valid 'device' request
 * variable wins and is remembered; otherwise the remembered device is used.
 *
 * @return int The host id, or 0 when none is available.
 */
function mikrotik_dash_resolve_device(): int {
	if (isset_request_var('device')) {
		$candidate = (string) get_nfilter_request_var('device');

		if (preg_match('/^[0-9]+$/', $candidate) && mikrotik_dash_device_exists((int) $candidate)) {
			if ((int) read_user_setting('mikrotik_dash_device', 0) !== (int) $candidate) {
				set_user_setting('mikrotik_dash_device', (int) $candidate);
			}

			return (int) $candidate;
		}
	}

	$stored = (int) read_user_setting('mikrotik_dash_device', 0);

	return mikrotik_dash_device_exists($stored) ? $stored : 0;
}

/**
 * The device's system, availability, health and API credential details.
 * Memoized per device.
 *
 * @param int $host_id The host id.
 *
 * @return array<string, mixed>
 */
function mikrotik_dash_device(int $host_id): array {
	static $cache = [];

	if (!array_key_exists($host_id, $cache)) {
		$row = db_fetch_row_prepared("SELECT ms.*, h.description, h.hostname, h.status, h.disabled, h.availability,
			h.cur_time, h.avg_time, h.status_event_count, h.status_fail_date, h.status_rec_date, h.status_last_error,
			h.snmp_version, COALESCE(s.name, '') AS site_name,
			sh.HlProcessorFrequency, sh.HlActiveFan,
			cr.`user` AS api_user, cr.`ssl` AS api_ssl
			FROM plugin_mikrotik_system AS ms
			INNER JOIN host AS h
			ON h.id = ms.host_id
			LEFT JOIN sites AS s
			ON s.id = h.site_id
			LEFT JOIN plugin_mikrotik_system_health AS sh
			ON sh.host_id = ms.host_id
			LEFT JOIN plugin_mikrotik_credentials AS cr
			ON cr.host_id = ms.host_id
			WHERE ms.host_id = ?",
			[$host_id]);

		$cache[$host_id] = is_array($row) ? $row : [];
	}

	return $cache[$host_id];
}

/**
 * The device's health sensors. Memoized per device.
 *
 * @param int $host_id The host id.
 *
 * @return array
 */
function mikrotik_dash_device_sensors(int $host_id): array {
	static $cache = [];

	if (!array_key_exists($host_id, $cache)) {
		$cache[$host_id] = mikrotik_dash_sensors('h.id = ?', [$host_id]);
	}

	return $cache[$host_id];
}

/**
 * Whether a plugin table holds rows for a device (with an optional constant
 * extra condition). Memoized.
 *
 * @param string $table   The plugin table.
 * @param int    $host_id The host id.
 * @param string $extra   An optional constant condition.
 *
 * @return bool
 */
function mikrotik_dash_host_has(string $table, int $host_id, string $extra = ''): bool {
	static $cache = [];

	$key = $table . '|' . $host_id . '|' . $extra;

	if (!array_key_exists($key, $cache)) {
		$cache[$key] = (bool) db_fetch_cell_prepared("SELECT 1 FROM $table WHERE host_id = ?" . ($extra !== '' ? " AND $extra" : '') . ' LIMIT 1', [$host_id]);
	}

	return $cache[$key];
}

/**
 * The device-level Cacti graphs (system, resource and health templates) the
 * user may view, in title order. Per-interface/queue/user graphs stay on their
 * own tabs.
 *
 * @param int $host_id The host id.
 *
 * @return array<int, array{local_graph_id: int, title_cache: string}>
 */
function mikrotik_dash_device_graphs(int $host_id): array {
	global $device_hashes, $device_health_hashes;

	static $cache = [];

	if (array_key_exists($host_id, $cache)) {
		return $cache[$host_id];
	}

	$hashes = array_merge(is_array($device_hashes) ? $device_hashes : [], is_array($device_health_hashes) ? array_values($device_health_hashes) : []);
	$ids    = [];

	if (cacti_sizeof($hashes)) {
		$rows = db_fetch_assoc_prepared('SELECT id FROM graph_templates WHERE hash IN (' . implode(',', array_fill(0, cacti_sizeof($hashes), '?')) . ')', $hashes);

		foreach ((is_array($rows) ? $rows : []) as $row) {
			$ids[] = (int) $row['id'];
		}
	}

	$graphs = [];

	if (cacti_sizeof($ids) && function_exists('get_allowed_graphs')) {
		$total  = 0;
		$graphs = get_allowed_graphs('gl.host_id=' . $host_id . ' AND gl.graph_template_id IN (' . implode(',', $ids) . ')', 'gtg.title_cache', '', $total);
	}

	$cache[$host_id] = is_array($graphs) ? $graphs : [];

	return $cache[$host_id];
}

/**
 * The Device Dashboard card registry for a device. Optional cards are listed
 * only when the device has that data; health cards only for the categories
 * the device reports; one card per device-level graph.
 *
 * @param int $host_id The host id.
 *
 * @return array<string, array{title: string, span: int, expandable: bool}>
 */
function mikrotik_dash_card_meta(int $host_id): array {
	$sensors = mikrotik_dash_device_sensors($host_id);

	$meta = [
		'identity'   => ['title' => __('Device Information', 'mikrotik'), 'span' => 4, 'expandable' => false],
		'gauge_cpu'  => ['title' => __('CPU', 'mikrotik'),                'span' => 2, 'expandable' => false],
		'gauge_mem'  => ['title' => __('Memory', 'mikrotik'),             'span' => 2, 'expandable' => false],
		'gauge_disk' => ['title' => __('Disk', 'mikrotik'),               'span' => 2, 'expandable' => false],
	];

	if (cacti_sizeof(mikrotik_dash_sensors_in($sensors, 'temperature'))) {
		$meta['gauge_temp'] = ['title' => __('Hottest Sensor', 'mikrotik'), 'span' => 2, 'expandable' => false];
	}

	if (mikrotik_dash_host_has('plugin_mikrotik_processor', $host_id)) {
		$meta['processors'] = ['title' => __('Processors', 'mikrotik'), 'span' => 4, 'expandable' => true];
	}

	if (mikrotik_dash_host_has('plugin_mikrotik_storage', $host_id, 'present = 1')) {
		$meta['storage'] = ['title' => __('Storage', 'mikrotik'), 'span' => 4, 'expandable' => true];
	}

	$has_interfaces = mikrotik_dash_host_has('plugin_mikrotik_interfaces', $host_id, 'present = 1');
	$has_dhcp       = mikrotik_dash_collector_enabled('mikrotik_dns_dhcp_list_freq') && mikrotik_dash_host_has('plugin_mikrotik_dhcp', $host_id);

	// Half-width summaries pair up ahead of the full-width tables.
	if ($has_interfaces) {
		$meta['traffic'] = ['title' => __('Traffic', 'mikrotik'), 'span' => 4, 'expandable' => false];
	}

	if ($has_dhcp) {
		$meta['dhcp'] = ['title' => __('DHCP Addresses', 'mikrotik'), 'span' => 4, 'expandable' => false];
	}

	if ($has_interfaces) {
		$meta['interfaces'] = ['title' => __('Interfaces', 'mikrotik'), 'span' => 8, 'expandable' => true];
	}

	if ($has_dhcp) {
		$meta['dhcp_leases'] = ['title' => __('DHCP Leases', 'mikrotik'), 'span' => 8, 'expandable' => true];
	}

	if (mikrotik_dash_collector_enabled('mikrotik_queues_freq') && mikrotik_dash_host_has('plugin_mikrotik_users', $host_id, 'userType = 1')) {
		$meta['pppoe'] = ['title' => __('PPPoE Clients', 'mikrotik'), 'span' => 8, 'expandable' => true];
	}

	if (mikrotik_dash_collector_enabled('mikrotik_users_freq') && mikrotik_dash_host_has('plugin_mikrotik_users', $host_id, 'userType = 0')) {
		$meta['hotspot'] = ['title' => __('HotSpot Users', 'mikrotik'), 'span' => 8, 'expandable' => true];
	}

	if (mikrotik_dash_collector_enabled('mikrotik_queues_freq') && mikrotik_dash_host_has('plugin_mikrotik_queues', $host_id)) {
		$meta['queues'] = ['title' => __('Simple Queues', 'mikrotik'), 'span' => 8, 'expandable' => true];
	}

	if (mikrotik_dash_collector_enabled('mikrotik_trees_freq') && mikrotik_dash_host_has('plugin_mikrotik_trees', $host_id)) {
		$meta['trees'] = ['title' => __('Queue Trees', 'mikrotik'), 'span' => 8, 'expandable' => true];
	}

	if (mikrotik_dash_host_has('plugin_mikrotik_wireless_aps', $host_id) || mikrotik_dash_host_has('plugin_mikrotik_wireless_registrations', $host_id)) {
		$meta['wireless'] = ['title' => __('Wireless', 'mikrotik'), 'span' => 8, 'expandable' => true];
	}

	if (cacti_sizeof(mikrotik_dash_sensors_in($sensors, 'temperature'))) {
		$meta['health_temp'] = ['title' => __('Temperatures', 'mikrotik'), 'span' => 4, 'expandable' => true];
	}

	if (cacti_sizeof(mikrotik_dash_sensors_in($sensors, 'power')) || cacti_sizeof(mikrotik_dash_sensors_in($sensors, 'state'))) {
		$meta['health_power'] = ['title' => __('Power', 'mikrotik'), 'span' => 4, 'expandable' => false];
	}

	if (cacti_sizeof(mikrotik_dash_sensors_in($sensors, 'fan'))) {
		$meta['health_fans'] = ['title' => __('Fans', 'mikrotik'), 'span' => 4, 'expandable' => false];
	}

	$meta['polling'] = ['title' => __('Polling Status', 'mikrotik'), 'span' => 4, 'expandable' => true];

	foreach (mikrotik_dash_device_graphs($host_id) as $graph) {
		$meta['graph_' . (int) $graph['local_graph_id']] = ['title' => (string) $graph['title_cache'], 'span' => 4, 'expandable' => false];
	}

	return $meta;
}

/**
 * Render the Device Information card.
 *
 * @param int $host_id The host id.
 *
 * @return string
 */
function mikrotik_dash_body_identity(int $host_id): string {
	$device = mikrotik_dash_device($host_id);

	if (!cacti_sizeof($device)) {
		return mikrotik_dash_empty(__('No information has been collected for this device yet.', 'mikrotik'));
	}

	$status = mikrotik_dash_device_status($device['status'], $device['disabled']);
	$latest = (string) read_config_option('mikrotik_latestversion');
	$ros    = (string) $device['licVersion'];

	if ($ros !== '' && $latest !== '' && version_compare($ros, $latest, '<')) {
		$ros = __('%s (%s available)', $ros, $latest, 'mikrotik');
	}

	$boot = (string) $device['firmwareVersion'];

	if ((string) $device['firmwareVersionLatest'] !== '' && (string) $device['firmwareVersionLatest'] !== $boot) {
		$boot = __('%s (upgrade to %s pending)', $boot, (string) $device['firmwareVersionLatest'], 'mikrotik');
	}

	$freq = isset($device['HlProcessorFrequency']) && is_numeric($device['HlProcessorFrequency']) && (float) $device['HlProcessorFrequency'] > 0
		? number_format_i18n((float) $device['HlProcessorFrequency'], 0) . ' MHz' : '';

	return '<div class="mikrotikDashStatus">' . mikrotik_dash_pill($status['label'], $status['severity']) . '</div>'
		. mikrotik_dash_kv([
			[__('Device', 'mikrotik'), $device['description']],
			[__('Hostname', 'mikrotik'), $device['hostname']],
			[__('Site', 'mikrotik'), $device['site_name']],
			[__('System Name', 'mikrotik'), $device['sysName']],
			[__('Description', 'mikrotik'), $device['sysDescr']],
			[__('RouterOS', 'mikrotik'), $ros],
			[__('RouterBOOT Firmware', 'mikrotik'), $boot],
			[__('Serial Number', 'mikrotik'), $device['serialNumber']],
			[__('Software ID', 'mikrotik'), $device['softwareID']],
			[__('CPUs', 'mikrotik'), (int) $device['numCpus'] > 0 ? (string) (int) $device['numCpus'] : ''],
			[__('CPU Frequency', 'mikrotik'), $freq],
			[__('Memory', 'mikrotik'), (float) $device['memSize'] > 0 ? mikrotik_dash_bytes((float) $device['memSize']) : ''],
			[__('Disk', 'mikrotik'), (float) $device['diskSize'] > 0 ? mikrotik_dash_bytes((float) $device['diskSize']) : ''],
			[__('Uptime', 'mikrotik'), (int) $device['uptime'] > 0 ? mikrotik_dash_duration((int) $device['uptime'] / 100) : ''],
			[__('Location', 'mikrotik'), $device['sysLocation']],
			[__('Contact', 'mikrotik'), $device['sysContact']],
		]);
}

/**
 * Render a resource gauge card (CPU, memory, disk) or the hottest-sensor gauge.
 *
 * @param string $key     'gauge_cpu', 'gauge_mem', 'gauge_disk' or 'gauge_temp'.
 * @param int    $host_id The host id.
 *
 * @return string
 */
function mikrotik_dash_body_gauge(string $key, int $host_id): string {
	$device = mikrotik_dash_device($host_id);

	if ($key === 'gauge_temp') {
		$hottest = null;

		foreach (mikrotik_dash_sensors_in(mikrotik_dash_device_sensors($host_id), 'temperature') as $sensor) {
			if ($hottest === null || $sensor['value'] > $hottest['value']) {
				$hottest = $sensor;
			}
		}

		if ($hottest === null) {
			return mikrotik_dash_empty(__('This device reports no temperatures.', 'mikrotik'));
		}

		return mikrotik_dash_gauge($hottest['value'], null, null, 100.0, mikrotik_dash_temp_severity($hottest['value']), mikrotik_dash_value($hottest['value'], '°C'), $hottest['label']);
	}

	$status = mikrotik_dash_device_status($device['status'] ?? 0, $device['disabled'] ?? '');

	if ($status['key'] !== 'up' && $status['key'] !== 'rec') {
		return mikrotik_dash_empty(__('The device is not reachable.', 'mikrotik'));
	}

	if ($key === 'gauge_cpu') {
		$loads = db_fetch_assoc_prepared('SELECT `load` FROM plugin_mikrotik_processor WHERE host_id = ? AND present = 1', [$host_id]);
		$range = mikrotik_fleet_range(array_map(function ($row) {
			return (float) $row['load'];
		}, is_array($loads) ? $loads : []));
		$value = (float) $device['cpuPercent'];
		$sub   = $range['min'] !== null && cacti_sizeof($loads) > 1 ? __('cores %s – %s', mikrotik_dash_value($range['min'], '%'), mikrotik_dash_value($range['max'], '%'), 'mikrotik') : '';

		return mikrotik_dash_gauge($value, cacti_sizeof($loads) > 1 ? $range['min'] : null, cacti_sizeof($loads) > 1 ? $range['max'] : null, 100.0, mikrotik_dash_pct_severity($value), mikrotik_dash_value($value, '%'), $sub);
	}

	$column = $key === 'gauge_mem' ? 'memUsed' : 'diskUsed';
	$size   = $key === 'gauge_mem' ? 'memSize' : 'diskSize';
	$value  = (float) $device[$column];
	$sub    = (float) $device[$size] > 0 ? __('of %s', mikrotik_dash_bytes((float) $device[$size]), 'mikrotik') : '';

	return mikrotik_dash_gauge($value, null, null, 100.0, mikrotik_dash_pct_severity($value), mikrotik_dash_value($value, '%'), $sub);
}

/**
 * Render a bullet per processor core.
 *
 * @param int $host_id The host id.
 *
 * @return string
 */
function mikrotik_dash_body_processors(int $host_id): string {
	$rows = db_fetch_assoc_prepared('SELECT `index`, `load` FROM plugin_mikrotik_processor WHERE host_id = ? AND present = 1 ORDER BY `index`', [$host_id]);

	if (!cacti_sizeof($rows)) {
		return mikrotik_dash_empty(__('No processor readings have been collected yet.', 'mikrotik'));
	}

	$html = '';
	$core = 0;

	foreach ($rows as $row) {
		$load  = (float) $row['load'];
		$html .= mikrotik_dash_bullet(__('Core %d', $core++, 'mikrotik'), $load, null, null, null, 100.0, '%', mikrotik_dash_pct_severity($load));
	}

	return $html;
}

/**
 * Render the storage table.
 *
 * @param int $host_id The host id.
 *
 * @return string
 */
function mikrotik_dash_body_storage(int $host_id): string {
	$rows = db_fetch_assoc_prepared('SELECT description, allocationUnits, size, used
		FROM plugin_mikrotik_storage
		WHERE host_id = ?
		AND present = 1
		ORDER BY description',
		[$host_id]);

	if (!cacti_sizeof($rows)) {
		return mikrotik_dash_empty(__('No storage has been collected yet.', 'mikrotik'));
	}

	$html = '<table class="mikrotikDashTable"><thead><tr>'
		. mikrotik_dash_th(__('Storage', 'mikrotik'))
		. mikrotik_dash_th(__('Size', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('Used', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('Used %', 'mikrotik'), true, 'right')
		. '</tr></thead><tbody>';

	foreach ($rows as $row) {
		$unit = max(1, (int) $row['allocationUnits']);
		$size = (float) $row['size'] * $unit;
		$used = (float) $row['used'] * $unit;
		$pct  = $size > 0 ? $used / $size * 100 : null;

		$html .= '<tr><td>' . html_escape((string) $row['description']) . '</td>'
			. mikrotik_dash_num_td(mikrotik_dash_bytes($size), $size)
			. mikrotik_dash_num_td(mikrotik_dash_bytes($used), $used)
			. mikrotik_dash_num_td(mikrotik_dash_value($pct, '%'), $pct, mikrotik_dash_meter($pct))
			. '</tr>';
	}

	return $html . '</tbody></table>';
}

/**
 * Render the device throughput tiles.
 *
 * @param int $host_id The host id.
 *
 * @return string
 */
function mikrotik_dash_body_traffic(int $host_id): string {
	// Interfaces are counted like the Interfaces tab, which lists only named interfaces
	$row = db_fetch_row_prepared("SELECT SUM(CASE WHEN name != '' THEN 1 ELSE 0 END) AS ifaces,
		SUM(CASE WHEN name != '' AND (curRxBytes > 0 OR curTxBytes > 0) THEN 1 ELSE 0 END) AS active,
		SUM(curRxBytes) AS rx, SUM(curTxBytes) AS tx, SUM(RxBytes) AS rx_total, SUM(TxBytes) AS tx_total,
		SUM(curRxDrop + curTxDrop) AS drops, MAX(last_seen) AS last_seen
		FROM plugin_mikrotik_interfaces
		WHERE host_id = ?
		AND present = 1",
		[$host_id]);

	if (!is_array($row) || (int) $row['ifaces'] === 0) {
		return mikrotik_dash_empty(__('No interfaces have been collected yet.', 'mikrotik'));
	}

	$title = __('List these interfaces', 'mikrotik');

	return mikrotik_dash_tiles([
		mikrotik_dash_tile(mikrotik_dash_bits((float) $row['rx']), __('Inbound', 'mikrotik')),
		mikrotik_dash_tile(mikrotik_dash_bits((float) $row['tx']), __('Outbound', 'mikrotik')),
		mikrotik_dash_tile(number_format_i18n((int) $row['ifaces'], 0), __('Interfaces', 'mikrotik'), '', mikrotik_dash_list_url('interfaces', ['device' => $host_id]), $title),
		mikrotik_dash_tile(number_format_i18n((int) $row['active'], 0), __('Passing Traffic', 'mikrotik'), (int) $row['active'] > 0 ? 'up' : '', mikrotik_dash_list_url('interfaces', ['device' => $host_id, 'active' => 'true']), $title),
		mikrotik_dash_tile(mikrotik_dash_bytes((float) $row['rx_total']), __('Received', 'mikrotik')),
		mikrotik_dash_tile(mikrotik_dash_bytes((float) $row['tx_total']), __('Sent', 'mikrotik')),
		mikrotik_dash_tile(number_format_i18n((float) $row['drops'], 0) . '/s', __('Drops', 'mikrotik'), (float) $row['drops'] > 0 ? 'rec' : ''),
	]) . '<p class="mikrotikDashNote">' . __esc('Summed across every interface; bridge, VLAN and tunnel interfaces can count the same traffic more than once.', 'mikrotik') . '</p>';
}

/**
 * Render the interfaces table, busiest first.
 *
 * @param int $host_id The host id.
 *
 * @return string
 */
function mikrotik_dash_body_interfaces(int $host_id): string {
	$rows = db_fetch_assoc_prepared('SELECT name, curRxBytes, curTxBytes, RxBytes, TxBytes,
		(RxTooShort + RxTooLong + RxFCFSError + RxAlignError + RxFragment + RxOverflow + RxLengthError + RxCodeError + RxCarrierError + RxJabber) AS rx_errors,
		(TxUnderrun + TxLateCollision + TxExCollision + TxJabber + TxFCFSError + TxFragment) AS tx_errors,
		(RxDrop + TxDrop) AS drops, last_seen
		FROM plugin_mikrotik_interfaces
		WHERE host_id = ?
		AND present = 1
		ORDER BY (curRxBytes + curTxBytes) DESC, name',
		[$host_id]);

	if (!cacti_sizeof($rows)) {
		return mikrotik_dash_empty(__('No interfaces have been collected yet.', 'mikrotik'));
	}

	$html = '<table class="mikrotikDashTable"><thead><tr>'
		. mikrotik_dash_th(__('Interface', 'mikrotik'))
		. mikrotik_dash_th(__('In', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('Out', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('Received', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('Sent', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('Rx Errors', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('Tx Errors', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('Drops', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('Last Seen', 'mikrotik'), false, 'right')
		. '</tr></thead><tbody>';

	foreach ($rows as $row) {
		$html .= '<tr><td>' . html_escape((string) $row['name']) . '</td>'
			. mikrotik_dash_num_td(mikrotik_dash_bits((float) $row['curRxBytes']), (float) $row['curRxBytes'])
			. mikrotik_dash_num_td(mikrotik_dash_bits((float) $row['curTxBytes']), (float) $row['curTxBytes'])
			. mikrotik_dash_num_td(mikrotik_dash_bytes((float) $row['RxBytes']), (float) $row['RxBytes'])
			. mikrotik_dash_num_td(mikrotik_dash_bytes((float) $row['TxBytes']), (float) $row['TxBytes'])
			. mikrotik_dash_num_td(number_format_i18n((float) $row['rx_errors'], 0), (float) $row['rx_errors'])
			. mikrotik_dash_num_td(number_format_i18n((float) $row['tx_errors'], 0), (float) $row['tx_errors'])
			. mikrotik_dash_num_td(number_format_i18n((float) $row['drops'], 0), (float) $row['drops'])
			. '<td class="mikrotikDashNum">' . html_escape((string) $row['last_seen']) . '</td>'
			. '</tr>';
	}

	return $html . '</tbody></table>';
}

/**
 * Render the device's DHCP summary.
 *
 * @param int $host_id The host id.
 *
 * @return string
 */
function mikrotik_dash_body_dhcp(int $host_id): string {
	$row = db_fetch_row_prepared("SELECT COUNT(*) AS total,
		SUM(CASE WHEN dynamic = 0 THEN 1 ELSE 0 END) AS static_leases,
		SUM(CASE WHEN dynamic = 1 THEN 1 ELSE 0 END) AS dynamic_leases,
		SUM(CASE WHEN status = 'bound' AND last_updated >= NOW() - INTERVAL ? SECOND THEN 1 ELSE 0 END) AS active,
		SUM(CASE WHEN blocked = 1 OR disabled = 1 THEN 1 ELSE 0 END) AS blocked,
		COUNT(DISTINCT server) AS servers
		FROM plugin_mikrotik_dhcp
		WHERE host_id = ?",
		[mikrotik_dash_dhcp_window(), $host_id]);

	return mikrotik_dash_dhcp_summary(is_array($row) ? $row : [], null, ['device' => $host_id]);
}

/**
 * Render the device's DHCP leases: static leases first, then dynamic, each by
 * address.
 *
 * @param int $host_id The host id.
 *
 * @return string
 */
function mikrotik_dash_body_dhcp_leases(int $host_id): string {
	$rows = db_fetch_assoc_prepared("SELECT address, active_address, mac_address, hostname, server, status, dynamic,
		blocked, disabled, expires_after,
		CASE WHEN status = 'bound' AND last_updated >= NOW() - INTERVAL ? SECOND THEN 1 ELSE 0 END AS active
		FROM plugin_mikrotik_dhcp
		WHERE host_id = ?
		ORDER BY dynamic ASC, INET_ATON(address), address
		LIMIT 1000",
		[mikrotik_dash_dhcp_window(), $host_id]);

	if (!cacti_sizeof($rows)) {
		return mikrotik_dash_empty(__('No DHCP leases have been collected yet.', 'mikrotik'));
	}

	$html = '<table class="mikrotikDashTable"><thead><tr>'
		. mikrotik_dash_th(__('Type', 'mikrotik'), false, 'center')
		. mikrotik_dash_th(__('Address', 'mikrotik'))
		. mikrotik_dash_th(__('MAC Address', 'mikrotik'))
		. mikrotik_dash_th(__('Hostname', 'mikrotik'))
		. mikrotik_dash_th(__('Server', 'mikrotik'))
		. mikrotik_dash_th(__('Status', 'mikrotik'), false, 'center')
		. mikrotik_dash_th(__('Expires', 'mikrotik'), true, 'right')
		. '</tr></thead><tbody>';

	foreach ($rows as $row) {
		if ((int) $row['blocked'] === 1 || (int) $row['disabled'] === 1) {
			$state = mikrotik_dash_pill((int) $row['blocked'] === 1 ? __('Blocked', 'mikrotik') : __('Disabled', 'mikrotik'), 'down');
		} else {
			$state = mikrotik_dash_pill((string) $row['status'] !== '' ? (string) $row['status'] : __('Unknown', 'mikrotik'), (int) $row['active'] === 1 ? 'up' : '');
		}

		$address = (string) $row['address'];

		if ((string) $row['active_address'] !== '' && (string) $row['active_address'] !== $address) {
			$address .= ' → ' . (string) $row['active_address'];
		}

		$expires = (int) $row['expires_after'];

		$html .= '<tr><td class="mikrotikDashCenter">' . ((int) $row['dynamic'] === 1 ? __esc('Dynamic', 'mikrotik') : __esc('Static', 'mikrotik')) . '</td>'
			. '<td>' . html_escape($address) . '</td>'
			. '<td>' . html_escape((string) $row['mac_address']) . '</td>'
			. '<td>' . html_escape((string) $row['hostname']) . '</td>'
			. '<td>' . html_escape((string) $row['server']) . '</td>'
			. '<td class="mikrotikDashCenter">' . $state . '</td>'
			. mikrotik_dash_num_td($expires > 0 ? mikrotik_dash_duration($expires) : __('Never', 'mikrotik'), $expires)
			. '</tr>';
	}

	return $html . '</tbody></table>';
}

/**
 * Render a device's PPPoE (userType 1) or HotSpot (userType 0) sessions.
 *
 * @param int $host_id   The host id.
 * @param int $user_type 1 for PPPoE, 0 for HotSpot.
 *
 * @return string
 */
function mikrotik_dash_body_users(int $host_id, int $user_type): string {
	$rows = db_fetch_assoc_prepared('SELECT name, ip, mac, connectTime, curBytesIn, curBytesOut, bytesIn, bytesOut, radius
		FROM plugin_mikrotik_users
		WHERE host_id = ?
		AND userType = ?
		AND present = 1
		ORDER BY (curBytesIn + curBytesOut) DESC, name
		LIMIT 1000',
		[$host_id, $user_type]);

	if (!cacti_sizeof($rows)) {
		return mikrotik_dash_empty($user_type === 1 ? __('No PPPoE clients are connected.', 'mikrotik') : __('No HotSpot users are connected.', 'mikrotik'));
	}

	$rin  = 0.0;
	$rout = 0.0;

	foreach ($rows as $row) {
		$rin  += (float) $row['curBytesIn'];
		$rout += (float) $row['curBytesOut'];
	}

	// Counted like the Users tab, which lists only named users, and beyond the table's row limit
	$sessions = (int) db_fetch_cell_prepared("SELECT COUNT(*)
		FROM plugin_mikrotik_users
		WHERE host_id = ?
		AND userType = ?
		AND present = 1
		AND name != ''",
		[$host_id, $user_type]);

	$html = mikrotik_dash_tiles([
		mikrotik_dash_tile(number_format_i18n($sessions, 0), $user_type === 1 ? __('Connected Clients', 'mikrotik') : __('Connected Users', 'mikrotik'), 'up', mikrotik_dash_list_url('users', ['device' => $host_id, 'type' => $user_type]), __('List these users', 'mikrotik')),
		mikrotik_dash_tile(mikrotik_dash_bits($rin), __('Inbound', 'mikrotik')),
		mikrotik_dash_tile(mikrotik_dash_bits($rout), __('Outbound', 'mikrotik')),
	]);

	$html .= '<table class="mikrotikDashTable"><thead><tr>'
		. mikrotik_dash_th(__('User', 'mikrotik'))
		. mikrotik_dash_th(__('Address', 'mikrotik'))
		. mikrotik_dash_th(__('Caller / MAC', 'mikrotik'))
		. mikrotik_dash_th(__('Uptime', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('In', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('Out', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('Received', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('Sent', 'mikrotik'), true, 'right')
		. '</tr></thead><tbody>';

	foreach ($rows as $row) {
		$html .= '<tr><td>' . html_escape((string) $row['name']) . ((int) $row['radius'] === 1 ? ' ' . mikrotik_dash_pill(__('RADIUS', 'mikrotik'), '') : '') . '</td>'
			. '<td>' . html_escape((string) $row['ip']) . '</td>'
			. '<td>' . html_escape((string) $row['mac']) . '</td>'
			. mikrotik_dash_num_td(mikrotik_dash_duration($row['connectTime']), (int) $row['connectTime'])
			. mikrotik_dash_num_td(mikrotik_dash_bits((float) $row['curBytesIn']), (float) $row['curBytesIn'])
			. mikrotik_dash_num_td(mikrotik_dash_bits((float) $row['curBytesOut']), (float) $row['curBytesOut'])
			. mikrotik_dash_num_td(mikrotik_dash_bytes((float) $row['bytesIn']), (float) $row['bytesIn'])
			. mikrotik_dash_num_td(mikrotik_dash_bytes((float) $row['bytesOut']), (float) $row['bytesOut'])
			. '</tr>';
	}

	return $html . '</tbody></table>';
}

/**
 * Render a device's Simple Queues.
 *
 * @param int $host_id The host id.
 *
 * @return string
 */
function mikrotik_dash_body_queues(int $host_id): string {
	$rows = db_fetch_assoc_prepared('SELECT name, srcAddr, srcMask, iFace, curBytesIn, curBytesOut, curDroppedIn, curDroppedOut, BytesIn, BytesOut
		FROM plugin_mikrotik_queues
		WHERE host_id = ?
		AND present = 1
		ORDER BY (curBytesIn + curBytesOut) DESC, name
		LIMIT 1000',
		[$host_id]);

	if (!cacti_sizeof($rows)) {
		return mikrotik_dash_empty(__('No Simple Queues have been collected yet.', 'mikrotik'));
	}

	$html = '<table class="mikrotikDashTable"><thead><tr>'
		. mikrotik_dash_th(__('Queue', 'mikrotik'))
		. mikrotik_dash_th(__('Target', 'mikrotik'))
		. mikrotik_dash_th(__('In', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('Out', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('Drops', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('Received', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('Sent', 'mikrotik'), true, 'right')
		. '</tr></thead><tbody>';

	foreach ($rows as $row) {
		$target = trim((string) $row['srcAddr']);
		$target = $target !== '' ? $target : (string) $row['iFace'];
		$drops  = (float) $row['curDroppedIn'] + (float) $row['curDroppedOut'];

		$html .= '<tr><td>' . html_escape((string) $row['name']) . '</td>'
			. '<td>' . html_escape($target) . '</td>'
			. mikrotik_dash_num_td(mikrotik_dash_bits((float) $row['curBytesIn']), (float) $row['curBytesIn'])
			. mikrotik_dash_num_td(mikrotik_dash_bits((float) $row['curBytesOut']), (float) $row['curBytesOut'])
			. mikrotik_dash_num_td(number_format_i18n($drops, 0) . '/s', $drops)
			. mikrotik_dash_num_td(mikrotik_dash_bytes((float) $row['BytesIn']), (float) $row['BytesIn'])
			. mikrotik_dash_num_td(mikrotik_dash_bytes((float) $row['BytesOut']), (float) $row['BytesOut'])
			. '</tr>';
	}

	return $html . '</tbody></table>';
}

/**
 * Render a device's Queue Trees with their parents.
 *
 * @param int $host_id The host id.
 *
 * @return string
 */
function mikrotik_dash_body_trees(int $host_id): string {
	$rows = db_fetch_assoc_prepared('SELECT t.name, t.flow, COALESCE(p.name, \'\') AS parent, t.curBytes, t.curPackets, t.bytes
		FROM plugin_mikrotik_trees AS t
		LEFT JOIN plugin_mikrotik_trees AS p
		ON p.host_id = t.host_id
		AND p.`index` = t.parentIndex
		WHERE t.host_id = ?
		AND t.present = 1
		ORDER BY t.curBytes DESC, t.name
		LIMIT 1000',
		[$host_id]);

	if (!cacti_sizeof($rows)) {
		return mikrotik_dash_empty(__('No Queue Trees have been collected yet.', 'mikrotik'));
	}

	$html = '<table class="mikrotikDashTable"><thead><tr>'
		. mikrotik_dash_th(__('Queue Tree', 'mikrotik'))
		. mikrotik_dash_th(__('Parent', 'mikrotik'))
		. mikrotik_dash_th(__('Flow', 'mikrotik'))
		. mikrotik_dash_th(__('Rate', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('Packets/s', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('Total Bytes', 'mikrotik'), true, 'right')
		. '</tr></thead><tbody>';

	foreach ($rows as $row) {
		$html .= '<tr><td>' . html_escape((string) $row['name']) . '</td>'
			. '<td>' . html_escape((string) $row['parent']) . '</td>'
			. '<td>' . html_escape((string) $row['flow']) . '</td>'
			. mikrotik_dash_num_td(mikrotik_dash_bits((float) $row['curBytes']), (float) $row['curBytes'])
			. mikrotik_dash_num_td(number_format_i18n((float) $row['curPackets'], 0), (float) $row['curPackets'])
			. mikrotik_dash_num_td(mikrotik_dash_bytes((float) $row['bytes']), (float) $row['bytes'])
			. '</tr>';
	}

	return $html . '</tbody></table>';
}

/**
 * Render a device's access points and wireless registrations.
 *
 * @param int $host_id The host id.
 *
 * @return string
 */
function mikrotik_dash_body_wireless(int $host_id): string {
	$aps  = db_fetch_assoc_prepared('SELECT apSSID, apBand, apFreq, apClientCount, apNoiseFloor, apOverallTxCCQ
		FROM plugin_mikrotik_wireless_aps
		WHERE host_id = ?
		AND present = 1
		ORDER BY apSSID',
		[$host_id]);
	$regs = db_fetch_assoc_prepared('SELECT `index`, Strength, SignalToNoise, TxRate, RxRate, Uptime, curRxBytes, curTxBytes
		FROM plugin_mikrotik_wireless_registrations
		WHERE host_id = ?
		AND present = 1
		ORDER BY Strength DESC
		LIMIT 500',
		[$host_id]);

	if (!cacti_sizeof($aps) && !cacti_sizeof($regs)) {
		return mikrotik_dash_empty(__('No wireless data has been collected yet.', 'mikrotik'));
	}

	$html = '';

	if (cacti_sizeof($aps)) {
		$html .= '<div class="mikrotikDashSection">' . __esc('Access Points', 'mikrotik') . '</div>'
			. '<table class="mikrotikDashTable"><thead><tr>'
			. mikrotik_dash_th(__('SSID', 'mikrotik'))
			. mikrotik_dash_th(__('Band', 'mikrotik'))
			. mikrotik_dash_th(__('Frequency', 'mikrotik'), true, 'right')
			. mikrotik_dash_th(__('Clients', 'mikrotik'), true, 'right')
			. mikrotik_dash_th(__('Noise Floor', 'mikrotik'), true, 'right')
			. mikrotik_dash_th(__('CCQ', 'mikrotik'), true, 'right')
			. '</tr></thead><tbody>';

		foreach ($aps as $ap) {
			$html .= '<tr><td>' . html_escape((string) $ap['apSSID']) . '</td>'
				. '<td>' . html_escape((string) $ap['apBand']) . '</td>'
				. mikrotik_dash_num_td($ap['apFreq'] !== null ? number_format_i18n((float) $ap['apFreq'], 0) . ' MHz' : __('N/A', 'mikrotik'), $ap['apFreq'])
				. mikrotik_dash_num_td(number_format_i18n((int) $ap['apClientCount'], 0), (int) $ap['apClientCount'])
				. mikrotik_dash_num_td($ap['apNoiseFloor'] !== null ? $ap['apNoiseFloor'] . ' dBm' : __('N/A', 'mikrotik'), $ap['apNoiseFloor'])
				. mikrotik_dash_num_td(mikrotik_dash_value($ap['apOverallTxCCQ'] !== null ? (float) $ap['apOverallTxCCQ'] : null, '%'), $ap['apOverallTxCCQ'])
				. '</tr>';
		}

		$html .= '</tbody></table>';
	}

	if (cacti_sizeof($regs)) {
		$html .= '<div class="mikrotikDashSection">' . __esc('Registrations', 'mikrotik') . '</div>'
			. '<table class="mikrotikDashTable"><thead><tr>'
			. mikrotik_dash_th(__('Client', 'mikrotik'))
			. mikrotik_dash_th(__('Signal', 'mikrotik'), true, 'right')
			. mikrotik_dash_th(__('SNR', 'mikrotik'), true, 'right')
			. mikrotik_dash_th(__('Tx Rate', 'mikrotik'), true, 'right')
			. mikrotik_dash_th(__('Rx Rate', 'mikrotik'), true, 'right')
			. mikrotik_dash_th(__('In', 'mikrotik'), true, 'right')
			. mikrotik_dash_th(__('Out', 'mikrotik'), true, 'right')
			. mikrotik_dash_th(__('Uptime', 'mikrotik'))
			. '</tr></thead><tbody>';

		foreach ($regs as $reg) {
			$html .= '<tr><td>' . html_escape((string) $reg['index']) . '</td>'
				. mikrotik_dash_num_td($reg['Strength'] . ' dBm', $reg['Strength'])
				. mikrotik_dash_num_td($reg['SignalToNoise'] !== null ? $reg['SignalToNoise'] . ' dB' : __('N/A', 'mikrotik'), $reg['SignalToNoise'])
				. mikrotik_dash_num_td(mikrotik_dash_bits((float) $reg['TxRate'] / 8), (float) $reg['TxRate'])
				. mikrotik_dash_num_td(mikrotik_dash_bits((float) $reg['RxRate'] / 8), (float) $reg['RxRate'])
				. mikrotik_dash_num_td(mikrotik_dash_bits((float) $reg['curRxBytes']), (float) $reg['curRxBytes'])
				. mikrotik_dash_num_td(mikrotik_dash_bits((float) $reg['curTxBytes']), (float) $reg['curTxBytes'])
				. '<td>' . html_escape((string) $reg['Uptime']) . '</td>'
				. '</tr>';
		}

		$html .= '</tbody></table>';
	}

	return $html;
}

/**
 * Render a device health card: temperature gauges, power/PSU readings or fans.
 *
 * @param int    $host_id  The host id.
 * @param string $category 'temperature', 'power' or 'fan'.
 *
 * @return string
 */
function mikrotik_dash_body_health(int $host_id, string $category): string {
	$sensors = mikrotik_dash_device_sensors($host_id);
	$list    = mikrotik_dash_sensors_in($sensors, $category);

	if ($category === 'temperature') {
		if (!cacti_sizeof($list)) {
			return mikrotik_dash_empty(__('This device reports no temperatures.', 'mikrotik'));
		}

		$html = '<div class="mikrotikGaugeGrid">';

		foreach ($list as $sensor) {
			$html .= mikrotik_dash_gauge_cell($sensor['label'], mikrotik_dash_gauge($sensor['value'], null, null, 100.0, mikrotik_dash_temp_severity($sensor['value']), mikrotik_dash_value($sensor['value'], '°C')));
		}

		return $html . '</div>';
	}

	$rows = [];

	if ($category === 'power') {
		foreach (mikrotik_dash_sensors_in($sensors, 'state') as $sensor) {
			$rows[] = [$sensor['label'], mikrotik_dash_state_pill($sensor['value']), true];
		}

		foreach ($list as $sensor) {
			$rows[] = [$sensor['label'], mikrotik_dash_value($sensor['value'], ' ' . $sensor['unit'])];
		}
	} else {
		foreach ($list as $sensor) {
			$pill   = $sensor['value'] > 0 ? mikrotik_dash_pill(__('Running', 'mikrotik'), 'up') : mikrotik_dash_pill(__('Stopped', 'mikrotik'), 'recovering');
			$rows[] = [$sensor['label'], html_escape(mikrotik_dash_value($sensor['value'], ' RPM')) . ' ' . $pill, true];
		}

		$device = mikrotik_dash_device($host_id);

		if (trim((string) ($device['HlActiveFan'] ?? '')) !== '') {
			$rows[] = [__('Active Fan', 'mikrotik'), (string) $device['HlActiveFan']];
		}
	}

	return cacti_sizeof($rows) ? mikrotik_dash_kv($rows) : mikrotik_dash_empty(__('This device reports no readings in this category.', 'mikrotik'));
}

/**
 * Render the device Polling Status card: Cacti availability, SNMP/API access
 * and how fresh each collected table is.
 *
 * @param int $host_id The host id.
 *
 * @return string
 */
function mikrotik_dash_body_polling(int $host_id): string {
	$device = mikrotik_dash_device($host_id);

	if (!cacti_sizeof($device)) {
		return mikrotik_dash_empty(__('No information has been collected for this device yet.', 'mikrotik'));
	}

	$status = mikrotik_dash_device_status($device['status'], $device['disabled']);
	$api    = read_config_option('mikrotik_api_enabled') !== 'on' ? __('Disabled globally', 'mikrotik')
		: (trim((string) $device['api_user']) !== '' ? ((string) $device['api_ssl'] === 'on' ? __('Configured (SSL)', 'mikrotik') : __('Configured', 'mikrotik')) : __('No credentials', 'mikrotik'));
	$date   = function ($value): string {
		$value = trim((string) $value);

		return ($value === '' || strpos($value, '0000-00-00') === 0) ? '' : $value;
	};

	$html = mikrotik_dash_tiles([
		mikrotik_dash_tile($status['label'], __('Cacti Status', 'mikrotik'), $status['severity'] === 'recovering' ? 'rec' : $status['severity']),
		mikrotik_dash_tile(mikrotik_dash_value((float) $device['availability'], '%'), __('Availability', 'mikrotik')),
		mikrotik_dash_tile(mikrotik_dash_value((float) $device['cur_time'], ' ms'), __('Response', 'mikrotik')),
		mikrotik_dash_tile(mikrotik_dash_value((float) $device['avg_time'], ' ms'), __('Avg Response', 'mikrotik')),
	]);

	$html .= mikrotik_dash_kv([
		[__('SNMP Version', 'mikrotik'), (string) $device['snmp_version']],
		[__('RouterOS API', 'mikrotik'), $api],
		[__('Failed Polls', 'mikrotik'), (string) (int) $device['status_event_count']],
		[__('Last Failure', 'mikrotik'), $date($device['status_fail_date'])],
		[__('Last Recovery', 'mikrotik'), $date($device['status_rec_date'])],
		[__('Last Error', 'mikrotik'), (string) $device['status_last_error']],
		[__('Device Clock', 'mikrotik'), $date($device['date'])],
	]);

	$freshness = [
		[__('Interfaces', 'mikrotik'),    'SELECT COUNT(*) AS items, MAX(last_seen) AS seen FROM plugin_mikrotik_interfaces WHERE host_id = ? AND present = 1'],
		[__('Health Sensors', 'mikrotik'), 'SELECT COUNT(*) AS items, MAX(last_seen) AS seen FROM plugin_mikrotik_health_sensors WHERE host_id = ? AND present = 1'],
		[__('Simple Queues', 'mikrotik'), 'SELECT COUNT(*) AS items, MAX(last_seen) AS seen FROM plugin_mikrotik_queues WHERE host_id = ? AND present = 1'],
		[__('Queue Trees', 'mikrotik'),   'SELECT COUNT(*) AS items, MAX(last_seen) AS seen FROM plugin_mikrotik_trees WHERE host_id = ? AND present = 1'],
		[__('Users', 'mikrotik'),         'SELECT COUNT(*) AS items, MAX(last_seen) AS seen FROM plugin_mikrotik_users WHERE host_id = ? AND present = 1'],
		[__('DHCP Leases', 'mikrotik'),   'SELECT COUNT(*) AS items, MAX(last_updated) AS seen FROM plugin_mikrotik_dhcp WHERE host_id = ?'],
		[__('DNS Cache', 'mikrotik'),     'SELECT COUNT(*) AS items, MAX(last_updated) AS seen FROM plugin_mikrotik_dns WHERE host_id = ?'],
		[__('Address Lists', 'mikrotik'), 'SELECT COUNT(*) AS items, MAX(last_updated) AS seen FROM plugin_mikrotik_lists WHERE host_id = ?'],
		[__('Wireless Registrations', 'mikrotik'), 'SELECT COUNT(*) AS items, MAX(last_seen) AS seen FROM plugin_mikrotik_wireless_registrations WHERE host_id = ? AND present = 1'],
	];

	$html .= '<div class="mikrotikDashSection">' . __esc('Data Freshness', 'mikrotik') . '</div>'
		. '<table class="mikrotikDashTable"><thead><tr>'
		. mikrotik_dash_th(__('Data', 'mikrotik'))
		. mikrotik_dash_th(__('Items', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('Last Updated', 'mikrotik'), false, 'right')
		. '</tr></thead><tbody>';

	foreach ($freshness as $item) {
		if (strpos($item[1], 'health_sensors') !== false && !db_table_exists('plugin_mikrotik_health_sensors')) {
			continue;
		}

		$row = db_fetch_row_prepared($item[1], [$host_id]);

		if (!is_array($row) || (int) $row['items'] === 0) {
			continue;
		}

		$html .= '<tr><td>' . html_escape($item[0]) . '</td>'
			. mikrotik_dash_num_td(number_format_i18n((int) $row['items'], 0), (int) $row['items'])
			. '<td class="mikrotikDashNum">' . html_escape((string) $row['seen']) . '</td>'
			. '</tr>';
	}

	return $html . '</tbody></table>';
}

/**
 * Render a device-level Cacti graph card for the session timespan.
 *
 * @param int $host_id        The host id.
 * @param int $local_graph_id The graph.
 *
 * @return string
 */
function mikrotik_dash_body_graph(int $host_id, int $local_graph_id): string {
	global $config;

	$allowed = false;

	foreach (mikrotik_dash_device_graphs($host_id) as $graph) {
		if ((int) $graph['local_graph_id'] === $local_graph_id) {
			$allowed = true;

			break;
		}
	}

	if (!$allowed) {
		return mikrotik_dash_empty(__('This graph is no longer available.', 'mikrotik'));
	}

	mikrotik_dash_init_timespan();

	$image = $config['url_path'] . 'graph_image.php?action=view&local_graph_id=' . $local_graph_id
		. '&rra_id=0&graph_start=' . (int) get_current_graph_start() . '&graph_end=' . (int) get_current_graph_end()
		. '&graph_height=180&graph_width=500';
	$view  = $config['url_path'] . 'graph.php?action=view&local_graph_id=' . $local_graph_id . '&rra_id=0';

	return '<div class="mikrotikDashGraph"><a href="' . html_escape($view) . '">'
		. '<img class="mikrotikDashGraphImg" loading="lazy" src="' . html_escape($image) . '" alt="' . __esc('Device graph', 'mikrotik') . '">'
		. '</a></div>';
}

/**
 * Render the inner body of a Device Dashboard card.
 *
 * @param string $key     The card identifier.
 * @param int    $host_id The host id.
 *
 * @return string
 */
function mikrotik_dash_card_body(string $key, int $host_id): string {
	if (strncmp($key, 'graph_', 6) === 0) {
		return mikrotik_dash_body_graph($host_id, (int) substr($key, 6));
	}

	if (strncmp($key, 'gauge_', 6) === 0) {
		return mikrotik_dash_body_gauge($key, $host_id);
	}

	switch ($key) {
		case 'identity':
			return mikrotik_dash_body_identity($host_id);
		case 'processors':
			return mikrotik_dash_body_processors($host_id);
		case 'storage':
			return mikrotik_dash_body_storage($host_id);
		case 'traffic':
			return mikrotik_dash_body_traffic($host_id);
		case 'interfaces':
			return mikrotik_dash_body_interfaces($host_id);
		case 'dhcp':
			return mikrotik_dash_body_dhcp($host_id);
		case 'dhcp_leases':
			return mikrotik_dash_body_dhcp_leases($host_id);
		case 'pppoe':
			return mikrotik_dash_body_users($host_id, 1);
		case 'hotspot':
			return mikrotik_dash_body_users($host_id, 0);
		case 'queues':
			return mikrotik_dash_body_queues($host_id);
		case 'trees':
			return mikrotik_dash_body_trees($host_id);
		case 'wireless':
			return mikrotik_dash_body_wireless($host_id);
		case 'health_temp':
			return mikrotik_dash_body_health($host_id, 'temperature');
		case 'health_power':
			return mikrotik_dash_body_health($host_id, 'power');
		case 'health_fans':
			return mikrotik_dash_body_health($host_id, 'fan');
		case 'polling':
			return mikrotik_dash_body_polling($host_id);
	}

	return '';
}

/**
 * The header severity accent of a Device Dashboard card.
 *
 * @param string $key     The card identifier.
 * @param int    $host_id The host id.
 *
 * @return string 'up', 'recovering', 'down' or ''.
 */
function mikrotik_dash_card_state(string $key, int $host_id): string {
	$device = mikrotik_dash_device($host_id);

	if (!cacti_sizeof($device)) {
		return '';
	}

	$status = mikrotik_dash_device_status($device['status'], $device['disabled']);
	$live   = $status['key'] === 'up' || $status['key'] === 'rec';

	switch ($key) {
		case 'identity':
		case 'polling':
			return $status['severity'];
		case 'gauge_cpu':
			return $live ? mikrotik_dash_pct_severity((float) $device['cpuPercent']) : '';
		case 'gauge_mem':
			return $live ? mikrotik_dash_pct_severity((float) $device['memUsed']) : '';
		case 'gauge_disk':
			return $live ? mikrotik_dash_pct_severity((float) $device['diskUsed']) : '';
		case 'gauge_temp':
		case 'health_temp':
			$max = null;

			foreach (mikrotik_dash_sensors_in(mikrotik_dash_device_sensors($host_id), 'temperature') as $sensor) {
				$max = $max === null ? $sensor['value'] : max($max, $sensor['value']);
			}

			return mikrotik_dash_temp_severity($max);
		case 'health_power':
			foreach (mikrotik_dash_sensors_in(mikrotik_dash_device_sensors($host_id), 'state') as $sensor) {
				if ((int) $sensor['value'] === 0) {
					return 'down';
				}
			}

			return '';
		case 'health_fans':
			foreach (mikrotik_dash_sensors_in(mikrotik_dash_device_sensors($host_id), 'fan') as $sensor) {
				if ($sensor['value'] <= 0) {
					return 'recovering';
				}
			}

			return '';
	}

	return '';
}

/**
 * Render a complete Device Dashboard card.
 *
 * @param string $key      The card identifier.
 * @param int    $host_id  The host id.
 * @param bool   $expanded Whether the card opens expanded.
 *
 * @return string '' for an unknown key.
 */
function mikrotik_dash_render_card(string $key, int $host_id, bool $expanded = false): string {
	$meta = mikrotik_dash_card_meta($host_id);

	if (!isset($meta[$key])) {
		return '';
	}

	return mikrotik_dash_card_chrome($key, $meta[$key]['title'], $meta[$key]['span'], $meta[$key]['expandable'], $expanded, mikrotik_dash_card_state($key, $host_id), mikrotik_dash_card_body($key, $host_id));
}

/**
 * AJAX: render one Device Dashboard card.
 *
 * @return string A JSON document with the card key and HTML.
 */
function mikrotik_dash_card_ajax(): string {
	if (!mikrotik_dash_valid_post()) {
		return mikrotik_dash_json(['error' => __('Invalid request. Please try again.', 'mikrotik')]);
	}

	$host_id = mikrotik_dash_resolve_device();

	if ($host_id === 0) {
		return mikrotik_dash_json(['error' => __('No device selected.', 'mikrotik')]);
	}

	$key = isset_request_var('card') ? (string) get_nfilter_request_var('card') : '';

	if (!isset(mikrotik_dash_card_meta($host_id)[$key])) {
		return mikrotik_dash_json(['error' => __('Unknown card.', 'mikrotik')]);
	}

	$expanded = isset_request_var('expanded') && get_nfilter_request_var('expanded') === '1';

	return mikrotik_dash_json(['card' => $key, 'html' => mikrotik_dash_render_card($key, $host_id, $expanded)]);
}

/**
 * AJAX: persist the posted Device Dashboard layout (shared by every device).
 *
 * @return string A JSON status document.
 */
function mikrotik_dash_layout_save(): string {
	if (!mikrotik_dash_valid_post()) {
		return mikrotik_dash_json(['error' => __('Invalid request. Please try again.', 'mikrotik')]);
	}

	$host_id = mikrotik_dash_resolve_device();

	if ($host_id === 0) {
		return mikrotik_dash_json(['error' => __('No device selected.', 'mikrotik')]);
	}

	return mikrotik_dash_layout_store('mikrotik_dash_layout', array_keys(mikrotik_dash_card_meta($host_id)));
}

/**
 * Render the Device Dashboard page. Called from mikrotik.php for
 * action=dashboard.
 *
 * @return void
 */
function mikrotik_device_dashboard(): void {
	global $config;

	$host_id = mikrotik_dash_resolve_device();

	mikrotik_dash_print_css();

	if ($host_id === 0) {
		html_start_box(__('Device Dashboard', 'mikrotik'), '100%', false, 3, 'center', '');
		print '<tr class="even"><td class="textArea"><p>' . __esc('Open a Device Dashboard from the Devices tab or the Fleet Dashboard by clicking the device\'s dashboard glyph. The Device Dashboard remembers the last device you opened.', 'mikrotik') . '</p></td></tr>';
		html_end_box();

		return;
	}

	mikrotik_dash_init_timespan();

	$meta      = mikrotik_dash_card_meta($host_id);
	$available = array_keys($meta);
	$layout    = mikrotik_dash_layout_normalize(json_decode((string) read_user_setting('mikrotik_dash_layout', '', true), true), $available);
	$absent    = array_values(array_diff($available, $layout['order']));
	$refresh   = (int) read_user_setting('mikrotik_dash_refresh', 0);
	$page      = $config['url_path'] . 'plugins/mikrotik/mikrotik.php?action=dashboard&device=' . $host_id . '&header=false';

	mikrotik_dash_print_scripts();
	mikrotik_dash_print_refresh($refresh, $page);

	$devices = [];
	$rows    = db_fetch_assoc('SELECT h.id, h.description
		FROM plugin_mikrotik_system AS ms
		INNER JOIN host AS h
		ON h.id = ms.host_id
		WHERE ' . mikrotik_allowed_host_clause('h.id') . '
		ORDER BY h.description');

	foreach ((is_array($rows) ? $rows : []) as $row) {
		$devices[(int) $row['id']] = (string) $row['description'];
	}

	mikrotik_dash_toolbar([
		[
			'id'       => 'mikrotik_dashboard_device',
			'label'    => __('Device', 'mikrotik'),
			'url'      => 'mikrotik.php?action=dashboard&device=',
			'options'  => $devices,
			'selected' => $host_id,
		],
	], true, $absent, $meta, $refresh);

	print '<div id="mikrotik_dashboard" class="ccGrid"'
		. ' data-scope-param="device" data-scope="' . $host_id . '"'
		. ' data-refresh-page="' . html_escape($page) . '"'
		. ' data-core-timer="' . html_escape((string) json_encode(mikrotik_dash_core_timer())) . '"'
		. ' data-reload="' . html_escape('mikrotik.php?action=dashboard&device=' . $host_id) . '">';

	foreach ($layout['order'] as $key) {
		print mikrotik_dash_render_card($key, $host_id, !empty($layout['expanded'][$key]));
	}

	print '</div>';

	mikrotik_dash_print_init($meta, $available);
}
