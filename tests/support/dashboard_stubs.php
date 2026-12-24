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

// Dashboard formatting and panel delivery are shared by the permission and rendering tests.
if (!function_exists('number_format_i18n')) {
	/**
	 * Format numbers without depending on the worker's locale.
	 *
	 * @param float|int|string $number   Dashboard value.
	 * @param int              $decimals Fractional digits.
	 *
	 * @return string Formatted value.
	 */
	function number_format_i18n($number, $decimals = 0) {
		return number_format((float) $number, (int) $decimals, '.', ',');
	}
}

if (!function_exists('save_panel_result')) {
	/**
	 * Append one render to the panel results cleared by the calling suite.
	 *
	 * @param array<string, mixed> $panel   Rendered panel.
	 * @param int                  $user_id Recipient.
	 *
	 * @return void
	 */
	function save_panel_result(array $panel, int $user_id = 0): void {
		$GLOBALS['__test_panel_results'][] = ['panel' => $panel, 'user_id' => $user_id];
	}
}
