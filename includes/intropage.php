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
 * Intropage integration: every Fleet Dashboard card is registered as an
 * Intropage panel through Intropage's registration API. Panels register on
 * install, re-sync from the poller (hash-checked, so cheap when unchanged) and
 * unregister on uninstall. Intropage includes this file to call
 * mikrotik_intropage_update(), which renders the card body for the panel.
 * Everything here is a no-op when Intropage is not installed.
 */

include_once(__DIR__ . '/dashboard_fleet.php');

/**
 * The request variable type of the panels' 'site' variable: numeric_list when
 * the installed Intropage supports it, otherwise string, which older Intropage
 * versions require (they reject unknown types).
 *
 * @return string
 */
function mikrotik_intropage_site_var_type(): string {
	return (function_exists('intropage_registration_request_var_types') && isset(intropage_registration_request_var_types()['numeric_list'])) ? 'numeric_list' : 'string';
}

/**
 * The Intropage panel definitions, one per Fleet Dashboard card.
 *
 * @return array<int, array<string, mixed>>
 */
function mikrotik_intropage_panels(): array {
	$panels = [];

	foreach (mikrotik_fleet_card_catalog() as $key => $card) {
		$panels[] = [
			'panel_id'     => 'mikrotik_fleet_' . $key,
			'plugin'       => 'mikrotik',
			'name'         => $card['title'],
			'description'  => __('The %s card of the MikroTik Fleet Dashboard.', $card['title'], 'mikrotik'),
			'class'        => 'mikrotik',
			// PANEL_USER: each user's panel is rendered for that user, so the
			// MikroTik Viewer realm is checked per user.
			'level'        => 1,
			// One Intropage column, except the wide Devices table (two columns).
			'width'        => $key === 'devices' ? 'half-panel' : 'quarter-panel',
			'height'       => 'normal',
			'refresh'      => 300,
			'trefresh'     => 0,
			'update_func'  => 'mikrotik_intropage_update',
			'include_file' => 'plugins/mikrotik/includes/intropage.php',
			'enabled'      => true,
			'request_vars' => [
				['name' => 'site', 'type' => mikrotik_intropage_site_var_type(), 'required' => false, 'default' => '-1'],
			],
		];
	}

	return $panels;
}

/**
 * The sync state of a set of panel definitions: a hash of the definitions and
 * the installed plugin version.
 *
 * @param array<int, array<string, mixed>> $panels The panel definitions.
 *
 * @return string
 */
function mikrotik_intropage_hash(array $panels): string {
	return hash('sha256', (string) json_encode($panels) . '|' . mikrotik_intropage_version());
}

/**
 * Register the panels with Intropage when their definitions changed since the
 * last sync, the registered panel ids differ from the defined ones or $force
 * is set, and withdraw panels this plugin registered that are no longer
 * defined.
 *
 * @param bool $force Re-register even when nothing changed.
 *
 * @return void
 */
function mikrotik_intropage_sync(bool $force = false): void {
	if (!function_exists('intropage_register_panel')) {
		return;
	}

	$panels     = mikrotik_intropage_panels();
	$hash       = mikrotik_intropage_hash($panels);
	$registered = intropage_get_panel_registrations('mikrotik');
	$defined    = array_column($panels, 'panel_id');
	$present    = array_column($registered, 'panel_id');

	sort($defined);
	sort($present);

	if (!$force && read_config_option('mikrotik_intropage_sync', true) === $hash && $present === $defined) {
		return;
	}

	$synced  = true;
	$enabled = array_column($registered, 'enabled', 'panel_id');

	foreach ($panels as $panel) {
		$panel_id = $panel['panel_id'];

		// A panel an administrator disabled in Intropage stays disabled: its
		// definition is updated in place, because registering it disabled
		// would delete its retained data and dashboard placements.
		if (isset($enabled[$panel_id]) && !$enabled[$panel_id]) {
			unset($panel['panel_id'], $panel['enabled']);

			$result = intropage_update_panel_registration($panel_id, $panel);
		} else {
			$result = intropage_register_panel($panel);
		}

		if ($result !== true) {
			$synced = false;

			cacti_log('WARNING: Unable to register the Intropage panel ' . $panel_id . ': ' . implode(' ', (array) $result), false, 'MIKROTIK');
		} elseif (!mikrotik_intropage_move_system_rows($panel_id)) {
			// The sync state is not recorded, so the next poller run retries.
			$synced = false;

			cacti_log('WARNING: Unable to move the dashboard placements of the Intropage panel ' . $panel_id . ' to per user rows', false, 'MIKROTIK');
		}
	}

	foreach ($registered as $row) {
		if (!in_array($row['panel_id'], $defined, true)) {
			intropage_unregister_panel($row['panel_id']);
		}
	}

	if ($synced) {
		set_config_option('mikrotik_intropage_sync', $hash);
	}
}

