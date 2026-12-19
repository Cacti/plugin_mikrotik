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
 |                                                                         |
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/**
 * Capability negotiation with Cacti core (falls back cleanly on 1.2.x).
 */
function mikrotik_core_supports(string $capability): bool {
	if (function_exists('cacti_supports')) {
		return cacti_supports($capability);
	}

	return false;
}

/**
 * Safe database reconnect wrapper avoiding pass-by-reference literal issues.
 */
function mikrotik_db_reconnect(bool $log = true): bool {
	if (function_exists('cacti_db_reconnect')) {
		return cacti_db_reconnect($log);
	}

	if (!function_exists('db_check_reconnect')) {
		return false;
	}

	$conn = false;

	return (bool) db_check_reconnect($conn, $log);
}

/**
 * Strict sql_save() result check (false/null vs valid id).
 */
function mikrotik_sql_save_ok(mixed $result): bool {
	if (function_exists('cacti_sql_save_ok')) {
		return cacti_sql_save_ok($result);
	}

	return $result !== false && $result !== null && is_numeric($result) && (int) $result >= 0;
}

/**
 * Renders a theme-consistent, escaped MikroTik status pill.
 */
function mikrotik_status_pill(string $label, string $state = 'unknown', string $title = ''): string {
	if (function_exists('cacti_status_pill')) {
		return cacti_status_pill($label, $state, $title);
	}

	$allowed = array(
		'up'         => 'deviceUp',
		'down'       => 'deviceDown',
		'recovering' => 'deviceRecovering',
		'disabled'   => 'deviceDisabled',
		'error'      => 'deviceError',
		'unknown'    => 'deviceUnknown',
	);
	$cls      = $allowed[$state] ?? 'deviceUnknown';
	$escLabel = htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
	$escTitle = $title !== '' ? ' title=\'' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '\'' : '';

	return '<span class=\'deviceStatus ' . $cls . '\'' . $escTitle . '>' . $escLabel . '</span>';
}
