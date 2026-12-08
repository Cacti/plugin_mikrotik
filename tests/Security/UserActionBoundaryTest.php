<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

mikrotik_test_load_function('mikrotik_users.php', 'form_actions');

beforeEach(function () {
	mikrotik_test_reset_db_mocks();
	$GLOBALS['__test_request'] = [];
	http_response_code(200);
});

afterEach(function () {
	unset($_SERVER['REQUEST_METHOD']);
	$GLOBALS['__test_request'] = [];
	http_response_code(200);
});

it('refuses non-POST actions before querying or deleting records', function ($method) {
	$_SERVER['REQUEST_METHOD'] = $method;
	$GLOBALS['__test_request'] = ['selected_items' => serialize(['ALICE']), 'drp_action' => '1'];
	form_actions();
	expect(http_response_code())->toBe(405);
	expect($GLOBALS['__test_db_calls'])->toBe([]);
})->with(['GET', 'HEAD', 'PUT', '']);

it('rejects nested or object selections before database access', function ($selection) {
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$GLOBALS['__test_request'] = ['selected_items' => serialize($selection), 'drp_action' => '1'];
	form_actions();
	expect(http_response_code())->toBe(400);
	expect($GLOBALS['__test_db_calls'])->toBe([]);
})->with([
	[[['ALICE']]],
	[[new stdClass()]],
	[[7]],
]);

it('binds every selected name as a parameter when removing users', function () {
	$source = plugin_test_read_source('mikrotik_users.php');
	preg_match('/^function form_actions\(\): void \{.*?^\}/ms', $source, $match);
	$names  = ['ALICE-SALES', "x') OR SLEEP(5) OR ('1"];
	$script = '<?php $_SERVER["REQUEST_METHOD"] = "POST"; ' .
		'$request = ["selected_items" => ' . var_export(serialize($names), true) . ', "drp_action" => "1"]; ' .
		'function get_request_var($name) { global $request; return $request[$name] ?? null; } ' .
		'function get_filter_request_var($name) { return get_request_var($name); } ' .
		'function isset_request_var($name) { global $request; return isset($request[$name]); } ' .
		'function set_request_var($name, $value) { global $request; $request[$name] = $value; } ' .
		'function cacti_sizeof($v) { return is_array($v) ? count($v) : 0; } ' .
		'function mikrotik_data_query_by_hash($hash) { return 1; } ' .
		'function db_fetch_assoc_prepared($sql, $params) { $GLOBALS["calls"][] = [$sql, $params]; return []; } ' .
		'function api_data_source_remove_multi($ids) {} function api_graph_remove_multi($ids) {} ' .
		'function db_execute_prepared($sql, $params) { $GLOBALS["calls"][] = [$sql, $params]; return true; } ' .
		'register_shutdown_function(function () { echo json_encode($GLOBALS["calls"] ?? null); }); ' .
		$match[0] . ' form_actions();';
	$file = tempnam(sys_get_temp_dir(), 'mikrotik-action-');

	try {
		file_put_contents($file, $script);
		exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file), $output, $status);
		expect($status)->toBe(0);
		$calls = json_decode(implode("\n", $output), true);
		expect($calls)->toHaveCount(3);

		foreach ($calls as [$sql, $params]) {
			expect($sql)->toContain('IN (?,?)')->not->toContain('SLEEP');
		}
		expect($calls[0][1])->toBe([...$names, 1]);
		expect($calls[1][1])->toBe([...$names, 1]);
		expect($calls[2][1])->toBe($names);
	} finally {
		unlink($file);
	}
});

it('does not build the removal queries with array_to_sql_or()', function () {
	expect(plugin_test_read_source('mikrotik_users.php'))->not->toContain('array_to_sql_or($selected_items');
});
