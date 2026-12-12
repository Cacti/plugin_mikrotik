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
 * devices of the selected Cacti Sites), on the same draggable card grid as the Device
 * Dashboard. Device rows carry the drilldown glyph into the Device Dashboard.
 * Cards for optional collectors (DHCP, PPPoE, HotSpot, Simple Queues, Queue
 * Trees, Wireless) and for each health category appear only when that data
 * is collected.
 */

include_once(__DIR__ . '/dashboard_common.php');

/**
 * Normalize a Site scope to a sorted list of unique site ids. Accepts an
 * array of ids or a comma separated list (a single legacy id included); -1 or
 * an empty value means all Sites (an empty list), 0 means devices without a
 * Site, and pieces that are not whole numbers are dropped.
 *
 * @param mixed $value The requested or remembered Site scope.
 *
 * @return int[] The site ids; empty for all Sites.
 */
function mikrotik_fleet_site_list($value): array {
	$pieces = is_array($value) ? $value : explode(',', is_scalar($value) ? (string) $value : '');
	$sites  = [];

	foreach ($pieces as $piece) {
		if (!is_scalar($piece) || !preg_match('/^\s*-?[0-9]+\s*$/', (string) $piece)) {
			continue;
		}

		$site = (int) $piece;

		if ($site === -1) {
			return [];
		}

		if ($site >= 0) {
			$sites[$site] = $site;
		}
	}

	sort($sites);

	return array_values($sites);
}

/**
 * The request/setting value of a Site scope: the comma separated site ids, or
 * -1 for all Sites.
 *
 * @param int[] $sites The Site scope.
 *
 * @return string
 */
function mikrotik_fleet_site_value(array $sites): string {
	return cacti_sizeof($sites) ? implode(',', $sites) : '-1';
}

/**
 * A comma separated list of $count prepared statement placeholders.
 *
 * @param int $count The number of placeholders.
 *
 * @return string
 */
function mikrotik_fleet_placeholders(int $count): string {
	return implode(', ', array_fill(0, max(1, $count), '?'));
}

/**
 * Drop the Sites of a scope that no longer exist, keeping 0 (no Site).
 *
 * @param int[] $sites The Site scope.
 *
 * @return int[]
 */
function mikrotik_fleet_known_sites(array $sites): array {
	$ids = array_values(array_filter($sites, function ($site) {
		return $site > 0;
	}));

	if (!cacti_sizeof($ids)) {
		return $sites;
	}

	$rows  = db_fetch_assoc_prepared('SELECT id
		FROM sites
		WHERE id IN (' . mikrotik_fleet_placeholders(cacti_sizeof($ids)) . ')',
		$ids);
	$known = array_map('intval', array_column(is_array($rows) ? $rows : [], 'id'));

	return array_values(array_filter($sites, function ($site) use ($known) {
		return $site === 0 || in_array($site, $known, true);
	}));
}

/**
 * Resolve the Sites the Fleet Dashboard is scoped to. A 'site' request
 * variable (a comma separated list of site ids) wins and is remembered;
 * otherwise the remembered Sites are used.
 *
 * @return int[] The site ids (0 for devices without a Site); empty for all.
 */
function mikrotik_fleet_resolve_site(): array {
	if (isset_request_var('site')) {
		$sites = mikrotik_fleet_known_sites(mikrotik_fleet_site_list(get_filter_request_var('site', FILTER_VALIDATE_IS_NUMERIC_LIST)));
		$value = mikrotik_fleet_site_value($sites);

		if ((string) read_user_setting('mikrotik_fleet_site', '-1') !== $value) {
			set_user_setting('mikrotik_fleet_site', $value);
		}

		return $sites;
	}

	return mikrotik_fleet_known_sites(mikrotik_fleet_site_list(read_user_setting('mikrotik_fleet_site', '-1')));
}

/**
 * The host condition (over alias 'h') and bound values for a Site scope. Site
 * 0 matches devices without a Site, including those whose Site was deleted.
 *
 * @param int[] $sites The site ids; empty for all Sites.
 *
 * @return array{0: string, 1: array}
 */
function mikrotik_fleet_scope(array $sites): array {
	// Every scope is also limited to the devices the logged in user may see
	$allowed = mikrotik_allowed_host_clause('h.id');

	if (!cacti_sizeof($sites)) {
		return [$allowed, []];
	}

	$ids = array_values(array_filter($sites, function ($site) {
		return $site > 0;
	}));

	$clauses = [];

	if (cacti_sizeof($ids)) {
		$clauses[] = 'h.site_id IN (' . mikrotik_fleet_placeholders(cacti_sizeof($ids)) . ')';
	}

	if (in_array(0, $sites, true)) {
		$clauses[] = 'NOT EXISTS (SELECT 1 FROM sites AS ns WHERE ns.id = h.site_id)';
	}

	return ['(' . implode(' OR ', $clauses) . ')' . ($allowed !== '1=1' ? ' AND ' . $allowed : ''), $ids];
}

/**
 * The Site filter options: "All Sites" (-1), "No Site" (0), each Site holding
 * MikroTik devices and any selected Site, so a selection can always be
 * cleared.
 *
 * @param int[] $selected The selected site ids.
 *
 * @return array<int, string>
 */
