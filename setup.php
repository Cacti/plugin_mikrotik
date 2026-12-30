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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require_once(__DIR__ . '/includes/database.php');

/**
 * Return the CSP nonce attribute for inline <script> tags, safely across
 * Cacti versions. Newer Cacti releases enforce a Content-Security-Policy that
 * requires a per-request nonce on parser-inserted scripts; older releases lack
 * the CactiSecureHeaders class, so this returns an empty string there.
 *
 * @return string The `nonce="..."` attribute when supported, otherwise ''.
 */
function plugin_mikrotik_csp_nonce(): string {
	if (class_exists('CactiSecureHeaders')) {
		return CactiSecureHeaders::getNonceAttribute();
	}

	return '';
}

/**
 * Plugin install hook: registers all of this plugin's Cacti hooks
 * (config arrays/settings, navigation text, poller_bottom, header
 * tabs, and host edit/save/delete integration), registers its two
 * admin realms, creates its database tables and registers the Fleet
 * Dashboard cards as Intropage panels. Called by Cacti's
 * plugin architecture when the plugin is installed.
 *
 * @return void
 */
function plugin_mikrotik_install(): void {
	// graph setup all arrays needed for automation
	api_plugin_register_hook('mikrotik', 'config_arrays',         'mikrotik_config_arrays',         'setup.php');
	api_plugin_register_hook('mikrotik', 'config_settings',       'mikrotik_config_settings',       'setup.php');
	api_plugin_register_hook('mikrotik', 'draw_navigation_text',  'mikrotik_draw_navigation_text',  'setup.php');
	api_plugin_register_hook('mikrotik', 'poller_bottom',         'mikrotik_poller_bottom',         'setup.php');
	api_plugin_register_hook('mikrotik', 'top_header_tabs',       'mikrotik_show_tab',              'setup.php');
	api_plugin_register_hook('mikrotik', 'top_graph_header_tabs', 'mikrotik_show_tab',              'setup.php');
	api_plugin_register_hook('mikrotik', 'host_edit_top',         'mikrotik_host_top',              'setup.php');
	api_plugin_register_hook('mikrotik', 'host_save',             'mikrotik_host_save',             'setup.php');
	api_plugin_register_hook('mikrotik', 'host_delete',           'mikrotik_host_delete',           'setup.php');

	api_plugin_register_realm('mikrotik', 'mikrotik.php', __('MikroTik Viewer', 'mikrotik'), 1);
	api_plugin_register_realm('mikrotik', 'mikrotik_users.php', __('MikroTik Admin', 'mikrotik'), 1);

	mikrotik_setup_table();

	include_once(__DIR__ . '/includes/intropage.php');
	mikrotik_intropage_sync(true);
}

/**
 * Plugin uninstall hook: drops all of this plugin's database tables
 * and withdraws its Intropage panels. Called by Cacti's plugin
 * architecture when the plugin is uninstalled.
 *
 * @return void
 */
function plugin_mikrotik_uninstall(): void {
	// Do any extra Uninstall stuff here
	db_execute('DROP TABLE IF EXISTS `plugin_mikrotik_system`');
	db_execute('DROP TABLE IF EXISTS `plugin_mikrotik_system_health`');
	db_execute('DROP TABLE IF EXISTS `plugin_mikrotik_health_sensors`');
	db_execute('DROP TABLE IF EXISTS `plugin_mikrotik_storage`');
	db_execute('DROP TABLE IF EXISTS `plugin_mikrotik_users`');
	db_execute('DROP TABLE IF EXISTS `plugin_mikrotik_trees`');
	db_execute('DROP TABLE IF EXISTS `plugin_mikrotik_queues`');
	db_execute('DROP TABLE IF EXISTS `plugin_mikrotik_interfaces`');
	db_execute('DROP TABLE IF EXISTS `plugin_mikrotik_wireless_aps`');
	db_execute('DROP TABLE IF EXISTS `plugin_mikrotik_wireless_registrations`');
	db_execute('DROP TABLE IF EXISTS `plugin_mikrotik_processes`');
	db_execute('DROP TABLE IF EXISTS `plugin_mikrotik_processor`');
	db_execute('DROP TABLE IF EXISTS `plugin_mikrotik_credentials`');
	db_execute('DROP TABLE IF EXISTS `plugin_mikrotik_dhcp`');
	db_execute('DROP TABLE IF EXISTS `plugin_mikrotik_dns`');
	db_execute('DROP TABLE IF EXISTS `plugin_mikrotik_lists`');

	include_once(__DIR__ . '/includes/intropage.php');
	mikrotik_intropage_unregister();
}

/**
 * Plugin config-check hook: ensures the plugin's schema/hooks are up to
 * date by delegating to mikrotik_check_upgrade(). Called by Cacti's
 * plugin architecture on relevant page loads.
 *
 * @return bool Always true.
 */
function plugin_mikrotik_check_config(): bool {
	// Here we will check to ensure everything is configured
	mikrotik_check_upgrade();

	return true;
}

/**
 * Plugin upgrade hook: brings the plugin's schema/hooks up to date by
 * delegating to mikrotik_check_upgrade(). Called by Cacti's plugin
 * architecture when the plugin is upgraded to a new version.
 *
 * @return bool Always true.
 */
function plugin_mikrotik_upgrade(): bool {
	// Here we will upgrade to the newest version
	mikrotik_check_upgrade();

	return true;
}

/**
 * Reads and returns this plugin's version/author/metadata info from its
 * INFO file. Called wherever plugin metadata is needed (e.g.
 * display_version() in the poller scripts, mikrotik_check_upgrade()).
 *
 * @return array The plugin's info array, as parsed from the INFO
 *               file's '[info]' section.
 *
 * @global array $config Cacti global configuration array; used to
 *                       locate the plugin's INFO file.
 */
function plugin_mikrotik_version(): array {
	global $config;
	$info = parse_ini_file($config['base_path'] . '/plugins/mikrotik/INFO', true);

	if (!is_array($info) || !isset($info['info']) || !is_array($info['info'])) {
		return [];
	}

	return $info['info'];
}

/**
 * Checks whether the plugin's recorded database version differs from
 * its actual (INFO file) version and, if so, re-enables its hooks,
 * applies a sequence of incremental schema changes (new trend/system
 * columns, a users-table primary key change, and any missing DHCP/DNS/
 * lists tables), updates the plugin_config record, and clears a stale
 * config_form hook registration. Only runs on plugins.php/mikrotik.php
 * page loads. Called from plugin_mikrotik_check_config() and
 * plugin_mikrotik_upgrade().
 *
 * @return void
 *
 * @global array $config           Cacti global configuration array
 *                                (declared but not directly used
 *                                here).
 * @global mixed $database_default Reserved/declared for parity with
 *                                other setup functions; not used
 *                                directly here.
 */
