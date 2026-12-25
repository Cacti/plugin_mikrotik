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

beforeAll(function () {
	require_once __DIR__ . '/../../includes/core_compat.php';
});

it('checks sql_save results cleanly', function () {
	expect(mikrotik_sql_save_ok(12))->toBeTrue()
		->and(mikrotik_sql_save_ok(0))->toBeTrue()
		->and(mikrotik_sql_save_ok(false))->toBeFalse()
		->and(mikrotik_sql_save_ok(null))->toBeFalse();
});

it('renders escaped theme-aware status pills with 1.2.x fallback', function () {
	$pill = mikrotik_status_pill('<script>x</script>', 'up', 'tip "1"');

	expect($pill)->toContain('deviceUp')
		->and($pill)->not->toContain('<script>')
		->and($pill)->toContain('&lt;script&gt;');
});

it('exposes namespaced Cacti\\Plugin\\Mikrotik\\MikrotikToolkit helpers cleanly', function () {
	require_once __DIR__ . '/../../includes/mikrotik_enhancements.php';

	expect(class_exists(\Cacti\Plugin\Mikrotik\MikrotikToolkit::class))->toBeTrue()
		->and(\Cacti\Plugin\Mikrotik\MikrotikToolkit::dbReconnect(false))->toBeBool()
		->and(\Cacti\Plugin\Mikrotik\MikrotikToolkit::sqlSaveOk(42))->toBeTrue()
		->and(\Cacti\Plugin\Mikrotik\MikrotikToolkit::sqlSaveOk(false))->toBeFalse()
		->and(\Cacti\Plugin\Mikrotik\MikrotikToolkit::statusPill('OK', 'up', 'tip'))->toContain('deviceUp')
		->and(\Cacti\Plugin\Mikrotik\MikrotikToolkit::restEndpoint('router.example.com'))->toBe('https://router.example.com:443/rest/system/resource')
		->and(\Cacti\Plugin\Mikrotik\MikrotikToolkit::tlsContextOptions()['ssl']['verify_peer'])->toBeTrue()
		->and(\Cacti\Plugin\Mikrotik\MikrotikToolkit::pollBackoffDue(1, 1000, 1060))->toBeTrue()
		->and(\Cacti\Plugin\Mikrotik\MikrotikToolkit::deviceDataset([
			['host_id' => 1, 'hostname' => 'r1.local', 'status' => 'up', 'site_id' => 2],
		], ['site_id' => 2]))->toHaveCount(1);
});

it('does not poll a router before its last attempt', function () {
	expect(\Cacti\Plugin\Mikrotik\MikrotikToolkit::pollBackoffDue(3, 2000, 1999))->toBeFalse();
});

it('skips rows that are not arrays and honours the site filter', function () {
	$rows = [
		'junk',
		['host_id' => 1, 'hostname' => 'a', 'status' => 'up', 'site_id' => 1],
		['host_id' => 2, 'hostname' => 'b', 'status' => 'up', 'site_id' => 2],
	];

	$dataset = \Cacti\Plugin\Mikrotik\MikrotikToolkit::deviceDataset($rows, ['site_id' => 2]);

	expect($dataset)->toHaveCount(1)
		->and($dataset[0]['host_id'])->toBe(2)
		->and(\Cacti\Plugin\Mikrotik\MikrotikToolkit::deviceDataset($rows))->toHaveCount(2);
});

it('keeps only the devices in the requested status', function () {
	$rows = [
		['host_id' => 1, 'hostname' => 'a', 'status' => 'up'],
		['host_id' => 2, 'hostname' => 'b', 'status' => 'DOWN'],
		['host_id' => 3, 'hostname' => 'c', 'status' => 'bogus'],
	];

	expect(array_column(\Cacti\Plugin\Mikrotik\MikrotikToolkit::deviceDataset($rows, ['status' => ' Down ']), 'host_id'))->toBe([2])
		->and(array_column(\Cacti\Plugin\Mikrotik\MikrotikToolkit::deviceDataset($rows, ['status' => 'unknown']), 'host_id'))->toBe([3]);
});
