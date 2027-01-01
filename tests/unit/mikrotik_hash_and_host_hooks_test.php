<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for mikrotik_template_by_hash(), mikrotik_data_query_by_hash(),
 * mikrotik_host_save(), and mikrotik_host_delete() in setup.php.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
});

beforeEach(function () {
	mikrotik_test_reset_db_mocks();
	mikrotik_test_mock_db('db_column_exists', 'plugin_mikrotik_credentials.port', true);
	$GLOBALS['__test_db_calls'] = array();
	$GLOBALS['__test_messages'] = array();
	test_set_request(array());
});

it('requires administrator opt-in before disabling API certificate verification', function () {
	mikrotik_config_settings();
	$setting = $GLOBALS['settings']['mikrotik']['mikrotik_api_allow_unverified_tls'];

	expect($setting['method'])->toBe('checkbox')
		->and($setting['default'])->toBe('');
});

it('looks up a graph template id by its hash', function () {
	mikrotik_test_mock_db('db_fetch_cell_prepared', function ($sql, $params) {
		return strpos($sql, 'graph_templates WHERE hash = ?') !== false && $params === array("abc'123");
	}, '42');

	expect(mikrotik_template_by_hash("abc'123"))->toBe('42');
});

it('reports the ssl port unavailable when the hostname is empty', function () {
	expect(mikrotik_ssl_port_available(''))->toBeFalse();
	expect(mikrotik_ssl_port_available('   '))->toBeFalse();
});

it('looks up a data query id by its hash', function () {
	mikrotik_test_mock_db('db_fetch_cell_prepared', function ($sql, $params) {
		return strpos($sql, 'snmp_query WHERE hash = ?') !== false && $params === array("abc'123");
	}, '7');

	expect(mikrotik_data_query_by_hash("abc'123"))->toBe('7');
});

it('saves credentials only when the mikrotik_user field was submitted', function () {
	$data = mikrotik_host_save(array('host_id' => 5));

	expect($GLOBALS['__test_db_calls'])->toBeEmpty();
	expect($data)->toBe(array('host_id' => 5));

	set_request_var('mikrotik_user', 'admin');
	set_request_var('mikrotik_password', 'secret');

	mikrotik_host_save(array('host_id' => 5));

	expect($GLOBALS['__test_db_calls'])->toHaveCount(1);
	expect($GLOBALS['__test_db_calls'][0]['sql'])->toContain('REPLACE INTO plugin_mikrotik_credentials');
	expect($GLOBALS['__test_db_calls'][0]['params'])->toBe(array(5, 'admin', 'secret', '', 0));
});

it('persists the ssl preference when the SSL dropdown is set to on', function () {
	set_request_var('mikrotik_user', 'admin');
	set_request_var('mikrotik_password', 'secret');
	set_request_var('mikrotik_ssl', 'on');

	mikrotik_host_save(array('host_id' => 5));

	expect($GLOBALS['__test_db_calls'])->toHaveCount(1);
	expect($GLOBALS['__test_db_calls'][0]['params'])->toBe(array(5, 'admin', 'secret', 'on', 0));
});

it('persists a valid API port and stores 0 for an empty or invalid one', function () {
	set_request_var('mikrotik_user', 'admin');
	set_request_var('mikrotik_password', 'secret');

	foreach (['18728' => 18728, ' 8080 ' => 8080, '' => 0, '70000' => 0, '-1' => 0, 'abc' => 0] as $submitted => $stored) {
		$GLOBALS['__test_db_calls'] = array();
		$GLOBALS['__test_messages'] = array();
		set_request_var('mikrotik_port', (string) $submitted);

		mikrotik_host_save(array('host_id' => 5));

		expect($GLOBALS['__test_db_calls'][0]['sql'])->toContain('`port`');
		expect($GLOBALS['__test_db_calls'][0]['params'][4])->toBe($stored);

		// only a value that was entered but rejected is reported
		$rejected = in_array((string) $submitted, ['70000', '-1', 'abc'], true);

		expect($GLOBALS['__test_messages'])->toHaveCount($rejected ? 1 : 0);

		if ($rejected) {
			expect($GLOBALS['__test_messages'][0]['id'])->toBe('mikrotik_port');
			expect($GLOBALS['__test_messages'][0]['level'])->toBe(MESSAGE_LEVEL_WARN);
		}
	}
});

it('saves credentials without the API port before the 3.6 upgrade adds its column', function () {
	mikrotik_test_reset_db_mocks();

	set_request_var('mikrotik_user', 'admin');
	set_request_var('mikrotik_password', 'secret');
	set_request_var('mikrotik_port', '8080');

	mikrotik_host_save(array('host_id' => 5));

	expect($GLOBALS['__test_db_calls'])->toHaveCount(1);
	expect($GLOBALS['__test_db_calls'][0]['sql'])->not->toContain('`port`');
	expect($GLOBALS['__test_db_calls'][0]['params'])->toBe(array(5, 'admin', 'secret', ''));
});

