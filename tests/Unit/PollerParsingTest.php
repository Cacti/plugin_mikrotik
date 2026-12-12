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

// poller_mikrotik.php is a CLI entry point, so only the specific pure
// parsing helper functions under test are isolated out of it (see
// mikrotik_test_load_function() in tests/bootstrap-unit.php) instead of
// requiring the whole file.
mikrotik_test_load_function('poller_mikrotik.php', 'mikrotik_dateParse');
mikrotik_test_load_function('poller_mikrotik.php', 'mikrotik_macParse');
mikrotik_test_load_function('poller_mikrotik.php', 'mikrotik_splitBaseIndex');
mikrotik_test_load_function('poller_mikrotik.php', 'mikrotik_parse_ttl');
mikrotik_test_load_function('poller_mikrotik.php', 'uptimeToSeconds');
mikrotik_test_load_function('poller_mikrotik.php', 'mikrotik_api_apply_ssl');

// mikrotik_api_port() and mikrotik_data_query_by_hash() live in setup.php,
// which other test files require whole; load it the same way.
require_once __DIR__ . '/../../setup.php';
mikrotik_test_load_function('poller_mikrotik.php', 'mikrotik_version_is_seven_plus');
mikrotik_test_load_function('poller_mikrotik.php', 'mikrotik_api_counter_pair');
mikrotik_test_load_function('poller_mikrotik.php', 'mikrotik_api_reply_lost');
mikrotik_test_load_function('poller_mikrotik.php', 'mikrotik_api_fetch');
mikrotik_test_load_function('poller_mikrotik.php', 'mikrotik_api_clamp_uint32');
mikrotik_test_load_function('poller_mikrotik.php', 'mikrotik_clean_dns_name');
mikrotik_test_load_function('poller_mikrotik.php', 'mikrotik_api_uptime_dhms');
mikrotik_test_load_function('poller_mikrotik.php', 'mikrotik_gauge_unit_label');
mikrotik_test_load_function('poller_mikrotik.php', 'mikrotik_gauge_scale');
mikrotik_test_load_function('poller_mikrotik.php', 'mikrotik_gauge_health_column');
mikrotik_test_load_function('poller_mikrotik.php', 'mikrotik_wifi_index');
mikrotik_test_load_function('poller_mikrotik.php', 'mikrotik_api_duration_seconds');
mikrotik_test_load_function('poller_mikrotik.php', 'mikrotik_api_counter');
mikrotik_test_load_function('poller_mikrotik.php', 'mikrotik_hotspot_api_users');
mikrotik_test_load_function('poller_mikrotik.php', 'mikrotik_rate_interval');
mikrotik_test_load_function('poller_mikrotik.php', 'mikrotik_rate_reset_stale');
mikrotik_test_load_function('poller_mikrotik.php', 'mikrotik_queue_renames');

if (!function_exists('update_poller_cache_from_query')) {
	function update_poller_cache_from_query($host_id, $data_query_id, $local_data_ids) {
		$GLOBALS['__test_queue_cache'][] = [$host_id, $data_query_id, $local_data_ids];
	}
}

if (!function_exists('update_data_source_title_cache_from_query')) {
	function update_data_source_title_cache_from_query($snmp_query_id, $snmp_index) {
		$GLOBALS['__test_queue_cache'][] = ['ds', $snmp_query_id, $snmp_index];
	}
}

if (!function_exists('update_graph_title_cache_from_query')) {
	function update_graph_title_cache_from_query($snmp_query_id, $snmp_index) {
		$GLOBALS['__test_queue_cache'][] = ['graph', $snmp_query_id, $snmp_index];
	}
}
mikrotik_test_load_function('poller_mikrotik.php', 'collectHostIndexedOid');

if (!defined('SNMP_WEBUI')) {
	define('SNMP_WEBUI', 1);
}

if (!function_exists('cacti_snmp_walk')) {
	function cacti_snmp_walk(...$args) {
		return $GLOBALS['__mikrotik_snmp_walks'][$args[2]] ?? [];
	}
}

if (!function_exists('debug')) {
	function debug($message) {
	}
}

if (!function_exists('db_qstr')) {
	function db_qstr($value) {
		return "'" . addslashes((string) $value) . "'";
	}
}

describe('mikrotik_dateParse()', function () {
	it('normalizes a parseable RouterOS clock value', function () {
		expect(mikrotik_dateParse('2024-01-02,03:04:05'))->toBe('2024-01-02 03:04:05');
	});

	it('drops sub-second precision before parsing', function () {
		expect(mikrotik_dateParse('2024-01-02,03:04:05.678'))->toBe('2024-01-02 03:04:05');
	});

	it('falls back to the current time for unparseable values', function () {
		expect(mikrotik_dateParse('garbage,unparsable.deeper'))->toMatch('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/');
	});
});

