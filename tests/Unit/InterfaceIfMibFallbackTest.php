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
 * IF-MIB counters for interfaces that mtxrInterfaceStatsTable leaves at zero
 * (CHR virtio NICs, issue #58) or does not list (PPPoE sessions, issue #60).
 */

mikrotik_test_load_functions('poller_mikrotik.php', [
	'mikrotik_interface_ifmib_oids',
	'mikrotik_interface_fallback_rows',
]);

function interface_fallback_ifmib(): array {
	return [
		'name'      => ['1' => 'ether1', '2' => 'ether2', '15' => '<pppoe-alice>'],
		'RxBytes'   => ['1' => '1000', '2' => '7000', '15' => '300'],
		'TxBytes'   => ['1' => '2000', '2' => '8000', '15' => '400'],
		'RxPackets' => ['1' => '10', '2' => '70', '15' => '3'],
		'TxPackets' => ['1' => '20', '2' => '80', '15' => '4'],
	];
}

test('the fallback walks the 64-bit IF-MIB ifXTable columns', function () {
	expect(mikrotik_interface_ifmib_oids())->toBe([
		'name'      => '.1.3.6.1.2.1.31.1.1.1.1',
		'RxBytes'   => '.1.3.6.1.2.1.31.1.1.1.6',
		'RxPackets' => '.1.3.6.1.2.1.31.1.1.1.7',
		'TxBytes'   => '.1.3.6.1.2.1.31.1.1.1.10',
		'TxPackets' => '.1.3.6.1.2.1.31.1.1.1.11',
	]);
});

test('#58: an interface whose MikroTik byte counters are zero takes the IF-MIB counters', function () {
	$rows = mikrotik_interface_fallback_rows(interface_fallback_ifmib(), [
		'1' => ['name' => 'ether1', 'RxBytes' => '0', 'TxBytes' => '0'],
		'2' => ['name' => 'ether2', 'RxBytes' => '5', 'TxBytes' => '0'],
	]);

	expect($rows[1])->toBe(['name' => 'ether1', 'RxBytes' => '1000', 'TxBytes' => '2000', 'RxPackets' => '10', 'TxPackets' => '20']);
});

test('an interface with MikroTik byte counters keeps them', function () {
	$rows = mikrotik_interface_fallback_rows(interface_fallback_ifmib(), [
		'2' => ['name' => 'ether2', 'RxBytes' => '5', 'TxBytes' => '0'],
	]);

	expect($rows)->not->toHaveKey(2);
});

test('#60: a PPPoE session missing from the MikroTik table is added under its ifIndex', function () {
	$rows = mikrotik_interface_fallback_rows(interface_fallback_ifmib(), []);

	expect($rows[15])->toBe(['name' => 'pppoe-alice', 'RxBytes' => '300', 'TxBytes' => '400', 'RxPackets' => '3', 'TxPackets' => '4']);
});

test('non-numeric counters, bad indexes and unnamed interfaces are not stored', function () {
	$rows = mikrotik_interface_fallback_rows([
		'name'    => ['3' => 'vlan10', 'x' => 'bogus', '4' => '<>'],
		'RxBytes' => ['3' => "1'; DROP TABLE host; --"],
		'TxBytes' => ['3' => '12'],
	], []);

	expect(array_keys($rows))->toBe([3])
		->and($rows[3]['RxBytes'])->toBe('0')
		->and($rows[3]['TxBytes'])->toBe('12')
		->and($rows[3]['RxPackets'])->toBe('0');
});

test('long interface names are cut to the 40 character column', function () {
	$rows = mikrotik_interface_fallback_rows(['name' => ['9' => str_repeat('a', 60)]], []);

	expect(mb_strlen($rows[9]['name']))->toBe(40);
});

test('nothing is returned without IF-MIB names', function () {
	expect(mikrotik_interface_fallback_rows(['RxBytes' => ['1' => '5']], []))->toBe([]);
});
