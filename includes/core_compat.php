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

require_once __DIR__ . '/Mikrotik/MikrotikToolkit.php';

/**
 * Capability negotiation with Cacti core (falls back cleanly on 1.2.x).
 */
function mikrotik_core_supports(string $capability): bool {
	return Cacti\Plugin\Mikrotik\MikrotikToolkit::coreSupports($capability);
}

/**
 * Safe database reconnect wrapper avoiding pass-by-reference literal issues.
 */
function mikrotik_db_reconnect(bool $log = true): bool {
	return Cacti\Plugin\Mikrotik\MikrotikToolkit::dbReconnect($log);
}

/**
 * Strict sql_save() result check (false/null vs valid id).
 */
function mikrotik_sql_save_ok(mixed $result): bool {
	return Cacti\Plugin\Mikrotik\MikrotikToolkit::sqlSaveOk($result);
}

/**
 * Renders a theme-consistent, escaped MikroTik status pill.
 */
function mikrotik_status_pill(string $label, string $state = 'unknown', string $title = ''): string {
	return Cacti\Plugin\Mikrotik\MikrotikToolkit::statusPill($label, $state, $title);
}