describe('mikrotik_macParse()', function () {
	it('returns already-hexadecimal values unchanged', function () {
		expect(mikrotik_macParse('aabbccddeeff'))->toBe('aabbccddeeff');
	});

	it('hex-encodes and colon-joins raw binary octets', function () {
		expect(mikrotik_macParse("\x00\x1A\xFF"))->toBe('00:1a:ff');
	});
});

describe('mikrotik_splitBaseIndex()', function () {
	it('splits off the trailing single sub-identifier by default', function () {
		expect(mikrotik_splitBaseIndex('10.20.30.40'))->toBe(array('10.20.30', '40'));
	});

	it('splits off multiple trailing sub-identifiers at a given depth', function () {
		expect(mikrotik_splitBaseIndex('10.20.30.40', 2))->toBe(array('10.20', '30.40'));
	});
});

describe('mikrotik_parse_ttl()', function () {
	it('accumulates days, hours, minutes, and seconds', function () {
		expect(mikrotik_parse_ttl('1d2h3m4s'))->toBe(93784);
	});

	it('accumulates a partial minutes/seconds value', function () {
		expect(mikrotik_parse_ttl('5m10s'))->toBe(310);
	});
});

describe('uptimeToSeconds()', function () {
	it('returns zero for "never"', function () {
		expect(uptimeToSeconds('never'))->toBe(0);
	});

	it('accumulates weeks, days, hours, minutes, and seconds', function () {
		expect(uptimeToSeconds('2w3d4h5m6s'))->toBe(1483506);
	});

	it('accumulates a value with no weeks component', function () {
		expect(uptimeToSeconds('1d2h3m4s'))->toBe(93784);
	});
});

describe('mikrotik_api_apply_ssl()', function () {
	it('enables SSL and selects the api-ssl port when the credential ssl flag is on', function () {
		$api = new stdClass();
		mikrotik_api_apply_ssl($api, array('ssl' => 'on'));

		expect($api->ssl)->toBeTrue();
		expect($api->port)->toBe(8729);
		expect($api->ssl_allow_self_signed)->toBeFalse();
	});

	it('allows unverified TLS only when explicitly configured', function () {
		$GLOBALS['__test_config_options']['mikrotik_api_allow_unverified_tls'] = 'on';

		try {
			$api = new stdClass();
			mikrotik_api_apply_ssl($api, ['ssl' => 'on']);

			expect($api->ssl)->toBeTrue()
				->and($api->ssl_allow_self_signed)->toBeTrue();
		} finally {
			unset($GLOBALS['__test_config_options']['mikrotik_api_allow_unverified_tls']);
		}
	});

	it('defaults to no SSL and the plaintext api port when ssl is unset', function () {
		$api = new stdClass();
		mikrotik_api_apply_ssl($api, array());

		expect($api->ssl)->toBeFalse();
		expect($api->port)->toBe(8728);
	});

	it('treats any non-"on" ssl value as disabled', function () {
		$api = new stdClass();
		mikrotik_api_apply_ssl($api, array('ssl' => ''));

		expect($api->ssl)->toBeFalse();
		expect($api->port)->toBe(8728);
	});

	it('uses a configured per-device port for either transport', function () {
		$api = new stdClass();
		mikrotik_api_apply_ssl($api, ['ssl' => 'on', 'port' => '18729']);

		expect($api->ssl)->toBeTrue();
		expect($api->port)->toBe(18729);

		mikrotik_api_apply_ssl($api, ['ssl' => '', 'port' => 8080]);

		expect($api->ssl)->toBeFalse();
		expect($api->port)->toBe(8080);
	});

	it('falls back to the transport default for an unset or invalid port', function () {
		$api = new stdClass();

		mikrotik_api_apply_ssl($api, ['ssl' => 'on', 'port' => 0]);
		expect($api->port)->toBe(8729);

		mikrotik_api_apply_ssl($api, ['ssl' => '', 'port' => 70000]);
		expect($api->port)->toBe(8728);
	});
});