/**
 * Retire the shared (user 0) data rows a panel kept from when it was a
 * PANEL_SYSTEM panel. Intropage serves such a row to every user and does not
 * remove it when the panel becomes PANEL_USER, but users' dashboards place the
 * panel by that row's id. Each user placing it gets a data row of their own
 * (reused when one exists, otherwise an empty one due at once, so the next
 * poll fills it through the realm check), the user's placements move to it
 * keeping their position and height, and the shared row goes with its
 * render-cache entries. Running again finds no shared row and does nothing.
 * When a row cannot be created or a placement cannot be moved, nothing is
 * deleted: placements already moved stay on their user's row and the next
 * sync retries the rest.
 *
 * @param string $panel_id The panel id.
 *
 * @return bool False when a placement could not be moved.
 */
function mikrotik_intropage_move_system_rows(string $panel_id): bool {
	if (!db_table_exists('plugin_intropage_panel_data') || !db_table_exists('plugin_intropage_panel_dashboard')) {
		return true;
	}

	$shared = db_fetch_assoc_prepared('SELECT id
		FROM plugin_intropage_panel_data
		WHERE panel_id = ?
		AND user_id = 0',
		[$panel_id]);

	// Older Intropage releases keep the height on the placement only.
	$height = db_column_exists('plugin_intropage_panel_data', 'height') ? ', height' : '';

	foreach (array_column(is_array($shared) ? $shared : [], 'id') as $shared_id) {
		$users = db_fetch_assoc_prepared('SELECT DISTINCT user_id
			FROM plugin_intropage_panel_dashboard
			WHERE panel_id = ?
			AND user_id > 0',
			[$shared_id]);

		foreach ((is_array($users) ? $users : []) as $user) {
			$own = db_fetch_cell_prepared('SELECT id
				FROM plugin_intropage_panel_data
				WHERE panel_id = ?
				AND user_id = ?',
				[$panel_id, $user['user_id']]);

			if (empty($own)) {
				$inserted = db_execute_prepared("INSERT INTO plugin_intropage_panel_data
					(panel_id, user_id, data, priority, alarm, refresh_interval, trend_interval$height, last_update)
					SELECT panel_id, ?, '', priority, 'grey', refresh_interval, trend_interval$height, DATE_SUB(NOW(), INTERVAL refresh_interval + 1 SECOND)
					FROM plugin_intropage_panel_data
					WHERE id = ?",
					[$user['user_id'], $shared_id]);

				$own = $inserted ? db_fetch_insert_id() : 0;
			}

			// IGNORE: the user may already place their own row on that dashboard.
			if (empty($own) || !db_execute_prepared('UPDATE IGNORE plugin_intropage_panel_dashboard
				SET panel_id = ?
				WHERE panel_id = ?
				AND user_id = ?',
				[$own, $shared_id, $user['user_id']])) {
				return false;
			}
		}

		db_execute_prepared('DELETE FROM plugin_intropage_panel_dashboard
			WHERE panel_id = ?',
			[$shared_id]);

		if (db_table_exists('plugin_intropage_panel_render_cache')) {
			db_execute_prepared('DELETE FROM plugin_intropage_panel_render_cache
				WHERE panel_data_id = ?',
				[$shared_id]);
		}

		db_execute_prepared('DELETE FROM plugin_intropage_panel_data
			WHERE id = ?',
			[$shared_id]);
	}

	return true;
}

/**
 * Whether a user holds the MikroTik Viewer realm (mikrotik.php), directly or
 * through a user group. Works without a session, so the poller can check any
 * user.
 *
 * @param int $user_id The user to check.
 *
 * @return bool
 */
