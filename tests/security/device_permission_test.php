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
 * The MikroTik list views and dashboards are limited to the devices Cacti's
 * device permissions allow the logged in user to see. Before this, any user
 * with the MikroTik Viewer realm saw DHCP leases, PPPoE/HotSpot users, DNS
 * caches and address lists of every MikroTik device.
 */

require_once dirname(__DIR__) . '/support/dashboard_stubs.php';
require_once dirname(__DIR__, 2) . '/includes/dashboard_device.php';
require_once dirname(__DIR__, 2) . '/includes/intropage.php';

beforeEach(function () {
	mikrotik_test_reset_db_mocks();

	$GLOBALS['__test_allowed_devices']       = [12 => [['id' => 5], ['id' => 9]]];
	$GLOBALS['__test_allowed_devices_calls'] = [];

	unset($_SESSION['sess_user_id']);
	mikrotik_permission_user(0);
	mikrotik_allowed_host_ids(true);
});

afterEach(function () {
	unset($GLOBALS['__test_panel_results'], $_SESSION['sess_user_id'], $GLOBALS['__test_allowed_devices'], $GLOBALS['__test_user_realms']);
	mikrotik_permission_user(0);
	mikrotik_allowed_host_ids(true);
});

test('a poller or CLI context without a web user is not restricted', function () {
	expect(mikrotik_allowed_host_ids())->toBeNull()
		->and(mikrotik_allowed_host_clause())->toBe('1=1')
		->and(mikrotik_host_allowed(7))->toBeTrue()
		->and(mikrotik_fleet_scope([3]))->toBe(['(h.site_id IN (?))', [3]])
		->and($GLOBALS['__test_allowed_devices_calls'])->toBe([]);
});

test('a web user only sees the MikroTik devices Cacti allows', function () {
	$_SESSION['sess_user_id'] = 12;

	expect(mikrotik_allowed_host_clause())->toBe('h.id IN (5,9)')
		->and(mikrotik_permission_where(''))->toBe('WHERE h.id IN (5,9)')
		->and(mikrotik_permission_where("WHERE hrswr.name!=''"))->toBe("WHERE hrswr.name!='' AND h.id IN (5,9)")
		->and(mikrotik_host_allowed(5))->toBeTrue()
		->and(mikrotik_host_allowed(7))->toBeFalse()
		->and(mikrotik_fleet_scope([]))->toBe(['h.id IN (5,9)', []])
		->and(mikrotik_fleet_scope([3]))->toBe(['(h.site_id IN (?)) AND h.id IN (5,9)', [3]]);

	// one permission lookup per request, limited to MikroTik devices
	expect($GLOBALS['__test_allowed_devices_calls'])->toBe([['h.id IN (SELECT host_id FROM plugin_mikrotik_system)', 12]]);
});

test('a web user without any allowed device matches nothing', function () {
	$_SESSION['sess_user_id']          = 12;
	$GLOBALS['__test_allowed_devices'] = [12 => []];

	expect(mikrotik_allowed_host_clause('h.id'))->toBe('1=0')
		->and(mikrotik_permission_where(''))->toBe('WHERE 1=0');
});

test('the Device Dashboard refuses a device the user may not see', function () {
	$_SESSION['sess_user_id'] = 12;

	mikrotik_test_mock_db('db_fetch_cell_prepared', 'plugin_mikrotik_system', '1');

	expect(mikrotik_dash_device_exists(5))->toBeTrue()
		->and(mikrotik_dash_device_exists(7))->toBeFalse();
});

test('every MikroTik list view applies the permission clause', function () {
	$source = plugin_test_read_source('mikrotik.php');

	expect(substr_count($source, '$sql_where = mikrotik_permission_where($sql_where);'))
		->toBe(substr_count($source, '$sql_order = get_order_string();'));
});

test('a list filter joined with OR is parenthesised so it cannot bypass the permission clause', function () {
	// WHERE allowed AND a OR b would return every row matching b
	preg_match_all('/\$sql_where \.= \([^;]*?\) \. \' ([^\']*)\' \. db_qstr[^;]* OR\b/s', plugin_test_read_source('mikrotik.php'), $filters);

	expect($filters[1])->not->toBeEmpty();

	foreach ($filters[1] as $start) {
		expect($start)->toStartWith('(');
	}
});

test('an Intropage panel is scoped to the user it is rendered for, and the scope is cleared afterwards', function () {
	$GLOBALS['__test_allowed_devices'] = [12 => [['id' => 5]], 13 => [['id' => 9]]];

	$scopes = [];

	mikrotik_test_mock_db('db_fetch_assoc_prepared', function ($sql) use (&$scopes) {
		if (strpos($sql, 'FROM plugin_mikrotik_system AS ms') !== false) {
			$scopes[] = strpos($sql, 'h.id IN (5)') !== false ? 12 : (strpos($sql, 'h.id IN (9)') !== false ? 13 : 0);
		}

		return false;
	}, []);

	// Both users hold the MikroTik Viewer realm (id 3, stored as 103); only their devices differ
	mikrotik_test_mock_db('db_fetch_cell_prepared', 'FROM plugin_realms', '3');

	$GLOBALS['__test_user_realms'] = [12 => [103], 13 => [103]];

	mikrotik_intropage_update(['id' => 1, 'panel_id' => 'mikrotik_fleet_devices'], 12);
	mikrotik_intropage_update(['id' => 2, 'panel_id' => 'mikrotik_fleet_devices'], 13);

	expect($scopes)->toBe([12, 13])
		->and(mikrotik_permission_user())->toBe(0)
		->and(mikrotik_allowed_host_ids())->toBeNull();
});
