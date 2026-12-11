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

chdir('../..');
include('./include/auth.php');
include_once('./lib/utility.php');
include_once('./lib/api_data_source.php');
include_once('./lib/api_graph.php');
include_once('./lib/api_device.php');

$user_actions = [
	1 => __('Delete', 'mikrotik'),
];

set_default_action('');

switch (get_request_var('action')) {
	case 'actions':
		form_actions();

		break;
	default:
		top_header();
		mikrotik_user();
		bottom_footer();

		break;
}

/* ------------------------
	The 'actions' function
   ------------------------ */

/**
 * Handles the bulk-action confirmation page/submission for the
 * Mikrotik users list (currently only 'delete'): on first display,
 * renders a confirmation box listing the selected users; on confirmed
 * submission, removes each selected user's associated data
 * sources/graphs and its plugin_mikrotik_users row, then redirects
 * back to the list. Called from this script's main request-dispatch
 * switch when action=actions.
 *
 * @return void
 *
 * @global array $colors            Reserved/declared for parity with
 *                                  other functions in this file; not
 *                                  used directly here.
 * @global array $user_actions      Map of drp_action value => action
 *                                  label, used as the confirmation
 *                                  box title.
 * @global array $fields_user_edit  Reserved/declared for parity with
 *                                  other functions in this file; not
 *                                  used directly here.
 */
function form_actions(): void {
	global $colors, $user_actions, $fields_user_edit;

	// Core validates CSRF tokens on POST, before dispatching this page.
	if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
		header('Allow: POST');
		http_response_code(405);

		return;
	}

	// ================= input validation =================
	get_filter_request_var('drp_action');
	// ====================================================

	// if we are to save this form, instead of display it
	if (isset_request_var('selected_items')) {
		$selected_keys  = get_request_var('selected_items');
		$selected_items = is_string($selected_keys)
			? mikrotik_users_from_keys($selected_keys === '' ? [] : explode(',', $selected_keys))
			: null;

		if ($selected_items === null) {
			http_response_code(400);

			return;
		}

		if (get_request_var('drp_action') == '1') { // delete
			if (!isset_request_var('delete_type')) {
				set_request_var('delete_type', 2);
			}

			$data_sources_to_act_on = [];
			$graphs_to_act_on       = [];

			// Names are data, not search expressions, so they are bound as
			// parameters: Cacti 1.2.29 and 1.2.30 array_to_sql_or() does not quote.
			if (cacti_sizeof($selected_items)) {
				$placeholders = implode(',', array_fill(0, cacti_sizeof($selected_items), '?'));
				$params       = array_merge($selected_items, [mikrotik_data_query_by_hash('ce63249e6cc3d52bc69659a3f32194fe')]);

				$data_sources = db_fetch_assoc_prepared("SELECT
					data_local.id AS local_data_id
					FROM data_local
					WHERE data_local.snmp_index IN ($placeholders)
					AND snmp_query_id = ?",
					$params);

				if (cacti_sizeof($data_sources)) {
					foreach ($data_sources as $data_source) {
						$data_sources_to_act_on[] = $data_source['local_data_id'];
					}
				}

				$graphs = db_fetch_assoc_prepared("SELECT
					graph_local.id AS local_graph_id
					FROM graph_local
					WHERE graph_local.snmp_index IN ($placeholders)
					AND snmp_query_id = ?",
					$params);

				if (cacti_sizeof($graphs)) {
					foreach ($graphs as $graph) {
						$graphs_to_act_on[] = $graph['local_graph_id'];
					}
				}

				api_data_source_remove_multi($data_sources_to_act_on);

				api_graph_remove_multi($graphs_to_act_on);

				db_execute_prepared("DELETE FROM plugin_mikrotik_users WHERE name IN ($placeholders)", $selected_items);
			}
		}

		header('Location: mikrotik_users.php?header=false');

		exit;
	}

	// setup some variables
	$user_list  = '';
	$user_keys  = [];
	$save_html  = '';

	// loop through each of the users selected on the previous page, keyed by mikrotik_users_key()
	foreach ($_POST as $var => $val) {
		if (preg_match('/^chk_(.+)$/', $var, $matches) && mikrotik_users_is_key($matches[1])) {
			$user_keys[] = $matches[1];
		}
	}

	// ================= input validation =================
	$user_array = mikrotik_users_from_keys($user_keys) ?? [];
	// ====================================================

	foreach ($user_array as $user_name) {
		$user_list .= '<li>' . html_escape($user_name) . '</li>';
	}

	top_header();

	html_start_box($user_actions[get_request_var('drp_action')], '60%', false, 3, 'center', '');

	print "<form action='mikrotik_users.php' autocomplete='off' method='post'>\n";

	if (cacti_sizeof($user_array)) {
		if (get_request_var('drp_action') == '1') { // delete
			print "	<tr>
					<td class='textArea'>
						<p>" . __('Click \'Continue\' to Delete the following Users(s) and their Graph(s).', 'mikrotik') . '</p>
						<ul>' . $user_list . '</ul>';
			print "</td></tr>
					</td>
				</tr>\n
				";
			$save_html = "<input class='cactiReturnTo' type='button' value='" . __esc('Cancel', 'mikrotik') . "'>&nbsp;<input type='submit' value='" . __esc('Continue', 'mikrotik') . "' title='" . __esc('Delete Device(s)', 'mikrotik') . "'>";
		}
	} else {
		print "<tr><td><span class='textError'>" . __('You must select at least one User.', 'mikrotik') . "</span></td></tr>\n";
		$save_html = "<input class='cactiReturnTo' type='button' value='" . __esc('Return', 'mikrotik') . "'>";
	}

	print "<tr class='saveRow'>
		<td colspan='2' align='right' bgcolor='#eaeaea'>
			<input type='hidden' name='action' value='actions'>
			<input type='hidden' name='selected_items' value='" . html_escape(implode(',', array_map('mikrotik_users_key', $user_array))) . "'>
			<input type='hidden' name='drp_action' value='" . get_request_var('drp_action') . "'>
			$save_html
		</td>
	</tr>\n";

	html_end_box();

	bottom_footer();
}