function mikrotik_check_upgrade(): void {
	global $config, $database_default;

	// Let's only run this check if we are on a page that actually needs the data
	$files = ['plugins.php', 'mikrotik.php'];

	if (!in_array(get_current_page(), $files, true)) {
		return;
	}

	$info    = plugin_mikrotik_version();
	$current = $info['version'];
	$old     = db_fetch_cell("SELECT version FROM plugin_config WHERE directory='mikrotik'");

	if ($current != $old) {
		if (api_plugin_is_enabled('mikrotik')) {
			api_plugin_enable_hooks('mikrotik');
		}

		if (!db_column_exists('plugin_mikrotik_trees', 'prevPackets')) {
			db_execute('ALTER TABLE plugin_mikrotik_trees ADD COLUMN prevPackets BIGINT UNSIGNED default NULL AFTER prevBytes');
			db_execute('ALTER TABLE plugin_mikrotik_trees ADD COLUMN prevHCBytes BIGINT UNSIGNED default NULL AFTER prevPackets');
			db_execute('ALTER TABLE plugin_mikrotik_trees ADD COLUMN curBytes BIGINT UNSIGNED default null AFTER HCBytes');
			db_execute('ALTER TABLE plugin_mikrotik_trees ADD COLUMN curPackets BIGINT UNSIGNED default null AFTER curBytes');
			db_execute('ALTER TABLE plugin_mikrotik_trees ADD COLUMN curHCBytes BIGINT UNSIGNED default null AFTER curPackets');
		}

		if (!db_column_exists('plugin_mikrotik_system', 'firmwareVersion')) {
			db_execute("ALTER TABLE plugin_mikrotik_system ADD COLUMN firmwareVersion varchar(20) NOT NULL default '' AFTER sysLocation");
			db_execute("ALTER TABLE plugin_mikrotik_system ADD COLUMN firmwareVersionLatest varchar(20) NOT NULL default '' AFTER firmwareVersion");
			db_execute("ALTER TABLE plugin_mikrotik_system ADD COLUMN licVersion varchar(20) NOT NULL default '' AFTER firmwareVersion");
			db_execute("ALTER TABLE plugin_mikrotik_system ADD COLUMN softwareID varchar(20) NOT NULL default '' AFTER licVersion");
			db_execute("ALTER TABLE plugin_mikrotik_system ADD COLUMN serialNumber varchar(20) NOT NULL default '' AFTER softwareID");
		}

		if (!db_column_exists('plugin_mikrotik_users', 'userType')) {
			db_execute("ALTER TABLE plugin_mikrotik_users ADD COLUMN userType int unsigned DEFAULT '0' AFTER `index`");
			db_execute('ALTER TABLE plugin_mikrotik_users DROP PRIMARY KEY, ADD PRIMARY KEY (`host_id`,`name`,`serverID`,`userType`)');
		}

		if (!db_column_exists('plugin_mikrotik_credentials', 'ssl')) {
			db_execute("ALTER TABLE plugin_mikrotik_credentials ADD COLUMN `ssl` varchar(3) NOT NULL default '' AFTER `password`");
		}

		if (!db_column_exists('plugin_mikrotik_credentials', 'port')) {
			db_execute("ALTER TABLE plugin_mikrotik_credentials ADD COLUMN `port` smallint unsigned NOT NULL default '0' AFTER `ssl`");
		}

		// The address each password was entered for. It was not stored before, so
		// the present address of the device is taken. NULL means not known yet and
		// '' that the password must be entered again, so this can be repeated.
		if (!db_column_exists('plugin_mikrotik_credentials', 'hostname')) {
			db_execute('ALTER TABLE plugin_mikrotik_credentials ADD COLUMN `hostname` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci default NULL AFTER `port`');
		}

		$addresses_stored = db_execute('UPDATE plugin_mikrotik_credentials AS pmc
			INNER JOIN host AS h
			ON h.id = pmc.host_id
			SET pmc.hostname = h.hostname
			WHERE pmc.hostname IS NULL');

		// Fields a collector does not report are stored as NULL so they graph as U, not 0.
		if (db_table_exists('plugin_mikrotik_wireless_registrations')) {
			db_execute('ALTER TABLE plugin_mikrotik_wireless_registrations
				MODIFY `TxStrengthCh0` int(11) NULL DEFAULT NULL,
				MODIFY `RxStrengthCh0` int(11) NULL DEFAULT NULL,
				MODIFY `TxStrengthCh1` int(11) NULL DEFAULT NULL,
				MODIFY `RxStrengthChl` int(11) NULL DEFAULT NULL,
				MODIFY `TxStrengthCh2` int(11) NULL DEFAULT NULL,
				MODIFY `RxStrengthCh2` int(11) NULL DEFAULT NULL,
				MODIFY `TxStrength` int(11) NULL DEFAULT NULL');
		}

		if (db_table_exists('plugin_mikrotik_wireless_aps')) {
			db_execute('ALTER TABLE plugin_mikrotik_wireless_aps
				MODIFY `apOverallTxCCQ` int(11) NULL DEFAULT NULL');
		}

		if (!db_column_exists('plugin_mikrotik_mac2hostname', 'source')) {
			db_execute("ALTER TABLE plugin_mikrotik_mac2hostname ADD COLUMN `source` tinyint unsigned NOT NULL default '0' AFTER `hostname`");
		}

		// @codeCoverageIgnoreStart
		if (!db_table_exists('plugin_mikrotik_dhcp') ||
			!db_table_exists('plugin_mikrotik_dns') ||
			!db_table_exists('plugin_mikrotik_lists') ||
			!db_table_exists('plugin_mikrotik_health_sensors')) {
			mikrotik_setup_table();
		}
		// @codeCoverageIgnoreEnd

		// Remove files tombstoned in manifest.json plus the dev-only tests/ tree.
		mikrotik_prune_files();

		// Keep the old version, so that the upgrade runs again.
		if (!$addresses_stored) {
			cacti_log('ERROR: The MikroTik upgrade could not store the device addresses of the API passwords. It runs again when the Plugins or MikroTik page is opened.', false, 'MIKROTIK');

			return;
		}

		db_execute_prepared('UPDATE plugin_config
			SET version = ?, name = ?, author = ?, webpage = ?
			WHERE directory = ?',
			[
				$info['version'],
				$info['longname'],
				$info['author'],
				$info['homepage'],
				$info['name']
			]
		);

		db_execute('DELETE FROM plugin_hooks WHERE name = "mikrotik" and hook = "config_form"');
	}
}

/**
 * Removes every graph using a given graph template along with any of
 * its data sources that would become orphaned (used by no other
 * graph), including cleanup of data sources left with no remaining
 * graph reference at all. Called during schema migrations/template
 * consolidations that retire a graph template.
 *
 * @param int $graph_template_id The graph_templates id whose graphs
 *                               (and now-orphaned data sources) should
 *                               be removed.
 *
 * @return void
 */
function mikrotik_delete_graphs_and_data_sources_from_hash(int $graph_template_id): void {
	$graphs = array_rekey(
		db_fetch_assoc_prepared('SELECT id
			FROM graph_local
			WHERE graph_template_id = ?',
			[$graph_template_id]),
		'id', 'id'
	);

	if (cacti_sizeof($graphs)) {
		$all_data_sources = array_rekey(db_fetch_assoc('SELECT DISTINCT dtd.local_data_id
			FROM data_template_data AS dtd
			INNER JOIN data_template_rrd AS dtr
			ON dtd.local_data_id=dtr.local_data_id
			INNER JOIN graph_templates_item AS gti
			ON dtr.id=gti.task_item_id
			WHERE ' . array_to_sql_or($graphs, 'gti.local_graph_id') . '
			AND dtd.local_data_id > 0'), 'local_data_id', 'local_data_id');

		$data_sources = array_rekey(db_fetch_assoc('SELECT dtd.local_data_id,
			COUNT(DISTINCT gti.local_graph_id) AS graphs
			FROM data_template_data AS dtd
			INNER JOIN data_template_rrd AS dtr
			ON dtd.local_data_id=dtr.local_data_id
			INNER JOIN graph_templates_item AS gti
			ON dtr.id=gti.task_item_id
			WHERE dtd.local_data_id > 0
			GROUP BY dtd.local_data_id
			HAVING graphs = 1
			AND ' . array_to_sql_or($all_data_sources, 'local_data_id')), 'local_data_id', 'local_data_id');

		if (cacti_sizeof($data_sources)) {
			api_data_source_remove_multi($data_sources);
			api_plugin_hook_function('data_source_remove', $data_sources);
		}

		api_graph_remove_multi($graphs);
		api_plugin_hook_function('graphs_remove', $graphs);

		// Remove orphaned data sources
		$data_sources = array_rekey(db_fetch_assoc('SELECT DISTINCT dtd.local_data_id
			FROM data_template_data AS dtd
			INNER JOIN data_template_rrd AS dtr
			ON dtd.local_data_id=dtr.local_data_id
			LEFT JOIN graph_templates_item AS gti
			ON dtr.id=gti.task_item_id
			WHERE ' . array_to_sql_or($all_data_sources, 'dtd.local_data_id') . '
			AND gti.local_graph_id IS NULL
			AND dtd.local_data_id > 0'), 'local_data_id', 'local_data_id');

		if (cacti_sizeof($data_sources)) {
			api_data_source_remove_multi($data_sources);
			api_plugin_hook_function('data_source_remove', $data_sources);
		}
	}
}

/**
 * Reports whether this plugin's dependencies are satisfied. Called by
 * Cacti's plugin architecture when checking whether the plugin can be
 * enabled.
 *
 * @return bool Always true (this plugin declares no extra
 *              dependencies).
 */
function mikrotik_check_dependencies(): bool {
	return true;
}


/**
 * Poller_bottom hook: launches the main MikroTik poller process
 * (poller_mikrotik.php -M) as a background process at the end of each
 * Cacti polling cycle, then re-syncs the Intropage panel registrations
 * (a no-op when unchanged). Called by Cacti's poller via the
 * 'poller_bottom' hook.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to
 *                       locate the PHP binary and this plugin's poller
 *                       script.
 */
function mikrotik_poller_bottom(): void {
	global $config;
	include_once($config['base_path'] . '/lib/poller.php');

	exec_background(read_config_option('path_php_binary'), ' -q ' . cacti_escapeshellarg($config['base_path'] . '/plugins/mikrotik/poller_mikrotik.php') . ' -M');

	include_once(__DIR__ . '/includes/intropage.php');
	mikrotik_intropage_sync();
}

/**
 * Builds a section heading (spacer) entry for the MikroTik settings tab.
 *
 * @param string $name The translated section heading.
 *
 * @return array The Cacti settings entry.
 */
function mikrotik_spacer_setting(string $name): array {
	return [
		'friendly_name' => $name,
		'method'        => 'spacer'
	];
}

/**
 * Builds a checkbox settings entry for the MikroTik settings tab.
 *
 * @param string $name        The translated option label.
 * @param string $description The translated option description.
 * @param string $default     'on' when checked by default, otherwise ''.
 *
 * @return array The Cacti settings entry.
 */
function mikrotik_checkbox_setting(string $name, string $description, string $default): array {
	return [
		'friendly_name' => $name,
		'description'   => $description,
		'method'        => 'checkbox',
		'default'       => $default
	];
}

/**
 * Builds a drop-down settings entry for the MikroTik settings tab, used
 * for the collection frequency and data retention options, which share
 * the same structure and differ only in labels, options and default.
 *
 * @param string $name        The translated option label.
 * @param string $description The translated option description.
 * @param array|null $options The value => label option list (set by
 *                            mikrotik_config_arrays()).
 * @param string $default     The default option value.
 *
 * @return array The Cacti settings entry.
 */
function mikrotik_drop_setting(string $name, string $description, ?array $options, string $default): array {
	return [
		'friendly_name' => $name,
		'description'   => $description,
		'method'        => 'drop_array',
		'default'       => $default,
		'array'         => $options
	];
}

/**
 * Config_settings hook: registers this plugin's 'MikroTik' settings tab
 * and all of its configuration fields (poller enable toggle, row-count/
 * frequency/retention defaults, and collection intervals). Called by
 * Cacti's settings framework via the 'config_settings' hook.
 *
 * @return void
 *
 * @global array $tabs                  Cacti's settings tabs registry;
 *                                      appended with this plugin's
 *                                      tab.
 * @global array $settings              Cacti's settings fields
 *                                      registry; appended with this
 *                                      plugin's fields.
 * @global array $mikrotik_frequencies  Map of frequency (seconds) =>
 *                                      display label, used as the
 *                                      option list for the frequency
 *                                      drop-downs.
 * @global array $mikrotik_retention    Map of retention period
 *                                      (seconds) => display label,
 *                                      used as the option list for the
 *                                      retention drop-downs.
 * @global array $item_rows             Cacti's standard row-count
 *                                      option list, used for the
 *                                      default row-count setting.
 */
function mikrotik_config_settings(): void {
	global $tabs, $settings, $mikrotik_frequencies, $mikrotik_retention, $item_rows;

	$tabs['mikrotik']     = __('MikroTik', 'mikrotik');
	$settings['mikrotik'] = [
		'mikrotik_header' => mikrotik_spacer_setting(__('General Settings', 'mikrotik')),
		'mikrotik_enabled' => mikrotik_checkbox_setting(__('Poller Enabled', 'mikrotik'), __('Check this box, if you want MikroTik polling to be enabled.  Otherwise, the poller will not function.', 'mikrotik'), 'on'),
		'mikrotik_api_enabled' => mikrotik_checkbox_setting(__('API Polling Enabled', 'mikrotik'), __('Check this box, if you want Cacti to poll various settings using the MikroTik API.  If for some reason you don\'t have access to the MikroTik API, uncheck this option.', 'mikrotik'), 'on'),
		'mikrotik_api_allow_unverified_tls' => mikrotik_checkbox_setting(__('Allow Unverified API TLS Certificates', 'mikrotik'), __('Disable certificate and hostname verification for RouterOS API connections. This can expose API credentials to an impersonated device. Leave unchecked and install trusted device certificates whenever possible.', 'mikrotik'), ''),
		'mikrotik_autodiscovery' => mikrotik_checkbox_setting(__('Automatically Discover Cacti Devices', 'mikrotik'), __('Do you wish to automatically scan for and add devices which support the MikroTik MIB from the Cacti host table?', 'mikrotik'), 'on'),
		'mikrotik_autopurge' => mikrotik_checkbox_setting(__('Automatically Purge Devices', 'mikrotik'), __('Do you wish to automatically purge devices that are removed from the Cacti system?', 'mikrotik'), 'on'),
		'mikrotik_concurrent_processes' => [
			'friendly_name' => __('Maximum Concurrent Collectors', 'mikrotik'),
			'description'   => __('What is the maximum number of concurrent collector process that you want to run at one time?', 'mikrotik'),
			'method'        => 'drop_array',
			'default'       => '10',
			'array'         => [
				1  => __('%d Process', 1, 'mikrotik'),
				2  => __('%d Processes', 2, 'mikrotik'),
				3  => __('%d Processes', 3, 'mikrotik'),
				4  => __('%d Processes', 4, 'mikrotik'),
				5  => __('%d Processes', 5, 'mikrotik'),
				10 => __('%d Processes', 10, 'mikrotik'),
				20 => __('%d Processes', 20, 'mikrotik'),
				30 => __('%d Processes', 30, 'mikrotik'),
				40 => __('%d Processes', 40, 'mikrotik'),
				50 => __('%d Processes', 50, 'mikrotik')
				]
			],
		'mikrotik_autodiscovery_header' => mikrotik_spacer_setting(__('Auto Discovery Settings', 'mikrotik')),
		'mikrotik_autodiscovery_freq' => mikrotik_drop_setting(__('Auto Discovery Frequency', 'mikrotik'), __('How often do you want to look for new Cacti Devices?', 'mikrotik'), $mikrotik_frequencies, '300'),
		'mikrotik_dhcp_header' => mikrotik_spacer_setting(__('Data Retention', 'mikrotik')),
		'mikrotik_dhcp_retention' => mikrotik_drop_setting(__('DHCP Retention', 'mikrotik'), __('How long would you like to retain DHCP IP registration history?', 'mikrotik'), $mikrotik_retention, '2419200'),
		'mikrotik_dns_retention' => mikrotik_drop_setting(__('DNS Retention', 'mikrotik'), __('How long would you like to retain DNS Cache history?', 'mikrotik'), $mikrotik_retention, '2419200'),
		'mikrotik_list_retention' => mikrotik_drop_setting(__('Address List Retention', 'mikrotik'), __('How long would you like to retain Address List history?', 'mikrotik'), $mikrotik_retention, '2419200'),
		'mikrotik_wireless_reg_retention' => mikrotik_drop_setting(__('Wireless Registration Retention', 'mikrotik'), __('How long would you like to retain Wireless Registrations that are no longer seen?  When a registration is removed, its Graphs and Data Sources are removed as well.', 'mikrotik'), $mikrotik_retention, '2419200'),
		'mikrotik_automation_header' => mikrotik_spacer_setting(__('Device Graph Automation', 'mikrotik')),
		'mikrotik_automation_frequency' => [
			'friendly_name' => __('Automatically Add New Graphs', 'mikrotik'),
			'description'   => __('How often do you want to check for new objects to graph?', 'mikrotik'),
			'method'        => 'drop_array',
			'default'       => '0',
			'array'         => [
				0    => __('Never', 'mikrotik'),
				10   => __('%d Minutes', 10, 'mikrotik'),
				20   => __('%d Minutes', 20, 'mikrotik'),
				30   => __('%d Minutes', 30, 'mikrotik'),
				60   => __('%d Hour', 1, 'mikrotik'),
				720  => __('%d Hours', 12, 'mikrotik'),
				1440 => __('%d Day', 1, 'mikrotik'),
				2880 => __('%d Days', 2, 'mikrotik')
				]
			],
		'mikrotik_user_exclusion' => [
			'friendly_name' => __('Exclude Users RegEx', 'mikrotik'),
			'description'   => __('User names that match this regex will not be graphed automatically', 'mikrotik'),
			'method'        => 'textbox',
			'default'       => '(^T-$)',
			'size'          => '40',
			'max_length'    => '40',
			],
		'mikrotik_user_exclusion_ttl' => [
			'friendly_name' => __('Exclude Users Time to Live', 'mikrotik'),
			'description'   => __('How long should an excluded user\'s data be preserved after they have disconnected.', 'mikrotik'),
			'method'        => 'drop_array',
			'default'       => '3600',
			'array'         => [
				'1800'  => __('%d Minutes', 30, 'mikrotik'),
				'3600'  => __('%d Hour', 1, 'mikrotik'),
				'7200'  => __('%d Hours', 2, 'mikrotik'),
				'14400' => __('%d Hours', 4, 'mikrotik'),
				'86400' => __('%d Day', 1, 'mikrotik')
				],
			],
		'mikrotik_frequencies' => mikrotik_spacer_setting(__('Device Collection Frequencies', 'mikrotik')),
		'mikrotik_storage_freq' => mikrotik_drop_setting(__('Storage Frequency', 'mikrotik'), __('How often do you want to scan Storage Statistics?', 'mikrotik'), $mikrotik_frequencies, '300'),
		'mikrotik_processor_freq' => mikrotik_drop_setting(__('Processor Frequency', 'mikrotik'), __('How often do you want to scan Device Processor Statistics?', 'mikrotik'), $mikrotik_frequencies, '300'),
		'mikrotik_interfaces_freq' => mikrotik_drop_setting(__('Interfaces Frequency', 'mikrotik'), __('How often do you want to scan the Interfaces?', 'mikrotik'), $mikrotik_frequencies, '300'),
		'mikrotik_dns_dhcp_list_freq' => mikrotik_drop_setting(__('DNS/DHCP/List Frequency', 'mikrotik'), __('How often do you want to scan the DNS/DHCP/Address Lists?', 'mikrotik'), $mikrotik_frequencies, '300'),
		'mikrotik_queue_tree' => mikrotik_spacer_setting(__('Queue/Tree Collection Frequencies', 'mikrotik')),
		'mikrotik_queues_freq' => mikrotik_drop_setting(__('Simple Queue/PPPoe Frequency', 'mikrotik'), __('How often do you want to scan Simple Queue Statistics?  Select <b>Disabled</b> to remove this feature.', 'mikrotik'), $mikrotik_frequencies, '300'),
		'mikrotik_trees_freq' => mikrotik_drop_setting(__('Queue Trees Frequency', 'mikrotik'), __('How often do you want to scan the Queue Trees?  Select <b>Disabled</b> to remove this feature.', 'mikrotik'), $mikrotik_frequencies, '300'),
		'mikrotik_wireless' => mikrotik_spacer_setting(__('Wireless Collection Frequencies', 'mikrotik')),
		'mikrotik_users_freq' => mikrotik_drop_setting(__('HotSpot Users Frequency', 'mikrotik'), __('How often do you want to scan Wireless User Statistics?  Select <b>Disabled</b> to remove this feature.', 'mikrotik'), $mikrotik_frequencies, '300'),
		'mikrotik_users_method' => mikrotik_drop_setting(__('HotSpot Users Collection Method', 'mikrotik'), __('How should HotSpot active user statistics be collected?  The RouterOS API returns every active user in a single request, which is much faster and lighter than SNMP on routers with many HotSpot users.  The API method needs API Polling Enabled and RouterOS API credentials on each device.  Devices without working API access are collected with SNMP.', 'mikrotik'), ['snmp' => __('SNMP', 'mikrotik'), 'api' => __('RouterOS API', 'mikrotik')], 'snmp'),
		'mikrotik_wireless_aps_freq' => mikrotik_drop_setting(__('Access Point Frequency', 'mikrotik'), __('How often do you want to scan the Wireless Access Points?  Select <b>Disabled</b> to remove this feature.', 'mikrotik'), $mikrotik_frequencies, '300'),
		'mikrotik_wireless_reg_freq' => mikrotik_drop_setting(__('Registrations Frequency', 'mikrotik'), __('How often do you want to scan the Wireless Registrations?  Select <b>Disabled</b> to remove this feature.', 'mikrotik'), $mikrotik_frequencies, '300'),
		'mikrotik_wireless_sta_freq' => mikrotik_drop_setting(__('Stations Frequency', 'mikrotik'), __('How often do you want to scan the Wireless Stations?  Select <b>Disabled</b> to remove this feature.', 'mikrotik'), $mikrotik_frequencies, '300')
		];
}

/**
 * Config_arrays hook: registers the MikroTik Users management menu
 * entry and user-realm role augmentations, initializes the collection
 * frequency/retention option lists, initializes every SNMP OID tree
 * map used by the poller collectors (system, storage, users, trees,
 * queues, wireless APs/registrations, interfaces, processor) and the
 * graph-template/data-query hash lists used to identify this plugin's
 * standard templates, surfaces any pending session message, and
 * triggers a schema/hooks upgrade check. Called by Cacti's plugin
 * framework via the 'config_arrays' hook on every page load.
 *
 * @return void
 *
 * @global array $menu                          Cacti's admin menu
 *                                              registry; appended with
 *                                              this plugin's Users
 *                                              entry.
 * @global array $messages                      Cacti's session-message
 *                                              display registry.
 * @global array $mikrotik_frequencies          Populated here with the
 *                                              map of frequency
 *                                              (seconds) => display
 *                                              label.
 * @global array $mikrotik_retention            Populated here with the
 *                                              map of retention period
 *                                              (seconds) => display
 *                                              label.
 * @global array $mikrotikSystem                Populated here with the
 *                                              system SNMP OID tree
 *                                              map.
 * @global array $mikrotikTrees                 Populated here with the
 *                                              trees SNMP OID tree
 *                                              map.
 * @global array $mikrotikQueueSimpleEntry       Populated here with the
 *                                              simple-queue SNMP OID
 *                                              tree map.
 * @global array $mikrotikUsers                 Populated here with the
 *                                              users SNMP OID tree
 *                                              map.
 * @global array $mikrotikProcessor              Populated here with the
 *                                              processor SNMP OID tree
 *                                              map.
 * @global array $mikrotikStorage                Populated here with the
 *                                              storage SNMP OID tree
 *                                              map.
 * @global array $mikrotikInterfaces             Populated here with the
 *                                              interfaces SNMP OID
 *                                              tree map.
 * @global array $mikrotikWirelessAps            Populated here with the
 *                                              wireless AP SNMP OID
 *                                              tree map.
 * @global array $mikrotikWirelessRegistrations  Populated here with the
 *                                              wireless registration
 *                                              SNMP OID tree map.
 * @global array $host_template_hashes           Populated here with the
 *                                              list of this plugin's
 *                                              host template hashes.
 * @global array $queue_hashes                   Populated here with the
 *                                              list of queue graph
 *                                              template hashes.
 * @global array $tree_hashes                    Populated here with the
 *                                              list of tree graph
 *                                              template hashes.
 * @global array $user_hashes                    Populated here with the
 *                                              list of user graph
 *                                              template hashes.
 * @global array $wireless_station_hashes        Initialized here to an
 *                                              empty array; there are
 *                                              currently no wireless AP
 *                                              station graph templates,
 *                                              so the APs view renders
 *                                              the placeholder link.
 * @global array $wireless_reg_hashes            Populated here with the
 *                                              list of wireless client
 *                                              registration graph
 *                                              template hashes.
 * @global array $interface_hashes               Populated here with the
 *                                              list of interface graph
 *                                              template hashes.
 * @global array $device_hashes                  Populated here with the
 *                                              list of standard
 *                                              device-level graph
 *                                              template hashes.
 * @global array $device_health_hashes           Populated here with the
 *                                              map of health column
 *                                              name => graph template
 *                                              hash.
 * @global array $graph_template_hashes          Populated here with the
 *                                              full combined list of
 *                                              this plugin's graph
 *                                              template hashes.
 * @global array $device_query_hashes            Populated here with the
 *                                              list of standard data
 *                                              query hashes.
 */
function mikrotik_config_arrays(): void {
	global $menu, $messages, $mikrotik_frequencies, $mikrotik_retention;
	global $mikrotikSystem, $mikrotikTrees, $mikrotikQueueSimpleEntry, $mikrotikUsers;
	global $mikrotikProcessor, $mikrotikStorage, $mikrotikInterfaces, $mikrotikWirelessAps;
	global $mikrotikWirelessRegistrations;
	global $host_template_hashes, $queue_hashes, $tree_hashes, $user_hashes;
	global $wireless_station_hashes, $wireless_reg_hashes, $interface_hashes;
	global $device_hashes, $device_health_hashes, $graph_template_hashes, $device_query_hashes;

	$menu[__('Management')]['plugins/mikrotik/mikrotik_users.php'] = __('MikroTik Users', 'mikrotik');

	if (function_exists('auth_augment_roles')) {
		auth_augment_roles(__('Normal User'), ['mikrotik.php']);
		auth_augment_roles(__('General Administration'), ['mikrotik_users.php']);
	}

	$queue_hashes = [
		'2873cd299a639cbdc19320c7c59b76e0',
		'f84afb6764a444799a4fdc6172127703',
		'8fa87e4b89385be56ebc567acefe9895',
		'3c64e6c838a93df2d1f077674e373546',
		'b16ae9022425599a6dc8235258f77246'
	];

	$tree_hashes = [
		'9cc1e791b12935d5d374cccece6e6e0a',
		'c6e96bdc60197dde8ba470305daf05f5'
	];

	$user_hashes = [
		'a52861518dd67783a211ae0938cb8ec5',
		'9a7dfd85d24b8320243521300cbfd1d2',
		'75a943d675f2d3e72353df4aa822c535',
		'0e5cd325b4956aaf11fc8e7d813a5e02',
		'a3b1e1488352975428edfb9dcbb29208'
	];

	// No wireless AP station graph templates currently ship with the plugin.
	$wireless_station_hashes = [];

	$wireless_reg_hashes = [
		'de393e2fe3c31572c0282607ce785335',
		'2c845abc422a651bb298211f6af3d332',
		'ac69d7ecba65c00e19d6db4ebc5132fd',
		'b6089dfa8d9b3638d8ff650e97376c90',
		'8b0b279ce963a63addfc211cb5fea19c',
		'a57cd92ecb5bcfb25735a3faa97c5618',
		'fc437d0fcbc097be52404deed5605ad4'
	];

	$interface_hashes = [
		'69ccb07edd51939407892ac334812c9a',
		'f4763dd2ab03be32c0afc934c077f34c',
		'42b97712b5edfa5eb54f0f40240dd3e2',
		'a384b1cc265554eb4d6ae4d0094ec4c4',
		'742515def28f84ac787195a3cc1639fa',
		'9266484d98848569fa13fb988699656b',
		'7514b3a58cf1ba6d3306e0dd3ff78928'
	];

	$device_hashes = [
		'7df474393f58bae8e8d6b85f10efad71',
		'0ece13b90785aa04d1f554a093685948',
		'8856e3943ecc70e5da835072f584d5a0',
		'32bd34d525944127063c2d94e2e8f1de',
		'4396ae857c4f9bc5ed1f26b5361e42d9',
		'47ced1c199d83e8dd79c6ba594c4e3be',
		'e797d967db24fd86341a8aa8c60fa9e0',
		'3d759e4fe07cfe5e0b22dd5a118c9a04',
		'30658723054a27b653af876191e12881',
		'7d8dc3050621a2cb937cac3895bc5d5b',
		'99e37ff13139f586d257ba9a637d7340',
		'b1d124f28ba3242cdcb8767b45bc0a9d',
		'f58edbcb3b6e682bc2332942c37b2652',
		'0c5c6edf53a418032801b9b67eb4ef42'
	];

	$device_health_hashes = [
		'HlTwelveVoltage'        => '1d877789bec088d883549afd7df9fae5',
		'HlThreeDotThreeVoltage' => '59730f20f092f0b3ac1eab830f8122bf',
		'HlFiveVoltage'          => 'dbed5f0a76bdf28db7778912caa916e0',
		'HlCoreVoltage'          => '5655ad58420de8558f9c389bce041ecf',
		'HlCpuTemperature'       => '5a78c04ce733347648d9abf9de79e5ee',
		'HlCurrent'              => 'd75fd3f8165d7de9108cb9df864f8b6b',
		'HlPower'                => '4667d991a762625ded916a2b53d8ce4f',
		'HlProcessorTemperature' => '05b5e6381976d49dc460418551dc8ccf',
		'HlSensorTemperature'    => 'c8f7d27b3eede759c355dfe075995620',
		'HlTemperature'          => 'bf336909dbede294a0dbfe77082b64f6',
		'HlVoltage'              => 'a8d04f1326b164ca9dd5368ea91dff67',
		'HlFanSpeed1'            => '7b78415b2270b9d0dddeba2430987715',
		'HlFanSpeed2'            => '7b0c76fb4d31a9d28518b6abbfbf2da7',
		'HlBoardTemperature'     => 'f0906a730972fecd03a0f600a58a4ea2',
		'HlProcessorFrequency'   => 'e1045051581c6a126678edb9cb81c1d1'
	];

	$device_query_hashes = [
		'11a443ebe40073aaa6972f8b357829de',
		'ce63249e6cc3d52bc69659a3f32194fe',
		'b11acd180dad8a955f88fb84237b0350',
		'dff839be04a5844e4d1033567f411c99',
		'7dd90372956af1dc8ec7b859a678f227',
		'25e2a46f8b3e160aed7e1d4ef3504cc3',
		'92851beeffcaf13735366a876ac3d8fa',
		'c63dfb86881117583c1dd9f201c88aa8',
		'012da8da68d82bc3b5d5fe9788589549',
	];

	$graph_template_hashes = [
		'7df474393f58bae8e8d6b85f10efad71',
		'0ece13b90785aa04d1f554a093685948',
		'1d877789bec088d883549afd7df9fae5',
		'59730f20f092f0b3ac1eab830f8122bf',
		'dbed5f0a76bdf28db7778912caa916e0',
		'5655ad58420de8558f9c389bce041ecf',
		'5a78c04ce733347648d9abf9de79e5ee',
		'd75fd3f8165d7de9108cb9df864f8b6b',
		'4667d991a762625ded916a2b53d8ce4f',
		'05b5e6381976d49dc460418551dc8ccf',
		'c8f7d27b3eede759c355dfe075995620',
		'bf336909dbede294a0dbfe77082b64f6',
		'a8d04f1326b164ca9dd5368ea91dff67',
		'8856e3943ecc70e5da835072f584d5a0',
		'32bd34d525944127063c2d94e2e8f1de',
		'4396ae857c4f9bc5ed1f26b5361e42d9',
		'47ced1c199d83e8dd79c6ba594c4e3be',
		'e797d967db24fd86341a8aa8c60fa9e0',
		'3d759e4fe07cfe5e0b22dd5a118c9a04',
		'30658723054a27b653af876191e12881',
		'7d8dc3050621a2cb937cac3895bc5d5b',
		'99e37ff13139f586d257ba9a637d7340',
		'b1d124f28ba3242cdcb8767b45bc0a9d',
		'f58edbcb3b6e682bc2332942c37b2652',
		'0c5c6edf53a418032801b9b67eb4ef42',
		'69ccb07edd51939407892ac334812c9a',
		'f4763dd2ab03be32c0afc934c077f34c',
		'42b97712b5edfa5eb54f0f40240dd3e2',
		'7514b3a58cf1ba6d3306e0dd3ff78928',
		'a384b1cc265554eb4d6ae4d0094ec4c4',
		'742515def28f84ac787195a3cc1639fa',
		'9266484d98848569fa13fb988699656b',
		'2873cd299a639cbdc19320c7c59b76e0',
		'f84afb6764a444799a4fdc6172127703',
		'8fa87e4b89385be56ebc567acefe9895',
		'3c64e6c838a93df2d1f077674e373546',
		'b16ae9022425599a6dc8235258f77246',
		'9cc1e791b12935d5d374cccece6e6e0a',
		'c6e96bdc60197dde8ba470305daf05f5',
		'a52861518dd67783a211ae0938cb8ec5',
		'9a7dfd85d24b8320243521300cbfd1d2',
		'75a943d675f2d3e72353df4aa822c535',
		'0e5cd325b4956aaf11fc8e7d813a5e02',
		'a3b1e1488352975428edfb9dcbb29208',
		'0e88ad681dda36417a537c2e06a2add3',
		'8cea2d49a035d5424ff28b9856d78053',
		'0a0e496b94667220dce953cb374cee7c',
		'98ee665dc39e0404a272c87cc4efea2e',
		'de393e2fe3c31572c0282607ce785335',
		'2c845abc422a651bb298211f6af3d332',
		'ac69d7ecba65c00e19d6db4ebc5132fd',
		'b6089dfa8d9b3638d8ff650e97376c90',
		'8b0b279ce963a63addfc211cb5fea19c',
		'7b78415b2270b9d0dddeba2430987715',
		'7b0c76fb4d31a9d28518b6abbfbf2da7',
		'f0906a730972fecd03a0f600a58a4ea2',
		'e1045051581c6a126678edb9cb81c1d1',
		'a57cd92ecb5bcfb25735a3faa97c5618',
		'fc437d0fcbc097be52404deed5605ad4',
		'3054cc4f3cf736b98f7e632375d1ec2a',
		'53990d2d69f105f610c49eb0d11ef93b',
		'80a89cea75505aa32a0f6ac5c02cda2f',
		'70e0c778c2ede7c8a5929153bee322c7',
		'1cea8b6bdbdef653ab06003286ca307b',
	];

	$host_template_hashes = [
		'd364e2b9570f166ab33c8df8bd503887'
	];

	$mikrotik_frequencies = [
		-1    => __('Disabled', 'mikrotik'),
		60    => __('%d Minute', 1, 'mikrotik'),
		300   => __('%d Minutes', 5, 'mikrotik'),
		600   => __('%d Minutes', 10, 'mikrotik'),
		1200  => __('%d Minutes', 20, 'mikrotik'),
		3600  => __('%d Hour', 1, 'mikrotik'),
		7200  => __('%d Hours', 2, 'mikrotik'),
		14400 => __('%d Hours', 4, 'mikrotik'),
		43200 => __('%d Hours', 12, 'mikrotik'),
		86400 => __('%d Day', 1, 'mikrotik')
	];

	$mikrotik_retention = [
		-1       => __('Indefinite', 'mikrotik'),
		86400    => __('%d Day',    1, 'mikrotik'),
		172800   => __('%d Days',   2, 'mikrotik'),
		259200   => __('%d Days',   3, 'mikrotik'),
		604800   => __('%d Week',   1, 'mikrotik'),
		1209600  => __('%d Weeks',  2, 'mikrotik'),
		2419200  => __('%d Weeks',  4, 'mikrotik'),
		5184000  => __('%d Months', 2, 'mikrotik'),
		15552000 => __('%d Months', 6, 'mikrotik'),
		31536000 => __('%d Year',   1, 'mikrotik')
	];

	$mikrotikSystem = [
		'baseOID'     => '.1.3.6.1.2.1.25.1.',
		'uptime'      => '.1.3.6.1.2.1.25.1.1.0',
		'date'        => '.1.3.6.1.2.1.25.1.2.0',
		'processes'   => '.1.3.6.1.2.1.1.7.0',
		'memory'      => '.1.3.6.1.2.1.25.2.2.0',
		'sysDescr'    => '.1.3.6.1.2.1.1.1.0',
		'sysObjectID' => '.1.3.6.1.2.1.1.2.0',
		'sysUptime'   => '.1.3.6.1.2.1.1.3.0',
		'sysContact'  => '.1.3.6.1.2.1.1.4.0',
		'sysName'     => '.1.3.6.1.2.1.1.5.0',
		'sysLocation' => '.1.3.6.1.2.1.1.6.0'
	];

	$mikrotikStorage = [
		'baseOID'         => '.1.3.6.1.2.1.25.2.3',
		'index'           => '.1.3.6.1.2.1.25.2.3.1.1',
		'type'            => '.1.3.6.1.2.1.25.2.3.1.2',
		'description'     => '.1.3.6.1.2.1.25.2.3.1.3',
		'allocationUnits' => '.1.3.6.1.2.1.25.2.3.1.4',
		'size'            => '.1.3.6.1.2.1.25.2.3.1.5',
		'used'            => '.1.3.6.1.2.1.25.2.3.1.6',
		'failures'        => '.1.3.6.1.2.1.25.2.3.1.7'
	];

	$mikrotikUsers = [
		'baseOID'         => '.1.3.6.1.4.1.14988.1.1.5.1.1',
		'serverId'        => '.1.3.6.1.4.1.14988.1.1.5.1.1.2',
		'name'            => '.1.3.6.1.4.1.14988.1.1.5.1.1.3',
		'domain'          => '.1.3.6.1.4.1.14988.1.1.5.1.1.4',
		'ip'              => '.1.3.6.1.4.1.14988.1.1.5.1.1.5',
		'mac'             => '.1.3.6.1.4.1.14988.1.1.5.1.1.6',
		'connectTime'     => '.1.3.6.1.4.1.14988.1.1.5.1.1.7',
		'validTillTime'   => '.1.3.6.1.4.1.14988.1.1.5.1.1.8',
		'idleStartTime'   => '.1.3.6.1.4.1.14988.1.1.5.1.1.9',
		'idleTimeout'     => '.1.3.6.1.4.1.14988.1.1.5.1.1.10',
		'pingTimeout'     => '.1.3.6.1.4.1.14988.1.1.5.1.1.11',
		'bytesIn'         => '.1.3.6.1.4.1.14988.1.1.5.1.1.12',
		'bytesOut'        => '.1.3.6.1.4.1.14988.1.1.5.1.1.13',
		'packetsIn'       => '.1.3.6.1.4.1.14988.1.1.5.1.1.14',
		'packetsOut'      => '.1.3.6.1.4.1.14988.1.1.5.1.1.15',
		'limitBytesIn'    => '.1.3.6.1.4.1.14988.1.1.5.1.1.16',
		'limitBytesOut'   => '.1.3.6.1.4.1.14988.1.1.5.1.1.17',
		'advertStatus'    => '.1.3.6.1.4.1.14988.1.1.5.1.1.18',
		'radius'          => '.1.3.6.1.4.1.14988.1.1.5.1.1.19',
		'blockedByAdvert' => '.1.3.6.1.4.1.14988.1.1.5.1.1.20',
	];

	$mikrotikTrees = [
		'name'        => '.1.3.6.1.4.1.14988.1.1.2.2.1.2',
		'flow'        => '.1.3.6.1.4.1.14988.1.1.2.2.1.3',
		'parentIndex' => '.1.3.6.1.4.1.14988.1.1.2.2.1.4',
		'bytes'       => '.1.3.6.1.4.1.14988.1.1.2.2.1.5',
		'packets'     => '.1.3.6.1.4.1.14988.1.1.2.2.1.6',
		'HCBytes'     => '.1.3.6.1.4.1.14988.1.1.2.2.1.7'
	];

	$mikrotikQueueSimpleEntry = [
		'name'       => '.1.3.6.1.4.1.14988.1.1.2.1.1.2',
		'srcAddr'    => '.1.3.6.1.4.1.14988.1.1.2.1.1.3',
		'srcMask'    => '.1.3.6.1.4.1.14988.1.1.2.1.1.4',
		'dstAddr'    => '.1.3.6.1.4.1.14988.1.1.2.1.1.5',
		'dstMask'    => '.1.3.6.1.4.1.14988.1.1.2.1.1.6',
		'iFace'      => '.1.3.6.1.4.1.14988.1.1.2.1.1.7',
		'BytesIn'    => '.1.3.6.1.4.1.14988.1.1.2.1.1.8',
		'BytesOut'   => '.1.3.6.1.4.1.14988.1.1.2.1.1.9',
		'PacketsIn'  => '.1.3.6.1.4.1.14988.1.1.2.1.1.10',
		'Packetsout' => '.1.3.6.1.4.1.14988.1.1.2.1.1.11',
		'QueuesIn'   => '.1.3.6.1.4.1.14988.1.1.2.1.1.12',
		'QueuesOut'  => '.1.3.6.1.4.1.14988.1.1.2.1.1.13',
		'DroppedIn'  => '.1.3.6.1.4.1.14988.1.1.2.1.1.14',
		'DroppedOut' => '.1.3.6.1.4.1.14988.1.1.2.1.1.15',
	];

	$mikrotikWirelessAps = [
		'apSSID'            => '.1.3.6.1.4.1.14988.1.1.1.3.1.4',
		'apTxRate'          => '.1.3.6.1.4.1.14988.1.1.1.3.1.2',
		'apRxRate'          => '.1.3.6.1.4.1.14988.1.1.1.3.1.3',
		'apBSSID'           => '.1.3.6.1.4.1.14988.1.1.1.3.1.5',
		'apClientCount'     => '.1.3.6.1.4.1.14988.1.1.1.3.1.6',
		'apFreq'            => '.1.3.6.1.4.1.14988.1.1.1.3.1.7',
		'apBand'            => '.1.3.6.1.4.1.14988.1.1.1.3.1.8',
		'apNoiseFloor'      => '.1.3.6.1.4.1.14988.1.1.1.3.1.9',
		'apOverallTxCCQ'    => '.1.3.6.1.4.1.14988.1.1.1.3.1.10',
		'apAuthClientCount' => '.1.3.6.1.4.1.14988.1.1.1.3.1.11',
	];

	$mikrotikWirelessRegistrations = [
		'index'           => '.1.3.6.1.4.1.14988.1.1.1.2.1.1',
		'Strength'        => '.1.3.6.1.4.1.14988.1.1.1.2.1.3',
		'TxBytes'         => '.1.3.6.1.4.1.14988.1.1.1.2.1.4',
		'RxBytes'         => '.1.3.6.1.4.1.14988.1.1.1.2.1.5',
		'TxPackets'       => '.1.3.6.1.4.1.14988.1.1.1.2.1.6',
		'RxPackets'       => '.1.3.6.1.4.1.14988.1.1.1.2.1.7',
		'TxRate'          => '.1.3.6.1.4.1.14988.1.1.1.2.1.8',
		'RxRate'          => '.1.3.6.1.4.1.14988.1.1.1.2.1.9',
		'RouterOSVersion' => '.1.3.6.1.4.1.14988.1.1.1.2.1.10',
		'Uptime'          => '.1.3.6.1.4.1.14988.1.1.1.2.1.11',
		'SignalToNoise'   => '.1.3.6.1.4.1.14988.1.1.1.2.1.12',
		'TxStrengthCh0'   => '.1.3.6.1.4.1.14988.1.1.1.2.1.13',
		'RxStrengthCh0'   => '.1.3.6.1.4.1.14988.1.1.1.2.1.14',
		'TxStrengthCh1'   => '.1.3.6.1.4.1.14988.1.1.1.2.1.15',
		'RxStrengthChl'   => '.1.3.6.1.4.1.14988.1.1.1.2.1.16',
		'TxStrengthCh2'   => '.1.3.6.1.4.1.14988.1.1.1.2.1.17',
		'RxStrengthCh2'   => '.1.3.6.1.4.1.14988.1.1.1.2.1.18',
		'TxStrength'      => '.1.3.6.1.4.1.14988.1.1.1.2.1.19',
	];

	$mikrotikInterfaces = [
		'name'             => '.1.3.6.1.4.1.14988.1.1.14.1.1.2',
		'RxBytes'          => '.1.3.6.1.4.1.14988.1.1.14.1.1.31',
		'RxPackets'        => '.1.3.6.1.4.1.14988.1.1.14.1.1.12',
		'RxTooShort'       => '.1.3.6.1.4.1.14988.1.1.14.1.1.33',
		'RxTo64'           => '.1.3.6.1.4.1.14988.1.1.14.1.1.34',
		'Rx65To127'        => '.1.3.6.1.4.1.14988.1.1.14.1.1.35',
		'Rx128to255'       => '.1.3.6.1.4.1.14988.1.1.14.1.1.36',
		'Rx256to511'       => '.1.3.6.1.4.1.14988.1.1.14.1.1.37',
		'Rx512to1023'      => '.1.3.6.1.4.1.14988.1.1.14.1.1.38',
		'Rx1024to1518'     => '.1.3.6.1.4.1.14988.1.1.14.1.1.39',
		'Rx1519toMax'      => '.1.3.6.1.4.1.14988.1.1.14.1.1.40',
		'RxTooLong'        => '.1.3.6.1.4.1.14988.1.1.14.1.1.41',
		'RxBroadcast'      => '.1.3.6.1.4.1.14988.1.1.14.1.1.42',
		'RxPause'          => '.1.3.6.1.4.1.14988.1.1.14.1.1.43',
		'RxMulticast'      => '.1.3.6.1.4.1.14988.1.1.14.1.1.44',
		'RxFCFSError'      => '.1.3.6.1.4.1.14988.1.1.14.1.1.45',
		'RxAlignError'     => '.1.3.6.1.4.1.14988.1.1.14.1.1.46',
		'RxFragment'       => '.1.3.6.1.4.1.14988.1.1.14.1.1.47',
		'RxOverflow'       => '.1.3.6.1.4.1.14988.1.1.14.1.1.48',
		'RxControl'        => '.1.3.6.1.4.1.14988.1.1.14.1.1.49',
		'RxUnknownOp'      => '.1.3.6.1.4.1.14988.1.1.14.1.1.50',
		'RxLengthError'    => '.1.3.6.1.4.1.14988.1.1.14.1.1.51',
		'RxCodeError'      => '.1.3.6.1.4.1.14988.1.1.14.1.1.52',
		'RxCarrierError'   => '.1.3.6.1.4.1.14988.1.1.14.1.1.53',
		'RxJabber'         => '.1.3.6.1.4.1.14988.1.1.14.1.1.54',
		'RxDrop'           => '.1.3.6.1.4.1.14988.1.1.14.1.1.55',
		'TxBytes'          => '.1.3.6.1.4.1.14988.1.1.14.1.1.61',
		'TxPackets'        => '.1.3.6.1.4.1.14988.1.1.14.1.1.14',
		'TxTooShort'       => '.1.3.6.1.4.1.14988.1.1.14.1.1.63',
		'TxTo64'           => '.1.3.6.1.4.1.14988.1.1.14.1.1.64',
		'Tx65To127'        => '.1.3.6.1.4.1.14988.1.1.14.1.1.65',
		'Tx128to255'       => '.1.3.6.1.4.1.14988.1.1.14.1.1.66',
		'Tx256to511'       => '.1.3.6.1.4.1.14988.1.1.14.1.1.67',
		'Tx512to1023'      => '.1.3.6.1.4.1.14988.1.1.14.1.1.68',
		'Tx1024to1518'     => '.1.3.6.1.4.1.14988.1.1.14.1.1.69',
		'Tx1519toMax'      => '.1.3.6.1.4.1.14988.1.1.14.1.1.70',
		'TxTooLong'        => '.1.3.6.1.4.1.14988.1.1.14.1.1.71',
		'TxBroadcast'      => '.1.3.6.1.4.1.14988.1.1.14.1.1.72',
		'TxPause'          => '.1.3.6.1.4.1.14988.1.1.14.1.1.73',
		'TxMulticast'      => '.1.3.6.1.4.1.14988.1.1.14.1.1.74',
		'TxUnderrun'       => '.1.3.6.1.4.1.14988.1.1.14.1.1.75',
		'TxCollision'      => '.1.3.6.1.4.1.14988.1.1.14.1.1.76',
		'TxExCollision'    => '.1.3.6.1.4.1.14988.1.1.14.1.1.77',
		'TxMultCollision'  => '.1.3.6.1.4.1.14988.1.1.14.1.1.78',
		'TxSingCollision'  => '.1.3.6.1.4.1.14988.1.1.14.1.1.79',
		'TxExDeferred'     => '.1.3.6.1.4.1.14988.1.1.14.1.1.80',
		'TxDeferred'       => '.1.3.6.1.4.1.14988.1.1.14.1.1.81',
		'TxLateCollision'  => '.1.3.6.1.4.1.14988.1.1.14.1.1.82',
		'TxTotalCollision' => '.1.3.6.1.4.1.14988.1.1.14.1.1.83',
		'TxPauseHonored'   => '.1.3.6.1.4.1.14988.1.1.14.1.1.84',
		'TxDrop'           => '.1.3.6.1.4.1.14988.1.1.14.1.1.85',
		'TxJabber'         => '.1.3.6.1.4.1.14988.1.1.14.1.1.86',
		'TxFCFSError'      => '.1.3.6.1.4.1.14988.1.1.14.1.1.87',
		'TxControl'        => '.1.3.6.1.4.1.14988.1.1.14.1.1.88',
		'TxFragment'       => '.1.3.6.1.4.1.14988.1.1.14.1.1.89',
	];

	$mikrotikProcessor = [
		'baseOID' => '.1.3.6.1.2.1.25.3.3.1',
		'load'    => '.1.3.6.1.2.1.25.3.3.1.2'
	];

	if (isset($_SESSION['mikrotik_message']) && $_SESSION['mikrotik_message'] != '') {
		$messages['mikrotik_message'] = ['message' => $_SESSION['mikrotik_message'], 'type' => 'info'];
	}

	mikrotik_check_upgrade();
}

/**
 * Draw_navigation_text hook: registers the breadcrumb/navigation title
 * entries for this plugin's mikrotik.php and mikrotik_users.php pages
 * and their sub-views. Called by Cacti's navigation framework via the
 * 'draw_navigation_text' hook.
 *
 * @param array $nav The navigation entries array being built up.
 *
 * @return array The $nav array with this plugin's entries added.
 */
function mikrotik_draw_navigation_text($nav): array {
	$nav['mikrotik.php:']              = ['title' => __('MikroTik', 'mikrotik'), 'mapping' => '', 'url' => 'mikrotik.php', 'level' => '0'];
	$nav['mikrotik.php:devices']       = ['title' => __('Devices', 'mikrotik'), 'mapping' => 'mikrotik.php:', 'url' => 'mikrotik.php?action=devices', 'level' => '1'];
	$nav['mikrotik.php:fleet']         = ['title' => __('Fleet Dashboard', 'mikrotik'), 'mapping' => 'mikrotik.php:', 'url' => 'mikrotik.php?action=fleet', 'level' => '1'];
	$nav['mikrotik.php:dashboard']     = ['title' => __('Device Dashboard', 'mikrotik'), 'mapping' => 'mikrotik.php:', 'url' => 'mikrotik.php?action=dashboard', 'level' => '1'];
	$nav['mikrotik.php:trees']         = ['title' => __('Trees', 'mikrotik'), 'mapping' => 'mikrotik.php:', 'url' => 'mikrotik.php', 'level' => '1'];
	$nav['mikrotik.php:queues']        = ['title' => __('Simple Queues', 'mikrotik'), 'mapping' => 'mikrotik.php:', 'url' => 'mikrotik.php', 'level' => '1'];
	$nav['mikrotik.php:users']         = ['title' => __('Users', 'mikrotik'), 'mapping' => 'mikrotik.php:', 'url' => 'mikrotik.php', 'level' => '1'];
	$nav['mikrotik.php:interfaces']    = ['title' => __('Interfaces', 'mikrotik'), 'mapping' => 'mikrotik.php:', 'url' => 'mikrotik.php', 'level' => '1'];
	$nav['mikrotik.php:storage']       = ['title' => __('Storage', 'mikrotik'), 'mapping' => 'mikrotik.php:', 'url' => 'mikrotik.php', 'level' => '1'];
	$nav['mikrotik.php:graphs']        = ['title' => __('Graphs', 'mikrotik'), 'mapping' => 'mikrotik.php:', 'url' => 'mikrotik.php', 'level' => '1'];
	$nav['mikrotik.php:wireless_aps']  = ['title' => __('Wireless Aps', 'mikrotik'), 'mapping' => 'mikrotik.php:', 'url' => 'mikrotik.php', 'level' => '1'];
	$nav['mikrotik.php:health']        = ['title' => __('Health', 'mikrotik'), 'mapping' => 'mikrotik.php:', 'url' => 'mikrotik.php', 'level' => '1'];
	$nav['mikrotik_users.php:']        = ['title' => __('MikroTik Users', 'mikrotik'), 'mapping' => 'index.php:', 'url' => 'mikrotik_users.php', 'level' => '1'];
	$nav['mikrotik_users.php:edit']    = ['title' => __('(edit)', 'mikrotik'), 'mapping' => 'index.php:,mikrotik_users.php:', 'url' => '', 'level' => '2'];
	$nav['mikrotik_users.php:actions'] = ['title' => __('Actions', 'mikrotik'), 'mapping' => 'index.php:,mikrotik_users.php:', 'url' => '', 'level' => '2'];

	return $nav;
}

/**
 * Top_header_tabs/top_graph_header_tabs hook: prints the MikroTik tab
 * icon/link in Cacti's page header, using the 'down' (active) icon when
 * currently viewing mikrotik.php. Called by Cacti's header rendering
 * via the 'top_header_tabs'/'top_graph_header_tabs' hooks.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to
 *                       build the tab's URL and image paths.
 */
function mikrotik_show_tab(): void {
	global $config;

	if (api_user_realm_auth('mikrotik.php')) {
		if (substr_count($_SERVER['REQUEST_URI'], 'mikrotik.php')) {
			print '<a href="' . $config['url_path'] . 'plugins/mikrotik/mikrotik.php"><img src="' . $config['url_path'] . 'plugins/mikrotik/images/tab_mikrotik_down.gif" alt="' . __('MikroTik', 'mikrotik') . '"></a>';
		} else {
			print '<a href="' . $config['url_path'] . 'plugins/mikrotik/mikrotik.php"><img src="' . $config['url_path'] . 'plugins/mikrotik/images/tab_mikrotik.gif" alt="' . __('MikroTik', 'mikrotik') . '"></a>';
		}
	}
}

/**
 * Looks up a graph template's id by its unique hash. Called throughout
 * the poller/UI code to resolve this plugin's known standard graph
 * templates.
 *
 * @param string $hash The graph template's hash to look up.
 *
 * @return int|null The matching graph_templates id, or null if not
 *                  found.
 */
function mikrotik_template_by_hash(string $hash) {
	return db_fetch_cell_prepared('SELECT id FROM graph_templates WHERE hash = ?', [$hash]);
}

/**
 * Looks up a data query's id by its unique hash. Called throughout the
 * poller/UI code to resolve this plugin's known standard data queries.
 *
 * @param string $hash The data query's hash to look up.
 *
 * @return int|null The matching snmp_query id, or null if not found.
 */
function mikrotik_data_query_by_hash(string $hash) {
	return db_fetch_cell_prepared('SELECT id FROM snmp_query WHERE hash = ?', [$hash]);
}

/**
 * Builds a 'view graphs' icon link to Cacti's selective graphs view for
 * all graphs using any of a set of graph template hashes, optionally
 * restricted to a specific device and/or SNMP index search string.
 * Called from mikrotik.php's list views to render each row's graph
 * link.
 *
 * @param array|null $hashes  The list of graph template hashes to
 *                            include. May be null when the caller's
 *                            hash list global has not been populated,
 *                            in which case the placeholder link is
 *                            returned.
 * @param int        $host_id Optional host id to restrict the search
 *                            to a single device.
 * @param string     $search  Optional SNMP index substring to restrict
 *                            the search to.
 *
 * @return string An HTML anchor linking to the matching graphs, or a
 *                disabled-looking placeholder link if none are found.
 *
 * @global array $config Cacti global configuration array; used to
 *                       build the link URL.
 */
function mikrotik_graphs_url_by_template_hashs(?array $hashes, int $host_id = 0, string $search = ''): string {
	global $config;

	$sql_where  = '';
	$sql_params = [];

	if ($host_id != 0) {
		$sql_where .= ' AND gl.host_id = ?';
		$sql_params[] = $host_id;
	}

	// Callers pass '%' for spaces on purpose, so only the value is bound and
	// LIKE wildcards in it keep their meaning.
	if ($search != '') {
		$sql_where .= ' AND gl.snmp_index LIKE ?';
		$sql_params[] = '%' . $search . '%';
	}

	if (cacti_sizeof($hashes)) {
		$graphs = array_rekey(db_fetch_assoc_prepared('SELECT gl.id
			FROM graph_local AS gl
			INNER JOIN graph_templates AS gt
			ON gl.graph_template_id=gt.id
			WHERE gt.hash IN (' . implode(', ', array_fill(0, cacti_sizeof($hashes), '?')) . ")
			$sql_where",
			array_merge(array_values($hashes), $sql_params)), 'id', 'id');

		if (cacti_sizeof($graphs)) {
			return "<a class='pic' href='" . htmlspecialchars($config['url_path'] . 'plugins/mikrotik/mikrotik.php?action=graphs&reset=1&style=selective&graph_list=' . implode(',', $graphs)) . "'><i class='fas fa-chart-line' style='color:orange;' title='" . __esc('View Graphs', 'mikrotik') . "'></i></a>";
		} else {
			return "<a class='pic' href='#'><i class='fas fa-chart-line' title='" . __esc('Graphs Skipped by Rule, or Not Created', 'mikrotik') . "'></i></a>";
		}
	} else {
		return "<a class='pic' href='#'><i class='fas fa-chart-line' title='" . __esc('Graphs Skipped by Rule, or Not Created', 'mikrotik') . "'></i></a>";
	}
}

/**
 * Returns the RouterOS API port for a device's stored credentials: the
 * per-device port when one is configured (1-65535), otherwise the
 * RouterOS default for the selected transport, 8729 for api-ssl and 8728
 * for the plaintext api service.
 *
 * @param array $creds The plugin_mikrotik_credentials row; uses its 'ssl'
 *                     and 'port' columns.
 *
 * @return int The TCP port to connect to.
 */
function mikrotik_api_port(array $creds): int {
	$port = (int) ($creds['port'] ?? 0);

	if ($port >= 1 && $port <= 65535) {
		return $port;
	}

	return (isset($creds['ssl']) && $creds['ssl'] == 'on') ? 8729 : 8728;
}

/**
 * Checks whether a MikroTik device's api-ssl service is usable so the host
 * edit form can offer (or disable) the SSL option. A plain TCP connect is not
 * enough: RouterOS may accept the TCP connection on port 8729 while the TLS
 * handshake still fails (for example when api-ssl is misconfigured), which is
 * exactly the case that floods the log. So this performs a real TLS handshake
 * using the same certificate policy as the RouterOS client, and
 * swallows any connect/handshake warnings with a scoped error handler so the
 * probe itself never writes to the Cacti log.
 *
 * @param string $hostname The device hostname or IP address.
 * @param int    $port     The api-ssl TCP port (8729 by default).
 * @param float  $timeout  Connection timeout, in seconds.
 *
 * @return bool True when a TLS connection to the api-ssl port succeeds.
 */
function mikrotik_ssl_port_available(string $hostname, int $port = 8729, float $timeout = 2.0): bool {
	if (trim($hostname) === '') {
		return false;
	}

	// @codeCoverageIgnoreStart
	// A closed port or a failed TLS handshake raises warnings that Cacti's
	// error handler logs even when prefixed with '@'. Swallow them for the
	// duration of the probe so merely opening the edit page stays quiet.
	set_error_handler(static function () { return true; });

	$allow_unverified = read_config_option('mikrotik_api_allow_unverified_tls') === 'on';
	$context          = stream_context_create([
		'ssl' => [
			'verify_peer'       => !$allow_unverified,
			'verify_peer_name'  => !$allow_unverified,
			'allow_self_signed' => $allow_unverified,
		],
	]);

	$errno  = 0;
	$errstr = '';

	$socket = @stream_socket_client('ssl://' . $hostname . ':' . $port, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $context);

	restore_error_handler();

	if ($socket === false) {
		return false;
	}

	fclose($socket);

	return true;
	// @codeCoverageIgnoreEnd
}

/**
 * Host_edit_top hook: when editing a device using this plugin's
 * MikroTik host template, adds credential fields (read-only
 * username/password) to the host edit form and, if credentials are
 * already set, attempts a live API connection to report success/
 * failure. Called by Cacti's host edit page via the 'host_edit_top'
 * hook.
 *
 * @return void
 *
 * @global array $fields_host_edit The host edit form's field
 *                                definitions array; appended with this
 *                                plugin's credential fields when
 *                                applicable.
 */
function mikrotik_host_top(): void {
	global $fields_host_edit;

	$id = get_filter_request_var('id');

	$template_id = db_fetch_cell('SELECT id FROM host_template WHERE hash="d364e2b9570f166ab33c8df8bd503887"');

	$is_tik = db_fetch_row_prepared('SELECT pmc.*, host.hostname AS device_address
		FROM host
		LEFT JOIN plugin_mikrotik_credentials AS pmc
		ON host.id=pmc.host_id
		WHERE host_template_id = ? AND host.id = ?', [$template_id, $id]);

	if (is_array($is_tik) && cacti_sizeof($is_tik)) {
		// @codeCoverageIgnoreStart
		// With SSL on, probe the port the poller will use. With SSL off a custom
		// port belongs to the plain API service, so probe the api-ssl default.
		$ssl_configured = (isset($is_tik['ssl']) && $is_tik['ssl'] == 'on');
		$ssl_port       = $ssl_configured ? mikrotik_api_port($is_tik) : 8729;
		$ssl_available  = mikrotik_ssl_port_available($is_tik['device_address'], $ssl_port);

		ob_start();
		form_text_box('mikrotik_password', '', '', '40', '30', 'password');
		$mikrotik_password_field = ob_get_clean();

		// SSL is always selectable so it can be enabled together with a custom
		// API Port in one save; a failed probe is only reported. Requiring a
		// save with SSL off first would make the connection test below send
		// the credentials in the clear. The poller never downgrades SSL.
		$ssl_array = [
			''   => __('No', 'mikrotik'),
			'on' => __('Yes', 'mikrotik')
		];

		if ($ssl_available) {
			$ssl_description = __('Connect to the MikroTik API over SSL (api-ssl, port %d). Enable the api-ssl service under IP > Services on the device before turning this on.', $ssl_port, 'mikrotik');
		} else {
			$ssl_description = __('An SSL connection to the MikroTik api-ssl service (port %d) could not be established. You can still enable SSL, for example together with a custom API Port; Cacti never falls back to the plain API port for an SSL device. Enable and verify the api-ssl service under IP > Services on the device.', $ssl_port, 'mikrotik');

			$ssl_array['on'] = __('Yes (currently unreachable)', 'mikrotik');
		}

		// A device without stored credentials starts on SSL when api-ssl answers
		$has_credentials = isset($is_tik['user']);
		$ssl_value       = $has_credentials ? (string) ($is_tik['ssl'] ?? '') : ($ssl_available ? 'on' : '');

		if ($ssl_value !== 'on') {
			$ssl_description .= ' ' . __('Without SSL the RouterOS API sends the password unencrypted.', 'mikrotik');
		}

		$mikrotik_ssl_field = [
			'method'        => 'drop_array',
			'friendly_name' => __('SSL', 'mikrotik'),
			'description'   => $ssl_description,
			'value'         => $ssl_value,
			'default'       => '',
			'array'         => $ssl_array
		];

		$fields_host_edit += [
			'mikrotik_head' => [
				'method'        => 'spacer',
				'collapsible'   => 'true',
				'friendly_name' => __('MikroTik Credentials', 'mikrotik')
			],
			'mikrotik_ssl'  => $mikrotik_ssl_field,
			'mikrotik_port' => [
				'method'        => 'textbox',
				'friendly_name' => __('API Port', 'mikrotik'),
				'description'   => __('The TCP port of the MikroTik API service, if it is not the RouterOS default. Leave this at 0 to use 8728, or 8729 when SSL is enabled.', 'mikrotik'),
				'value'         => (int) ($is_tik['port'] ?? 0),
				'default'       => '0',
				'max_length'    => '5',
				'size'          => '5'
			],
			'mikrotik_user' => [
				'method'        => 'textbox',
				'friendly_name' => __('Read Only User', 'mikrotik'),
				'description'   => __('Provide a read only username for the MikroTik.', 'mikrotik'),
				'value'         => $is_tik['user'],
				'max_length'    => '40',
				'size'          => '20'
			],
			'mikrotik_password' => [
				'method'        => 'custom',
				'friendly_name' => __('Password', 'mikrotik'),
				'description'   => __('Provide the read only password for this MikroTik. Leave this field blank to keep the currently stored password. Enter it again when you change the address of the device, the API port, the user or the SSL setting.', 'mikrotik'),
				'value'         => $mikrotik_password_field,
			]
		];

		if ($is_tik['user'] != '') {
			$ssl_note       = (!$ssl_available ? ' — ' . __('SSL not present on this device', 'mikrotik') : '');

			if (!mikrotik_api_password_applies($is_tik, (string) $is_tik['device_address'])) {
				$fields_host_edit += [
					'mikrotik_result' => [
						'method'        => 'other',
						'friendly_name' => __('Connection Result', 'mikrotik'),
						'description'   => __('Ok if Cacti can connect to the MikroTik over its API port.', 'mikrotik'),
						'value'         => __('The API connection of this device changed; enter the password again. Until then, Cacti does not log in.', 'mikrotik')
					]
				];
			} elseif ($ssl_configured && !$ssl_available) {
				// SSL is the configured transport but its port is unreachable.
				// Do not fall back to plaintext: that would send the stored
				// credentials over port 8728 in the clear. Skip the test instead.
				$fields_host_edit += [
					'mikrotik_result' => [
						'method'        => 'other',
						'friendly_name' => __('Connection Result', 'mikrotik'),
						'description'   => __('Ok if Cacti can connect to the MikroTik over its API port.', 'mikrotik'),
						'value'         => __('SSL is enabled but the api-ssl port (%d) is not reachable; connection not tested.', $ssl_port, 'mikrotik')
					]
				];
			} else {
				include_once('./plugins/mikrotik/RouterOS/routeros_api.class.php');

				$api = new RouterosAPI();

				$api->debug = false;

				$api->ssl                   = $ssl_configured;
				$api->port                  = mikrotik_api_port($is_tik);
				$api->ssl_allow_self_signed = read_config_option('mikrotik_api_allow_unverified_tls') === 'on';

				if ($api->connect($is_tik['device_address'], $is_tik['user'], $is_tik['password'])) {
					$api->disconnect();

					$fields_host_edit += [
						'mikrotik_result' => [
							'method'        => 'other',
							'friendly_name' => __('Connection Result', 'mikrotik'),
							'description'   => __('Ok if Cacti can connect to the MikroTik over its API port.', 'mikrotik'),
							'value'         => __('Connected Successfully', 'mikrotik') . $ssl_note
						]
					];
				} else {
					$fields_host_edit += [
						'mikrotik_result' => [
							'method'        => 'other',
							'friendly_name' => __('Connection Result', 'mikrotik'),
							'description'   => __('Ok if Cacti can connect to the MikroTik over its API port.', 'mikrotik'),
							'value'         => __('Connection Failed', 'mikrotik') . $ssl_note
						]
					];
				}
			}
		}
		// @codeCoverageIgnoreEnd
	}
}

/**
 * Whether the stored API password was entered for the present address of the
 * device. The address can also change without the device form, for example by
 * a command line script or automation. Until the upgrade has stored the
 * address, it is not known and the password is used as before. Called before each API login, from
 * mikrotik_host_top() and the poller's mikrotik_api_open().
 *
 * @param array<string, mixed> $creds    The plugin_mikrotik_credentials row.
 * @param string               $hostname The address of the device.
 *
 * @return bool False when the password must be entered again.
 */
function mikrotik_api_password_applies(array $creds, string $hostname): bool {
	return !isset($creds['hostname']) || strcasecmp(trim($creds['hostname']), trim($hostname)) === 0;
}

/**
 * Fills in the stored API password for a device that is saved without one,
 * when it still logs in to the same service. Otherwise the password stays
 * blank, and so does the address, which marks it as to be entered again.
 * Called from mikrotik_host_save().
 *
 * @param array<string, mixed> $creds  The submitted credentials.
 * @param array<string, mixed> $stored The stored row, or an empty array.
 *
 * @return array<string, mixed> The credentials to store.
 */
function mikrotik_keep_api_password(array $creds, array $stored): array {
	$waiting = ($stored['hostname'] ?? null) === '';

	if (($stored['password'] ?? '') === '' && !$waiting) {
		return $creds;
	}

	if (!$waiting
		&& mikrotik_api_password_applies($stored, $creds['hostname'])
		&& mikrotik_api_port($stored) === mikrotik_api_port($creds)
		&& ($stored['ssl'] ?? '')     === $creds['ssl']
		&& (string) $stored['user']   === $creds['user']) {
		$creds['password'] = $stored['password'];
	} else {
		$creds['hostname'] = '';
	}

	return $creds;
}

/**
 * Host_save hook: persists a submitted MikroTik read-only username,
 * password and SSL preference into plugin_mikrotik_credentials for the
 * saved host. The password field is write-only on the edit form: when it
 * is submitted blank, the previously stored password is preserved rather
 * than being overwritten with an empty value, unless the address, port, user
 * or SSL setting changed: then it is dropped and must be entered again, so
 * that it is not sent to another service. Called by Cacti's host edit
 * page via the 'host_save' hook.
 *
 * @param array $data The host save-hook data, including 'host_id'.
 *
 * @return array The unmodified $data array.
 */
function mikrotik_host_save(array $data): array {
	$id = $data['host_id'];

	if (isset_request_var('mikrotik_user')) {
		$ssl = (isset_request_var('mikrotik_ssl') && get_nfilter_request_var('mikrotik_ssl') == 'on') ? 'on' : '';

		// 0 keeps the RouterOS default port for the selected transport.
		$port = isset_request_var('mikrotik_port') ? trim((string) get_nfilter_request_var('mikrotik_port')) : '';

		if ($port !== '' && (!ctype_digit($port) || (int) $port > 65535)) {
			raise_message('mikrotik_port', __('The MikroTik API Port must be a number from 0 to 65535. The RouterOS default port will be used.', 'mikrotik'), MESSAGE_LEVEL_WARN);
		}

		$port = (ctype_digit($port) && (int) $port <= 65535) ? (int) $port : 0;

		$creds = [
			'host_id'  => $id,
			'user'     => (string) get_nfilter_request_var('mikrotik_user'),
			'password' => isset_request_var('mikrotik_password') ? (string) get_nfilter_request_var('mikrotik_password') : '',
			'ssl'      => $ssl,
			'port'     => $port,
			'hostname' => (string) db_fetch_cell_prepared('SELECT hostname FROM host WHERE id = ?', [$id])
		];

		if ($creds['password'] === '' && $creds['user'] !== '') {
			$stored = db_fetch_row_prepared('SELECT * FROM plugin_mikrotik_credentials WHERE host_id = ?', [$id]);
			$creds  = mikrotik_keep_api_password($creds, is_array($stored) ? $stored : []);

			if ($creds['hostname'] === '') {
				raise_message('mikrotik_password', __('The API connection of this device changed. Enter the MikroTik password again.', 'mikrotik'), MESSAGE_LEVEL_WARN);
			}
		}

		// These columns are added by an upgrade, which only runs when a plugin
		// page loads; a device saved before that must not fail.
		foreach (['port', 'hostname'] as $column) {
			if (!db_column_exists('plugin_mikrotik_credentials', $column)) {
				unset($creds[$column]);
			}
		}

		db_execute_prepared('REPLACE INTO plugin_mikrotik_credentials
			(`' . implode('`, `', array_keys($creds)) . '`)
			VALUES (' . implode(', ', array_fill(0, cacti_count($creds), '?')) . ')',
			array_values($creds));
	}

	return $data;
}

/**
 * Host_delete hook: removes this plugin's stored credentials for one
 * or more deleted hosts. Called by Cacti's host admin via the
 * 'host_delete' hook.
 *
 * @param array $data The list of deleted host ids.
 *
 * @return array The unmodified $data array.
 */
function mikrotik_host_delete(array $data): array {
	db_execute_prepared('DELETE FROM plugin_mikrotik_credentials WHERE host_id IN(' . implode(',', array_fill(0, cacti_sizeof($data), '?')) . ')', array_values($data));

	return $data;
}

/**
 * Removes files and directories that a previous version of this plugin
 * shipped but that have since moved or been deleted, using the tombstone
 * and whitelist lists in manifest.json. Whitelisted (user-data) paths and
 * any VCS metadata (.git*) are never touched; the dev-only tests/ tree is
 * removed. Any path that resolves outside the plugin directory (a tampered
 * manifest.json) is refused, and any file/directory that cannot be removed
 * (e.g. read-only) is reported to the Cacti log. Any top-level entry that is
 * neither expected nor a tombstone nor whitelisted is logged to the Cacti
 * log and left in place. Called on a plugin version change.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to resolve
 *                       the plugin directory.
 */
function mikrotik_prune_files(): void {
	global $config;

	$plugin_dir    = $config['base_path'] . '/plugins/mikrotik';
	$manifest_path = $plugin_dir . '/manifest.json';

	if (!is_readable($manifest_path)) {
		return;
	}

	$manifest = json_decode((string) file_get_contents($manifest_path), true);

	if (!is_array($manifest)) {
		cacti_log('WARNING: mikrotik manifest.json could not be parsed; skipping file prune', false, 'MIKROTIK');

		return;
	}

	$tombstones = isset($manifest['tombstones']) && is_array($manifest['tombstones']) ? $manifest['tombstones'] : [];
	$expected   = isset($manifest['expected'])   && is_array($manifest['expected'])   ? $manifest['expected']   : [];
	$whitelist  = isset($manifest['whitelist'])  && is_array($manifest['whitelist'])  ? $manifest['whitelist']  : [];

	$protected = function (string $rel) use ($whitelist): bool {
		if (strncmp($rel, '.git', 4) === 0 || strncmp($rel, '.md', 3) === 0) {
			return true;
		}

		foreach ($whitelist as $entry) {
			$entry = trim((string) $entry, '/');

			if ($entry !== '' && ($rel === $entry
				|| strncmp($rel, $entry . '/', strlen($entry) + 1) === 0
				|| strncmp($entry, $rel . '/', strlen($rel) + 1) === 0)) {
				return true;
			}
		}

		return false;
	};

	// Security: resolve the plugin directory so a tampered manifest.json
	// cannot steer the prune outside of it.
	$plugin_real = realpath($plugin_dir);

	// Remove tombstoned (moved/deleted) paths plus the dev-only tests/
	// tree and the phpunit.xml test configuration.
	$remove   = $tombstones;
	$remove[] = 'tests/';
	$remove[] = 'phpunit.xml';

	foreach ($remove as $rel) {
		$rel = trim((string) $rel, '/');

		if ($rel === '' || $protected($rel)) {
			continue;
		}

		// A tombstone must never contain '.'/'..' segments; a tampered manifest
		// could use them to escape the plugin directory or target its root.
		$segments = explode('/', $rel);

		if (in_array('.', $segments, true) || in_array('..', $segments, true)) {
			cacti_log(sprintf('WARNING: mikrotik prune refused to remove %s: path contains a traversal segment (tampered manifest.json?)', $rel), false, 'MIKROTIK');

			continue;
		}

		$path = $plugin_dir . '/' . $rel;

		if (!is_link($path) && !file_exists($path)) {
			continue;
		}

		// Refuse any path that, after resolving symlinks and ../ segments,
		// escapes the plugin directory (protects user data from a tampered
		// manifest.json).
		$anchor = is_link($path) ? dirname($path) : $path;
		$real   = realpath($anchor);

		if ($real === false || ($real !== $plugin_real && strncmp($real, $plugin_real . DIRECTORY_SEPARATOR, strlen((string) $plugin_real) + 1) !== 0)) {
			cacti_log(sprintf('WARNING: mikrotik prune refused to remove %s: path resolves outside the plugin directory (tampered manifest.json?)', $rel), false, 'MIKROTIK');

			continue;
		}

		if (is_dir($path) && !is_link($path)) {
			$removed = mikrotik_rmtree($path);
		} else {
			$removed = @unlink($path);
		}

		if (!$removed) {
			cacti_log(sprintf('WARNING: mikrotik upgrade could not remove %s (check file/directory permissions)', $rel), false, 'MIKROTIK');
		}
	}

	// Surface any top-level entry the manifest does not account for.
	$known = [];

	foreach (array_merge($expected, $tombstones) as $entry) {
		$top = explode('/', trim((string) $entry, '/'))[0];

		if ($top !== '') {
			$known[$top] = true;
		}
	}

	$entries = scandir($plugin_dir);

	foreach (($entries !== false ? $entries : []) as $entry) {
		if ($entry === '.' || $entry === '..' || $entry === 'tests' || $entry === 'phpunit.xml' || $protected($entry) || isset($known[$entry])) {
			continue;
		}

		cacti_log(sprintf('WARNING: mikrotik upgrade found a file/directory not described in manifest.json: %s (left in place)', $entry), false, 'MIKROTIK');
	}
}

/**
 * Recursively deletes a directory and its contents. Symlinks are removed
 * without being followed. Helper for mikrotik_prune_files().
 *
 * @param string $dir Absolute path to the directory to remove.
 *
 * @return bool True if the directory and everything under it was removed;
 *              false if any entry could not be deleted.
 */
function mikrotik_rmtree(string $dir): bool {
	$entries = scandir($dir);
	$ok      = true;

	foreach (($entries !== false ? $entries : []) as $entry) {
		if ($entry === '.' || $entry === '..') {
			continue;
		}

		$path = $dir . '/' . $entry;

		if (is_dir($path) && !is_link($path)) {
			if (!mikrotik_rmtree($path)) {
				$ok = false;
			}
		} elseif (!@unlink($path)) {
			$ok = false;
		}
	}

	if (!@rmdir($dir)) {
		$ok = false;
	}

	return $ok;
}
