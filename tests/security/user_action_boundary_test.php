<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

mikrotik_test_load_functions('mikrotik_users.php', [
	'form_actions',
	'mikrotik_users_key',
	'mikrotik_users_is_key',
	'mikrotik_users_from_keys',
]);

/**
 * Runs one step of the Users page in a separate PHP process.
 *
 * Every function of mikrotik_users.php is loaded next to stubs of the Cacti
 * core functions it calls. form_alternate_row() and form_checkbox_cell()
 * print their markup as Cacti core does, the stored user names answer the
 * page's lookups by exact match, and the prepared statements are recorded.
 *
 * @param string               $step    render, confirm or submit
 * @param array<string, mixed> $request The request variables
 * @param array<string, mixed> $post    The parsed POST fields
 * @param array<int, string>   $stored  The names in plugin_mikrotik_users
 *
 * @return array{output: string, calls: array<int, array{0: string, 1: array<int, mixed>}>}
 */
function mikrotik_users_test_step(string $step, array $request, array $post, array $stored): array {
	preg_match_all('/^function \w+\(.*?^\}/ms', plugin_test_read_source('mikrotik_users.php'), $matches);

	$script = '<?php
		$request = ' . var_export($request, true) . ';
		$stored  = ' . var_export($stored, true) . ';
		$_POST   = ' . var_export($post, true) . ';
		$_SERVER["REQUEST_METHOD"] = "POST";
		$GLOBALS["calls"] = [];
		$user_actions = [1 => "Delete"];
		$item_rows    = [];
		const MAX_DISPLAY_PAGES = 5;
		function get_request_var($name) { global $request; return $request[$name] ?? ""; }
		function get_filter_request_var($name, $filter = FILTER_VALIDATE_INT, $options = []) { return get_request_var($name); }
		function isset_request_var($name) { global $request; return isset($request[$name]); }
		function set_request_var($name, $value) { global $request; $request[$name] = $value; }
		function validate_store_request_vars($filters, $session) {}
		function read_config_option($name) { return 30; }
		function cacti_sizeof($v) { return is_array($v) ? count($v) : 0; }
		function html_escape($s) { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_HTML5, "UTF-8", false); }
		function sanitize_search_string($s) { return $s; }
		function filter_value($s, $f) { return html_escape($s); }
		function __($s, ...$a) { return $s; }
		function __esc($s, ...$a) { return html_escape($s); }
		function plugin_mikrotik_csp_nonce() { return ""; }
		function top_header() {} function bottom_footer() {}
		function html_start_box(...$a) {} function html_end_box(...$a) {}
		function html_nav_bar(...$a) { return ""; } function html_header_sort_checkbox(...$a) {}
		function form_start(...$a) {} function form_end() {} function draw_actions_dropdown($a) {}
		function form_selectable_cell(...$a) {} function form_end_row() {}
		function get_order_string() { return ""; }
		function db_qstr($s) { return "\'" . addslashes($s) . "\'"; }
		function db_fetch_cell($sql) { global $stored; return count($stored); }
		function db_fetch_assoc($sql) {
			global $stored;
			return array_map(function ($name) {
				return ["name" => $name, "domain" => "", "userType" => "0", "last_seen" => "", "present" => "1"];
			}, $stored);
		}
		function form_alternate_row($row_id = "", $light = false) { print "<tr id=\'$row_id\'>"; }
		function form_checkbox_cell($title, $id) {
			print "<input type=\'checkbox\' title=\'" . html_escape($title) . "\' id=\'chk_" . $id . "\' name=\'chk_" . $id . "\'>\n";
		}
		function mikrotik_data_query_by_hash($hash) { return 1; }
		function db_fetch_assoc_prepared($sql, $params) {
			global $stored;
			$GLOBALS["calls"][] = [$sql, $params];
			if (strpos($sql, "plugin_mikrotik_users") === false) {
				return [];
			}
			return array_map(function ($name) { return ["name" => $name]; }, array_values(array_intersect($stored, $params)));
		}
		function api_data_source_remove_multi($ids) {} function api_graph_remove_multi($ids) {}
		function db_execute_prepared($sql, $params) { $GLOBALS["calls"][] = [$sql, $params]; return true; }
		ob_start();
		register_shutdown_function(function () { echo json_encode(["output" => ob_get_clean(), "calls" => $GLOBALS["calls"]]); });
		' . implode("\n", $matches[0]) . '
		' . ($step === 'render' ? 'mikrotik_user();' : 'form_actions();');

	$file = tempnam(sys_get_temp_dir(), 'mikrotik-users-');

	try {
		file_put_contents($file, $script);
		exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1', $output, $status);
		expect($status)->toBe(0, implode("\n", $output));

		return json_decode(implode("\n", $output), true);
	} finally {
		unlink($file);
	}
}

beforeEach(function () {
	mikrotik_test_reset_db_mocks();
	$GLOBALS['__test_db_calls'] = [];
	$GLOBALS['__test_request']  = [];
	http_response_code(200);
});

afterEach(function () {
	unset($_SERVER['REQUEST_METHOD']);
	$GLOBALS['__test_request'] = [];
	http_response_code(200);
});