/**
 * Renders the main Mikrotik Users list page: validates/stores this
 * view's filter request variables (rows, type, page, status, text
 * filter, sort), then queries and displays a sortable/paginated table
 * of Mikrotik PPP/hotspot users along with the bulk-actions dropdown.
 * Called from this script's main request-dispatch switch as the
 * default view.
 *
 * @return void
 *
 * @global array $user_actions Map of drp_action value => action label,
 *                             used for the bulk-actions dropdown.
 * @global array $item_rows    Cacti's standard row-count option list,
 *                             used to populate the rows dropdown.
 */
function mikrotik_user(): void {
	global $user_actions, $item_rows;

	// ================= input validation and session storage =================
	$filters = [
		'rows' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
			],
		'type' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
			],
		'page' => [
			'filter'  => FILTER_VALIDATE_INT,
			'default' => '1'
			],
		'status' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1',
			],
		'filter' => [
			'filter'  => FILTER_CALLBACK,
			'pageset' => true,
			'default' => '',
			'options' => ['options' => 'sanitize_search_string']
			],
		'sort_column' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'name',
			'options' => ['options' => 'sanitize_search_string']
			],
		'sort_direction' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'ASC',
			'options' => ['options' => 'sanitize_search_string']
			]
	];

	validate_store_request_vars($filters, 'sess_mtue');
	// ================= input validation and session storage =================

	// if the number of rows is -1, set it to the default
	if (get_request_var('rows') != '-1') {
		$rows = get_request_var('rows');
	} else {
		$rows = read_config_option('num_rows_table');
	}

	?>
	<script type='text/javascript' <?php print plugin_mikrotik_csp_nonce(); ?>>
	function applyFilter(objForm) {
		strURL  = 'mikrotik_users.php?filter=' + $('#filter').val();
		strURL += '&status=' + $('#status').val();
		strURL += '&type=' + $('#type').val();
		strURL += '&rows=' + $('#rows').val();
		strURL += '&header=false';
		loadPageNoHeader(strURL);
	}

	function clearFilter() {
		strURL  = 'mikrotik_users.php?clear=1';
		strURL += '&header=false';
		loadPageNoHeader(strURL);
	}

	$(function() {
		$('#type, #rows, #status').off('change').on('change', function() {
			applyFilter();
		});

		$('#refresh').off('click').on('click', function() {
			applyFilter();
		});

		$('#clear').off('click').on('click', function() {
			clearFilter();
		});

		$('#users').submit(function(event) {
			event.preventDefault();
			applyFilter();
		});
	});
	</script>
	<?php

	html_start_box(__('MikroTik Users', 'mikrotik'), '100%', false, 3, 'center', '');

	?>
	<tr class='even'>
		<td>
		<form id='users' action='mikrotik_users.php'>
			<table class='filterTable'>
				<tr>
					<td>
						<?php print __('Search', 'mikrotik'); ?>
					</td>
					<td>
						<input type='text' id='filter' size='25' value='<?php print htmlspecialchars(get_request_var('filter')); ?>'>
					</td>
					<td>
						<?php print __('Type', 'mikrotik'); ?>
					</td>
					<td>
						<select id='type'>
							<option value='-1'<?php if (get_request_var('type') == '-1') {?> selected<?php }?>><?php print __('All', 'mikrotik'); ?></option>
							<option value='0'<?php if (get_request_var('type') == '0') {?> selected<?php }?>><?php print __('Hotspot', 'mikrotik'); ?></option>
							<option value='1'<?php if (get_request_var('type') == '1') {?> selected<?php }?>><?php print __('PPPoe', 'mikrotik'); ?></option>
						</select>
					</td>
					<td>
						<?php print __('Users', 'mikrotik'); ?>
					</td>
					<td>
						<select id='rows'>
							<option value='-1'<?php if (get_request_var('rows') == '-1') {?> selected<?php }?>><?php print __('Default', 'mikrotik'); ?></option>
							<?php
							if (cacti_sizeof($item_rows)) {
								foreach ($item_rows as $key => $value) {
									print "<option value='" . $key . "'";

									if (get_request_var('rows') == $key) {
										print ' selected';
									} print '>' . htmlspecialchars($value) . "</option>\n";
								}
							}
	?>
						</select>
					</td>
					<td>
						<?php print __('Status', 'mikrotik'); ?>
					</td>
					<td>
						<select id='status'>
							<option value='-1'<?php if (get_request_var('status') == '-1') {?> selected<?php }?>><?php print __('All', 'mikrotik'); ?></option>
							<option value='1'<?php if (get_request_var('status') == '1') {?> selected<?php }?>><?php print __('Active', 'mikrotik'); ?></option>
							<option value='2'<?php if (get_request_var('status') == '2') {?> selected<?php }?>><?php print __('Inactive', 'mikrotik'); ?></option>
						</select>
					<td>
						<span>
							<input id='refresh' type='button' value='<?php print __esc('Go', 'mikrotik'); ?>' title='<?php print __esc('Set/Refresh Filters', 'mikrotik'); ?>'>
							<input id='clear' type='button' value='<?php print __esc('Clear', 'mikrotik'); ?>' title='<?php print __esc('Clear Filters', 'mikrotik'); ?>'>
						<span>
					</td>
				</tr>
			</table>
		</form>
		</td>
	</tr>
	<?php

	html_end_box();

	// form the 'where' clause for our main sql query
	if (strlen(get_request_var('filter'))) {
		$sql_where = 'WHERE (name LIKE ' . db_qstr('%' . get_request_var('filter') . '%') . ") AND name!=''";
	} else {
		$sql_where = "WHERE name!=''";
	}

	if (get_request_var('status') == 1) {
		$sql_where .= ' AND present=1';
	} elseif (get_request_var('status') == 2) {
		$sql_where .= ' AND present=0';
	}

	if (get_request_var('type') == '0') {
		$sql_where .= (strlen($sql_where) ? ' AND' : 'WHERE') . ' userType=0';
	} elseif (get_request_var('type') == '1') {
		$sql_where .= (strlen($sql_where) ? ' AND' : 'WHERE') . ' userType=1';
	}

	$total_rows = db_fetch_cell("SELECT
		COUNT(DISTINCT name)
		FROM plugin_mikrotik_users
		$sql_where");

	$sql_order = get_order_string();
	$sql_limit = ' LIMIT ' . ($rows * (get_request_var('page') - 1)) . ', ' . $rows;

	$sql_query = "SELECT name, domain, userType, MAX(last_seen) AS last_seen, MAX(present) AS present
		FROM plugin_mikrotik_users
		$sql_where
		GROUP BY name, domain
		$sql_order
		$sql_limit";

	$users = db_fetch_assoc($sql_query);

	$nav = html_nav_bar('mikrotik_users.php?filter=' . get_request_var('filter'), MAX_DISPLAY_PAGES, get_request_var('page'), $rows, $total_rows, 6, __('Users', 'mikrotik'), 'page', 'main');

	form_start('mikrotik_users.php', 'chk');

	print $nav;

	html_start_box('', '100%', false, 3, 'center', '');

	$display_text = [
		'name'      => [__('User Name', 'mikrotik'), 'ASC'],
		'domain'    => [__('Domain', 'mikrotik'), 'ASC'],
		'type'      => [__('Type', 'mikrotik'), 'ASC'],
		'last_seen' => [__('Last Seen', 'mikrotik'), 'DESC'],
		'present'   => [__('Active', 'mikrotik'), 'ASC']];

	html_header_sort_checkbox($display_text, get_request_var('sort_column'), get_request_var('sort_direction'), false);

	if (cacti_sizeof($users)) {
		foreach ($users as $user) {
			form_alternate_row('line' . mikrotik_users_key($user['name']), true);
			form_selectable_cell("<span class='noLinkEditMain'>" . filter_value($user['name'], get_request_var('filter')) . '</span>', $user['name'], 250);
			form_selectable_cell(($user['domain'] != '' ? html_escape($user['domain']) : 'Not Set'), $user['name']);
			form_selectable_cell(($user['userType'] == '0' ? 'Hotspot' : 'PPPoe'), $user['name']);
			form_selectable_cell(html_escape($user['last_seen']), $user['name']);
			form_selectable_cell(($user['present'] == 0 ? '<b><i>' . __('Inactive', 'mikrotik') . '</i></b>' : '<b><i>' . __('Active', 'mikrotik') . '</i></b>'), $user['name']);
			form_checkbox_cell($user['name'], mikrotik_users_key($user['name']));
			form_end_row();
		}
	} else {
		print '<tr><td><em>' . __('No Users Found', 'mikrotik') . '</em></td></tr>';
	}

	html_end_box(false);

	if (cacti_sizeof($users)) {
		print $nav;
	}

	// draw the dropdown containing a list of available actions for this form
	draw_actions_dropdown($user_actions);

	form_end();
}

