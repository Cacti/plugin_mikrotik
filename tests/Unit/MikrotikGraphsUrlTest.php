<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for mikrotik_graphs_url_by_template_hashs() in setup.php.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
});

beforeEach(function () {
	mikrotik_test_reset_db_mocks();
});

it('links to a filtered graph list when matching graphs exist', function () {
	mikrotik_test_mock_db('db_fetch_assoc_prepared', 'graph_local', array(array('id' => 3), array('id' => 7)));

	$html = mikrotik_graphs_url_by_template_hashs(array('hash1'));

	expect($html)->toContain('graph_list=3,7');
	expect($html)->toContain('View Graphs');
});

it('binds the hashes, device and search text instead of writing them into the SQL', function () {
	$seen = null;

	mikrotik_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params) use (&$seen) {
		$seen = array($sql, $params);

		return true;
	}, array(array('id' => 5)));

	$html = mikrotik_graphs_url_by_template_hashs(array(2 => 'h1', 9 => "h'2"), 12, "ether'1%x");

	expect($html)->toContain('graph_list=5');
	expect($seen[0])->toContain('gt.hash IN (?, ?)')
		->and($seen[0])->toContain('gl.host_id = ?')
		->and($seen[0])->toContain('gl.snmp_index LIKE ?')
		->and($seen[0])->not->toContain("ether'1")
		->and($seen[0])->not->toContain("h'2");
	expect($seen[1])->toBe(array('h1', "h'2", 12, "%ether'1%x%"));
});

it('leaves the device and search filters out when they are not given', function () {
	$seen = null;

	mikrotik_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params) use (&$seen) {
		$seen = array($sql, $params);

		return true;
	}, array());

	mikrotik_graphs_url_by_template_hashs(array('h1'));

	expect($seen[0])->not->toContain('host_id')
		->and($seen[0])->not->toContain('LIKE');
	expect($seen[1])->toBe(array('h1'));
});

it('renders a skipped-graphs placeholder when no hashes are given', function () {
	$html = mikrotik_graphs_url_by_template_hashs(array());

	expect($html)->toContain('Graphs Skipped by Rule');
});

it('renders a skipped-graphs placeholder when the hash list is null', function () {
	mikrotik_test_mock_db('db_fetch_assoc_prepared', 'graph_local', array(array('id' => 9)));

	$html = mikrotik_graphs_url_by_template_hashs(null);

	expect($html)->toContain('Graphs Skipped by Rule');
	expect($html)->not->toContain('graph_list=');
});

it('renders a skipped-graphs placeholder when no graphs match', function () {
	mikrotik_test_mock_db('db_fetch_assoc_prepared', 'graph_local', array());

	$html = mikrotik_graphs_url_by_template_hashs(array('hash1'));

	expect($html)->toContain('Graphs Skipped by Rule');
});