it('refuses non-POST actions before querying or deleting records', function ($method) {
	$_SERVER['REQUEST_METHOD'] = $method;
	$GLOBALS['__test_request'] = ['selected_items' => bin2hex('ALICE'), 'drp_action' => '1'];
	form_actions();
	expect(http_response_code())->toBe(405);
	expect($GLOBALS['__test_db_calls'])->toBe([]);
})->with(['GET', 'HEAD', 'PUT', '']);

it('rejects selections that are not user keys before database access', function ($selection) {
	$lookups = 0;
	mikrotik_test_mock_db('db_fetch_assoc_prepared', function () use (&$lookups) {
		$lookups++;

		return true;
	}, []);
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$GLOBALS['__test_request'] = ['selected_items' => $selection, 'drp_action' => '1'];
	form_actions();
	expect(http_response_code())->toBe(400);
	expect($lookups)->toBe(0);
	expect($GLOBALS['__test_db_calls'])->toBe([]);
})->with([
	'serialized array'   => [serialize(['ALICE'])],
	'serialized object'  => [serialize([new stdClass()])],
	'raw name'           => ['alice'],
	'odd length'         => ['616c696365a'],
	'uppercase hex'      => ['414C494345'],
	'empty key'          => [bin2hex('alice') . ','],
	'trailing newline'   => [bin2hex('alice') . "\n"],
	'array'              => [[bin2hex('alice')]],
]);

it('encodes any user name as a reversible field name safe key', function ($name) {
	$key = mikrotik_users_key($name);
	expect($key)->toMatch('/^[0-9a-f]+$/');
	expect(mikrotik_users_is_key($key))->toBeTrue();
	expect(hex2bin($key))->toBe($name);
})->with(['alice', 'user@realm', 'first.last', 'a-b', 'a b', 'back\\slash', '<b>"Q\'&</b>', 'ALICE']);

it('keeps only the selected names that are stored', function () {
	$bound = null;
	mikrotik_test_mock_db('db_fetch_assoc_prepared', 'plugin_mikrotik_users', function ($sql, $params) use (&$bound) {
		$bound = $params;

		return [['name' => 'a b'], ['name' => 'user@realm']];
	});
	$keys = array_map('mikrotik_users_key', ['user@realm', 'a b', 'a b', 'ghost']);
	expect(mikrotik_users_from_keys($keys))->toBe(['user@realm', 'a b']);
	expect($bound)->toBe(['user@realm', 'a b', 'ghost']);
	expect(mikrotik_users_from_keys([]))->toBe([]);
});

it('selects, confirms and deletes a user whatever its name holds', function ($name) {
	$stored = [$name, 'KEEPUSER'];
	$page   = mikrotik_users_test_step('render', ['rows' => '-1', 'page' => '1'], [], $stored)['output'];

	preg_match_all("/<input type='checkbox' title='([^']*)' id='[^']*' name='([^']*)'>/", $page, $boxes, PREG_SET_ORDER);
	$fields = [];

	foreach ($boxes as $box) {
		$fields[html_entity_decode($box[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')] = $box[2];
	}

	// The title is escaped once, so one decode gives the stored name back.
	expect(array_keys($fields))->toBe($stored);

	// PHP builds $_POST from the browser's form body, rewriting dots and spaces.
	parse_str(http_build_query([$fields[$name] => 'on']), $post);

	$confirm = mikrotik_users_test_step('confirm', ['drp_action' => '1'], $post, $stored)['output'];
	expect($confirm)->toContain('<li>' . htmlspecialchars($name, ENT_QUOTES | ENT_HTML5, 'UTF-8', false) . '</li>');
	expect(preg_match("/name='selected_items' value='([^']*)'/", $confirm, $hidden))->toBe(1);

	$calls = mikrotik_users_test_step('submit', [
		'selected_items' => html_entity_decode($hidden[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
		'drp_action'     => '1',
	], [], $stored)['calls'];

	$delete = end($calls);
	expect($delete[0])->toContain('DELETE FROM plugin_mikrotik_users');
	expect($delete[1])->toBe([$name]);
	expect($calls[1][1])->toBe([$name, 1]);
	expect($calls[2][1])->toBe([$name, 1]);
})->with(['alice', 'user@realm', 'first.last', 'a-b', 'a b', 'back\\slash', '<b>"Q\'&</b>']);

it('binds every selected name as a parameter when removing users', function () {
	$names = ['ALICE-SALES', "x') OR SLEEP(5) OR ('1"];
	$calls = mikrotik_users_test_step('submit', [
		'selected_items' => implode(',', array_map('bin2hex', $names)),
		'drp_action'     => '1',
	], [], $names)['calls'];

	expect($calls)->toHaveCount(4);

	foreach ($calls as [$sql, $params]) {
		expect($sql)->toContain('IN (?,?)')->not->toContain('SLEEP');
	}
	expect($calls[0][1])->toBe($names);
	expect($calls[1][1])->toBe([...$names, 1]);
	expect($calls[2][1])->toBe([...$names, 1]);
	expect($calls[3][1])->toBe($names);
});

it('does not build the removal queries with array_to_sql_or()', function () {
	expect(plugin_test_read_source('mikrotik_users.php'))->not->toContain('array_to_sql_or($selected_items');
});