describe('collectHostIndexedOid()', function () {
	beforeEach(function () {
		$GLOBALS['__test_db_calls'] = [];
		$GLOBALS['__mikrotik_snmp_walks'] = [];
	});

	it('keeps the previous rows visible when a required walk is empty', function () {
		$GLOBALS['__mikrotik_snmp_walks'] = [
			'.1.3.6.1.4.1.14988.1.1.2.2.1.2' => [],
			'.1.3.6.1.4.1.14988.1.1.2.2.1.3' => [
				['oid' => '.1.3.6.1.4.1.14988.1.1.2.2.1.3.7', 'value' => 'some-flow'],
			],
		];

		$host = [
			'id' => 8, 'description' => 'router', 'hostname' => '192.0.2.1',
			'snmp_community' => 'public', 'snmp_version' => 2, 'snmp_username' => '',
			'snmp_password' => '', 'snmp_auth_protocol' => '', 'snmp_priv_passphrase' => '',
			'snmp_priv_protocol' => '', 'snmp_context' => '', 'snmp_port' => 161,
			'snmp_timeout' => 500, 'max_oids' => 10, 'snmp_engine_id' => '',
		];

		collectHostIndexedOid(
			$host,
			[
				'name' => '.1.3.6.1.4.1.14988.1.1.2.2.1.2',
				'flow' => '.1.3.6.1.4.1.14988.1.1.2.2.1.3',
			],
			'plugin_mikrotik_trees',
			'trees',
			true
		);

		expect($GLOBALS['__test_db_calls'])->toBeEmpty();
	});

	it('marks prior rows absent only after required walks succeed', function () {
		$GLOBALS['__mikrotik_snmp_walks'] = [
			'.1.3.6.1.4.1.14988.1.1.2.2.1.2' => [
				['oid' => '.1.3.6.1.4.1.14988.1.1.2.2.1.2.7', 'value' => 'queue-a'],
			],
			'.1.3.6.1.4.1.14988.1.1.2.2.1.3' => [],
		];

		$host = [
			'id' => 8, 'description' => 'router', 'hostname' => '192.0.2.1',
			'snmp_community' => 'public', 'snmp_version' => 2, 'snmp_username' => '',
			'snmp_password' => '', 'snmp_auth_protocol' => '', 'snmp_priv_passphrase' => '',
			'snmp_priv_protocol' => '', 'snmp_context' => '', 'snmp_port' => 161,
			'snmp_timeout' => 500, 'max_oids' => 10, 'snmp_engine_id' => '',
		];

		collectHostIndexedOid(
			$host,
			[
				'name' => '.1.3.6.1.4.1.14988.1.1.2.2.1.2',
				'flow' => '.1.3.6.1.4.1.14988.1.1.2.2.1.3',
			],
			'plugin_mikrotik_trees',
			'trees',
			true
		);

		expect($GLOBALS['__test_db_calls'])->not->toBeEmpty();
		expect($GLOBALS['__test_db_calls'][0]['sql'])->toContain('SET present=0');
	});
});

describe('mikrotik_version_is_seven_plus()', function () {
	it('returns true for a v7 version string', function () {
		expect(mikrotik_version_is_seven_plus('7.25.1'))->toBeTrue();
	});

	it('returns true for a major version above 7', function () {
		expect(mikrotik_version_is_seven_plus('8.0.0'))->toBeTrue();
	});

	it('returns false for a pre-v7 version string', function () {
		expect(mikrotik_version_is_seven_plus('6.49.7'))->toBeFalse();
	});

	it('returns false for an empty or null version', function () {
		expect(mikrotik_version_is_seven_plus(''))->toBeFalse();
		expect(mikrotik_version_is_seven_plus(null))->toBeFalse();
	});
});

describe('mikrotik_api_counter_pair()', function () {
	it('splits a tx,rx counter pair into integers', function () {
		expect(mikrotik_api_counter_pair('8058206,30403984'))->toBe([8058206, 30403984]);
	});

	it('defaults a missing rx component to zero', function () {
		expect(mikrotik_api_counter_pair('123'))->toBe([123, 0]);
	});

	it('defaults non-numeric or empty components to zero', function () {
		expect(mikrotik_api_counter_pair(''))->toBe([0, 0]);
		expect(mikrotik_api_counter_pair('abc,def'))->toBe([0, 0]);
	});
});

describe('mikrotik_clean_dns_name()', function () {
	it('lower-cases a resolved name and strips the trailing dot', function () {
		expect(mikrotik_clean_dns_name('CIQBOX01.LAN.', '192.168.11.82'))->toBe('ciqbox01.lan');
	});

	it('rejects the lookup failure sentinels', function () {
		expect(mikrotik_clean_dns_name('192.168.11.3', '192.168.11.3'))->toBe('');
		expect(mikrotik_clean_dns_name('ERROR', '192.168.11.3'))->toBe('');
		expect(mikrotik_clean_dns_name('timed_out', '192.168.11.3'))->toBe('');
		expect(mikrotik_clean_dns_name(false, '192.168.11.3'))->toBe('');
	});

	it('rejects addresses and malformed names', function () {
		expect(mikrotik_clean_dns_name('10.0.0.1', '192.168.11.3'))->toBe('');
		expect(mikrotik_clean_dns_name('bad name<script>', '192.168.11.3'))->toBe('');
	});

	it('truncates to the mac2hostname column width', function () {
		expect(strlen(mikrotik_clean_dns_name(str_repeat('a', 80) . '.lan', '192.168.11.3')))->toBe(64);
	});
});

