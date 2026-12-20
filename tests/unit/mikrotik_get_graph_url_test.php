<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for mikrotik_get_graph_url() in mikrotik.php.
 *
 * mikrotik.php is a UI entry point, so the function under test is isolated
 * out of it (see mikrotik_test_load_function() in tests/bootstrap-unit.php)
 * rather than requiring the whole file.
 */

beforeAll(function () {
	mikrotik_test_load_function('mikrotik.php', 'mikrotik_get_graph_url');
	mikrotik_test_load_function('mikrotik.php', 'mikrotik_get_graph_template_url');
	mikrotik_test_load_function('mikrotik.php', 'mikrotik_graph_templates_from_hashes');
	mikrotik_test_load_function('mikrotik.php', 'mikrotik_host_ids_from_hashes');
});

beforeEach(function () {
	mikrotik_test_reset_db_mocks();
});

it('tolerates a null data query (unset Host MIB setting) without a TypeError', function () {
	// read_config_option('mikrotik_dq_host_cpu') returns null when unset;
	// mikrotik_devices() passes that straight through as $data_query.
	$html = mikrotik_get_graph_url(null, 5, '', '4', false);

	expect($html)->toBe('4');
});

it('shows the select-a-data-query hint for a null data query in image mode', function () {
	$html = mikrotik_get_graph_url(null, 5, '', '', true);

	expect($html)->toContain('Please select Data Query first');
});

it('links to the matching graphs when a data query resolves graphs', function () {
	mikrotik_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params) {
		return strpos($sql, 'gl.snmp_query_id = ?') !== false && $params === array(7, 5);
	}, array(array('id' => 11), array('id' => 12)));

	$html = mikrotik_get_graph_url(7, 5, '', '', true);

	expect($html)->toContain('graph_add=11,12');
	expect($html)->toContain('View Graphs');
});

it('binds the snmp index instead of writing it into the SQL', function () {
	$seen = null;

	mikrotik_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params) use (&$seen) {
		$seen = array($sql, $params);

		return true;
	}, array(array('id' => 4)));

	$html = mikrotik_get_graph_url(7, 5, "ether'1", '', true);

	expect($html)->toContain('graph_add=4');
	expect($seen[0])->toContain('gl.snmp_index IN (?)')
		->and($seen[0])->not->toContain("ether'1");
	expect($seen[1])->toBe(array(7, "ether'1", 5));
});

it('binds the graph template and device of a template graph link', function () {
	$seen = null;

	mikrotik_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params) use (&$seen) {
		$seen = array($sql, $params);

		return true;
	}, array(array('id' => 8)));

	$html = mikrotik_get_graph_template_url(21, 5);

	expect($html)->toContain('graph_add=8');
	expect($seen[0])->toContain('gl.graph_template_id = ?')
		->and($seen[0])->toContain('gl.host_id = ?')
		->and($seen[0])->not->toMatch('/\b(21|5)\b/');
	expect($seen[1])->toBe(array(21, 5));
});

it('binds the template hashes when resolving graph templates and devices', function () {
	$calls = array();

	mikrotik_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params) use (&$calls) {
		$calls[] = array($sql, $params);

		return true;
	}, array(array('id' => 3)));

	expect(mikrotik_graph_templates_from_hashes(array(4 => 'a1', 9 => "b'2")))->toBe(array(3 => 3));
	expect(mikrotik_host_ids_from_hashes(array('c3')))->toBe(array(3 => 3));

	expect($calls[0][0])->toContain('hash IN (?, ?)')
		->and($calls[0][0])->not->toContain('a1');
	expect($calls[0][1])->toBe(array('a1', "b'2"));
	expect($calls[1][0])->toContain('hash IN (?)');
	expect($calls[1][1])->toBe(array('c3'));
});

it('matches nothing for an empty hash list without querying', function () {
	$GLOBALS['__test_db_calls'] = array();

	expect(mikrotik_graph_templates_from_hashes(array()))->toBe(array());
	expect(mikrotik_host_ids_from_hashes(array()))->toBe(array());
	expect($GLOBALS['__test_db_calls'])->toBe(array());
});
