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
 * Shared building blocks for the MikroTik Fleet and Device Dashboards: the
 * Card API asset loading, value formatters, the card chrome, the .cc* chart
 * primitives (tiles, bullets, gauges, stacked bars, pills, meters), layout and
 * refresh persistence and the health-sensor discovery both dashboards use. The
 * dashboards mirror the apcupsd plugin's Fleet and UPS Dashboards.
 */

/**
 * The user whose device permissions scope the MikroTik data: the web session's
 * user, or the user an Intropage panel is being rendered for (set by
 * mikrotik_intropage_update(), which runs in Intropage's poller without a
 * session).
 *
 * @param int|null $user_id Render for this user from now on; 0 clears it.
 *
 * @return int The user id, or 0 when there is none.
 */
function mikrotik_permission_user(?int $user_id = null): int {
	static $render_user = 0;

	if ($user_id !== null) {
		$render_user = max(0, $user_id);
	}

	if ($render_user > 0) {
		return $render_user;
	}

	$session_key = defined('SESS_USER_ID') ? SESS_USER_ID : 'sess_user_id';

	return empty($_SESSION[$session_key]) ? 0 : (int) $_SESSION[$session_key];
}

/**
 * The ids of the MikroTik devices the current user (see
 * mikrotik_permission_user()) may see under Cacti's device and graph
 * permissions, as returned by get_allowed_devices(). Memoized per user.
 *
 * Returns null when there is no user, for example when a poller collects
 * data, so those callers keep seeing every device.
 *
 * @param bool $reset Forget the memoized ids.
 *
 * @return array<int, int>|null
 */
function mikrotik_allowed_host_ids(bool $reset = false): ?array {
	static $cache = [];

	if ($reset) {
		$cache = [];
	}

	$user_id = mikrotik_permission_user();

	if ($user_id <= 0) {
		return null;
	}

	if (!isset($cache[$user_id])) {
		$ids        = [];
		$total_rows = -1;

		$hosts = get_allowed_devices('h.id IN (SELECT host_id FROM plugin_mikrotik_system)', 'description', '', $total_rows, $user_id);

		foreach ((is_array($hosts) ? $hosts : []) as $host) {
			$ids[(int) $host['id']] = (int) $host['id'];
		}

		$cache[$user_id] = $ids;
	}

	return $cache[$user_id];
}

/**
 * An SQL predicate limiting a host id column to the devices the logged in
 * user may see (see mikrotik_allowed_host_ids()). The ids are integers.
 *
 * @param string $column The host id column, e.g. 'h.id'.
 *
 * @return string
 */
function mikrotik_allowed_host_clause(string $column = 'h.id'): string {
	$ids = mikrotik_allowed_host_ids();

	if ($ids === null) {
		return '1=1';
	}

	return cacti_sizeof($ids) ? $column . ' IN (' . implode(',', $ids) . ')' : '1=0';
}

/**
 * Appends mikrotik_allowed_host_clause() to a list view's WHERE clause, which
 * is either empty or starts with 'WHERE'.
 *
 * @param string $sql_where The WHERE clause built so far.
 * @param string $column    The host id column.
 *
 * @return string
 */
function mikrotik_permission_where(string $sql_where, string $column = 'h.id'): string {
	return $sql_where . (strlen($sql_where) ? ' AND ' : 'WHERE ') . mikrotik_allowed_host_clause($column);
}

/**
 * Whether the logged in user may see a device.
 *
 * @param int $host_id The host id.
 *
 * @return bool
 */
function mikrotik_host_allowed(int $host_id): bool {
	$ids = mikrotik_allowed_host_ids();

	return $ids === null || isset($ids[$host_id]);
}

/**
 * Emit the dashboard stylesheets: the shared Card API chrome and chart widgets
 * (only when the running Cacti core does not ship them), the plugin's base
 * rules and the active theme's override file when one is shipped.
 *
 * @return void
 */
function mikrotik_dash_print_css(): void {
	global $config;

	// @codeCoverageIgnoreStart -- the bundled copies load only on cores lacking them.
	if (!file_exists($config['base_path'] . '/include/css/cards.css')) {
		print get_md5_include_css('plugins/mikrotik/css/cards.css');
	}

	if (!file_exists($config['base_path'] . '/include/css/card-widgets.css')) {
		print get_md5_include_css('plugins/mikrotik/css/card-widgets.css');
	}
	// @codeCoverageIgnoreEnd

	print get_md5_include_css('plugins/mikrotik/css/mikrotik.css');

	$theme   = get_selected_theme();
	$shipped = ['classic', 'dark', 'deepness', 'emerald', 'midwinter', 'modern', 'paper-plane', 'paw', 'sunrise'];

	if (in_array($theme, $shipped, true) && file_exists($config['base_path'] . '/plugins/mikrotik/css/' . $theme . '.css')) {
		print get_md5_include_css('plugins/mikrotik/css/' . $theme . '.css');
	}
}

/**
 * Emit the Card API controller (only when core does not ship it) and the
 * dashboard adapter. The adapter goes first in document order relative to the
 * refresh script so its functions exist when Cacti loads the page via ajax.
 *
 * @return void
 */
function mikrotik_dash_print_scripts(): void {
	global $config;

	// @codeCoverageIgnoreStart -- bundled copy loads only on cores lacking it.
	if (!file_exists($config['base_path'] . '/include/js/cards.js')) {
		print '<script type="text/javascript" ' . plugin_mikrotik_csp_nonce() . ' src="' . $config['url_path'] . 'plugins/mikrotik/js/cards.js?v=' . filemtime($config['base_path'] . '/plugins/mikrotik/js/cards.js') . '"></script>';
	}
	// @codeCoverageIgnoreEnd

	print '<script type="text/javascript" ' . plugin_mikrotik_csp_nonce() . ' src="' . $config['url_path'] . 'plugins/mikrotik/js/mikrotik_dashboard.js?v=' . filemtime($config['base_path'] . '/plugins/mikrotik/js/mikrotik_dashboard.js') . '"></script>';
}

/**
 * Restore Cacti's session graph timespan so the graph cards share one window.
 *
 * @return void
 */
function mikrotik_dash_init_timespan(): void {
	static $done = false;

	if ($done) {
		return;
	}

	$done = true;

	global $config;

	include($config['base_path'] . '/lib/timespan_settings.php');
}

/**
 * Whether a collector is enabled: its frequency setting is not 'Disabled' (-1).
 *
 * @param string $option The collector's frequency setting name.
 *
 * @return bool
 */
function mikrotik_dash_collector_enabled(string $option): bool {
	return (string) read_config_option($option) !== '-1';
}