describe('mikrotik_api_clamp_uint32()', function () {
	it('passes through an in-range value', function () {
		expect(mikrotik_api_clamp_uint32(1201000000))->toBe(1201000000);
	});

	it('clamps a value above the unsigned 32-bit maximum', function () {
		expect(mikrotik_api_clamp_uint32('6000000000'))->toBe(4294967295);
	});

	it('clamps a negative value to zero', function () {
		expect(mikrotik_api_clamp_uint32(-5))->toBe(0);
	});
});

describe('mikrotik_api_uptime_dhms()', function () {
	it('formats a RouterOS uptime string as d:h:m:s', function () {
		expect(mikrotik_api_uptime_dhms('4d16h56m23s'))->toBe('4:16:56:23');
	});

	it('handles a sub-day uptime', function () {
		expect(mikrotik_api_uptime_dhms('13h52m56s'))->toBe('0:13:52:56');
	});

	it('returns zeroes for "never"', function () {
		expect(mikrotik_api_uptime_dhms('never'))->toBe('0:0:0:0');
	});
});

describe('mikrotik_gauge_unit_label()', function () {
    it('maps each mtxrGaugeUnit enum value to its label', function () {
        expect(mikrotik_gauge_unit_label(1))->toBe('C');
        expect(mikrotik_gauge_unit_label(2))->toBe('RPM');
        expect(mikrotik_gauge_unit_label(3))->toBe('V');
        expect(mikrotik_gauge_unit_label(4))->toBe('A');
        expect(mikrotik_gauge_unit_label(5))->toBe('W');
        expect(mikrotik_gauge_unit_label(6))->toBe('status');
    });

    it('returns an empty label for an unknown enum value', function () {
        expect(mikrotik_gauge_unit_label(0))->toBe('');
        expect(mikrotik_gauge_unit_label(99))->toBe('');
    });
});

describe('mikrotik_gauge_scale()', function () {
    it('leaves celsius, rpm, and status values unscaled', function () {
        expect(mikrotik_gauge_scale(59, 1))->toBe(59.0);
        expect(mikrotik_gauge_scale(5654, 2))->toBe(5654.0);
        expect(mikrotik_gauge_scale(1, 6))->toBe(1.0);
    });

    it('divides deci-volt/amp/watt values by ten', function () {
        expect(mikrotik_gauge_scale(121, 3))->toBe(12.1);
        expect(mikrotik_gauge_scale(42, 4))->toBe(4.2);
        expect(mikrotik_gauge_scale(508, 5))->toBe(50.8);
    });
});

describe('mikrotik_gauge_health_column()', function () {
    it('maps well-known sensor names to legacy health columns', function () {
        expect(mikrotik_gauge_health_column('cpu-temperature'))->toBe('HlCpuTemperature');
        expect(mikrotik_gauge_health_column('fan1-speed'))->toBe('HlFanSpeed1');
        expect(mikrotik_gauge_health_column('power-consumption'))->toBe('HlPower');
    });

    it('is case-insensitive', function () {
        expect(mikrotik_gauge_health_column('CPU-Temperature'))->toBe('HlCpuTemperature');
    });

    it('returns null for sensors with no fixed-column equivalent', function () {
        expect(mikrotik_gauge_health_column('sfp-temperature'))->toBeNull();
        expect(mikrotik_gauge_health_column('fan3-speed'))->toBeNull();
    });
});

describe('mikrotik_wifi_index()', function () {
    it('derives a stable unsigned index from the RouterOS .id', function () {
        expect(mikrotik_wifi_index('*2'))->toBe(2);
        expect(mikrotik_wifi_index('*A'))->toBe(10);
        expect(mikrotik_wifi_index('*1E6'))->toBe(486);
    });

    it('gives distinct indexes to distinct interfaces (no collision)', function () {
        // wifi1 and ap1 would both be index 1 under a name-suffix scheme;
        // their distinct .id values keep them apart.
        expect(mikrotik_wifi_index('*3'))->not->toBe(mikrotik_wifi_index('*4'));
    });

    it('returns 0 for a missing or invalid id', function () {
        expect(mikrotik_wifi_index(''))->toBe(0);
        expect(mikrotik_wifi_index('*'))->toBe(0);
        expect(mikrotik_wifi_index('wifi1'))->toBe(0);
    });
});