function mikrotik_intropage_realm_allowed(int $user_id): bool {
	$realm = (int) db_fetch_cell_prepared('SELECT id
		FROM plugin_realms
		WHERE plugin = ?
		AND file = ?',
		['mikrotik', 'mikrotik.php']);

	if ($realm <= 0 || $user_id <= 0) {
		return false;
	}

	// Plugin realms are stored in the auth tables offset by 100.
	return (bool) is_realm_allowed($realm + 100, $user_id);
}

/**
 * Withdraw every panel this plugin registered with Intropage and forget the
 * sync state.
 *
 * @return void
 */
function mikrotik_intropage_unregister(): void {
	if (function_exists('intropage_unregister_plugin_panels')) {
		intropage_unregister_plugin_panels('mikrotik');
	}

	db_execute_prepared('DELETE FROM settings
		WHERE name = ?',
		['mikrotik_intropage_sync']);
}

/**
 * The Fleet Dashboard card a panel renders, or '' for an unknown panel.
 *
 * @param string $panel_id The Intropage panel id.
 *
 * @return string
 */
function mikrotik_intropage_card_key(string $panel_id): string {
	$prefix = 'mikrotik_fleet_';

	if (strncmp($panel_id, $prefix, strlen($prefix)) !== 0) {
		return '';
	}

	$key = substr($panel_id, strlen($prefix));

	return array_key_exists($key, mikrotik_fleet_card_catalog()) ? $key : '';
}

/**
 * Map a card severity to an Intropage alarm color.
 *
 * @param string $state The card severity ('up', 'recovering', 'down', ...).
 *
 * @return string 'red', 'yellow', 'green' or 'grey'.
 */
function mikrotik_intropage_alarm(string $state): string {
	switch ($state) {
		case 'down':
		case 'crit':
		case 'error':
			return 'red';
		case 'recovering':
		case 'warn':
		case 'warning':
			return 'yellow';
		case 'up':
		case 'ok':
			return 'green';
	}

	return 'grey';
}

/**
 * The installed plugin version, as Cacti recorded it.
 *
 * @return string
 */
function mikrotik_intropage_version(): string {
	return (string) db_fetch_cell_prepared('SELECT version
		FROM plugin_config
		WHERE directory = ?',
		['mikrotik']);
}

/**
 * The link to the panel stylesheet (css/intropage.css): Intropage loads only
 * the shared Card API stylesheet, and mikrotik.css also styles core Card API
 * classes, so the panels link a stylesheet scoped to mikrotik* classes.
 *
 * @return string
 */
function mikrotik_intropage_css_link(): string {
	global $config;

	return "<link rel='stylesheet' href='" . html_escape($config['url_path'] . 'plugins/mikrotik/css/intropage.css?v=' . rawurlencode(mikrotik_intropage_version())) . "'>";
}

/**
 * A short panel notice.
 *
 * @param string $message The message.
 *
 * @return string
 */
function mikrotik_intropage_notice(string $message): string {
	return mikrotik_intropage_css_link() . mikrotik_dash_empty($message);
}

/**
 * The Fleet Dashboard URL for a Site scope.
 *
 * @param int[] $sites The Site scope.
 *
 * @return string
 */
function mikrotik_intropage_fleet_url(array $sites): string {
	global $config;

	return $config['url_path'] . 'plugins/mikrotik/mikrotik.php?action=fleet&site=' . mikrotik_fleet_site_value($sites);
}

/**
 * The rows a panel may show, sized like Intropage's own panels: the user's
 * "Number of lines" setting, doubled or tripled for taller panels, or 5 when
 * Intropage does not provide it.
 *
 * @param array $panel   The Intropage panel (height, ...).
 * @param int   $user_id The Intropage user.
 *
 * @return int
 */
function mikrotik_intropage_lines(array $panel, int $user_id): int {
	return function_exists('get_panel_lines_count') ? (int) get_panel_lines_count((string) ($panel['height'] ?? 'normal'), $user_id) : 5;
}

/**
 * The short stand-in for a card too large for an Intropage panel: a link to
 * the Fleet Dashboard, after the fleet overview for the Devices card.
 *
 * @param string $key   The card identifier.
 * @param int[]  $sites The Site scope.
 *
 * @return string
 */
