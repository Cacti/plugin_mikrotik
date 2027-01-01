<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for mikrotik_check_upgrade()'s version-drift path in
 * setup.php, including the upgrade-time manifest prune
 * (mikrotik_prune_files()).
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
});

beforeEach(function () {
	$GLOBALS['__test_db_calls']    = array();
	$GLOBALS['__test_db_fixtures'] = array();
	unset($GLOBALS['__test_current_page']);
});

it('runs the schema upgrade and prune, then updates plugin_config on a version drift', function () {
	$GLOBALS['__test_current_page'] = 'plugins.php';
	mikrotik_test_mock_db('db_fetch_cell', 'plugin_config', '0.0.0');

	// Sandbox base_path so plugin_mikrotik_version() reads a temp INFO and the
	// upgrade-time prune runs against a temp tree, never the real checkout.
	$restore = $GLOBALS['config']['base_path'];
	$base    = sys_get_temp_dir() . '/mikrotik-upg-' . uniqid();
	mkdir($base . '/plugins/mikrotik', 0777, true);
	file_put_contents($base . '/plugins/mikrotik/INFO', "[info]\nversion = 9.9.9\nname = mikrotik\nlongname = MikroTik\nauthor = x\nhomepage = x\n");
	$GLOBALS['config']['base_path'] = $base;

	try {
		mikrotik_check_upgrade();
	} finally {
		$GLOBALS['config']['base_path'] = $restore;
		unset($GLOBALS['__test_current_page']);
	}

	$updates = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared' && stripos($call['sql'], 'UPDATE plugin_config') !== false;
	}));

	expect($updates)->toHaveCount(1);

	$source_alters = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute' && stripos($call['sql'], 'ALTER TABLE plugin_mikrotik_mac2hostname ADD COLUMN `source`') !== false;
	});

	expect($source_alters)->toHaveCount(1);
});

it('adds the API port column and makes the uncollected wireless fields default to NULL on upgrade', function () {
	$GLOBALS['__test_current_page'] = 'plugins.php';
	mikrotik_test_mock_db('db_fetch_cell', 'plugin_config', '0.0.0');
	mikrotik_test_mock_db('db_table_exists', 'plugin_mikrotik_wireless_registrations', true);
	mikrotik_test_mock_db('db_table_exists', 'plugin_mikrotik_wireless_aps', true);

	$restore = $GLOBALS['config']['base_path'];
	$base    = sys_get_temp_dir() . '/mikrotik-upg-' . uniqid();
	mkdir($base . '/plugins/mikrotik', 0777, true);
	file_put_contents($base . '/plugins/mikrotik/INFO', "[info]\nversion = 9.9.9\nname = mikrotik\nlongname = MikroTik\nauthor = x\nhomepage = x\n");
	$GLOBALS['config']['base_path'] = $base;

	try {
		mikrotik_check_upgrade();
	} finally {
		$GLOBALS['config']['base_path'] = $restore;
		unset($GLOBALS['__test_current_page']);
	}

	$sql = implode("\n", array_column(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute';
	}), 'sql'));

	expect($sql)->toContain('ALTER TABLE plugin_mikrotik_credentials ADD COLUMN `port`');
	expect($sql)->toContain('MODIFY `TxStrengthCh0` int(11) NULL DEFAULT NULL');
	expect($sql)->toContain('MODIFY `TxStrength` int(11) NULL DEFAULT NULL');
	expect($sql)->toContain('MODIFY `apOverallTxCCQ` int(11) NULL DEFAULT NULL');
});

/**
 * Runs the upgrade from version 0.0.0 in a sandbox, so the plugin's own INFO
 * file is not read and the upgrade cannot remove files from the checkout.
 *
 * @return array The recorded database calls.
 */
function mikrotik_test_run_upgrade(): array {
	$GLOBALS['__test_current_page'] = 'plugins.php';
	mikrotik_test_mock_db('db_fetch_cell', 'plugin_config', '0.0.0');

	$restore = $GLOBALS['config']['base_path'];
	$base    = sys_get_temp_dir() . '/mikrotik-upg-' . uniqid();
	mkdir($base . '/plugins/mikrotik', 0777, true);
	file_put_contents($base . '/plugins/mikrotik/INFO', "[info]\nversion = 9.9.9\nname = mikrotik\nlongname = MikroTik\nauthor = x\nhomepage = x\n");
	$GLOBALS['config']['base_path'] = $base;

	try {
		mikrotik_check_upgrade();
	} finally {
		$GLOBALS['config']['base_path'] = $restore;
		unset($GLOBALS['__test_current_page']);
	}

	return $GLOBALS['__test_db_calls'];
}

it('moves the device removal handler to the hook Cacti calls on upgrade', function () {
	$GLOBALS['__test_hook_calls'] = array();

	$calls = mikrotik_test_run_upgrade();

	expect($GLOBALS['__test_hook_calls'])->toBe(array(
		array('plugin' => 'mikrotik', 'hook' => 'device_remove', 'function' => 'mikrotik_host_delete', 'file' => 'setup.php'),
	));

	expect(implode("\n", array_column($calls, 'sql')))->toContain('DELETE FROM plugin_hooks WHERE name = "mikrotik" AND hook = "host_delete"');
});