describe('mikrotik_api_duration_seconds()', function () {
	it('parses the suffix form, including milliseconds', function () {
		expect(mikrotik_api_duration_seconds('1w2d3h4m5s'))->toBe(788645);
		expect(mikrotik_api_duration_seconds('5m'))->toBe(300);
		expect(mikrotik_api_duration_seconds('5m500ms'))->toBe(300);
		expect(mikrotik_api_duration_seconds('500ms'))->toBe(0);
	});

	it('parses the clock form with an optional day prefix', function () {
		expect(mikrotik_api_duration_seconds('00:05:00'))->toBe(300);
		expect(mikrotik_api_duration_seconds('1d02:03:04'))->toBe(93784);
	});

	it('returns 0 for unset or unrecognized values', function () {
		expect(mikrotik_api_duration_seconds('none'))->toBe(0);
		expect(mikrotik_api_duration_seconds(''))->toBe(0);
		expect(mikrotik_api_duration_seconds('soon'))->toBe(0);
	});
});

describe('mikrotik_hotspot_api_users()', function () {
	$servers = [
		['.id' => '*1', 'name' => 'hs-lan'],
		['.id' => '*A', 'name' => 'hs-guest'],
	];

	it('maps an API row onto the SNMP users columns and keys', function () use ($servers) {
		$users = mikrotik_hotspot_api_users([[
			'.id'               => '*1F',
			'server'            => 'hs-guest',
			'user'              => 'alice',
			'domain'            => 'corp',
			'address'           => '10.5.50.10',
			'mac-address'       => 'AA:BB:CC:DD:EE:FF',
			'uptime'            => '1h2m3s',
			'session-time-left' => '30m',
			'idle-time'         => '15s',
			'idle-timeout'      => '5m',
			'keepalive-timeout' => '2m',
			'bytes-in'          => '6442450944',
			'bytes-out'         => '1024',
			'packets-in'        => '10',
			'packets-out'       => '20',
			'limit-bytes-in'    => '1000000',
			'limit-bytes-out'   => '2000000',
			'radius'            => 'true',
			'blocked'           => 'true',
		]], $servers);

		expect($users)->toBe([[
			'index'           => 31,
			'serverID'        => 10,
			'name'            => 'alice',
			'domain'          => 'corp',
			'ip'              => '10.5.50.10',
			'mac'             => 'AA:BB:CC:DD:EE:FF',
			'connectTime'     => 3723,
			'validTillTime'   => 1800,
			'idleStartTime'   => 15,
			'idleTimeout'     => 300,
			'pingTimeout'     => 120,
			'bytesIn'         => '6442450944',
			'bytesOut'        => '1024',
			'packetsIn'       => '10',
			'packetsOut'      => '20',
			'limitBytesIn'    => '1000000',
			'limitBytesOut'   => '2000000',
			'radius'          => 1,
			'blockedByAdvert' => 1,
		]]);
	});

	it('defaults the properties the API omits', function () use ($servers) {
		$users = mikrotik_hotspot_api_users([[
			'.id'    => '*2',
			'server' => 'unknown',
			'user'   => '<bob>',
		]], $servers);

		expect($users[0])->toMatchArray([
			'index'         => 2,
			'serverID'      => 0,
			'name'          => 'bob',
			'domain'        => '',
			'validTillTime' => 0,
			'limitBytesIn'  => '0',
			'radius'        => 0,
		]);
	});

	it('skips rows without a usable id or user name', function () use ($servers) {
		expect(mikrotik_hotspot_api_users([
			['user' => 'noid'],
			['.id' => '*3'],
			['.id' => '*4', 'user' => ''],
		], $servers))->toBe([]);
	});
});

describe('mikrotik_api_counter()', function () {
	it('keeps unsigned 64-bit counters above PHP_INT_MAX', function () {
		expect(mikrotik_api_counter('9223372036854775807'))->toBe('9223372036854775807');
		expect(mikrotik_api_counter('9223372036854775808'))->toBe('9223372036854775808');
		expect(mikrotik_api_counter('18446744073709551615'))->toBe('18446744073709551615');
		expect(mikrotik_api_counter('007'))->toBe('7');
	});

	it('returns 0 for missing, non-numeric or out-of-range values', function () {
		expect(mikrotik_api_counter(''))->toBe('0');
		expect(mikrotik_api_counter('-1'))->toBe('0');
		expect(mikrotik_api_counter('1e3'))->toBe('0');
		expect(mikrotik_api_counter('18446744073709551616'))->toBe('0');
		expect(mikrotik_api_counter('100000000000000000000'))->toBe('0');
	});
});

