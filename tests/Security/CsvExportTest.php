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
 * The DNS cache and address list CSV exports. Their values come from the
 * router and, for DNS, from whatever names its clients resolve, so a cell
 * must not break out of its column or run as a spreadsheet formula.
 */

mikrotik_test_load_functions('mikrotik.php', ['mikrotik_csv_line', 'mikrotik_csv_export']);

test('quotes every cell and doubles embedded quotes', function () {
	expect(mikrotik_csv_line(['a', 'b"c', 'd,e']))->toBe('"a","b""c","d,e"' . PHP_EOL);
});

test('neutralises cells a spreadsheet would evaluate as formulas', function () {
	$line = mikrotik_csv_line(['=HYPERLINK("http://x")', '+1+cmd|\' /C calc\'!A0', '-2+3', '@SUM(A1)', "\tx", 'ok']);

	expect(str_getcsv(trim($line), ',', '"', ''))->toBe([
		"'=HYPERLINK(\"http://x\")",
		"'+1+cmd|' /C calc'!A0",
		"'-2+3",
		"'@SUM(A1)",
		"'\tx",
		'ok',
	]);
});

test('leaves numbers alone, including negative ones', function () {
	expect(mikrotik_csv_line([300, '-1', '0']))->toBe('"300","-1","0"' . PHP_EOL);
});

test('exports the header and every column in the same order', function () {
	$display_text = [
		'description'      => ['display' => 'Description'],
		'dns.type'         => ['display' => 'Type'],
		'dns.static'       => ['display' => 'Static'],
		'dns.last_updated' => ['display' => 'Last Updated'],
	];

	$csv = mikrotik_csv_export($display_text, [
		['description' => 'router', 'type' => 'TXT', 'static' => 'false', 'last_updated' => '2026-12-11 10:00:00'],
	]);

	expect($csv)->toBe(
		'"Description","Type","Static","Last Updated"' . PHP_EOL .
		'"router","TXT","false","2026-12-11 10:00:00"' . PHP_EOL
	);
});