it('keeps the stored password when the password field is submitted blank', function () {
	mikrotik_test_mock_db('db_fetch_row_prepared', 'plugin_mikrotik_credentials', array('user' => 'admin', 'password' => 'storedsecret', 'ssl' => '', 'port' => '0'));

	set_request_var('mikrotik_user', 'admin');
	set_request_var('mikrotik_password', '');

	mikrotik_host_save(array('host_id' => 5));

	expect($GLOBALS['__test_db_calls'])->toHaveCount(1);
	expect($GLOBALS['__test_db_calls'][0]['sql'])->toContain('REPLACE INTO plugin_mikrotik_credentials');
	expect($GLOBALS['__test_db_calls'][0]['params'])->toBe(array(5, 'admin', 'storedsecret', '', 0));
});

it('asks for the password again when the API connection changed', function (array $stored, array $request, string $password, string $hostname) {
	mikrotik_test_mock_db('db_column_exists', 'plugin_mikrotik_credentials.hostname', true);
	mikrotik_test_mock_db('db_fetch_cell_prepared', 'SELECT hostname FROM host', 'router.example');
	mikrotik_test_mock_db('db_fetch_row_prepared', 'plugin_mikrotik_credentials', $stored + array('user' => 'admin', 'password' => 'storedsecret', 'ssl' => '', 'port' => '0', 'hostname' => 'router.example'));

	foreach ($request + array('mikrotik_user' => 'admin', 'mikrotik_password' => '', 'mikrotik_ssl' => '', 'mikrotik_port' => '0') as $name => $value) {
		set_request_var($name, $value);
	}

	mikrotik_host_save(array('host_id' => 5));

	$params = $GLOBALS['__test_db_calls'][0]['params'];

	expect($params[2])->toBe($password)
		->and($params[5])->toBe($hostname)
		->and(array_column($GLOBALS['__test_messages'], 'id'))->toBe($hostname === '' ? array('mikrotik_password') : array());
})->with([
	'nothing changed'                    => array(array(), array(), 'storedsecret', 'router.example'),
	'the default port is written out'    => array(array(), array('mikrotik_port' => '8728'), 'storedsecret', 'router.example'),
	'the case of the address'            => array(array('hostname' => 'Router.Example'), array(), 'storedsecret', 'router.example'),
	'another address'                    => array(array('hostname' => 'old.example'), array(), '', ''),
	'another port'                       => array(array(), array('mikrotik_port' => '9000'), '', ''),
	'another user'                       => array(array(), array('mikrotik_user' => 'other'), '', ''),
	'SSL turned off'                     => array(array('ssl' => 'on'), array(), '', ''),
	'still waiting for the password'     => array(array('password' => '', 'hostname' => ''), array(), '', ''),
	'the password is entered'            => array(array('hostname' => 'old.example'), array('mikrotik_password' => 'new'), 'new', 'router.example'),
	'the user has no password'           => array(array('password' => '', 'hostname' => 'old.example'), array(), '', 'router.example'),
	'the address is not known yet'       => array(array('hostname' => null), array(), 'storedsecret', 'router.example'),
	'the user is removed'                => array(array(), array('mikrotik_user' => ''), '', 'router.example'),
]);

it('adds no API fields to the form of a device of another type', function () {
	global $fields_host_edit;

	$fields_host_edit = array('hostname' => array('method' => 'textbox'));
	set_request_var('id', 5);
	mikrotik_test_mock_db('db_fetch_cell', 'host_template', '3');

	mikrotik_host_top();

	expect(array_keys($fields_host_edit))->toBe(array('hostname'));
});

it('updates the stored password when a new value is provided', function () {
	mikrotik_test_mock_db('db_fetch_row_prepared', 'plugin_mikrotik_credentials', array('user' => 'admin', 'password' => 'storedsecret', 'ssl' => '', 'port' => '0'));

	set_request_var('mikrotik_user', 'admin');
	set_request_var('mikrotik_password', 'newsecret');

	mikrotik_host_save(array('host_id' => 5));

	expect($GLOBALS['__test_db_calls'])->toHaveCount(1);
	expect($GLOBALS['__test_db_calls'][0]['params'])->toBe(array(5, 'admin', 'newsecret', '', 0));
});

it('deletes credentials for every host id passed', function () {
	$data = mikrotik_host_delete(array(3, 4));

	expect($GLOBALS['__test_db_calls'])->toHaveCount(1);
	expect($GLOBALS['__test_db_calls'][0]['fn'])->toBe('db_execute_prepared');
	expect($GLOBALS['__test_db_calls'][0]['sql'])->toContain('WHERE host_id IN(?,?)');
	expect($GLOBALS['__test_db_calls'][0]['params'])->toBe(array(3, 4));
	expect($data)->toBe(array(3, 4));
});