describe('RouterosAPI::parseResponse()', function () {
	it('keeps attribute values that contain "="', function () {
		require_once dirname(__DIR__, 2) . '/RouterOS/routeros_api.class.php';

		$api = new RouterosAPI();

		expect($api->parseResponse([
			'!re', '=.id=*1', '=user=alice=one', '=server=hs=lan', '=comment=',
			'!re', '=.id=*2', '=user=alice=two',
			'!done',
		]))->toBe([
			['.id' => '*1', 'user' => 'alice=one', 'server' => 'hs=lan', 'comment' => ''],
			['.id' => '*2', 'user' => 'alice=two'],
		]);

		expect($api->parseResponse4Smarty(['!re', '=user=a=b', '!done']))->toBe([['user' => 'a=b']]);
	});
});

/**
 * Returns a connected RouterosAPI reading from one end of a local socket
 * pair, and the other end to play the router.
 *
 * @param string $reply   The bytes the router sends before going quiet.
 * @param int    $timeout The client read timeout in seconds.
 *
 * @return array{RouterosAPI, resource} The client and the router end.
 */
function mikrotik_test_api_pair(string $reply, int $timeout = 1): array {
	require_once dirname(__DIR__, 2) . '/RouterOS/routeros_api.class.php';

	[$client, $router] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

	stream_set_timeout($client, $timeout);
	fwrite($router, $reply);

	$api            = new RouterosAPI();
	$api->socket    = $client;
	$api->connected = true;

	return [$api, $router];
}

describe('RouterosAPI::read()', function () {
	it('returns a complete reply unchanged', function () {
		[$api, $router] = mikrotik_test_api_pair("\x03!re\x0d=user=alice=1\x05!done\x00");

		expect($api->read(false))->toBe(['!re', '=user=alice=1', '!done']);

		fclose($router);
	});

	it('ends a reply the router closes part-way as !fatal instead of reading forever', function () {
		// A sentence that announces 13 bytes but delivers 5 before the close.
		[$api, $router] = mikrotik_test_api_pair("\x03!re\x0d=user");
		fclose($router);

		$start = microtime(true);

		expect($api->read(false))->toBe(['!re', '!fatal']);
		expect(microtime(true) - $start)->toBeLessThan(1.0);
	});

	it('ends a reply the router stops sending as !fatal once the read times out', function () {
		[$api, $router] = mikrotik_test_api_pair("\x03!re");

		$start = microtime(true);

		expect($api->read(false))->toBe(['!re', '!fatal']);
		expect(microtime(true) - $start)->toBeGreaterThan(0.9)->toBeLessThan(10.0);

		// The late rest of the reply must not be read as the next command's answer.
		expect($api->connected)->toBeFalse();
		expect($api->write('/ip/hotspot/print'))->toBeFalse();
		expect($api->read(false))->toBe(['!fatal']);

		fclose($router);
	});

	it('refuses a reply word longer than the word limit without reading it', function () {
		// 0xF0 announces a four-byte length: 0x7FFFFFFF bytes (2 GiB)
		[$api, $router] = mikrotik_test_api_pair("\x03!re\xF0\x7F\xFF\xFF\xFF");

		expect($api->read(false))->toBe(['!re', '!fatal'])
			->and($api->connected)->toBeFalse();

		fclose($router);
	});

	it('refuses a reply larger than the reply limit', function () {
		[$api, $router] = mikrotik_test_api_pair("\x03!re\x0d=user=alice=1\x03!re\x0d=user=bobby=2\x05!done\x00");

		$api->word_overhead   = 0;
		$api->max_reply_bytes = 20;

		// 3 + 13 + 3 bytes fit in 20; the next 13-byte word does not
		expect($api->read(false))->toBe(['!re', '=user=alice=1', '!re', '!fatal']);

		fclose($router);
	});

	it('counts the per-word overhead, so a flood of tiny words cannot exhaust memory', function () {
		// 2,000 one-byte words: 2,000 payload bytes but about 194 KB as PHP strings
		[$api, $router] = mikrotik_test_api_pair(str_repeat("\x01x", 2000) . "\x05!done\x00");

		$api->max_reply_bytes = 65536;

		$reply = $api->read(false);

		expect(end($reply))->toBe('!fatal')
			->and(count($reply))->toBeLessThan(700);

		fclose($router);
	});

	it('ends a reply that runs past the whole-reply deadline even while data keeps arriving', function () {
		[$api, $router] = mikrotik_test_api_pair("\x03!re\x0d=user=alice=1\x05!done\x00");

		$api->reply_timeout = 1e-9;

		expect($api->read(false))->toBe(['!fatal'])
			->and($api->connected)->toBeFalse();

		fclose($router);
	});
});