/**
 * Format a number with the user's locale.
 *
 * @param float|int|null $value    The value.
 * @param int            $decimals Decimal places.
 *
 * @return string The formatted number, or 'N/A' for an unknown value.
 */
function mikrotik_dash_num($value, int $decimals = 0): string {
	if ($value === null || !is_numeric($value)) {
		return __('N/A', 'mikrotik');
	}

	return number_format_i18n((float) $value, $decimals);
}

/**
 * Format a value with a unit suffix, or 'N/A' when unknown.
 *
 * @param float|null $value The value.
 * @param string     $unit  The unit suffix (e.g. '%', ' V').
 *
 * @return string
 */
function mikrotik_dash_value(?float $value, string $unit): string {
	if ($value === null || !is_finite($value)) {
		return __('N/A', 'mikrotik');
	}

	$decimals = (abs($value) >= 100 || floor($value) == $value) ? 0 : 1;

	return number_format_i18n($value, $decimals) . $unit;
}

/**
 * Format a byte-per-second rate as a bit rate (1000-based, bps .. Tbps).
 *
 * @param float|null $bytes_per_second The rate in bytes per second.
 *
 * @return string
 */
function mikrotik_dash_bits(?float $bytes_per_second): string {
	if ($bytes_per_second === null || !is_finite($bytes_per_second)) {
		return __('N/A', 'mikrotik');
	}

	$value = max(0.0, $bytes_per_second * 8);
	$units = ['bps', 'Kbps', 'Mbps', 'Gbps', 'Tbps'];
	$i     = 0;

	while ($value >= 1000 && $i < cacti_sizeof($units) - 1) {
		$value /= 1000;
		$i++;
	}

	return number_format_i18n($value, $i === 0 ? 0 : 2) . ' ' . $units[$i];
}

/**
 * Format a byte count (1024-based, B .. PB).
 *
 * @param float|null $bytes The byte count.
 *
 * @return string
 */
function mikrotik_dash_bytes(?float $bytes): string {
	if ($bytes === null || !is_finite($bytes)) {
		return __('N/A', 'mikrotik');
	}

	$value = max(0.0, $bytes);
	$units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
	$i     = 0;

	while ($value >= 1024 && $i < cacti_sizeof($units) - 1) {
		$value /= 1024;
		$i++;
	}

	return number_format_i18n($value, $i === 0 ? 0 : 2) . ' ' . $units[$i];
}

/**
 * Format a duration in seconds as 'Nd Nh Nm' (dropping leading zero parts).
 *
 * @param float|int|null $seconds The duration.
 *
 * @return string
 */
function mikrotik_dash_duration($seconds): string {
	if ($seconds === null || !is_numeric($seconds) || $seconds < 0) {
		return __('N/A', 'mikrotik');
	}

	$seconds = (int) $seconds;
	$days    = intdiv($seconds, 86400);
	$hours   = intdiv($seconds % 86400, 3600);
	$minutes = intdiv($seconds % 3600, 60);

	if ($days > 0) {
		return __('%dd %dh %dm', $days, $hours, $minutes, 'mikrotik');
	}

	if ($hours > 0) {
		return __('%dh %dm', $hours, $minutes, 'mikrotik');
	}

	return __('%dm %ds', $minutes, $seconds % 60, 'mikrotik');
}

/**
 * Severity of a utilisation percentage.
 *
 * @param float|null $pct  The percentage.
 * @param float      $warn The warning threshold.
 * @param float      $crit The critical threshold.
 *
 * @return string 'up', 'recovering', 'down' or '' when unknown.
 */
function mikrotik_dash_pct_severity(?float $pct, float $warn = 70.0, float $crit = 90.0): string {
	if ($pct === null) {
		return '';
	}

	return $pct >= $crit ? 'down' : ($pct >= $warn ? 'recovering' : 'up');
}

/**
 * Severity of a temperature reading in degrees Celsius.
 *
 * @param float|null $celsius The temperature.
 *
 * @return string 'up', 'recovering', 'down' or '' when unknown.
 */
function mikrotik_dash_temp_severity(?float $celsius): string {
	return mikrotik_dash_pct_severity($celsius, 60.0, 75.0);
}

/**
 * Map a severity token to its CSS modifier ('warn' for recovering).
 *
 * @param string $severity 'up', 'recovering', 'down' or ''.
 *
 * @return string 'up', 'warn', 'down' or 'none'.
 */
function mikrotik_dash_sev_class(string $severity): string {
	if ($severity === 'recovering') {
		return 'warn';
	}

	return in_array($severity, ['up', 'down'], true) ? $severity : 'none';
}

/**
 * Describe a Cacti device's availability.
 *
 * @param int|string|null $status   The host.status value.
 * @param string|null     $disabled The host.disabled value ('on' when disabled).
 *
 * @return array{key: string, label: string, severity: string}
 */
function mikrotik_dash_device_status($status, ?string $disabled): array {
	if ($disabled === 'on') {
		return ['key' => 'dis', 'label' => __('Disabled', 'mikrotik'), 'severity' => ''];
	}

	switch ((int) $status) {
		case 3:
			return ['key' => 'up', 'label' => __('Up', 'mikrotik'), 'severity' => 'up'];
		case 2:
			return ['key' => 'rec', 'label' => __('Recovering', 'mikrotik'), 'severity' => 'recovering'];
		case 1:
			return ['key' => 'down', 'label' => __('Down', 'mikrotik'), 'severity' => 'down'];
		default:
			return ['key' => 'unk', 'label' => __('Unknown', 'mikrotik'), 'severity' => ''];
	}
}

/**
 * Render a coloured status pill.
 *
 * @param string $label    The pill text.
 * @param string $severity 'up', 'recovering', 'down' or '' (neutral).
 *
 * @return string
 */
function mikrotik_dash_pill(string $label, string $severity): string {
	$sev = mikrotik_dash_sev_class($severity);

	// The plugin's own modifier carries the per-theme pill colours (css/<theme>.css).
	return '<span class="ccPill ccPill--' . $sev . ' mikrotikDashPill mikrotikDashPill--' . ($sev === 'none' ? 'unknown' : $sev) . '">' . html_escape($label) . '</span>';
}

/**
 * Render an empty-state message.
 *
 * @param string $message The (untranslated-safe) message.
 *
 * @return string
 */
function mikrotik_dash_empty(string $message): string {
	return '<p class="ccEmpty">' . html_escape($message) . '</p>';
}

/**
 * Wrap a card body in the shared panel/card chrome (drag handle, title and the
 * expand/collapse/maximize/refresh/remove toolbar).
 *
 * @param string $key        The card identifier (data-card).
 * @param string $title      The card title.
 * @param int    $span       The column span (out of 8).
 * @param bool   $expandable Whether the card clips with a "show more" control.
 * @param bool   $expanded   Whether it opens expanded.
 * @param string $state      Header severity accent ('up'/'recovering'/'down'/'').
 * @param string $body       The card body HTML.
 *
 * @return string The card HTML.
 */
