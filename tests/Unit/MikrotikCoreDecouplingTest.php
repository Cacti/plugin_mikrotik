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

it('negotiates core capabilities and checks sql_save results cleanly', function () {
	expect(mikrotik_core_supports('unknown_cap'))->toBeBool()
		->and(mikrotik_sql_save_ok(12))->toBeTrue()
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