describe('mikrotik_api_reply_lost()', function () {
	it('passes a finished reply through', function () {
		[$api, $router] = mikrotik_test_api_pair('');

		$GLOBALS['__test_cacti_log'] = [];

		expect(mikrotik_api_reply_lost($api, ['!re', '=address=10.0.0.1', '!done'], ['id' => 7], 'Address List'))->toBeFalse();
		expect($GLOBALS['__test_cacti_log'])->toBe([]);
		expect($api->connected)->toBeTrue();

		fclose($router);
	});

	it('logs a cut-off reply and closes the connection so no partial list is written', function () {
		[$api, $router] = mikrotik_test_api_pair('');

		$GLOBALS['__test_cacti_log'] = [];

		expect(mikrotik_api_reply_lost($api, ['!re', '=address=10.0.0.1', '!fatal'], ['id' => 7], 'Address List'))->toBeTrue();
		expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
		expect($GLOBALS['__test_cacti_log'][0])->toContain('Device[7] RouterOS API Address List reply ended early');
		expect($api->connected)->toBeFalse();

		fclose($router);
	});
});

describe('mikrotik_api_fetch()', function () {
	it('sends the command and returns the finished reply unparsed', function () {
		[$api, $router] = mikrotik_test_api_pair("\x03!re\x11=address=10.0.0.1\x05!done\x00");

		$GLOBALS['__test_cacti_log'] = [];

		expect(mikrotik_api_fetch($api, '/ip/firewall/address-list/print', ['id' => 7], 'Address List'))->toBe(['!re', '=address=10.0.0.1', '!done']);
		expect(fread($router, 64))->toContain('/ip/firewall/address-list/print');
		expect($GLOBALS['__test_cacti_log'])->toBe([]);
		expect($api->connected)->toBeTrue();

		fclose($router);
	});

	it('returns null and closes the connection when the reply is cut off', function () {
		[$api, $router] = mikrotik_test_api_pair("\x03!re\x11=address");
		stream_socket_shutdown($router, STREAM_SHUT_WR);

		$GLOBALS['__test_cacti_log'] = [];

		expect(mikrotik_api_fetch($api, '/ip/dns/cache/print', ['id' => 7], 'DNS Cache'))->toBeNull();
		expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
		expect($GLOBALS['__test_cacti_log'][0])->toContain('Device[7] RouterOS API DNS Cache reply ended early');
		expect($api->connected)->toBeFalse();

		fclose($router);
	});
});

describe('mikrotik_rate_interval()', function () {
	it('divides by the real time since the previous run, not the configured frequency', function () {
		// A 60 second frequency under a 300 second poller must not inflate rates 5x.
		expect(mikrotik_rate_interval(1000300.0, '1000000', '60'))->toBe(300);
		// A forced early run must not understate them either.
		expect(mikrotik_rate_interval(1000030.4, 1000000, 300))->toBe(30);
	});

	it('falls back to the frequency without a usable previous run', function () {
		expect(mikrotik_rate_interval(1000000.0, '', '300'))->toBe(300);
		expect(mikrotik_rate_interval(1000000.0, null, '60'))->toBe(60);
		expect(mikrotik_rate_interval(1000000.0, 1000500, 300))->toBe(300);
		expect(mikrotik_rate_interval(1000000.0, '', null))->toBe(1);
	});
});

describe('mikrotik_rate_reset_stale()', function () {
	beforeEach(function () {
		$GLOBALS['__test_db_calls'] = [];
	});

	it('clears the baseline of present rows not collected since the cycle started', function () {
		mikrotik_rate_reset_stale('plugin_mikrotik_queues', ['BytesIn', 'BytesOut'], 1000000);

		expect($GLOBALS['__test_db_calls'])->toHaveCount(1);
		expect($GLOBALS['__test_db_calls'][0]['sql'])->toContain('UPDATE plugin_mikrotik_queues');
		expect($GLOBALS['__test_db_calls'][0]['sql'])->toContain('SET prevBytesIn=0, prevBytesOut=0');
		expect($GLOBALS['__test_db_calls'][0]['sql'])->toContain('WHERE present=1');
		expect($GLOBALS['__test_db_calls'][0]['sql'])->toContain('AND last_seen < FROM_UNIXTIME(?)');
		expect($GLOBALS['__test_db_calls'][0]['params'])->toBe([1000000]);
	});

	it('does nothing without counters or a cycle start time', function () {
		mikrotik_rate_reset_stale('plugin_mikrotik_queues', [], 1000000);
		mikrotik_rate_reset_stale('plugin_mikrotik_queues', ['BytesIn'], 0);

		expect($GLOBALS['__test_db_calls'])->toBe([]);
	});
});

