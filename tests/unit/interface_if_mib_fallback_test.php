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
	'mikrotik_interface_ifname',
	'mikrotik_interface_ifmib_oids',
	'mikrotik_interface_fallback_rows',
	'mikrotik_splitBaseIndex',
	'mikrotik_ifmib_walk',
	'mikrotik_interfaces_ifmib_fallback',
	'mikrotik_interface_restore_rows',
	'mikrotik_interfaces_restore',
	'collectHostIndexedOid',
	'collect_interfaces',
]);

if (!function_exists('db_qstr')) {
	function db_qstr($value) {
		return "'" . addslashes((string) $value) . "'";
	}
}

if (!defined('SNMP_WEBUI')) {
	define('SNMP_WEBUI', 1);
}

if (!function_exists('cacti_snmp_walk')) {
	function cacti_snmp_walk(...$args) {
		return $GLOBALS['__mikrotik_snmp_walks'][$args[2]] ?? [];
	}
}

// debug() comes from poller_graphs.php, which other test files load whole;
// declaring a stub here would collide with it
if (!defined('MIKROTIK_POLLER_GRAPHS_NO_MAIN')) {
	define('MIKROTIK_POLLER_GRAPHS_NO_MAIN', true);
}

ob_start();
require_once dirname(__DIR__, 2) . '/poller_graphs.php';
ob_get_clean();

/**
 * @return array<string, mixed> A device row as the poller reads it from host.
 */
function interface_fallback_host(): array {
	return [
		'id'                   => 4,
		'description'          => 'chr',
		'hostname'             => '192.0.2.1',
		'snmp_community'       => 'public',
		'snmp_version'         => 2,
		'snmp_username'        => '',
		'snmp_password'        => '',
		'snmp_auth_protocol'   => '',
		'snmp_priv_passphrase' => '',
		'snmp_priv_protocol'   => '',
		'snmp_context'         => '',
		'snmp_port'            => 161,
		'snmp_timeout'         => 500,
		'max_oids'             => 10,
		'snmp_engine_id'       => '',
	];
}

/**
 * Stubs the IF-MIB walks from column => [ifIndex => value].
 *
 * @param array<string, array<string, string>> $columns The walked values.
 *
 * @return void
 */
function interface_fallback_walks(array $columns): void {
	$GLOBALS['__mikrotik_snmp_walks'] = [];

	foreach (mikrotik_interface_ifmib_oids() as $column => $oid) {
		foreach ($columns[$column] ?? [] as $index => $value) {
			$GLOBALS['__mikrotik_snmp_walks'][$oid][] = ['oid' => $oid . '.' . $index, 'value' => $value];
		}
	}
}

/**
 * @return array<int, array<string, mixed>> The db_execute_prepared() calls made.
 */
function interface_fallback_writes(): array {
	return array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared';
	}));
}

beforeEach(function () {
	mikrotik_test_reset_db_mocks();

	$GLOBALS['__test_db_calls']       = [];
	$GLOBALS['__mikrotik_snmp_walks'] = [];
});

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

test('an interface missing a counter, a bad index or a name is not stored', function () {
	$rows = mikrotik_interface_fallback_rows([
		'name'      => ['3' => 'vlan10', '5' => 'vlan20', 'x' => 'bogus', '4' => '<>'],
		'RxBytes'   => ['3' => "1'; DROP TABLE host; --", '5' => '7', 'x' => '1', '4' => '1'],
		'TxBytes'   => ['3' => '12', '5' => '8', 'x' => '1', '4' => '1'],
		'RxPackets' => ['3' => '1', '5' => '1', 'x' => '1', '4' => '1'],
		'TxPackets' => ['3' => '1', '5' => '1', 'x' => '1', '4' => '1'],
	], []);

	expect(array_keys($rows))->toBe([5]);
});

test('long interface names are cut to the 40 character column', function () {
	$rows = mikrotik_interface_fallback_rows([
		'name'      => ['9' => str_repeat('a', 60)],
		'RxBytes'   => ['9' => '1'],
		'TxBytes'   => ['9' => '1'],
		'RxPackets' => ['9' => '1'],
		'TxPackets' => ['9' => '1'],
	], []);

	expect(mb_strlen($rows[9]['name']))->toBe(40);
});

test('nothing is returned without IF-MIB names', function () {
	expect(mikrotik_interface_fallback_rows(['RxBytes' => ['1' => '5']], []))->toBe([]);
});