function mikrotik_fleet_site_options(array $selected = []): array {
	$options = [-1 => __('All Sites', 'mikrotik'), 0 => __('No Site', 'mikrotik')];

	$rows = db_fetch_assoc('SELECT DISTINCT s.id, s.name
		FROM plugin_mikrotik_system AS ms
		INNER JOIN host AS h
		ON h.id = ms.host_id
		INNER JOIN sites AS s
		ON s.id = h.site_id
		WHERE ' . mikrotik_allowed_host_clause('h.id') . '
		ORDER BY s.name');

	foreach ((is_array($rows) ? $rows : []) as $row) {
		$options[(int) $row['id']] = (string) $row['name'];
	}

	$missing = array_values(array_filter($selected, function ($site) use ($options) {
		return $site > 0 && !isset($options[$site]);
	}));

	if (cacti_sizeof($missing)) {
		$rows = db_fetch_assoc_prepared('SELECT id, name
			FROM sites
			WHERE id IN (' . mikrotik_fleet_placeholders(cacti_sizeof($missing)) . ')
			ORDER BY name',
			$missing);

		foreach ((is_array($rows) ? $rows : []) as $row) {
			$options[(int) $row['id']] = (string) $row['name'];
		}
	}

	return $options;
}
/**
 * The scoped devices with their latest system readings and per-device rollups
 * (interface throughput, DHCP leases, PPPoE sessions). Memoized per Site.
 *
 * @param int[] $sites The Site scope.
 *
 * @return array<int, array<string, mixed>>
 */
function mikrotik_fleet_devices(array $sites): array {
	static $cache = [];

	$key = mikrotik_permission_user() . '|' . implode(',', $sites);

	if (!array_key_exists($key, $cache)) {
		[$where, $params] = mikrotik_fleet_scope($sites);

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

		$cache[$key] = is_array($rows) ? $rows : [];
	}

	return $cache[$key];
}

/**
 * Availability counts and resource rollups across the scoped devices.
 *
 * @param int[] $sites The Site scope.
 *
 * @return array<string, mixed>
 */
function mikrotik_fleet_stats(array $sites): array {
	static $cache = [];

	$key = mikrotik_permission_user() . '|' . implode(',', $sites);

	if (array_key_exists($key, $cache)) {
		return $cache[$key];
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

	foreach (mikrotik_fleet_devices($sites) as $device) {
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

	$cache[$key] = $stats;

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
 * @param int[]  $sites The Site scope.
 * @param string $extra An optional constant condition.
 *
 * @return bool
 */
function mikrotik_fleet_has_rows(string $table, array $sites, string $extra = ''): bool {
	static $cache = [];

	$key = mikrotik_permission_user() . '|' . $table . '|' . implode(',', $sites) . '|' . $extra;

	if (!array_key_exists($key, $cache)) {
		[$where, $params] = mikrotik_fleet_scope($sites);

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
 * @param int[] $sites The Site scope.
 *
 * @return array
 */
function mikrotik_fleet_sensors(array $sites): array {
	static $cache = [];

	$key = mikrotik_permission_user() . '|' . implode(',', $sites);

	if (!array_key_exists($key, $cache)) {
		[$where, $params] = mikrotik_fleet_scope($sites);

		$cache[$key] = mikrotik_dash_sensors($where, $params);
	}

	return $cache[$key];
}

/**
 * Count, or reset, the rows a row-limited card render left out. A card body
 * rendered for an Intropage panel adds what it cut; the panel then appends a
 * single "+N more" line.
 *
 * @param int  $add   Rows to add to the count.
 * @param bool $reset Start a new count.
 *
 * @return int The rows left out so far.
 */
function mikrotik_fleet_cut(int $add = 0, bool $reset = false): int {
	static $cut = 0;

	if ($reset) {
		$cut = 0;
	}

	$cut += $add;

	return $cut;
}

/**
 * The row budget for a row-limited card: null (show everything) when there is
 * no limit or everything fits, otherwise the limit less the "+N more" line.
 *
 * @param ?int $lines The panel's row limit; null for none.
 * @param int  $need  The rows the card needs to show everything.
 *
 * @return ?int
 */
function mikrotik_fleet_budget(?int $lines, int $need): ?int {
	return $lines === null || $need <= $lines ? null : $lines - 1;
}

/**
 * The number of rows of a block to show within a row budget, adding the rest
 * to mikrotik_fleet_cut(). Once a block was cut, every later block is left
 * out, so the "+N more" line ends the panel.
 *
 * @param ?int $budget The budget from mikrotik_fleet_budget().
 * @param int  $used   The rows already used, including the block's own
 *                     heading and table header.
 * @param int  $count  The block's rows.
 * @param int  $min    The fewest rows to keep (1 for a card's main table).
 *
 * @return int The rows to show; 0 to leave the block out.
 */
function mikrotik_fleet_take(?int $budget, int $used, int $count, int $min = 0): int {
	if ($budget === null) {
		return $count;
	}

	$keep = mikrotik_fleet_cut() > 0 ? 0 : max($min, $budget - $used);

	if ($keep >= $count) {
		return $count;
	}

	mikrotik_fleet_cut($count - max(0, $keep));

	return max(0, $keep);
}

/**
 * The panel rows a tile grid takes: two tiles a row in a one column panel.
 *
 * @param int $tiles The number of tiles.
 *
 * @return int
 */
function mikrotik_fleet_tile_lines(int $tiles): int {
	return (int) ceil($tiles / 2);
}

/**
 * Every Fleet Dashboard card in its default order: title, column span (out of
 * 8) and whether the card clips with a "show more" control.
 *
 * @return array<string, array{title: string, span: int, expandable: bool}>
 */
function mikrotik_fleet_card_catalog(): array {
	return [
		'overview'       => ['title' => __('Fleet Overview', 'mikrotik'),       'span' => 4, 'expandable' => false],
		'status'         => ['title' => __('Status Distribution', 'mikrotik'),  'span' => 4, 'expandable' => false],
		'resources'      => ['title' => __('Fleet Resources', 'mikrotik'),      'span' => 4, 'expandable' => false],
		'gauges'         => ['title' => __('Fleet Gauges', 'mikrotik'),         'span' => 4, 'expandable' => false],
		'traffic'        => ['title' => __('Fleet Traffic', 'mikrotik'),        'span' => 4, 'expandable' => false],
		'top_interfaces' => ['title' => __('Busiest Interfaces', 'mikrotik'),   'span' => 4, 'expandable' => true],
		'dhcp'           => ['title' => __('DHCP Addresses', 'mikrotik'),       'span' => 4, 'expandable' => false],
		'dhcp_servers'   => ['title' => __('DHCP Servers', 'mikrotik'),         'span' => 4, 'expandable' => true],
		'pppoe'          => ['title' => __('PPPoE Clients', 'mikrotik'),        'span' => 4, 'expandable' => true],
		'hotspot'        => ['title' => __('HotSpot Users', 'mikrotik'),        'span' => 4, 'expandable' => true],
		'queues'         => ['title' => __('Simple Queues', 'mikrotik'),        'span' => 4, 'expandable' => true],
		'trees'          => ['title' => __('Queue Trees', 'mikrotik'),          'span' => 4, 'expandable' => true],
		'wireless'       => ['title' => __('Wireless', 'mikrotik'),             'span' => 4, 'expandable' => true],
		'health_temp'    => ['title' => __('Fleet Temperatures', 'mikrotik'),   'span' => 4, 'expandable' => true],
		'health_power'   => ['title' => __('Fleet Power Supplies', 'mikrotik'), 'span' => 4, 'expandable' => true],
		'health_fans'    => ['title' => __('Fleet Fans', 'mikrotik'),           'span' => 4, 'expandable' => true],
		'firmware'       => ['title' => __('RouterOS Versions', 'mikrotik'),    'span' => 4, 'expandable' => true],
		'polling'        => ['title' => __('Polling Status', 'mikrotik'),       'span' => 4, 'expandable' => true],
		'devices'        => ['title' => __('Devices', 'mikrotik'),              'span' => 8, 'expandable' => true],
	];
}

/**
 * Whether a Fleet Dashboard card applies to a Site scope. Optional-collector
 * cards apply only while their collector is enabled and has collected data;
 * health cards only when the scoped devices report that category.
 *
 * @param string $key   The card identifier.
 * @param int[]  $sites The Site scope.
 *
 * @return bool
 */
function mikrotik_fleet_card_available(string $key, array $sites): bool {
	switch ($key) {
		case 'traffic':
		case 'top_interfaces':
			return mikrotik_dash_collector_enabled('mikrotik_interfaces_freq') && mikrotik_fleet_has_rows('plugin_mikrotik_interfaces', $sites);
		case 'dhcp':
		case 'dhcp_servers':
			return mikrotik_dash_collector_enabled('mikrotik_dns_dhcp_list_freq') && mikrotik_fleet_has_rows('plugin_mikrotik_dhcp', $sites);
		case 'pppoe':
			return mikrotik_dash_collector_enabled('mikrotik_queues_freq') && mikrotik_fleet_has_rows('plugin_mikrotik_users', $sites, 't.userType = 1');
		case 'hotspot':
			return mikrotik_dash_collector_enabled('mikrotik_users_freq') && mikrotik_fleet_has_rows('plugin_mikrotik_users', $sites, 't.userType = 0');
		case 'queues':
			return mikrotik_dash_collector_enabled('mikrotik_queues_freq') && mikrotik_fleet_has_rows('plugin_mikrotik_queues', $sites);
		case 'trees':
			return mikrotik_dash_collector_enabled('mikrotik_trees_freq') && mikrotik_fleet_has_rows('plugin_mikrotik_trees', $sites);
		case 'wireless':
			return mikrotik_fleet_has_rows('plugin_mikrotik_wireless_aps', $sites) || mikrotik_fleet_has_rows('plugin_mikrotik_wireless_registrations', $sites);
		case 'health_temp':
			return cacti_sizeof(mikrotik_dash_sensors_in(mikrotik_fleet_sensors($sites), 'temperature')) > 0;
		case 'health_power':
			return cacti_sizeof(mikrotik_dash_sensors_in(mikrotik_fleet_sensors($sites), 'power')) > 0 || cacti_sizeof(mikrotik_dash_sensors_in(mikrotik_fleet_sensors($sites), 'state')) > 0;
		case 'health_fans':
			return cacti_sizeof(mikrotik_dash_sensors_in(mikrotik_fleet_sensors($sites), 'fan')) > 0;
	}

	return array_key_exists($key, mikrotik_fleet_card_catalog());
}

/**
 * The Fleet Dashboard card registry for a Site scope: the catalogue cards
 * that apply to it (see mikrotik_fleet_card_available()).
 *
 * @param int[] $sites The Site scope.
 *
 * @return array<string, array{title: string, span: int, expandable: bool}>
 */
function mikrotik_fleet_card_meta(array $sites): array {
	$meta = [];

	foreach (mikrotik_fleet_card_catalog() as $key => $card) {
		if (mikrotik_fleet_card_available($key, $sites)) {
			$meta[$key] = $card;
		}
	}

	return $meta;
}
/**
 * The tooltip of a Fleet Dashboard tile that opens a list tab. The list tabs
 * have no Site filter, so under a Site scope the tooltip says the list covers
 * every Site.
 *
 * @param string $title The tooltip.
 * @param int[]  $sites The Site scope.
 *
 * @return string
 */
function mikrotik_fleet_tile_title(string $title, array $sites): string {
	return cacti_sizeof($sites) ? $title . ' ' . __('(every Site: the list has no Site filter)', 'mikrotik') : $title;
}

/**
 * Render the Fleet Overview tiles.
 *
 * @param int[] $sites The Site scope.
 *
 * @return string
 */
function mikrotik_fleet_body_overview(array $sites): string {
	$stats = mikrotik_fleet_stats($sites);

	if ($stats['total'] === 0) {
		return mikrotik_dash_empty(__('No MikroTik devices have been discovered for this scope yet.', 'mikrotik'));
	}

	$upgrades = 0;
	$latest   = (string) read_config_option('mikrotik_latestversion');

	foreach (mikrotik_fleet_devices($sites) as $device) {
		if ($latest !== '' && (string) $device['licVersion'] !== '' && version_compare((string) $device['licVersion'], $latest, '<')) {
			$upgrades++;
		}
	}

	$title = mikrotik_fleet_tile_title(__('List these devices', 'mikrotik'), $sites);

	return mikrotik_dash_tiles([
		mikrotik_dash_tile(number_format_i18n($stats['total'], 0), __('Devices', 'mikrotik'), '', mikrotik_dash_list_url('devices'), $title),
		mikrotik_dash_tile(number_format_i18n($stats['up'], 0), __('Up', 'mikrotik'), $stats['up'] > 0 ? 'up' : '', mikrotik_dash_list_url('devices', ['status' => 3]), $title),
		mikrotik_dash_tile(number_format_i18n($stats['down'], 0), __('Down', 'mikrotik'), $stats['down'] > 0 ? 'down' : '', mikrotik_dash_list_url('devices', ['status' => 1]), $title),
		mikrotik_dash_tile(number_format_i18n($stats['rec'], 0), __('Recovering', 'mikrotik'), $stats['rec'] > 0 ? 'rec' : '', mikrotik_dash_list_url('devices', ['status' => 2]), $title),
		mikrotik_dash_tile(number_format_i18n($stats['dis'], 0), __('Disabled', 'mikrotik'), '', mikrotik_dash_list_url('devices', ['status' => -2]), $title),
		mikrotik_dash_tile(number_format_i18n(cacti_sizeof($stats['sites']), 0), __('Sites', 'mikrotik')),
		mikrotik_dash_tile(number_format_i18n($upgrades, 0), __('RouterOS Behind', 'mikrotik'), $upgrades > 0 ? 'rec' : ''),
	]);
}

/**
 * Render the Status Distribution bar.
 *
 * @param int[] $sites The Site scope.
 *
 * @return string
 */
function mikrotik_fleet_body_status(array $sites): string {
	$stats = mikrotik_fleet_stats($sites);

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
 * @param int[] $sites The Site scope.
 *
 * @return string
 */
function mikrotik_fleet_body_resources(array $sites): string {
	$stats = mikrotik_fleet_stats($sites);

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
 * @param int[] $sites The Site scope.
 *
 * @return string
 */
function mikrotik_fleet_body_gauges(array $sites): string {
	$stats = mikrotik_fleet_stats($sites);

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
 * @param int[] $sites The Site scope.
 *
 * @return string
 */
function mikrotik_fleet_body_traffic(array $sites): string {
	[$where, $params] = mikrotik_fleet_scope($sites);

	// Counted like the Interfaces tab, which lists only named interfaces
	$row = db_fetch_row_prepared("SELECT SUM(CASE WHEN i.name != '' THEN 1 ELSE 0 END) AS ifaces,
		SUM(CASE WHEN i.name != '' AND (i.curRxBytes > 0 OR i.curTxBytes > 0) THEN 1 ELSE 0 END) AS active,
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

	$rx    = (float) $row['rx'];
	$tx    = (float) $row['tx'];
	$title = mikrotik_fleet_tile_title(__('List these interfaces', 'mikrotik'), $sites);

	return mikrotik_dash_tiles([
		mikrotik_dash_tile(mikrotik_dash_bits($rx), __('Inbound', 'mikrotik')),
		mikrotik_dash_tile(mikrotik_dash_bits($tx), __('Outbound', 'mikrotik')),
		mikrotik_dash_tile(mikrotik_dash_bits($rx + $tx), __('Total', 'mikrotik')),
		mikrotik_dash_tile(number_format_i18n((int) $row['ifaces'], 0), __('Interfaces', 'mikrotik'), '', mikrotik_dash_list_url('interfaces'), $title),
		mikrotik_dash_tile(number_format_i18n((int) $row['active'], 0), __('Passing Traffic', 'mikrotik'), (int) $row['active'] > 0 ? 'up' : '', mikrotik_dash_list_url('interfaces', ['active' => 'true']), $title),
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
 * @param int[] $sites The Site scope.
 * @param ?int  $lines The panel row limit; null for none.
 *
 * @return string
 */
function mikrotik_fleet_body_top_interfaces(array $sites, ?int $lines = null): string {
	[$where, $params] = mikrotik_fleet_scope($sites);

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

	$rows = is_array($rows) ? $rows : [];
	$rows = array_slice($rows, 0, mikrotik_fleet_take(mikrotik_fleet_budget($lines, 1 + cacti_sizeof($rows)), 1, cacti_sizeof($rows), 1));

	return mikrotik_fleet_rate_table($rows, __('Interface', 'mikrotik'), __('No interfaces are passing traffic.', 'mikrotik'));
}

/**
 * Render the DHCP address tiles and distributions.
 *
 * @param int[] $sites The Site scope.
 * @param ?int  $lines The panel row limit; null for none.
 *
 * @return string
 */
function mikrotik_fleet_body_dhcp(array $sites, ?int $lines = null): string {
	[$where, $params] = mikrotik_fleet_scope($sites);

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

	return mikrotik_dash_dhcp_summary(is_array($row) ? $row : [], $lines, [], mikrotik_fleet_tile_title(__('List these DHCP leases', 'mikrotik'), $sites));
}

/**
 * Render a DHCP summary row (shared by the Fleet and Device dashboards):
 * total, active, static (listed first) and dynamic addresses. Each count
 * tile opens the DHCP tab filtered to its leases.
 *
 * @param array  $row     The summary row.
 * @param ?int   $lines   The panel row limit; null for none.
 * @param array  $filters The DHCP tab filters of the scope (e.g. the device).
 * @param string $title   The tooltip of the tiles that open the DHCP tab.
 *
 * @return string
 */
function mikrotik_dash_dhcp_summary(array $row, ?int $lines = null, array $filters = [], string $title = ''): string {
	$total = (int) ($row['total'] ?? 0);

	if ($total === 0) {
		return mikrotik_dash_empty(__('No DHCP leases have been collected for this scope yet.', 'mikrotik'));
	}

	$active  = (int) $row['active'];
	$static  = (int) $row['static_leases'];
	$dynamic = (int) $row['dynamic_leases'];
	$title   = $title !== '' ? $title : __('List these DHCP leases', 'mikrotik');

	$url = function (string $state) use ($filters): string {
		return mikrotik_dash_list_url('dhcp', ['state' => $state] + $filters);
	};

	$html = mikrotik_dash_tiles([
		mikrotik_dash_tile(number_format_i18n($total, 0), __('Total Addresses', 'mikrotik'), '', $url('-1'), $title),
		mikrotik_dash_tile(number_format_i18n($active, 0), __('Active', 'mikrotik'), $active > 0 ? 'up' : '', $url('active'), $title),
		mikrotik_dash_tile(number_format_i18n($static, 0), __('Static', 'mikrotik'), '', $url('static'), $title),
		mikrotik_dash_tile(number_format_i18n($dynamic, 0), __('Dynamic', 'mikrotik'), '', $url('dynamic'), $title),
		mikrotik_dash_tile(number_format_i18n((int) $row['blocked'], 0), __('Blocked / Disabled', 'mikrotik'), (int) $row['blocked'] > 0 ? 'rec' : '', $url('blocked'), $title),
		mikrotik_dash_tile(number_format_i18n((int) $row['servers'], 0), __('Servers', 'mikrotik')),
	]);

	$sections = [
		'<div class="mikrotikDashSection">' . __esc('Lease Type', 'mikrotik') . '</div>'
		. mikrotik_dash_stack([
			['count' => $static,  'class' => 'a', 'label' => __('Static', 'mikrotik')],
			['count' => $dynamic, 'class' => 'b', 'label' => __('Dynamic', 'mikrotik')],
		]),
		'<div class="mikrotikDashSection">' . __esc('Lease Activity', 'mikrotik') . '</div>'
		. mikrotik_dash_stack([
			['count' => $active,                     'class' => 'up',  'label' => __('Active', 'mikrotik')],
			['count' => max(0, $total - $active),    'class' => 'dis', 'label' => __('Inactive', 'mikrotik')],
		]),
	];

	// Each section is a heading and a bar.
	$budget = mikrotik_fleet_budget($lines, mikrotik_fleet_tile_lines(6) + 2 * cacti_sizeof($sections));
	$used   = mikrotik_fleet_tile_lines(6);

	foreach ($sections as $section) {
		if (mikrotik_fleet_take($budget, $used + 1, 1) > 0) {
			$html .= $section;
			$used += 2;
		}
	}

	return $html;
}

/**
 * Render the per-server DHCP lease breakdown.
 *
 * @param int[] $sites The Site scope.
 * @param ?int  $lines The panel row limit; null for none.
 *
 * @return string
 */
function mikrotik_fleet_body_dhcp_servers(array $sites, ?int $lines = null): string {
	[$where, $params] = mikrotik_fleet_scope($sites);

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

	$rows = array_slice($rows, 0, mikrotik_fleet_take(mikrotik_fleet_budget($lines, 1 + cacti_sizeof($rows)), 1, cacti_sizeof($rows), 1));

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
 * @param int[] $sites     The Site scope.
 * @param int   $user_type 1 for PPPoE, 0 for HotSpot.
 * @param ?int  $lines     The panel row limit; null for none.
 *
 * @return string
 */
function mikrotik_fleet_body_users(array $sites, int $user_type, ?int $lines = null): string {
	[$where, $params] = mikrotik_fleet_scope($sites);

	// Sessions are counted like the Users tab, which lists only named users
	$summary = db_fetch_row_prepared("SELECT SUM(CASE WHEN u.name != '' THEN 1 ELSE 0 END) AS sessions, COUNT(DISTINCT u.host_id) AS devices,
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

	// Tiles, then the heading, table header and sessions (or the empty line).
	$keep = mikrotik_fleet_take(mikrotik_fleet_budget($lines, mikrotik_fleet_tile_lines(6) + 2 + max(1, cacti_sizeof($rows))), mikrotik_fleet_tile_lines(6) + 2, cacti_sizeof($rows));

	return mikrotik_dash_tiles([
		mikrotik_dash_tile(number_format_i18n($sessions, 0), $user_type === 1 ? __('Connected Clients', 'mikrotik') : __('Connected Users', 'mikrotik'), 'up', mikrotik_dash_list_url('users', ['type' => $user_type]), mikrotik_fleet_tile_title(__('List these users', 'mikrotik'), $sites)),
		mikrotik_dash_tile(number_format_i18n((int) $summary['devices'], 0), __('Devices', 'mikrotik')),
		mikrotik_dash_tile(mikrotik_dash_bits((float) $summary['rin']), __('Inbound', 'mikrotik')),
		mikrotik_dash_tile(mikrotik_dash_bits((float) $summary['rout']), __('Outbound', 'mikrotik')),
		mikrotik_dash_tile(mikrotik_dash_bytes((float) $summary['total_in']), __('Received', 'mikrotik')),
		mikrotik_dash_tile(mikrotik_dash_bytes((float) $summary['total_out']), __('Sent', 'mikrotik')),
	])
		. (cacti_sizeof($rows) && $keep === 0 ? '' : '<div class="mikrotikDashSection">' . __esc('Busiest Sessions', 'mikrotik') . '</div>'
		. mikrotik_fleet_rate_table(array_slice($rows, 0, $keep), __('User', 'mikrotik'), __('No sessions are passing traffic.', 'mikrotik'), [__('Address', 'mikrotik') => 'ip', __('Uptime', 'mikrotik') => 'uptime']));
}

/**
 * Render the Simple Queue summary and the busiest queues.
 *
 * @param int[] $sites The Site scope.
 * @param ?int  $lines The panel row limit; null for none.
 *
 * @return string
 */
function mikrotik_fleet_body_queues(array $sites, ?int $lines = null): string {
	[$where, $params] = mikrotik_fleet_scope($sites);

	// Counted like the Queues tab, which lists only named queues
	$summary = db_fetch_row_prepared("SELECT SUM(CASE WHEN q.name != '' THEN 1 ELSE 0 END) AS queues,
		SUM(CASE WHEN q.name != '' AND (q.curBytesIn > 0 OR q.curBytesOut > 0) THEN 1 ELSE 0 END) AS active,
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

	$rows = is_array($rows) ? $rows : [];
	$keep = mikrotik_fleet_take(mikrotik_fleet_budget($lines, mikrotik_fleet_tile_lines(5) + 2 + max(1, cacti_sizeof($rows))), mikrotik_fleet_tile_lines(5) + 2, cacti_sizeof($rows));

	$title = mikrotik_fleet_tile_title(__('List these queues', 'mikrotik'), $sites);

	return mikrotik_dash_tiles([
		mikrotik_dash_tile(number_format_i18n((int) $summary['queues'], 0), __('Queues', 'mikrotik'), '', mikrotik_dash_list_url('queues'), $title),
		mikrotik_dash_tile(number_format_i18n((int) $summary['active'], 0), __('Passing Traffic', 'mikrotik'), (int) $summary['active'] > 0 ? 'up' : '', mikrotik_dash_list_url('queues', ['active' => 'true']), $title),
		mikrotik_dash_tile(mikrotik_dash_bits((float) $summary['rin']), __('Inbound', 'mikrotik')),
		mikrotik_dash_tile(mikrotik_dash_bits((float) $summary['rout']), __('Outbound', 'mikrotik')),
		mikrotik_dash_tile(number_format_i18n((float) $summary['drops'], 0) . '/s', __('Drops', 'mikrotik'), (float) $summary['drops'] > 0 ? 'rec' : ''),
	])
		. (cacti_sizeof($rows) && $keep === 0 ? '' : '<div class="mikrotikDashSection">' . __esc('Busiest Queues', 'mikrotik') . '</div>'
		. mikrotik_fleet_rate_table(array_slice($rows, 0, $keep), __('Queue', 'mikrotik'), __('No queues are passing traffic.', 'mikrotik'), [__('Target', 'mikrotik') => 'srcAddr']));
}

/**
 * Render the Queue Tree summary and the busiest trees.
 *
 * @param int[] $sites The Site scope.
 * @param ?int  $lines The panel row limit; null for none.
 *
 * @return string
 */
function mikrotik_fleet_body_trees(array $sites, ?int $lines = null): string {
	[$where, $params] = mikrotik_fleet_scope($sites);

	// Counted like the Queue Trees tab, which lists only named trees
	$summary = db_fetch_row_prepared("SELECT SUM(CASE WHEN t.name != '' THEN 1 ELSE 0 END) AS trees,
		SUM(CASE WHEN t.name != '' AND t.curBytes > 0 THEN 1 ELSE 0 END) AS active,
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

	$rows = is_array($rows) ? $rows : [];
	$keep = mikrotik_fleet_take(mikrotik_fleet_budget($lines, mikrotik_fleet_tile_lines(4) + 2 + max(1, cacti_sizeof($rows))), mikrotik_fleet_tile_lines(4) + 2, cacti_sizeof($rows));

	$title = mikrotik_fleet_tile_title(__('List these queue trees', 'mikrotik'), $sites);

	$html = mikrotik_dash_tiles([
		mikrotik_dash_tile(number_format_i18n((int) $summary['trees'], 0), __('Queue Trees', 'mikrotik'), '', mikrotik_dash_list_url('trees'), $title),
		mikrotik_dash_tile(number_format_i18n((int) $summary['active'], 0), __('Passing Traffic', 'mikrotik'), (int) $summary['active'] > 0 ? 'up' : '', mikrotik_dash_list_url('trees', ['active' => 'true']), $title),
		mikrotik_dash_tile(mikrotik_dash_bits((float) $summary['rate']), __('Throughput', 'mikrotik')),
		mikrotik_dash_tile(mikrotik_dash_bytes((float) $summary['total']), __('Total Bytes', 'mikrotik')),
	]);

	if (!cacti_sizeof($rows)) {
		return $html . '<div class="mikrotikDashSection">' . __esc('Busiest Queue Trees', 'mikrotik') . '</div>' . mikrotik_dash_empty(__('No Queue Trees are passing traffic.', 'mikrotik'));
	}

	if ($keep === 0) {
		return $html;
	}

	$html .= '<div class="mikrotikDashSection">' . __esc('Busiest Queue Trees', 'mikrotik') . '</div>'
		. '<table class="mikrotikDashTable"><thead><tr><th></th>'
		. mikrotik_dash_th(__('Device', 'mikrotik'))
		. mikrotik_dash_th(__('Queue Tree', 'mikrotik'))
		. mikrotik_dash_th(__('Flow', 'mikrotik'))
		. mikrotik_dash_th(__('Rate', 'mikrotik'), true, 'right')
		. '</tr></thead><tbody>';

	foreach (array_slice($rows, 0, $keep) as $row) {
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
 * @param int[] $sites The Site scope.
 * @param ?int  $lines The panel row limit; null for none.
 *
 * @return string
 */
function mikrotik_fleet_body_wireless(array $sites, ?int $lines = null): string {
	[$where, $params] = mikrotik_fleet_scope($sites);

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

	// Clients are counted like the Wireless Registrations tab, which skips rows without an index
	$regs = db_fetch_row_prepared("SELECT SUM(CASE WHEN r.`index` != '' THEN 1 ELSE 0 END) AS clients, AVG(r.Strength) AS strength, AVG(r.SignalToNoise) AS snr,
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
		mikrotik_dash_tile(number_format_i18n(cacti_sizeof($aps), 0), __('Access Points', 'mikrotik'), '', mikrotik_dash_list_url('wireless_aps'), mikrotik_fleet_tile_title(__('List these access points', 'mikrotik'), $sites)),
		mikrotik_dash_tile(number_format_i18n($clients, 0), __('Clients', 'mikrotik'), $clients > 0 ? 'up' : '', mikrotik_dash_list_url('wireless_regs'), mikrotik_fleet_tile_title(__('List these wireless clients', 'mikrotik'), $sites)),
		mikrotik_dash_tile($num($regs['strength'] ?? null, ' dBm'), __('Avg Signal', 'mikrotik')),
		mikrotik_dash_tile($num($regs['weakest'] ?? null, ' dBm'), __('Weakest Signal', 'mikrotik')),
		mikrotik_dash_tile($num($regs['snr'] ?? null, ' dB'), __('Avg SNR', 'mikrotik')),
	]);

	if (!cacti_sizeof($aps)) {
		return $html;
	}

	$keep = mikrotik_fleet_take(mikrotik_fleet_budget($lines, mikrotik_fleet_tile_lines(5) + 2 + cacti_sizeof($aps)), mikrotik_fleet_tile_lines(5) + 2, cacti_sizeof($aps));

	if ($keep === 0) {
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

	foreach (array_slice($aps, 0, $keep) as $ap) {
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
 * @param int[]  $sites    The Site scope.
 * @param string $category 'temperature', 'power' or 'fan'.
 * @param ?int   $lines    The panel row limit; null for none.
 *
 * @return string
 */
function mikrotik_fleet_body_health(array $sites, string $category, ?int $lines = null): string {
	$sensors = mikrotik_fleet_sensors($sites);
	$list    = mikrotik_dash_sensors_in($sensors, $category);
	$tiles   = [];
	$notes   = [];
	$bullets = [];
	$hottest = [];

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

		if (cacti_sizeof($states)) {
			$tiles[] = mikrotik_dash_tile(number_format_i18n(cacti_sizeof($states) - cacti_sizeof($failed), 0), __('PSUs OK', 'mikrotik'), 'up');
			$tiles[] = mikrotik_dash_tile(number_format_i18n(cacti_sizeof($failed), 0), __('PSUs Failed', 'mikrotik'), cacti_sizeof($failed) ? 'down' : '');
		}

		if ($wcount > 0) {
			$tiles[] = mikrotik_dash_tile(mikrotik_dash_value($watts, ' W'), __('Total Power', 'mikrotik'));
		}

		foreach ($failed as $state) {
			$notes[] = '<p class="mikrotikDashNote">' . mikrotik_dash_glyph($state['host_id']) . ' '
				. html_escape(__('%s: %s has failed', $state['description'], $state['label'], 'mikrotik')) . '</p>';
		}
	} elseif ($category === 'fan') {
		$stopped = 0;

		foreach ($list as $sensor) {
			if ($sensor['value'] <= 0) {
				$stopped++;
			}
		}

		$tiles[] = mikrotik_dash_tile(number_format_i18n(cacti_sizeof($list), 0), __('Fans Reporting', 'mikrotik'));
		$tiles[] = mikrotik_dash_tile(number_format_i18n($stopped, 0), __('Stopped', 'mikrotik'), $stopped > 0 ? 'rec' : '');
	}

	$is_temp = $category === 'temperature';

	foreach (mikrotik_fleet_sensor_ranges($list) as $label => $range) {
		$unit  = $range['unit'] === 'C' ? '°C' : ' ' . $range['unit'];
		$scale = $is_temp ? max(100.0, (float) $range['max'] * 1.1) : max(1.0, (float) $range['max'] * 1.25);
		$sev   = $is_temp ? mikrotik_dash_temp_severity($range['max']) : '';

		$bullets[] = mikrotik_dash_bullet($label . ' (' . number_format_i18n($range['count'], 0) . ')', null, $range['min'], $range['avg'], $range['max'], $scale, $unit, $sev);
	}

	if ($is_temp) {
		usort($list, function ($a, $b) {
			return $b['value'] <=> $a['value'];
		});

		foreach (array_slice($list, 0, 10) as $sensor) {
			$hottest[] = '<tr><td>' . mikrotik_dash_glyph($sensor['host_id']) . '</td>'
				. '<td>' . html_escape($sensor['description']) . '</td>'
				. '<td>' . html_escape($sensor['label']) . '</td>'
				. mikrotik_dash_num_td(mikrotik_dash_value($sensor['value'], '°C'), $sensor['value'])
				. '</tr>';
		}
	}

	// Tiles, failure notes and bullets take a row each; the table adds its heading and header.
	$used   = mikrotik_fleet_tile_lines(cacti_sizeof($tiles));
	$budget = mikrotik_fleet_budget($lines, $used + cacti_sizeof($notes) + cacti_sizeof($bullets) + (cacti_sizeof($hottest) ? 2 + cacti_sizeof($hottest) : 0));
	$html   = cacti_sizeof($tiles) ? mikrotik_dash_tiles($tiles) : '';

	foreach ([$notes, $bullets] as $rows) {
		$keep  = mikrotik_fleet_take($budget, $used, cacti_sizeof($rows));
		$html .= implode('', array_slice($rows, 0, $keep));
		$used += $keep;
	}

	$keep = mikrotik_fleet_take($budget, $used + 2, cacti_sizeof($hottest));

	if ($keep > 0) {
		$html .= '<div class="mikrotikDashSection">' . __esc('Hottest Sensors', 'mikrotik') . '</div>'
			. '<table class="mikrotikDashTable"><thead><tr><th></th>'
			. mikrotik_dash_th(__('Device', 'mikrotik'))
			. mikrotik_dash_th(__('Sensor', 'mikrotik'))
			. mikrotik_dash_th(__('Temperature', 'mikrotik'), true, 'right')
			. '</tr></thead><tbody>'
			. implode('', array_slice($hottest, 0, $keep))
			. '</tbody></table>';
	}

	return $html !== '' ? $html : mikrotik_dash_empty(__('No health readings are available for this scope.', 'mikrotik'));
}

/**
 * Render the RouterOS version distribution and pending upgrades.
 *
 * @param int[] $sites The Site scope.
 * @param ?int  $lines The panel row limit; null for none.
 *
 * @return string
 */
function mikrotik_fleet_body_firmware(array $sites, ?int $lines = null): string {
	$devices = mikrotik_fleet_devices($sites);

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

	$keep = mikrotik_fleet_take(mikrotik_fleet_budget($lines, mikrotik_fleet_tile_lines(4) + 1 + cacti_sizeof($versions)), mikrotik_fleet_tile_lines(4) + 1, cacti_sizeof($versions), 1);

	foreach (array_slice($versions, 0, $keep, true) as $version => $count) {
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
 * @param int[] $sites The Site scope.
 * @param ?int  $lines The panel row limit; null for none.
 *
 * @return string
 */
function mikrotik_fleet_body_polling(array $sites, ?int $lines = null): string {
	$stats   = mikrotik_dash_parse_stats((string) read_config_option('stats_mikrotik'));
	$running = (int) db_fetch_cell('SELECT COUNT(*) FROM plugin_mikrotik_processes');
	$enabled = read_config_option('mikrotik_enabled')     === 'on';
	$api     = read_config_option('mikrotik_api_enabled') === 'on';
	$fleet   = mikrotik_fleet_stats($sites);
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

	$collectors = mikrotik_dash_collector_status();
	$checked    = (int) read_config_option('mikrotik_latestversioncheck');
	$budget     = mikrotik_fleet_budget($lines, mikrotik_fleet_tile_lines(8) + 1 + cacti_sizeof($collectors) + ($checked > 0 ? 1 : 0));
	$keep       = mikrotik_fleet_take($budget, mikrotik_fleet_tile_lines(8) + 1, cacti_sizeof($collectors));

	if ($keep > 0 || $budget === null) {
		$html .= mikrotik_fleet_collector_table(array_slice($collectors, 0, $keep, true));
	}

	if ($checked > 0 && mikrotik_fleet_take($budget, mikrotik_fleet_tile_lines(8) + 1 + $keep, 1) > 0) {
		$html .= '<p class="mikrotikDashNote">' . html_escape(__('Latest RouterOS version last checked %s ago.', mikrotik_dash_duration(time() - $checked), 'mikrotik')) . '</p>';
	}

	return $html;
}

/**
 * Render the collector schedule table of the Polling Status card.
 *
 * @param array $collectors The collectors from mikrotik_dash_collector_status().
 *
 * @return string
 */
function mikrotik_fleet_collector_table(array $collectors): string {
	$html = '<table class="mikrotikDashTable"><thead><tr>'
		. mikrotik_dash_th(__('Collector', 'mikrotik'))
		. mikrotik_dash_th(__('Frequency', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('Last Run', 'mikrotik'), true, 'right')
		. mikrotik_dash_th(__('State', 'mikrotik'), false, 'center')
		. '</tr></thead><tbody>';

	foreach ($collectors as $collector) {
		$ago = $collector['lastrun'] > 0 ? __('%s ago', mikrotik_dash_duration(time() - $collector['lastrun']), 'mikrotik') : __('N/A', 'mikrotik');

		$html .= '<tr><td>' . html_escape($collector['label']) . '</td>'
			. mikrotik_dash_num_td($collector['freq'] === -1 ? __('Disabled', 'mikrotik') : $collector['freq_txt'], $collector['freq'])
			. mikrotik_dash_num_td($ago, $collector['lastrun'])
			. '<td class="mikrotikDashCenter">' . mikrotik_dash_pill($collector['state'], $collector['severity']) . '</td>'
			. '</tr>';
	}

	return $html . '</tbody></table>';
}

/**
 * Render the scoped Devices table: availability, RouterOS, uptime, resource
 * meters, throughput and client counts, with the Device Dashboard drilldown.
 *
 * @param int[] $sites The Site scope.
 * @param ?int  $lines The panel row limit; null for none.
 *
 * @return string
 */
function mikrotik_fleet_body_devices(array $sites, ?int $lines = null): string {
	$devices = mikrotik_fleet_devices($sites);

	if (!cacti_sizeof($devices)) {
		return mikrotik_dash_empty(__('No MikroTik devices have been discovered for this scope yet.', 'mikrotik'));
	}

	$devices = array_slice($devices, 0, mikrotik_fleet_take(mikrotik_fleet_budget($lines, 1 + cacti_sizeof($devices)), 1, cacti_sizeof($devices), 1));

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
 * Render the inner body of a Fleet Dashboard card. With a row limit (an
 * Intropage panel) the body fits that many rows and counts what it left out
 * in mikrotik_fleet_cut(); the Fleet Dashboard passes none.
 *
 * @param string $key   The card identifier.
 * @param int[]  $sites The Site scope.
 * @param ?int   $lines The panel row limit; null for none.
 *
 * @return string
 */
function mikrotik_fleet_card_body(string $key, array $sites, ?int $lines = null): string {
	switch ($key) {
		case 'overview':
			return mikrotik_fleet_body_overview($sites);
		case 'status':
			return mikrotik_fleet_body_status($sites);
		case 'resources':
			return mikrotik_fleet_body_resources($sites);
		case 'gauges':
			return mikrotik_fleet_body_gauges($sites);
		case 'traffic':
			return mikrotik_fleet_body_traffic($sites);
		case 'top_interfaces':
			return mikrotik_fleet_body_top_interfaces($sites, $lines);
		case 'dhcp':
			return mikrotik_fleet_body_dhcp($sites, $lines);
		case 'dhcp_servers':
			return mikrotik_fleet_body_dhcp_servers($sites, $lines);
		case 'pppoe':
			return mikrotik_fleet_body_users($sites, 1, $lines);
		case 'hotspot':
			return mikrotik_fleet_body_users($sites, 0, $lines);
		case 'queues':
			return mikrotik_fleet_body_queues($sites, $lines);
		case 'trees':
			return mikrotik_fleet_body_trees($sites, $lines);
		case 'wireless':
			return mikrotik_fleet_body_wireless($sites, $lines);
		case 'health_temp':
			return mikrotik_fleet_body_health($sites, 'temperature', $lines);
		case 'health_power':
			return mikrotik_fleet_body_health($sites, 'power', $lines);
		case 'health_fans':
			return mikrotik_fleet_body_health($sites, 'fan', $lines);
		case 'firmware':
			return mikrotik_fleet_body_firmware($sites, $lines);
		case 'polling':
			return mikrotik_fleet_body_polling($sites, $lines);
		case 'devices':
			return mikrotik_fleet_body_devices($sites, $lines);
	}

	return '';
}

/**
 * The header severity accent of a Fleet Dashboard card.
 *
 * @param string $key   The card identifier.
 * @param int[]  $sites The Site scope.
 *
 * @return string 'up', 'recovering', 'down' or ''.
 */
function mikrotik_fleet_card_state(string $key, array $sites): string {
	switch ($key) {
		case 'overview':
		case 'status':
		case 'devices':
			$stats = mikrotik_fleet_stats($sites);

			return $stats['down'] > 0 ? 'down' : ($stats['rec'] > 0 ? 'recovering' : ($stats['up'] > 0 ? 'up' : ''));
		case 'resources':
		case 'gauges':
			$stats = mikrotik_fleet_stats($sites);

			return mikrotik_dash_pct_severity(mikrotik_fleet_range($stats['cpu'])['max']);
		case 'health_temp':
			$max = null;

			foreach (mikrotik_dash_sensors_in(mikrotik_fleet_sensors($sites), 'temperature') as $sensor) {
				$max = $max === null ? $sensor['value'] : max($max, $sensor['value']);
			}

			return mikrotik_dash_temp_severity($max);
		case 'health_power':
			foreach (mikrotik_dash_sensors_in(mikrotik_fleet_sensors($sites), 'state') as $sensor) {
				if ((int) $sensor['value'] === 0) {
					return 'down';
				}
			}

			return '';
		case 'health_fans':
			foreach (mikrotik_dash_sensors_in(mikrotik_fleet_sensors($sites), 'fan') as $sensor) {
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
 * @param int[]  $sites    The Site scope.
 * @param bool   $expanded Whether the card opens expanded.
 *
 * @return string '' for an unknown key.
 */
function mikrotik_fleet_render_card(string $key, array $sites, bool $expanded = false): string {
	$meta = mikrotik_fleet_card_meta($sites);

	if (!isset($meta[$key])) {
		return '';
	}

	return mikrotik_dash_card_chrome($key, $meta[$key]['title'], $meta[$key]['span'], $meta[$key]['expandable'], $expanded, mikrotik_fleet_card_state($key, $sites), mikrotik_fleet_card_body($key, $sites));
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

	$sites = mikrotik_fleet_resolve_site();
	$key   = isset_request_var('card') ? (string) get_nfilter_request_var('card') : '';

	if (!isset(mikrotik_fleet_card_meta($sites)[$key])) {
		return mikrotik_dash_json(['error' => __('Unknown card.', 'mikrotik')]);
	}

	$expanded = isset_request_var('expanded') && get_nfilter_request_var('expanded') === '1';

	return mikrotik_dash_json(['card' => $key, 'html' => mikrotik_fleet_render_card($key, $sites, $expanded)]);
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

	$sites = mikrotik_fleet_resolve_site();

	return mikrotik_dash_layout_store('mikrotik_fleet_layout', array_keys(mikrotik_fleet_card_meta($sites)));
}

/**
 * Render the Fleet Dashboard page. Called from mikrotik.php for action=fleet.
 *
 * @return void
 */
function mikrotik_fleet_dashboard(): void {
	global $config;

	$sites     = mikrotik_fleet_resolve_site();
	$scope     = mikrotik_fleet_site_value($sites);
	$meta      = mikrotik_fleet_card_meta($sites);
	$available = array_keys($meta);
	$layout    = mikrotik_dash_layout_normalize(json_decode((string) read_user_setting('mikrotik_fleet_layout', '', true), true), $available);
	$absent    = array_values(array_diff($available, $layout['order']));
	$refresh   = (int) read_user_setting('mikrotik_fleet_refresh', 0);
	$page      = $config['url_path'] . 'plugins/mikrotik/mikrotik.php?action=fleet&site=' . $scope . '&header=false';

	mikrotik_dash_print_css();
	mikrotik_dash_print_scripts();
	mikrotik_dash_print_refresh($refresh, $page);

	mikrotik_dash_toolbar([
		[
			'id'       => 'site',
			'label'    => __('Site', 'mikrotik'),
			'url'      => 'mikrotik.php?action=fleet&site=',
			'options'  => mikrotik_fleet_site_options($sites),
			'selected' => cacti_sizeof($sites) ? $sites : [-1],
			'multiple' => true,
			'all'      => __('All Sites', 'mikrotik'),
		],
	], false, $absent, $meta, $refresh);

	if (cacti_sizeof($sites)) {
		print '<p class="mikrotikDashNote">' . __esc('The list tabs have no Site filter, so the tiles open the rows of every Site.', 'mikrotik') . '</p>';
	}

	print '<div id="mikrotik_dashboard" class="ccGrid"'
		. ' data-card-action="fleet_card" data-layout-action="fleet_layout" data-refresh-action="fleet_refresh"'
		. ' data-scope-param="site" data-scope="' . html_escape($scope) . '"'
		. ' data-refresh-page="' . html_escape($page) . '"'
		. ' data-core-timer="' . html_escape((string) json_encode(mikrotik_dash_core_timer())) . '"'
		. ' data-reload="' . html_escape('mikrotik.php?action=fleet&site=' . $scope) . '">';

	foreach ($layout['order'] as $key) {
		print mikrotik_fleet_render_card($key, $sites, !empty($layout['expanded'][$key]));
	}

	print '</div>';

	mikrotik_dash_print_init($meta, $available);
}
