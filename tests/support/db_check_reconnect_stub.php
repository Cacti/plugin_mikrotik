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
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Core's db_check_reconnect(), with its signature: the first argument is by reference, so
 * passing a literal raises an Error. Declaring it is permanent for the process, so only the
 * golden record test that checks the wrapper both ways loads this file.
 */
function db_check_reconnect(mixed &$db_conn = false, bool $log = true): bool {
	$GLOBALS['mikrotik_reconnect'][] = [$db_conn, $log];

	return $log;
}