test('a failed counter walk leaves every interface alone instead of zeroing its baseline', function () {
	$full = interface_fallback_ifmib();

	unset($full['TxBytes']);
	interface_fallback_walks($full);

	mikrotik_interfaces_ifmib_fallback(interface_fallback_host(), 1700000000);

	expect(interface_fallback_writes())->toBe([]);
});

test('#60: a PPPoE session that reconnects under a new ifIndex moves its row and restarts its rates', function () {
	interface_fallback_walks([
		'name'      => ['22' => '<pppoe-alice>'],
		'RxBytes'   => ['22' => '300'],
		'TxBytes'   => ['22' => '400'],
		'RxPackets' => ['22' => '3'],
		'TxPackets' => ['22' => '4'],
	]);

	mikrotik_interfaces_ifmib_fallback(interface_fallback_host(), 1700000000);

	$writes = interface_fallback_writes();
	$upsert = $writes[0];

	// Rows are keyed by (host_id, name): the duplicate key update must move the index
	expect($upsert['sql'])->toContain('`index`=VALUES(`index`)')
		->and($upsert['params'])->toBe([4, 22, 'pppoe-alice', '300', '400', '3', '4']);

	// The baselines compare against the old index, so they must be reset before it changes
	$reset = strpos($upsert['sql'], 'prevRxBytes=IF(`index`=VALUES(`index`), prevRxBytes, 0)');

	preg_match('/^\s*`index`=VALUES\(`index`\),/m', $upsert['sql'], $move, PREG_OFFSET_CAPTURE);

	expect($reset)->not->toBeFalse()
		->and($move)->not->toBeEmpty()
		->and($reset)->toBeLessThan($move[0][1]);

	// Interfaces not seen this cycle are marked absent, nothing is deleted
	expect($writes)->toHaveCount(2)
		->and($writes[1]['sql'])->toContain('SET present = 0')
		->and($writes[1]['params'])->toBe([4, 1700000000]);
});

test('a failed IF-MIB walk through collect_interfaces() keeps the IF-MIB interfaces as they were', function () {
	$mtxr = '.1.3.6.1.4.1.14988.1.1.14.1.1';

	$GLOBALS['mikrotikInterfaces'] = ['name' => $mtxr . '.2', 'RxBytes' => $mtxr . '.31', 'TxBytes' => $mtxr . '.61'];

	// The MikroTik table lists only the CHR NIC, with zero counters; the TxBytes IF-MIB walk fails
	interface_fallback_walks(['name' => ['1' => 'ether1', '15' => '<pppoe-alice>']]);

	$GLOBALS['__mikrotik_snmp_walks'][$mtxr . '.2']  = [['oid' => $mtxr . '.2.1', 'value' => 'ether1']];
	$GLOBALS['__mikrotik_snmp_walks'][$mtxr . '.31'] = [['oid' => $mtxr . '.31.1', 'value' => '0']];
	$GLOBALS['__mikrotik_snmp_walks'][$mtxr . '.61'] = [['oid' => $mtxr . '.61.1', 'value' => '0']];

	mikrotik_test_mock_db('db_fetch_cell', 'UNIX_TIMESTAMP()', '1700000300');
	mikrotik_test_mock_db('db_fetch_assoc_prepared', 'UNIX_TIMESTAMP(last_seen)', [
		['index' => '1', 'name' => 'ether1', 'RxBytes' => '5000', 'TxBytes' => '6000', 'RxPackets' => '50', 'TxPackets' => '60', 'last_seen' => '1700000000'],
		['index' => '15', 'name' => 'pppoe-alice', 'RxBytes' => '300', 'TxBytes' => '400', 'RxPackets' => '3', 'TxPackets' => '4', 'last_seen' => '1700000000'],
		['index' => '2', 'name' => 'ether2', 'RxBytes' => '900', 'TxBytes' => '800', 'RxPackets' => '9', 'TxPackets' => '8', 'last_seen' => '1700000000'],
	]);
	mikrotik_test_mock_db('db_fetch_assoc_prepared', 'AS fresh', [
		['name' => 'ether1', 'fresh' => '1', 'RxBytes' => '0', 'TxBytes' => '0'],
		['name' => 'pppoe-alice', 'fresh' => '0', 'RxBytes' => '300', 'TxBytes' => '400'],
		['name' => 'ether2', 'fresh' => '1', 'RxBytes' => '950', 'TxBytes' => '850'],
	]);

	$host = interface_fallback_host();

	collect_interfaces($host);

	$restored = array_values(array_filter(interface_fallback_writes(), function ($call) {
		return strpos($call['sql'], 'present = 1, last_seen = FROM_UNIXTIME(?)') !== false;
	}));

	// The CHR NIC and the PPPoE session keep their counters, present, with the old last_seen
	expect(array_column($restored, 'params'))->toBe([
		['5000', '6000', '50', '60', 1700000000, 4, 'ether1'],
		['300', '400', '3', '4', 1700000000, 4, 'pppoe-alice'],
	]);

	// No IF-MIB counters were written
	expect(array_filter(interface_fallback_writes(), function ($call) {
		return strpos($call['sql'], 'INSERT INTO plugin_mikrotik_interfaces') !== false;
	}))->toBe([]);
});