/**
 * Encodes a user name as the key of its row and checkbox on the list.
 *
 * RouterOS user names hold any character, while Cacti builds the checkbox
 * field name from the key and PHP rewrites dots and spaces in field names,
 * so the name travels as lowercase hex.
 *
 * @param string $name The user name as stored in plugin_mikrotik_users
 *
 * @return string The hex encoded name
 */
function mikrotik_users_key(string $name): string {
	return bin2hex($name);
}

/**
 * Checks that a value is a key made by mikrotik_users_key().
 *
 * @param mixed $key The value taken from the request
 *
 * @return bool True when the value is a non empty lowercase hex string
 */
function mikrotik_users_is_key($key): bool {
	return is_string($key) && preg_match('/^(?:[0-9a-f]{2})+\z/', $key) === 1;
}

/**
 * Decodes selected user keys into the user names that exist.
 *
 * Every key is checked before the database is read. Names that are not
 * stored are dropped. A name shown on the list is a stored value, so the
 * table returns it unchanged.
 *
 * @param array<mixed> $keys The keys made by mikrotik_users_key()
 *
 * @return array<int, string>|null The existing user names, without
 *                                 duplicates, or null when a key is malformed
 */
function mikrotik_users_from_keys(array $keys): ?array {
	$names = [];

	foreach ($keys as $key) {
		if (!mikrotik_users_is_key($key)) {
			return null;
		}

		$names[] = (string) hex2bin($key);
	}

	$names = array_values(array_unique($names));

	if (!cacti_sizeof($names)) {
		return [];
	}

	$placeholders = implode(',', array_fill(0, cacti_sizeof($names), '?'));
	$stored       = db_fetch_assoc_prepared("SELECT name
		FROM plugin_mikrotik_users
		WHERE name IN ($placeholders)",
		$names);

	return array_values(array_intersect($names, array_column((array) $stored, 'name')));
}