function mikrotik_dash_card_chrome(string $key, string $title, int $span, bool $expandable, bool $expanded, string $state, string $body): string {
	$tool = function (string $name, string $label, string $icon): string {
		return '<button type="button" class="ccTool" data-tool="' . $name . '" aria-label="' . html_escape($label) . '" title="' . html_escape($label) . '"><i class="fas ' . $icon . '" aria-hidden="true"></i></button>';
	};

	$tools = '';

	if ($expandable) {
		$tools .= $tool('expand', __('Show more', 'mikrotik'), 'fa-chevron-down');
		$tools .= $tool('collapse', __('Show less', 'mikrotik'), 'fa-chevron-up');
	}

	$tools .= $tool('maximize', __('Open in a dialog', 'mikrotik'), 'fa-window-maximize');
	$tools .= $tool('refresh', __('Refresh', 'mikrotik'), 'fa-sync-alt');
	$tools .= $tool('remove', __('Remove from page', 'mikrotik'), 'fa-times');

	$classes = 'ccCard ccW' . max(1, min(8, $span));

	if ($expandable) {
		$classes .= ' ccCardExpandable';
	}

	if ($expanded) {
		$classes .= ' ccCardExpanded';
	}

	$severity = mikrotik_dash_sev_class($state);

	return '<section class="' . $classes . '" data-card="' . html_escape($key) . '" data-severity="' . $severity . '"'
		. ($expandable ? ' data-expandable="1"' : '')
		. ' data-expanded="' . ($expanded ? '1' : '0') . '">'
		. '<header class="ccCardHeader">'
		. '<button type="button" class="ccDrag" aria-label="' . __esc('Drag to reorder card', 'mikrotik') . '"><i class="fas fa-bars" aria-hidden="true"></i></button>'
		. '<h2 class="ccTitle">' . html_escape($title) . '</h2>'
		. '<span class="ccTools">' . $tools . '</span>'
		. '</header>'
		. '<div class="ccCardBody">' . $body . '</div>'
		. '</section>';
}

/**
 * Render a single stat tile. Given a URL, the tile is a link that opens the
 * list of the rows behind its number.
 *
 * @param string $value    The already-formatted value.
 * @param string $label    The tile label.
 * @param string $modifier An optional severity modifier ('up'/'rec'/'down').
 * @param string $href     An optional URL the tile opens.
 * @param string $title    An optional tooltip for the link.
 *
 * @return string
 */
function mikrotik_dash_tile(string $value, string $label, string $modifier = '', string $href = '', string $title = ''): string {
	$class = 'mikrotikFleetTile' . ($modifier !== '' ? ' mikrotikFleetTile--' . $modifier : '');
	$body  = '<span class="mikrotikFleetTileValue">' . html_escape($value) . '</span>'
		. '<span class="mikrotikFleetTileLabel">' . html_escape($label) . '</span>';

	if ($href === '') {
		return '<div class="' . $class . '">' . $body . '</div>';
	}

	return '<a class="' . $class . ' mikrotikDashTileLink" href="' . html_escape($href) . '"'
		. ($title !== '' ? ' title="' . html_escape($title) . '"' : '') . '>' . $body . '</a>';
}

/**
 * The URL of a MikroTik list tab with every one of its filters set, so that a
 * filter remembered from an earlier visit cannot hide rows: the given filters,
 * the tab's defaults for the rest (every device, no search) and the first page.
 *
 * @param string               $action  The tab: 'devices', 'interfaces', 'queues',
 *                                      'trees', 'wireless_aps', 'wireless_regs',
 *                                      'users' or 'dhcp'.
 * @param array<string, mixed> $filters The filters that select the rows.
 *
 * @return string
 */
