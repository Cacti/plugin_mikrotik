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

describe('Property tests: mikrotik_poll_backoff_due()', function () {
	it('is monotonic in failures and time and respects base/max bounds across 80 seeded trials', function () {
		mikrotik_test_seed(20260401);

		for ($i = 0; $i < 80; $i++) {
			$failures     = mikrotik_test_rand(1, 20);
			$base_seconds = mikrotik_test_rand(10, 120);
			$max_seconds  = mikrotik_test_rand($base_seconds, 7200);
			$last_attempt = mikrotik_test_rand(1_700_000_000, 1_700_100_000);
			$elapsed      = mikrotik_test_rand(0, $max_seconds + 500);
			$now          = $last_attempt + $elapsed;

			$due_f     = mikrotik_poll_backoff_due($failures, $last_attempt, $now, $base_seconds, $max_seconds);
			$due_f_inc = mikrotik_poll_backoff_due($failures + 1, $last_attempt, $now, $base_seconds, $max_seconds);

			// Monotonicity in failures: if due at failures + 1, must be due at failures.
			if ($due_f_inc) {
				expect($due_f)->toBeTrue();
			}

			// Monotonicity in time: if due at $now, must remain due later.
			if ($due_f) {
				expect(mikrotik_poll_backoff_due($failures, $last_attempt, $now + mikrotik_test_rand(1, 1000), $base_seconds, $max_seconds))->toBeTrue();
			}

			// Bounds: never due before base_seconds, always due at or after max_seconds.
			expect(mikrotik_poll_backoff_due($failures, $last_attempt, $last_attempt + $base_seconds - 1, $base_seconds, $max_seconds))->toBeFalse();
			expect(mikrotik_poll_backoff_due($failures, $last_attempt, $last_attempt + $max_seconds, $base_seconds, $max_seconds))->toBeTrue();
		}
	});
});

describe('Property tests: mikrotik_rest_endpoint()', function () {
	it('preserves URL invariants across 80 seeded valid endpoints', function () {
		mikrotik_test_seed(20260402);

		$segments = ['rest', 'system', 'resource', 'interface', 'ip', 'address', 'queue', 'simple'];

		for ($i = 0; $i < 80; $i++) {
			$host    = sprintf('10.%d.%d.%d', mikrotik_test_rand(0, 255), mikrotik_test_rand(0, 255), mikrotik_test_rand(1, 254));
			$port    = mikrotik_test_rand(1, 65535);
			$use_tls = (mikrotik_test_rand(0, 1) === 1);
			$path    = $segments[mikrotik_test_rand(0, count($segments) - 1)] . '/' . $segments[mikrotik_test_rand(0, count($segments) - 1)];

			$url = mikrotik_rest_endpoint($host, $port, $path, $use_tls);

			expect($url)->not->toBeNull();
			$parts = parse_url((string) $url);
			expect($parts)->toBeArray()
				->and($parts['scheme'])->toBe($use_tls ? 'https' : 'http')
				->and($parts['host'])->toBe($host)
				->and($parts['port'])->toBe($port)
				->and($parts['path'])->toBe('/' . $path);
		}
	});
});

describe('Property tests: mikrotik_sql_save_ok()', function () {
	it('accepts non-negative numeric IDs and rejects invalid values across 60 seeded trials', function () {
		mikrotik_test_seed(20260403);

		for ($i = 0; $i < 60; $i++) {
			$valid_int = mikrotik_test_rand(0, 1_000_000);
			$bad_int   = -mikrotik_test_rand(1, 1_000_000);

			expect(mikrotik_sql_save_ok($valid_int))->toBeTrue()
				->and(mikrotik_sql_save_ok((string) $valid_int))->toBeTrue()
				->and(mikrotik_sql_save_ok($bad_int))->toBeFalse()
				->and(mikrotik_sql_save_ok(false))->toBeFalse()
				->and(mikrotik_sql_save_ok(null))->toBeFalse()
				->and(mikrotik_sql_save_ok('invalid-' . $i))->toBeFalse();
		}
	});
});