function mikrotik_intropage_fallback(string $key, array $sites): string {
	$url = mikrotik_intropage_fleet_url($sites);

	return mikrotik_intropage_css_link()
		. ($key === 'devices' ? mikrotik_fleet_body_overview($sites) : '')
		. '<p class="mikrotikDashNote">' . __esc('This card holds too much data to show here.', 'mikrotik')
		. ' <a href="' . html_escape($url) . '">' . __esc('Open the Fleet Dashboard', 'mikrotik') . '</a></p>';
}

/**
 * Keep panel HTML within Intropage's data column, using the fallback when the
 * HTML is too large.
 *
 * @param string $html     The panel HTML.
 * @param string $fallback The short stand-in.
 * @param int    $limit    The largest HTML size, in bytes.
 *
 * @return string
 */
function mikrotik_intropage_fit(string $html, string $fallback, int $limit = 60000): string {
	return strlen($html) < $limit ? $html : $fallback;
}

/**
 * Render a panel: the card body (no card chrome) fitted to the panel's rows,
 * ending in a "+N more" link to the Fleet Dashboard when rows were left out,
 * and its alarm; a "not in use" notice for an optional card with no data in
 * the Site scope, or a notice for an unknown panel.
 *
 * @param string $key   The card identifier ('' when unknown).
 * @param int[]  $sites The Site scope.
 * @param int    $lines The rows the panel may show.
 *
 * @return array{data: string, alarm: string}
 */
function mikrotik_intropage_render(string $key, array $sites, int $lines = 5): array {
	if ($key === '') {
		return ['data' => mikrotik_intropage_notice(__('This MikroTik panel is no longer available.', 'mikrotik')), 'alarm' => 'grey'];
	}

	if (!mikrotik_fleet_card_available($key, $sites)) {
		return ['data' => mikrotik_intropage_notice(__('Not in use: this data is not collected for the selected Sites.', 'mikrotik')), 'alarm' => 'grey'];
	}

	mikrotik_fleet_cut(0, true);

	$body = mikrotik_fleet_card_body($key, $sites, $lines);
	$more = mikrotik_fleet_cut();

	if ($more > 0) {
		$body .= '<p class="mikrotikDashNote"><a href="' . html_escape(mikrotik_intropage_fleet_url($sites)) . '">' . __esc('+%s more', number_format_i18n($more, 0), 'mikrotik') . '</a></p>';
	}

	$html = mikrotik_intropage_css_link() . '<div class="mikrotikIntropagePanel">' . $body . '</div>';

	return [
		'data'  => mikrotik_intropage_fit($html, mikrotik_intropage_fallback($key, $sites)),
		'alarm' => mikrotik_intropage_alarm(mikrotik_fleet_card_state($key, $sites)),
	];
}

/**
 * Intropage update function for every MikroTik panel. The Site scope comes
 * from the panel's 'site' variable, normalized like the Fleet Dashboard's
 * (all Sites when absent or when only deleted Sites remain), and the row limit
 * from the panel's height. A user without the MikroTik Viewer realm gets a
 * short permission notice instead.
 *
 * @param array $panel   The Intropage panel (panel_id, id, vars, ...).
 * @param int   $user_id The user the panel is rendered for.
 *
 * @return void
 */
function mikrotik_intropage_update(array $panel, int $user_id): void {
	if (!mikrotik_intropage_realm_allowed($user_id)) {
		$result = ['data' => mikrotik_intropage_notice(__('You do not have permission to view the MikroTik Fleet Dashboard.', 'mikrotik')), 'alarm' => 'grey'];
	} else {
		// Scope the card to the devices this user may see, then restore the caller's scope
		mikrotik_permission_user($user_id);

		try {
			$sites  = mikrotik_fleet_known_sites(mikrotik_fleet_site_list($panel['vars']['site'] ?? '-1'));
			$result = mikrotik_intropage_render(mikrotik_intropage_card_key((string) ($panel['panel_id'] ?? '')), $sites, mikrotik_intropage_lines($panel, $user_id));
		} finally {
			mikrotik_permission_user(0);
		}
	}

	$panel['data']  = $result['data'];
	$panel['alarm'] = $result['alarm'];

	save_panel_result($panel, $user_id);
}
