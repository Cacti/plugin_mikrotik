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

describe('Fuzz tests: mikrotik_rest_endpoint()', function () {
	it('rejects 100+ malformed hosts, ports, and paths without throwing', function () {
		mikrotik_test_seed(20260404);

		$bad_hosts = [
			'',
			' ',
			"\0",
			"router\0.local",
			"router\n.local",
			"router\r.local",
			"router\t.local",
			'router .local',
			'user@router.local',
			'router.local/path',
			'router.local:443',
			'router.local?x=1',
			'router.local#frag',
			'[]',
			'[not-ipv6]',
			str_repeat('a', 260),
		];

		foreach ($bad_hosts as $host) {
			expect(mikrotik_rest_endpoint($host, 443, '/rest/system/resource', true))->toBeNull();
		}

		for ($i = 0; $i < 60; $i++) {
			$ctrl = chr(mikrotik_test_rand(0, 32));
			expect(mikrotik_rest_endpoint('router' . $ctrl . '.local', 443, '/rest/system/resource', true))->toBeNull();
			expect(mikrotik_rest_endpoint('router.local', 443, '/rest/' . $ctrl . 'system', true))->toBeNull();
		}

		$bad_ports = [-100, -1, 0, 65536, 70000, PHP_INT_MIN, PHP_INT_MAX];
		foreach ($bad_ports as $port) {
			expect(mikrotik_rest_endpoint('192.0.2.1', $port, '/rest/system/resource', true))->toBeNull();
		}

		for ($i = 0; $i < 30; $i++) {
			expect(mikrotik_rest_endpoint('192.0.2.1', 443, '/rest\\evil\\' . $i, true))->toBeNull();
		}
	});
});

describe('Fuzz tests: mikrotik_tls_context_options()', function () {
	it('rejects NUL and control characters in ca_file and preserves safe TLS defaults', function () {
		for ($c = 0; $c <= 31; $c++) {
			$path = '/etc/ssl/ca' . chr($c) . '.pem';
			expect(fn () => mikrotik_tls_context_options(true, $path))->toThrow(InvalidArgumentException::class);
		}

		expect(fn () => mikrotik_tls_context_options(false, "/etc/ssl/ca\x7F.pem"))
			->toThrow(InvalidArgumentException::class);

		for ($i = 0; $i < 20; $i++) {
			$verify = ($i % 2 === 0);
			$opts   = mikrotik_tls_context_options($verify, '');
			expect($opts['ssl']['verify_peer'])->toBe($verify)
				->and($opts['ssl']['verify_peer_name'])->toBe($verify)
				->and($opts['ssl']['allow_self_signed'])->toBeFalse();
		}
	});
});

describe('Fuzz tests: mikrotik_status_pill()', function () {
	it('escapes XSS payloads, quotes, NULs, and control characters across 100+ inputs', function () {
		mikrotik_test_seed(20260405);

		$payloads = [
			'<script>alert(1)</script>',
			'<img src=x onerror=alert(1)>',
			'\' onmouseover=\'alert(1)',
			'" onclick="alert(1)',
			"bad\0label",
			"ctrl\x07\x1Blabel",
			'&lt;already&gt;',
		];

		for ($i = 0; $i < 100; $i++) {
			$payload = $payloads[$i % count($payloads)] . '-' . chr(mikrotik_test_rand(65, 90)) . $i;
			$state   = ($i % 3 === 0) ? 'up' : (($i % 3 === 1) ? '<script>' : 'unknown_state_' . $i);

			$pill = mikrotik_status_pill($payload, $state, $payload);

			expect($pill)->not->toContain('<script>')
				->and($pill)->not->toContain('<img ')
				->and($pill)->toStartWith('<span class=\'deviceStatus ')
				->and($pill)->toEndWith('</span>');

			if ($state !== 'up') {
				expect($pill)->toContain('deviceUnknown');
			}
		}
	});
});
