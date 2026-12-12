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
 * Graphs view request validation (issue #97). Cacti develop's
 * html_graph_validate_preview_request_vars() crashed on PHP 8 with
 * "filter_var(): Option must be a valid callback", and its '-1' page size
 * produced a negative LIMIT, so the plugin validates its own variables.
 */

if (!defined('FILTER_VALIDATE_IS_REGEX')) {
	define('FILTER_VALIDATE_IS_REGEX', 99999);
}

if (!defined('FILTER_VALIDATE_IS_NUMERIC_LIST')) {
	define('FILTER_VALIDATE_IS_NUMERIC_LIST', 100001);
}

mikrotik_test_load_functions('mikrotik.php', [
	'mikrotik_graph_preview_filters',
	'mikrotik_graph_preview_page_size',
	'mikrotik_graph_preview_columns',
	'mikrotik_graph_preview_template_ids',
]);

beforeEach(function () {
	$GLOBALS['__test_user_settings'] = [];
});

test('#97: no Graphs view filter hands filter_var() a callback it cannot run', function () {
	foreach (mikrotik_graph_preview_filters() as $variable => $options) {
		expect($options['filter'])->not->toBe(FILTER_CALLBACK, $variable)
			->and($options)->not->toHaveKey('filter_options');

		if ($options['filter'] === FILTER_VALIDATE_REGEXP) {
			// validate_store_request_vars() passes 'options' straight to filter_var()
			expect(filter_var($options['default'], FILTER_VALIDATE_REGEXP, $options['options']))->toBe($options['default']);
		}
	}
});

test('the thumbnails and style filters reject anything else', function () {
	$filters = mikrotik_graph_preview_filters();

	expect(filter_var('true', FILTER_VALIDATE_REGEXP, $filters['thumbnails']['options']))->toBe('true')
		->and(filter_var('true<script>', FILTER_VALIDATE_REGEXP, $filters['thumbnails']['options']))->toBeFalse()
		->and(filter_var('selective', FILTER_VALIDATE_REGEXP, $filters['style']['options']))->toBe('selective')
		->and(filter_var('other', FILTER_VALIDATE_REGEXP, $filters['style']['options']))->toBeFalse();
});

test('#97: a -1 or out of range page size falls back to the preview default', function () {
	$GLOBALS['__test_user_settings']['preview_graphs_per_page'] = 16;

	expect(mikrotik_graph_preview_page_size('-1'))->toBe(16)
		->and(mikrotik_graph_preview_page_size('0'))->toBe(16)
		->and(mikrotik_graph_preview_page_size('5000'))->toBe(16)
		->and(mikrotik_graph_preview_page_size('24'))->toBe(24);

	$GLOBALS['__test_user_settings']['preview_graphs_per_page'] = '-1';

	expect(mikrotik_graph_preview_page_size('-1'))->toBe(20);
});

test('the column count stays within 1 to 6', function () {
	$GLOBALS['__test_user_settings']['num_columns'] = 3;

	expect(mikrotik_graph_preview_columns('9'))->toBe(3)
		->and(mikrotik_graph_preview_columns('4'))->toBe(4);

	$GLOBALS['__test_user_settings']['num_columns'] = 0;

	expect(mikrotik_graph_preview_columns('-1'))->toBe(2);
});

test('the template selection keeps only positive ids', function () {
	expect(mikrotik_graph_preview_template_ids('-1'))->toBe([])
		->and(mikrotik_graph_preview_template_ids('0'))->toBe([])
		->and(mikrotik_graph_preview_template_ids('-1,12,7,12'))->toBe([12, 7])
		->and(mikrotik_graph_preview_template_ids('5) OR (1=1'))->toBe([]);
});