describe('mikrotik_queue_renames()', function () {
	beforeEach(function () {
		$GLOBALS['__test_db_calls']    = [];
		$GLOBALS['__test_db_fixtures'] = [];
		$GLOBALS['__test_queue_cache'] = [];

		mikrotik_test_mock_db('db_fetch_assoc_prepared', 'INNER JOIN plugin_mikrotik_queues AS o', [
			['old_name' => 'office uplink', 'new_name' => 'office wan'],
		]);
		mikrotik_test_mock_db('db_fetch_cell_prepared', 'FROM snmp_query WHERE hash = ?', '7');
		mikrotik_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params) {
			return strpos($sql, 'SELECT id') !== false && $params === [5, '7', 'office_uplink'];
		}, [['id' => 11], ['id' => 12]]);
	});

	it('moves the renamed queue\'s Data Sources and Graphs to the new index', function () {
		mikrotik_test_mock_db('db_fetch_cell_prepared', 'SELECT COUNT(*)', '0');

		mikrotik_queue_renames(['id' => 5]);

		$calls = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return $call['fn'] === 'db_execute_prepared';
		}));
		$sql   = implode("\n", array_column($calls, 'sql'));

		// the stale row is dropped after its counters are carried over
		expect($sql)->toContain('SET n.prevBytesIn = o.bytesIn');
		expect($calls[1]['sql'])->toContain('DELETE FROM plugin_mikrotik_queues');
		expect($calls[1]['params'])->toBe([5, 'office uplink']);

		foreach (['data_local', 'graph_local'] as $table) {
			$update = array_values(array_filter($calls, function ($call) use ($table) {
				return strpos($call['sql'], "UPDATE $table") !== false;
			}));

			expect($update)->toHaveCount(1);
			expect($update[0]['params'])->toBe(['office_wan', 5, '7', 'office_uplink']);
		}

		expect($sql)->toContain('UPDATE host_snmp_cache');

		// the saved reindex identity follows the rename, for qsName-keyed sources only
		$identity = array_values(array_filter($calls, function ($call) {
			return strpos($call['sql'], 'UPDATE data_input_data') !== false;
		}));

		expect($identity)->toHaveCount(1);
		expect($identity[0]['params'])->toBe(['index_value', 'index_type', 'office uplink', 'office wan', 'office_wan', 11, 12, 'qsName', 'office uplink', 'office_uplink']);
		expect($GLOBALS['__test_queue_cache'])->toBe([[5, '7', [11, 12]], ['ds', '7', 'office_wan'], ['graph', '7', 'office_wan']]);
	});

	it('leaves existing Graphs alone when the new name already has Data Sources', function () {
		mikrotik_test_mock_db('db_fetch_cell_prepared', 'SELECT COUNT(*)', '2');

		mikrotik_queue_renames(['id' => 5]);

		$sql = implode("\n", array_column($GLOBALS['__test_db_calls'], 'sql'));

		expect($sql)->toContain('DELETE FROM plugin_mikrotik_queues');
		expect($sql)->not->toContain('UPDATE data_local');
		expect($GLOBALS['__test_queue_cache'])->toBe([]);
	});

	it('only pairs an absent row seen within two collection intervals', function () {
		$GLOBALS['__test_config_options']['mikrotik_queues_freq'] = '60';
		$GLOBALS['__test_config_options']['poller_interval']      = '300';
		$GLOBALS['__test_db_fixtures']                            = [];
		$seen                                                     = null;

		mikrotik_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params) use (&$seen) {
			if (strpos($sql, 'INNER JOIN plugin_mikrotik_queues AS o') !== false) {
				$seen = [$sql, $params];
			}

			return false;
		}, []);

		mikrotik_queue_renames(['id' => 5]);

		unset($GLOBALS['__test_config_options']['mikrotik_queues_freq'], $GLOBALS['__test_config_options']['poller_interval']);

		expect($seen[0])->toContain('AND o.last_seen >= FROM_UNIXTIME(UNIX_TIMESTAMP() - ?)');
		expect($seen[1])->toBe([5, 600]);
	});

	it('does nothing when no queue was renamed', function () {
		$GLOBALS['__test_db_fixtures'] = [];

		mikrotik_queue_renames(['id' => 5]);

		expect($GLOBALS['__test_db_calls'])->toBe([]);
	});
});