test('only interfaces present before the cycle are restored', function () {
	expect(mikrotik_interface_restore_rows([
		['index' => '1', 'name' => 'gone', 'RxBytes' => '1', 'TxBytes' => '1'],
	], [], ['1' => 'gone']))->toBe([]);
});

test('a removed or renamed physical interface the MikroTik table stopped reporting stays absent', function () {
	$before = [
		['index' => '3', 'name' => 'ether3', 'RxBytes' => '10', 'TxBytes' => '10'],
		['index' => '4', 'name' => 'ether4', 'RxBytes' => '10', 'TxBytes' => '10'],
		['index' => '15', 'name' => 'pppoe-alice', 'RxBytes' => '10', 'TxBytes' => '10'],
	];
	$after = [
		'ether3'      => ['fresh' => '0', 'RxBytes' => '10', 'TxBytes' => '10'],
		'ether4'      => ['fresh' => '0', 'RxBytes' => '10', 'TxBytes' => '10'],
		'pppoe-alice' => ['fresh' => '0', 'RxBytes' => '10', 'TxBytes' => '10'],
	];

	// ether3 was removed, ether4 was renamed to uplink; the PPPoE session is still listed
	$rows = mikrotik_interface_restore_rows($before, $after, ['4' => 'uplink', '15' => '<pppoe-alice>']);

	expect(array_column($rows, 'name'))->toBe(['pppoe-alice']);
});

test('an SNMPv1 device, without Counter64, never has IF-MIB rows restored', function () {
	$mtxr = '.1.3.6.1.4.1.14988.1.1.14.1.1';

	$GLOBALS['mikrotikInterfaces'] = ['name' => $mtxr . '.2', 'RxBytes' => $mtxr . '.31', 'TxBytes' => $mtxr . '.61'];

	interface_fallback_walks(['name' => ['1' => 'ether1', '15' => '<pppoe-alice>']]);

	$GLOBALS['__mikrotik_snmp_walks'][$mtxr . '.2']  = [['oid' => $mtxr . '.2.1', 'value' => 'ether1']];
	$GLOBALS['__mikrotik_snmp_walks'][$mtxr . '.31'] = [['oid' => $mtxr . '.31.1', 'value' => '0']];
	$GLOBALS['__mikrotik_snmp_walks'][$mtxr . '.61'] = [['oid' => $mtxr . '.61.1', 'value' => '0']];

	mikrotik_test_mock_db('db_fetch_assoc_prepared', 'UNIX_TIMESTAMP(last_seen)', [
		['index' => '15', 'name' => 'pppoe-alice', 'RxBytes' => '300', 'TxBytes' => '400', 'RxPackets' => '3', 'TxPackets' => '4', 'last_seen' => '1700000000'],
	]);
	mikrotik_test_mock_db('db_fetch_assoc_prepared', 'AS fresh', [
		['name' => 'pppoe-alice', 'fresh' => '0', 'RxBytes' => '300', 'TxBytes' => '400'],
	]);

	$host                 = interface_fallback_host();
	$host['snmp_version'] = 1;

	collect_interfaces($host);

	expect(array_filter(interface_fallback_writes(), function ($call) {
		return strpos($call['sql'], 'present = 1, last_seen = FROM_UNIXTIME(?)') !== false;
	}))->toBe([]);
});

test('a long IF-MIB name matches the 40 character name it was stored under', function () {
	$long = 'pppoe-' . str_repeat('x', 50);

	$stored = mikrotik_interface_ifname('<' . $long . '>');

	$rows = mikrotik_interface_restore_rows(
		[['index' => '15', 'name' => $stored, 'RxBytes' => '1', 'TxBytes' => '1']],
		[$stored => ['fresh' => '0', 'RxBytes' => '1', 'TxBytes' => '1']],
		['15' => '<' . $long . '>']
	);

	expect(mb_strlen($stored))->toBe(40)
		->and($rows)->toHaveCount(1);
});

