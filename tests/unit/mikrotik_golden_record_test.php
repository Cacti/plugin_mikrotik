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

require_once __DIR__ . '/../../includes/core_compat.php';
require_once __DIR__ . '/../../includes/mikrotik_enhancements.php';

$setupPath = realpath(__DIR__ . '/../../setup.php');
if ($setupPath === false) {
	throw new RuntimeException('Unable to resolve required file: setup.php');
}
mikrotik_test_load($setupPath);

describe('Golden records: includes/core_compat.php', function () {
	it('matches golden outputs for core_compat helpers', function () {
		expect(mikrotik_db_reconnect(false))->toBeFalse();

		// Declaring core's function is permanent for the process, so this stays the last step
		// of the only test that calls the helper. Same signature as core's: the first argument
		// is by reference, so a literal would raise an Error.
		eval('function db_check_reconnect(mixed &$db_conn = false, bool $log = true): bool { $GLOBALS["mikrotik_reconnect"][] = [$db_conn, $log]; return $log; }');

		expect(mikrotik_db_reconnect(true))->toBeTrue()
			->and(mikrotik_db_reconnect(false))->toBeFalse()
			->and($GLOBALS['mikrotik_reconnect'])->toBe([[false, true], [false, false]]);

		expect(mikrotik_sql_save_ok(42))->toBeTrue()
			->and(mikrotik_sql_save_ok(0))->toBeTrue()
			->and(mikrotik_sql_save_ok('7'))->toBeTrue()
			->and(mikrotik_sql_save_ok(false))->toBeFalse()
			->and(mikrotik_sql_save_ok(null))->toBeFalse()
			->and(mikrotik_sql_save_ok(-1))->toBeFalse();

		expect(mikrotik_status_pill('Up', 'up', 'Core Router'))
			->toBe('<span class=\'deviceStatus deviceUp\' title=\'Core Router\'>Up</span>');
		expect(mikrotik_status_pill('Down', 'down'))
			->toBe('<span class=\'deviceStatus deviceDown\'>Down</span>');
		expect(mikrotik_status_pill('Mystery', 'bogus_state'))
			->toBe('<span class=\'deviceStatus deviceUnknown\'>Mystery</span>');
	});
});

describe('Golden records: includes/mikrotik_enhancements.php', function () {
	it('matches golden REST endpoints for IPv4, IPv6, and hostnames', function () {
		expect(mikrotik_rest_endpoint('192.0.2.10'))->toBe('https://192.0.2.10:443/rest/system/resource')
			->and(mikrotik_rest_endpoint('router.example.com', 8443, 'rest/interface', true))
			->toBe('https://router.example.com:8443/rest/interface')
			->and(mikrotik_rest_endpoint('2001:db8::1', 80, '//rest/system/identity', false))
			->toBe('http://[2001:db8::1]:80/rest/system/identity') // NOSONAR php:S5332 - golden value of the plain-HTTP option, no request is made
			->and(mikrotik_rest_endpoint('[::1]', 443, '', true))
			->toBe('https://[::1]:443/');
	});

	it('matches golden TLS context options', function () {
		$options = mikrotik_tls_context_options(true, '/etc/ssl/certs/ca-bundle.crt');

		expect($options['ssl']['verify_peer'])->toBeTrue()
			->and($options['ssl']['verify_peer_name'])->toBeTrue()
			->and($options['ssl']['allow_self_signed'])->toBeFalse()
			->and($options['ssl']['cafile'])->toBe('/etc/ssl/certs/ca-bundle.crt')
			->and($options['ssl']['crypto_method'])->toBeInt();
	});

	it('matches golden exponential backoff schedule', function () {
		$last = 1_700_000_000;

		expect(mikrotik_poll_backoff_due(0, $last, $last + 1))->toBeTrue()
			->and(mikrotik_poll_backoff_due(1, $last, $last + 59))->toBeFalse()
			->and(mikrotik_poll_backoff_due(1, $last, $last + 60))->toBeTrue()
			->and(mikrotik_poll_backoff_due(2, $last, $last + 119))->toBeFalse()
			->and(mikrotik_poll_backoff_due(2, $last, $last + 120))->toBeTrue()
			->and(mikrotik_poll_backoff_due(10, $last, $last + 3599))->toBeFalse()
			->and(mikrotik_poll_backoff_due(10, $last, $last + 3600))->toBeTrue();
	});

	it('matches golden device dataset output', function () {
		$devices = [
			['host_id' => 10, 'hostname' => 'gw-1.example.net', 'description' => 'Gateway 1', 'site_id' => 2, 'status' => 'up', 'failures' => 0],
			['host_id' => 11, 'hostname' => 'gw-2.example.net', 'description' => 'Gateway 2', 'site_id' => 3, 'status' => 'down', 'failures' => 3],
		];

		expect(mikrotik_device_dataset($devices, ['site_id' => 2]))->toBe([
			[
				'host_id'     => 10,
				'hostname'    => 'gw-1.example.net',
				'description' => 'Gateway 1',
				'site_id'     => 2,
				'status'      => 'up',
				'status_pill' => '<span class=\'deviceStatus deviceUp\' title=\'Gateway 1\'>Up</span>',
				'failures'    => 0,
			],
		]);
	});
});

describe('Golden records: setup.php pure helpers', function () {
	it('matches golden setting builders, API port resolver, and navigation map', function () {
		expect(mikrotik_spacer_setting('General'))->toBe([
			'friendly_name' => 'General',
			'method'        => 'spacer',
		]);

		expect(mikrotik_checkbox_setting('Enable', 'Turn on polling', 'on'))->toBe([
			'friendly_name' => 'Enable',
			'description'   => 'Turn on polling',
			'method'        => 'checkbox',
			'default'       => 'on',
		]);

		expect(mikrotik_drop_setting('Frequency', 'Poll interval', [60 => '1 Minute'], '60'))->toBe([
			'friendly_name' => 'Frequency',
			'description'   => 'Poll interval',
			'method'        => 'drop_array',
			'default'       => '60',
			'array'         => [60 => '1 Minute'],
		]);

		expect(mikrotik_api_port(['ssl' => 'on', 'port' => 0]))->toBe(8729)
			->and(mikrotik_api_port(['ssl' => '', 'port' => 0]))->toBe(8728)
			->and(mikrotik_api_port(['ssl' => 'on', 'port' => 9729]))->toBe(9729);

		$nav = mikrotik_draw_navigation_text([]);
		expect($nav['mikrotik.php:'])->toBe([
			'title'   => 'MikroTik',
			'mapping' => '',
			'url'     => 'mikrotik.php',
			'level'   => '0',
		]);
	});
});