function mikrotik_dash_list_url(string $action, array $filters = []): string {
	global $config;

	$traffic = ['device' => -1, 'active' => 'false', 'sincereset' => 'false', 'present' => 'true'];

	$defaults = [
		'devices'       => ['status' => -1],
		'interfaces'    => $traffic,
		'queues'        => $traffic,
		'trees'         => ['device' => -1, 'active' => 'false', 'present' => 'true'],
		'wireless_aps'  => ['device' => -1, 'present' => 'true'],
		'wireless_regs' => $traffic,
		'users'         => ['device' => -1, 'type' => -1, 'active' => 'true'],
		'dhcp'          => ['device' => -1, 'state' => -1],
	];

	$query = ['action' => $action] + $filters + ($defaults[$action] ?? []) + ['filter' => '', 'page' => 1];

	return $config['url_path'] . 'plugins/mikrotik/mikrotik.php?' . http_build_query($query, '', '&');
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
 * Render a group of stat tiles.
 *
 * @param string[] $tiles Tile HTML fragments from mikrotik_dash_tile().
 *
 * @return string
 */
function mikrotik_dash_tiles(array $tiles): string {
	return '<div class="mikrotikFleetTiles">' . implode('', $tiles) . '</div>';
}

/**
 * Render a min/avg/max bullet chart on a 0..scale track with the current value
 * (or the average when there is no single current value) as the marker.
 *
 * @param string     $label    The reading label.
 * @param float|null $current  The current value, or null.
 * @param float|null $min      The minimum, or null.
 * @param float|null $avg      The average, or null.
 * @param float|null $max      The maximum, or null.
 * @param float      $scale    The full-scale value.
 * @param string     $unit     The unit suffix.
 * @param string     $severity The band tint.
 *
 * @return string
 */
function mikrotik_dash_bullet(string $label, ?float $current, ?float $min, ?float $avg, ?float $max, float $scale, string $unit, string $severity): string {
	$marker = $current !== null ? $current : $avg;
	$parts  = [];

	if ($current !== null) {
		$parts[] = __('now %s', mikrotik_dash_value($current, $unit), 'mikrotik');
	}

	if ($min !== null) {
		$parts[] = __('min %s', mikrotik_dash_value($min, $unit), 'mikrotik');
	}

	if ($avg !== null) {
		$parts[] = __('avg %s', mikrotik_dash_value($avg, $unit), 'mikrotik');
	}

	if ($max !== null) {
		$parts[] = __('max %s', mikrotik_dash_value($max, $unit), 'mikrotik');
	}

	$head = '<div class="ccBulletHead">'
		. '<span class="ccBulletLabel">' . html_escape($label) . '</span>'
		. '<span class="ccBulletAvg">' . html_escape(implode(' · ', $parts)) . '</span>'
		. '</div>';

	if ($marker === null || $scale <= 0) {
		return '<div class="ccBullet">' . $head . '<div class="ccBulletTrack"></div></div>';
	}

	$clamp = function (float $value) use ($scale): float {
		return max(0.0, min($scale, $value));
	};

	$lo    = $clamp($min !== null ? $min : $marker);
	$hi    = $clamp($max !== null ? $max : $marker);
	$left  = $lo / $scale * 100;
	$width = max(0.75, ($hi - $lo) / $scale * 100);
	$mark  = $clamp($marker) / $scale * 100;

	$avg_marker = '';

	if ($avg !== null && $current !== null) {
		$avg_marker = '<div class="ccBulletAvgMarker" style="left:' . number_format($clamp($avg) / $scale * 100, 2, '.', '') . '%" title="' . __esc('Average', 'mikrotik') . '"></div>';
	}

	return '<div class="ccBullet">' . $head
		. '<div class="ccBulletTrack">'
		. '<div class="ccBulletRange ccBulletRange--' . mikrotik_dash_sev_class($severity) . '" style="left:' . number_format($left, 2, '.', '') . '%;width:' . number_format($width, 2, '.', '') . '%"></div>'
		. $avg_marker
		. '<div class="ccBulletMarker" style="left:' . number_format($mark, 2, '.', '') . '%"></div>'
		. '</div>'
		. '<div class="ccBulletScale"><span>' . html_escape(mikrotik_dash_value(0.0, $unit)) . '</span><span>' . html_escape(mikrotik_dash_value($scale, $unit)) . '</span></div>'
		. '</div>';
}

/**
 * Render a half-donut gauge with optional min/max ticks.
 *
 * @param float|null $current      The value swept on the dial.
 * @param float|null $min          A faint min tick, or null.
 * @param float|null $max          A faint max tick, or null.
 * @param float      $scale        The full-sweep value.
 * @param string     $severity     The sweep tint.
 * @param string     $center_label The large centre text.
 * @param string     $sub_label    An optional caption.
 *
 * @return string
 */
function mikrotik_dash_gauge(?float $current, ?float $min, ?float $max, float $scale, string $severity, string $center_label, string $sub_label = ''): string {
	$frac = ($current !== null && $scale > 0) ? max(0.0, min(1.0, $current / $scale)) : 0.0;

	$tick = function (?float $value) use ($scale): string {
		if ($value === null || $scale <= 0) {
			return '';
		}

		$angle = M_PI * (1 - max(0.0, min(1.0, $value / $scale)));

		return '<line class="ccGaugeTick" x1="' . number_format(60 + 44 * cos($angle), 2, '.', '') . '" y1="' . number_format(60 - 44 * sin($angle), 2, '.', '')
			. '" x2="' . number_format(60 + 56 * cos($angle), 2, '.', '') . '" y2="' . number_format(60 - 56 * sin($angle), 2, '.', '') . '" />';
	};

	return '<div class="ccGauge">'
		. '<svg class="ccGaugeSvg" viewBox="0 0 120 68" role="img" aria-label="' . html_escape($center_label) . '">'
		. '<path class="ccGaugeTrack" d="M10 60 A50 50 0 0 1 110 60" fill="none" pathLength="100" />'
		. '<path class="ccGaugeValue ccGaugeValue--' . mikrotik_dash_sev_class($severity) . '" d="M10 60 A50 50 0 0 1 110 60" fill="none" pathLength="100" stroke-dasharray="' . number_format($frac * 100, 2, '.', '') . ' 100" />'
		. $tick($min) . $tick($max)
		. '</svg>'
		. '<div class="ccGaugeText">'
		. '<span class="ccGaugeValueText">' . html_escape($center_label) . '</span>'
		. ($sub_label !== '' ? '<span class="ccGaugeSub">' . html_escape($sub_label) . '</span>' : '')
		. '</div></div>';
}

/**
 * Render a labelled gauge cell for a gauge grid.
 *
 * @param string $label The cell label.
 * @param string $gauge The gauge HTML.
 *
 * @return string
 */
function mikrotik_dash_gauge_cell(string $label, string $gauge): string {
	return '<div class="mikrotikGaugeCell"><span class="mikrotikGaugeCellLabel">' . html_escape($label) . '</span>' . $gauge . '</div>';
}

/**
 * Render a stacked distribution bar with its legend.
 *
 * @param array<int, array{count: int, class: string, label: string}> $segments The segments.
 *
 * @return string '' when every segment is empty.
 */
function mikrotik_dash_stack(array $segments): string {
	$total = 0;

	foreach ($segments as $segment) {
		$total += (int) $segment['count'];
	}

	if ($total === 0) {
		return '';
	}

	$bar    = '';
	$legend = '';

	foreach ($segments as $segment) {
		$count = (int) $segment['count'];
		$text  = $segment['label'] . ' (' . number_format_i18n($count, 0) . ')';

		if ($count > 0) {
			$bar .= '<div class="mikrotikStackSeg mikrotikStackSeg--' . $segment['class'] . '" style="width:' . number_format($count / $total * 100, 2, '.', '') . '%" title="' . html_escape($text) . '"></div>';
		}

		$legend .= '<span><span class="mikrotikStackChip mikrotikStackSeg--' . $segment['class'] . '"></span>' . html_escape($text) . '</span>';
	}

	return '<div class="mikrotikStackBar">' . $bar . '</div><div class="mikrotikStackLegend">' . $legend . '</div>';
}

/**
 * Render a small inline percentage meter.
 *
 * @param float|null $pct The percentage (0..100).
 *
 * @return string '' when unknown.
 */
function mikrotik_dash_meter(?float $pct): string {
	if ($pct === null || !is_finite($pct)) {
		return '';
	}

	$sev = mikrotik_dash_pct_severity($pct);
	$mod = $sev === 'recovering' ? 'rec' : $sev;

	return '<span class="mikrotikMeter" aria-hidden="true"><span class="mikrotikMeterFill mikrotikMeterFill--' . $mod . '" style="width:' . number_format(max(0.0, min(100.0, $pct)), 2, '.', '') . '%"></span></span>';
}

/**
 * Render a sortable table header cell (sorted client-side by the adapter).
 *
 * @param string $label   The header text.
 * @param bool   $numeric Sort numerically by data-sort-value.
 * @param string $align   '', 'right' or 'center'.
 *
 * @return string
 */
function mikrotik_dash_th(string $label, bool $numeric = false, string $align = ''): string {
	$classes = 'mikrotikDashSortable';

	if ($align === 'right') {
		$classes .= ' mikrotikDashNum';
	} elseif ($align === 'center') {
		$classes .= ' mikrotikDashCenter';
	}

	return '<th class="' . $classes . '"' . ($numeric ? ' data-sort="num"' : '') . '>' . html_escape($label) . '</th>';
}

/**
 * Render a numeric table cell carrying its raw sort value.
 *
 * @param string $display The formatted (unescaped) text.
 * @param mixed  $raw     The numeric sort value.
 * @param string $extra   Extra trusted HTML appended after the text.
 *
 * @return string
 */
function mikrotik_dash_num_td(string $display, $raw, string $extra = ''): string {
	$sort = ($raw !== null && is_numeric($raw)) ? (string) (float) $raw : '';

	return '<td class="mikrotikDashNum" data-sort-value="' . $sort . '">' . html_escape($display) . $extra . '</td>';
}

/**
 * Render a key/value table, hiding rows with no value.
 *
 * @param array<int, array{0: string, 1: mixed, 2?: bool}> $rows Label, value and
 *                                                               whether the value is trusted HTML.
 *
 * @return string
 */
function mikrotik_dash_kv(array $rows): string {
	$html = '';

	foreach ($rows as $row) {
		$value = $row[1];
		$raw   = !empty($row[2]);

		if ($value === null || trim((string) $value) === '') {
			continue;
		}

		$html .= '<tr><th>' . html_escape($row[0]) . '</th><td>' . ($raw ? (string) $value : html_escape((string) $value)) . '</td></tr>';
	}

	return '<table class="mikrotikDashTable mikrotikDashKv"><tbody>' . $html . '</tbody></table>';
}

/**
 * The drilldown glyph that opens a device's Device Dashboard.
 *
 * @param int $host_id The device.
 *
 * @return string
 */
function mikrotik_dash_glyph(int $host_id): string {
	return '<a class="mikrotikDashGlyph" href="' . html_escape(mikrotik_dash_device_url($host_id)) . '" title="' . __esc('Open Device Dashboard', 'mikrotik') . '"><i class="fas fa-tachometer-alt" aria-hidden="true"></i></a>';
}

/**
 * The Device Dashboard URL for a device.
 *
 * @param int $host_id The device.
 *
 * @return string
 */
function mikrotik_dash_device_url(int $host_id): string {
	global $config;

	return $config['url_path'] . 'plugins/mikrotik/mikrotik.php?action=dashboard&device=' . $host_id;
}

/**
 * Whether the current request is a CSRF-validated POST.
 *
 * @return bool
 */
function mikrotik_dash_valid_post(): bool {
	return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && function_exists('csrf_check') && csrf_check(false);
}

/**
 * Encode a JSON response document.
 *
 * @param array $data The document.
 *
 * @return string
 */
function mikrotik_dash_json(array $data): string {
	return (string) json_encode($data);
}

/**
 * Validate a saved layout against the cards currently available. With no
 * usable saved layout every available card is shown in its default order.
 * Cards that were not available when the layout was saved (another device's
 * graphs, a newly enabled collector) are appended unless the user removed them.
 *
 * @param mixed    $saved     The decoded saved layout (order, expanded, removed).
 * @param string[] $available The available card keys in default order.
 *
 * @return array{order: string[], expanded: array<string, bool>}
 */
function mikrotik_dash_layout_normalize($saved, array $available): array {
	if (!is_array($saved) || !isset($saved['order']) || !is_array($saved['order'])) {
		return ['order' => $available, 'expanded' => []];
	}

	$order = [];

	foreach ($saved['order'] as $key) {
		if (is_string($key) && in_array($key, $available, true) && !in_array($key, $order, true)) {
			$order[] = $key;
		}
	}

	if (isset($saved['removed']) && is_array($saved['removed'])) {
		foreach ($available as $key) {
			if (!in_array($key, $order, true) && !in_array($key, $saved['removed'], true) && !in_array($key, $saved['order'], true)) {
				$order[] = $key;
			}
		}
	}

	$expanded = [];

	if (isset($saved['expanded']) && is_array($saved['expanded'])) {
		foreach ($saved['expanded'] as $key => $on) {
			if ($on && in_array((string) $key, $order, true)) {
				$expanded[(string) $key] = true;
			}
		}
	}

	return ['order' => $order, 'expanded' => $expanded];
}

/**
 * Read the posted layout (card order and expanded state), validated against
 * the available cards. Every available card missing from the posted order is
 * recorded as removed.
 *
 * @param string[] $available The available card keys.
 *
 * @return array{order: string[], expanded: array<string, bool>, removed: string[]}
 */
function mikrotik_dash_layout_posted(array $available): array {
	$posted = json_decode(isset_request_var('layout') ? (string) get_nfilter_request_var('layout') : '', true);

	if (!is_array($posted) || !isset($posted['order']) || !is_array($posted['order'])) {
		$layout = ['order' => [], 'expanded' => []];
	} else {
		$layout = mikrotik_dash_layout_normalize(['order' => $posted['order'], 'expanded' => $posted['expanded'] ?? []], $available);
	}

	$layout['removed'] = array_values(array_diff($available, $layout['order']));

	return $layout;
}

/**
 * Persist a posted layout under a settings_user name. One layout serves every
 * scope (device or Site) while the available cards differ per scope, so the
 * stored order and removals of cards outside the current scope are carried
 * over rather than forgotten.
 *
 * @param string   $setting   The settings_user name.
 * @param string[] $available The available card keys.
 *
 * @return string A JSON status document.
 */
function mikrotik_dash_layout_store(string $setting, array $available): string {
	$merged = mikrotik_dash_layout_merge(mikrotik_dash_layout_posted($available), json_decode((string) read_user_setting($setting, '', true), true), $available);
	$value  = (string) json_encode($merged);

	// settings_user values are capped, so when the other scopes' cards no longer
	// fit, forget only their positions and expanded state; their removals are
	// always kept so a removed card never reappears.
	if (strlen($value) > 2000) {
		$merged['order']    = array_values(array_intersect($merged['order'], $available));
		$merged['expanded'] = array_intersect_key($merged['expanded'], array_flip($available));
		$value              = (string) json_encode($merged);
	}

	if (strlen($value) > 2000) {
		return mikrotik_dash_json(['error' => __('This dashboard has too many cards to save its layout.', 'mikrotik')]);
	}

	set_user_setting($setting, $value);

	return mikrotik_dash_json(['ok' => true]);
}

/**
 * Merge a layout posted for one scope into the saved layout shared by every
 * scope. The current scope's cards take, in their new order, the positions
 * its cards held in the saved order, so cards of other scopes keep both their
 * positions and their expanded state; extra current-scope cards are appended.
 *
 * @param array{order: string[], expanded: array<string, bool>, removed: string[]} $layout    The posted layout.
 * @param mixed                                                                    $previous  The decoded saved layout.
 * @param string[]                                                                 $available The current scope's card keys.
 *
 * @return array{order: string[], expanded: array<string, bool>, removed: string[]}
 */
function mikrotik_dash_layout_merge(array $layout, $previous, array $available): array {
	if (!is_array($previous)) {
		return $layout;
	}

	$list = function (string $name) use ($previous): array {
		return array_values(array_filter(isset($previous[$name]) && is_array($previous[$name]) ? $previous[$name] : [], 'is_string'));
	};

	$order = [];
	$next  = 0;

	foreach (array_unique($list('order')) as $key) {
		if (!in_array($key, $available, true)) {
			$order[] = $key;
		} elseif ($next < cacti_sizeof($layout['order'])) {
			$order[] = $layout['order'][$next++];
		}
	}

	$order = array_merge($order, array_slice($layout['order'], $next));

	$expanded = $layout['expanded'];

	foreach ((isset($previous['expanded']) && is_array($previous['expanded']) ? $previous['expanded'] : []) as $key => $on) {
		if ($on && !in_array((string) $key, $available, true) && in_array((string) $key, $order, true)) {
			$expanded[(string) $key] = true;
		}
	}

	$removed = $layout['removed'];

	foreach ($list('removed') as $key) {
		if (!in_array($key, $available, true) && !in_array($key, $removed, true)) {
			$removed[] = $key;
		}
	}

	return ['order' => $order, 'expanded' => $expanded, 'removed' => $removed];
}

/**
 * Persist the posted auto-refresh interval for the current user. Accepts only
 * a CSRF-validated POST carrying an interval the picker offers (0 = off).
 *
 * @param string $setting The settings_user name to store the interval under.
 *
 * @return string A JSON status document.
 */
function mikrotik_dash_refresh_save(string $setting): string {
	global $page_refresh_interval;

	if (!mikrotik_dash_valid_post()) {
		return mikrotik_dash_json(['error' => __('Invalid request. Please try again.', 'mikrotik')]);
	}

	$posted    = isset_request_var('refresh') ? (string) get_nfilter_request_var('refresh') : '';
	$intervals = (is_array($page_refresh_interval) && cacti_sizeof($page_refresh_interval)) ? $page_refresh_interval : [30 => '', 60 => '', 300 => ''];
	$allowed   = array_map('intval', array_keys($intervals));
	$allowed[] = 0;

	if (!preg_match('/^[0-9]+$/', $posted) || !in_array((int) $posted, $allowed, true)) {
		return mikrotik_dash_json(['error' => __('Invalid refresh interval.', 'mikrotik')]);
	}

	set_user_setting($setting, (int) $posted);

	return mikrotik_dash_json(['ok' => true]);
}

/**
 * Return the page timer Cacti's footer arms when no page refresh is set.
 *
 * @return array{seconds: int, page: string, logout: bool}
 */
function mikrotik_dash_core_timer(): array {
	global $config;

	// Mirrors include/global_session.php: remembered sessions, the guest user
	// and Basic authentication never time out, a console user's own auto
	// logout time applies, and otherwise the session lifetime.
	// mikrotikDashGuardPageTimer() restores it once the dashboard has left the
	// screen, so the dashboard's refresh cannot outlive it.

	$never  = ['seconds' => 99999999, 'page' => '', 'logout' => false];
	$logout = $config['url_path'] . 'logout.php?action=timeout';

	if (read_config_option('auth_cache_enabled') == 'on' && !empty($_SESSION['cacti_remembers'])) {
		$timer = $never;
	} elseif (read_user_setting('user_auto_logout_time') > 0 && is_realm_allowed(8)) {
		$timer = ['seconds' => (int) read_user_setting('user_auto_logout_time'), 'page' => $logout, 'logout' => true];
	} else {
		$timer = ['seconds' => (int) ini_get('session.gc_maxlifetime'), 'page' => $logout, 'logout' => true];
	}

	$guest = isset($_SESSION['sess_user_id']) && $_SESSION['sess_user_id'] == read_config_option('guest_user');

	if ($guest || read_config_option('auth_method') == 2) {
		$timer = $never;
	}

	return $timer;
}

/**
 * Arm Cacti's page refresh for a dashboard (refreshed in place by the adapter).
 *
 * @param int    $seconds The interval; 0 or less leaves Cacti's default timer.
 * @param string $page    The URL Cacti re-fetches on each tick.
 *
 * @return void
 */
function mikrotik_dash_print_refresh(int $seconds, string $page): void {
	if ($seconds <= 0 || !function_exists('set_page_refresh')) {
		return;
	}

	// Cacti's footer turns this into the page timer globals, which outlive ajax
	// navigation; mikrotikDashGuardPageTimer() (js/mikrotik_dashboard.js) resets
	// them once the dashboard has left the screen.
	set_page_refresh([
		'seconds' => $seconds,
		'page'    => $page,
		'logout'  => 'false'
	]);
}

/**
 * Whether Cacti core ships select2, whose applySkin() renders a
 * select2-multi-count multiple select as an "N Selected" control; older
 * releases use jQuery UI MultiSelect instead.
 *
 * @return bool
 */
function mikrotik_dash_select2_multi(): bool {
	global $config;

	return file_exists($config['base_path'] . '/include/js/select2.js');
}

/**
 * Print the toolbar above a dashboard grid: scope pickers, the optional
 * timespan selector, the add-card catalogue and the refresh controls.
 *
 * @param array    $pickers  Each: id, label, url (value is appended), options
 *                           (value => label) and selected; a multiple picker
 *                           (the Site filter) also sets multiple, takes a
 *                           list of selected values and names its "all"
 *                           option (value -1) with all.
 * @param bool     $timespan Whether to offer Cacti's graph timespans.
 * @param string[] $absent   Card keys not currently on the page.
 * @param array    $meta     The card registry (key => title, ...).
 * @param int      $refresh  The current auto-refresh interval.
 *
 * @return void
 */
function mikrotik_dash_toolbar(array $pickers, bool $timespan, array $absent, array $meta, int $refresh): void {
	global $page_refresh_interval, $graph_timespans;

	if (empty($page_refresh_interval) || !is_array($page_refresh_interval)) {
		$page_refresh_interval = [30 => __('30 Seconds', 'mikrotik'), 60 => __('1 Minute', 'mikrotik'), 300 => __('5 Minutes', 'mikrotik')];
	}

	print '<div class="ccToolbar">';

	foreach ($pickers as $picker) {
		$multiple = !empty($picker['multiple']);
		$selected = array_map('strval', is_array($picker['selected']) ? $picker['selected'] : [$picker['selected']]);

		print '<label class="ccToolbarLabel" for="' . html_escape($picker['id']) . '">' . html_escape($picker['label']) . '</label>';

		if ($multiple) {
			// Cacti core's applySkin() turns select2-multi-count into its select2 "N Selected" control.
			print '<select id="' . html_escape($picker['id']) . '" class="mikrotikSiteFilter ' . (mikrotik_dash_select2_multi() ? 'select2-multi-count' : 'multiselect') . '" multiple'
				. ' data-url="' . html_escape($picker['url']) . '"'
				. ' data-select-all-value="-1"'
				. ' data-select-all-text="' . html_escape($picker['all'] ?? '') . '"'
				. ' data-select-count-text="' . __esc('Selected', 'mikrotik') . '"'
				. ' data-selected-text="' . __esc('# Selected', 'mikrotik') . '">';
		} else {
			print '<select id="' . html_escape($picker['id']) . '" class="mikrotikDashPicker" data-url="' . html_escape($picker['url']) . '">';
		}

		foreach ($picker['options'] as $value => $label) {
			print '<option value="' . html_escape((string) $value) . '"' . (in_array((string) $value, $selected, true) ? ' selected' : '') . '>' . html_escape($label) . '</option>';
		}

		print '</select>';
	}

	if ($timespan) {
		$current_span = isset($_SESSION['sess_current_timespan']) ? (int) $_SESSION['sess_current_timespan'] : 0;

		print '<label class="ccToolbarLabel" for="mikrotik_dashboard_timespan">' . __esc('Timespan', 'mikrotik') . '</label>';
		print '<select id="mikrotik_dashboard_timespan" class="mikrotikDashTimespan">';

		foreach ((is_array($graph_timespans) ? $graph_timespans : []) as $key => $text) {
			print '<option value="' . (int) $key . '"' . ($current_span === (int) $key ? ' selected' : '') . '>' . html_escape($text) . '</option>';
		}

		print '</select>';
	}

	print '<label class="ccToolbarLabel" for="mikrotik_dashboard_add">' . __esc('Add card', 'mikrotik') . '</label>';
	print '<select id="mikrotik_dashboard_add" class="ccAdd"><option value="">' . __esc('Add a card…', 'mikrotik') . '</option>';

	foreach ($absent as $key) {
		print '<option value="' . html_escape($key) . '">' . html_escape($meta[$key]['title']) . '</option>';
	}

	print '</select>';

	print '<div class="ccRefresh">';
	print '<label class="ccToolbarLabel" for="mikrotik_dashboard_refresh">' . __esc('Refresh', 'mikrotik') . '</label>';
	print '<select id="mikrotik_dashboard_refresh" class="ccRefreshInterval">';
	print '<option value="0"' . ($refresh === 0 ? ' selected' : '') . '>' . __esc('No Refresh', 'mikrotik') . '</option>';

	foreach ($page_refresh_interval as $seconds => $text) {
		if ((int) $seconds === 0) {
			continue;
		}

		print '<option value="' . (int) $seconds . '"' . ($refresh === (int) $seconds ? ' selected' : '') . '>' . html_escape($text) . '</option>';
	}

	print '</select>';
	print '<button type="button" id="mikrotik_dashboard_refresh_now" class="ccTool mikrotikDashRefreshNow" aria-label="' . __esc('Refresh', 'mikrotik') . '" title="' . __esc('Refresh', 'mikrotik') . '"><i class="fas fa-sync-alt" aria-hidden="true"></i></button>';
	print '</div>';
	print '<span class="mikrotikDashSaveStatus" role="status" aria-live="polite" hidden></span>';
	print '</div>';
}

/**
 * Print the add-card catalogue and start the adapter.
 *
 * @param array    $meta      The card registry.
 * @param string[] $available The available card keys.
 *
 * @return void
 */
function mikrotik_dash_print_init(array $meta, array $available): void {
	$catalog = [];

	foreach ($available as $key) {
		$catalog[$key] = $meta[$key]['title'];
	}

	print '<div id="mikrotik_dashboard_dialog" class="mikrotikDashDialog" style="display:none"></div>';

	// JSON_HEX_* keeps a card title from breaking out of the inline <script>.
	print '<script type="text/javascript" ' . plugin_mikrotik_csp_nonce() . '>var mikrotikDashCatalog = ' . json_encode($catalog, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '; initMikrotikDashboard();</script>';
}

/**
 * A readable label for a RouterOS health sensor name (e.g. 'cpu-temperature'
 * becomes 'CPU Temperature').
 *
 * @param string $name The sensor name.
 *
 * @return string
 */
function mikrotik_dash_sensor_label(string $name): string {
	$label = ucwords(str_replace(['-', '_'], ' ', strtolower(trim($name))));

	return (string) preg_replace_callback('/\b(Cpu|Psu|Poe|Sfp|Pcie)(?=\d|\b)/', function ($match) {
		return ['Cpu' => 'CPU', 'Psu' => 'PSU', 'Poe' => 'PoE', 'Sfp' => 'SFP', 'Pcie' => 'PCIe'][$match[1]];
	}, $label);
}

/**
 * The dashboard category of a health sensor, from its unit. RouterOS reports
 * temperatures (C), fan speeds (RPM), voltage (V), current (A), power (W) and
 * PSU/state flags (status).
 *
 * @param string $unit The sensor unit.
 *
 * @return string 'temperature', 'fan', 'power', 'state' or '' when unknown.
 */
function mikrotik_dash_sensor_category(string $unit): string {
	switch (strtoupper(trim($unit))) {
		case 'C':
			return 'temperature';
		case 'RPM':
			return 'fan';
		case 'V':
		case 'A':
		case 'W':
			return 'power';
		case 'STATUS':
			return 'state';
		default:
			return '';
	}
}

/**
 * The legacy (RouterOS 6) fixed health columns the dashboards read when a
 * device has no RouterOS 7 gauge-table sensors, with their RouterOS 7 names
 * and units. HlCurrent is left out because its legacy scaling is ambiguous.
 *
 * @return array<string, array{0: string, 1: string}>
 */
function mikrotik_dash_legacy_health_map(): array {
	return [
		'HlCpuTemperature'         => ['cpu-temperature', 'C'],
		'HlProcessorTemperature'   => ['processor-temperature', 'C'],
		'HlBoardTemperature'       => ['board-temperature', 'C'],
		'HlSensorTemperature'      => ['sensor-temperature', 'C'],
		'HlTemperature'            => ['temperature', 'C'],
		'HlVoltage'                => ['voltage', 'V'],
		'HlCoreVoltage'            => ['core-voltage', 'V'],
		'HlThreeDotThreeVoltage'   => ['3.3-voltage', 'V'],
		'HlFiveVoltage'            => ['5-voltage', 'V'],
		'HlTwelveVoltage'          => ['12-voltage', 'V'],
		'HlPower'                  => ['power-consumption', 'W'],
		'HlFanSpeed1'              => ['fan1-speed', 'RPM'],
		'HlFanSpeed2'              => ['fan2-speed', 'RPM'],
		'HlPowerSupplyState'       => ['psu1-state', 'status'],
		'HlBackupPowerSupplyState' => ['psu2-state', 'status'],
	];
}

/**
 * The health sensors reported by the devices matching a host filter. Devices
 * with RouterOS 7 gauge-table sensors use those; the others fall back to the
 * legacy fixed health columns. Only sensors with a numeric reading and a known
 * category are returned, so a dashboard shows only the health it really has.
 *
 * @param string $where  A condition over the host alias 'h' (constant text).
 * @param array  $params The condition's bound values.
 *
 * @return array<int, array{host_id: int, description: string, name: string, label: string, value: float, unit: string, category: string}>
 */
function mikrotik_dash_sensors(string $where, array $params): array {
	$sensors = [];
	$gauged  = [];

	if (db_table_exists('plugin_mikrotik_health_sensors')) {
		$rows = db_fetch_assoc_prepared("SELECT hs.host_id, h.description, hs.name, hs.value, hs.unit
			FROM plugin_mikrotik_health_sensors AS hs
			INNER JOIN plugin_mikrotik_system AS ms
			ON ms.host_id = hs.host_id
			INNER JOIN host AS h
			ON h.id = hs.host_id
			WHERE hs.present = 1
			AND $where
			ORDER BY h.description, hs.name",
			$params);

		foreach ((is_array($rows) ? $rows : []) as $row) {
			$gauged[(int) $row['host_id']] = true;

			$category = mikrotik_dash_sensor_category((string) $row['unit']);

			if ($category === '' || $row['value'] === null || !is_numeric($row['value'])) {
				continue;
			}

			$sensors[] = [
				'host_id'     => (int) $row['host_id'],
				'description' => (string) $row['description'],
				'name'        => (string) $row['name'],
				'label'       => mikrotik_dash_sensor_label((string) $row['name']),
				'value'       => (float) $row['value'],
				'unit'        => (string) $row['unit'],
				'category'    => $category,
			];
		}
	}

	$legacy = db_fetch_assoc_prepared("SELECT sh.*, h.description
		FROM plugin_mikrotik_system_health AS sh
		INNER JOIN plugin_mikrotik_system AS ms
		ON ms.host_id = sh.host_id
		INNER JOIN host AS h
		ON h.id = sh.host_id
		WHERE $where
		ORDER BY h.description",
		$params);

	foreach ((is_array($legacy) ? $legacy : []) as $row) {
		if (isset($gauged[(int) $row['host_id']])) {
			continue;
		}

		foreach (mikrotik_dash_legacy_health_map() as $column => $info) {
			if (!isset($row[$column]) || !is_numeric($row[$column])) {
				continue;
			}

			$sensors[] = [
				'host_id'     => (int) $row['host_id'],
				'description' => (string) $row['description'],
				'name'        => $info[0],
				'label'       => mikrotik_dash_sensor_label($info[0]),
				'value'       => (float) $row[$column],
				'unit'        => $info[1],
				'category'    => mikrotik_dash_sensor_category($info[1]),
			];
		}
	}

	return $sensors;
}

/**
 * Filter sensors to one category.
 *
 * @param array  $sensors  Sensors from mikrotik_dash_sensors().
 * @param string $category The category.
 *
 * @return array
 */
function mikrotik_dash_sensors_in(array $sensors, string $category): array {
	return array_values(array_filter($sensors, function ($sensor) use ($category) {
		return $sensor['category'] === $category;
	}));
}

/**
 * Render a state sensor (PSU state etc.) as a pill: 1 is OK, 0 is failed.
 *
 * @param float $value The state value.
 *
 * @return string
 */
function mikrotik_dash_state_pill(float $value): string {
	if ((int) $value === 1) {
		return mikrotik_dash_pill(__('OK', 'mikrotik'), 'up');
	}

	if ((int) $value === 0) {
		return mikrotik_dash_pill(__('Failed', 'mikrotik'), 'down');
	}

	return mikrotik_dash_pill(__('Unknown', 'mikrotik'), '');
}

/**
 * The plugin's collectors and their schedule settings, for the polling cards.
 *
 * @return array<string, array{label: string, freq: string, lastrun: string}>
 */
function mikrotik_dash_collectors(): array {
	return [
		'autodiscovery' => ['label' => __('Auto Discovery', 'mikrotik'),             'freq' => 'mikrotik_autodiscovery_freq', 'lastrun' => 'mikrotik_autodiscovery_lastrun'],
		'storage'       => ['label' => __('Storage', 'mikrotik'),                    'freq' => 'mikrotik_storage_freq',       'lastrun' => 'mikrotik_storage_lastrun'],
		'processor'     => ['label' => __('Processor', 'mikrotik'),                  'freq' => 'mikrotik_processor_freq',     'lastrun' => 'mikrotik_processor_lastrun'],
		'interfaces'    => ['label' => __('Interfaces', 'mikrotik'),                 'freq' => 'mikrotik_interfaces_freq',    'lastrun' => 'mikrotik_interfaces_lastrun'],
		'queues'        => ['label' => __('Simple Queues / PPPoE', 'mikrotik'),      'freq' => 'mikrotik_queues_freq',        'lastrun' => 'mikrotik_queues_lastrun'],
		'trees'         => ['label' => __('Queue Trees', 'mikrotik'),                'freq' => 'mikrotik_trees_freq',         'lastrun' => 'mikrotik_trees_lastrun'],
		'users'         => ['label' => __('HotSpot Users', 'mikrotik'),              'freq' => 'mikrotik_users_freq',         'lastrun' => 'mikrotik_users_lastrun'],
		'wireless_reg'  => ['label' => __('Wireless Registrations', 'mikrotik'),     'freq' => 'mikrotik_wireless_reg_freq',  'lastrun' => 'mikrotik_wireless_reg_lastrun'],
		'dns_dhcp_list' => ['label' => __('DNS / DHCP / Address Lists', 'mikrotik'), 'freq' => 'mikrotik_dns_dhcp_list_freq', 'lastrun' => ''],
	];
}

/**
 * Parse the 'stats_mikrotik' summary ('Time:1.23 Processes:4 Hosts:...').
 *
 * @param string $stats The stored summary.
 *
 * @return array<string, string>
 */
function mikrotik_dash_parse_stats(string $stats): array {
	$parsed = [];

	foreach (preg_split('/\s+/', trim($stats)) as $pair) {
		if (strpos($pair, ':') !== false) {
			[$name, $value] = explode(':', $pair, 2);
			$parsed[$name]  = $value;
		}
	}

	return $parsed;
}