test('two long names sharing their first 40 characters keep separate rows', function () {
	$prefix = 'pppoe-' . str_repeat('subscriber', 4);

	$rows = mikrotik_interface_fallback_rows([
		'name'      => ['15' => '<' . $prefix . '-alice>', '16' => '<' . $prefix . '-bob>'],
		'RxBytes'   => ['15' => '1', '16' => '2'],
		'TxBytes'   => ['15' => '1', '16' => '2'],
		'RxPackets' => ['15' => '1', '16' => '2'],
		'TxPackets' => ['15' => '1', '16' => '2'],
	], []);

	expect($rows[15]['name'])->not->toBe($rows[16]['name'])
		->and(mb_strlen($rows[15]['name']))->toBe(40)
		->and(mb_strlen($rows[16]['name']))->toBe(40)
		// the same session maps to the same row on every cycle, whatever its ifIndex
		->and(mikrotik_interface_ifname('<' . $prefix . '-alice>'))->toBe($rows[15]['name'])
		// short names are stored as they are
		->and(mikrotik_interface_ifname('<pppoe-alice>'))->toBe('pppoe-alice');
});

test('an interface missing from one IF-MIB counter walk is restored while the others take their new samples', function () {
	$mtxr = '.1.3.6.1.4.1.14988.1.1.14.1.1';

	$GLOBALS['mikrotikInterfaces'] = ['name' => $mtxr . '.2', 'RxBytes' => $mtxr . '.31', 'TxBytes' => $mtxr . '.61'];

	// Every walk answers, but TxPackets has no value for the PPPoE session
	interface_fallback_walks([
		'name'      => ['1' => 'ether1', '15' => '<pppoe-alice>'],
		'RxBytes'   => ['1' => '7000', '15' => '310'],
		'TxBytes'   => ['1' => '8000', '15' => '410'],
		'RxPackets' => ['1' => '70', '15' => '4'],
		'TxPackets' => ['1' => '80'],
	]);

	$GLOBALS['__mikrotik_snmp_walks'][$mtxr . '.2']  = [['oid' => $mtxr . '.2.1', 'value' => 'ether1']];
	$GLOBALS['__mikrotik_snmp_walks'][$mtxr . '.31'] = [['oid' => $mtxr . '.31.1', 'value' => '0']];
	$GLOBALS['__mikrotik_snmp_walks'][$mtxr . '.61'] = [['oid' => $mtxr . '.61.1', 'value' => '0']];

	mikrotik_test_mock_db('db_fetch_cell', 'UNIX_TIMESTAMP()', '1700000300');
	mikrotik_test_mock_db('db_fetch_assoc_prepared', 'UNIX_TIMESTAMP(last_seen)', [
		['index' => '1', 'name' => 'ether1', 'RxBytes' => '5000', 'TxBytes' => '6000', 'RxPackets' => '50', 'TxPackets' => '60', 'last_seen' => '1700000000'],
		['index' => '15', 'name' => 'pppoe-alice', 'RxBytes' => '300', 'TxBytes' => '400', 'RxPackets' => '3', 'TxPackets' => '4', 'last_seen' => '1700000000'],
	]);
	mikrotik_test_mock_db('db_fetch_assoc_prepared', 'AS fresh', [
		['name' => 'ether1', 'fresh' => '1', 'RxBytes' => '7000', 'TxBytes' => '8000'],
		['name' => 'pppoe-alice', 'fresh' => '0', 'RxBytes' => '300', 'TxBytes' => '400'],
	]);

	$host = interface_fallback_host();

	collect_interfaces($host);

	$writes = interface_fallback_writes();

	$upserts = array_values(array_filter($writes, function ($call) {
		return strpos($call['sql'], 'INSERT INTO plugin_mikrotik_interfaces') !== false;
	}));

	$restored = array_values(array_filter($writes, function ($call) {
		return strpos($call['sql'], 'present = 1, last_seen = FROM_UNIXTIME(?)') !== false;
	}));

	// ether1 takes its new IF-MIB sample; only the incomplete PPPoE session is put back
	expect($upserts)->toHaveCount(1)
		->and($upserts[0]['params'])->toBe([4, 1, 'ether1', '7000', '8000', '70', '80'])
		->and(array_column($restored, 'params'))->toBe([['300', '400', '3', '4', 1700000000, 4, 'pppoe-alice']]);
});
