# AI Coding Agent Instructions

## Priority Guidelines

When generating code for this repository:

1. **Version Compatibility**: This is a Cacti plugin (`mikrotik`, version 3.6.1) targeting Cacti 1.2.29+
2. **Context Files**: Prioritize patterns and standards defined in this file (`AGENTS.md`)
3. **Codebase Patterns**: When context files don't provide specific guidance, scan the codebase for established patterns
4. **Architectural Consistency**: Maintain plugin-based architecture extending Cacti core
5. **Code Quality**: Prioritize security, maintainability, and compatibility in all generated code

## Technology Stack

### Core Technologies
- **PHP**: Compatible with Cacti 1.2.x supported versions
- **Platform**: Cacti Plugin Architecture (Cacti 1.2.29+)
- **Database**: MySQL/MariaDB with InnoDB engine
- **SNMP**: Cacti's SNMP library for MikroTik RouterOS device polling

### Key Dependencies
- Cacti core framework (`api_plugin_*`, `db_*`, `cacti_snmp_*`)
- `RouterOS/` and `templates/` provide device/graph template XML used during discovery
- Optional: `gettext` for internationalization

## Project Structure

```
mikrotik/               # Repository root (install to plugins/mikrotik/ in Cacti)
├── RouterOS/           # RouterOS-specific data query/template assets
├── templates/          # Graph/device template XML (exported *.xml.gz packages)
├── resource/           # Script-server data query XML (resource/script_server/mikrotik_*.xml)
├── scripts/            # Script-server data backends (ss_mikrotik_*.php) feeding graph data sources
├── images/             # UI icons
├── locales/            # Internationalization files
├── mikrotik.php        # Main viewer page (tabs, interfaces, queues, trees, wireless)
├── mikrotik_users.php  # Admin page for wireless/PPPoE user views
├── poller_graphs.php   # Graph URL helper output
├── poller_mikrotik.php # Background poller entry point (CLI)
├── mikrotik-6.mib      # Vendor MIB reference (RouterOS 6)
├── mikrotik-7.mib      # Vendor MIB reference (RouterOS 7)
├── INFO                # Plugin metadata (name, version, compat)
├── README.md
└── setup.php           # Plugin install/uninstall/upgrade hooks
```

## Naming Conventions

### Function Names
- **Plugin lifecycle/hook-registration functions** MUST be prefixed `plugin_mikrotik_`: `plugin_mikrotik_install()`, `plugin_mikrotik_upgrade()`, `plugin_mikrotik_version()`.
- **All other functions** MUST be prefixed `mikrotik_`: `mikrotik_check_upgrade()`, `mikrotik_get_network()`, `mikrotik_users_exist()`.
- Match the existing prefix used by the function you are editing; do not introduce a third naming scheme.

### Database Tables
All plugin tables are prefixed `plugin_mikrotik_` (see `plugin_mikrotik_uninstall()` for the authoritative list):

```
plugin_mikrotik_system, plugin_mikrotik_system_health, plugin_mikrotik_storage,
plugin_mikrotik_users, plugin_mikrotik_trees, plugin_mikrotik_queues,
plugin_mikrotik_interfaces, plugin_mikrotik_wireless_aps,
plugin_mikrotik_wireless_registrations, plugin_mikrotik_processes,
plugin_mikrotik_processor, plugin_mikrotik_credentials, plugin_mikrotik_dhcp,
plugin_mikrotik_dns, plugin_mikrotik_lists
```

### Variables and Constants
- Use snake_case for variables: `$host_id`, `$graph_template`.

## Code Style

### Indentation and Formatting
- **Tabs**: Use tabs (not spaces) for indentation throughout all PHP files.
- **Braces**: Opening brace on the same line for functions and control structures.
- **Spacing**: Space after control structure keywords (`if`, `foreach`, `while`).

### File Headers
ALL PHP files MUST include the standard GPL v2 license header used throughout this repository (see `setup.php` for the exact block), crediting "The Cacti Group".

### JavaScript

- **Scope:** These rules apply to new JavaScript and to the code you are editing. Existing files such as `js/cards.js` and `js/mikrotik_dashboard.js` still use native DOM APIs heavily. Do not rewrite existing code only to comply. Vendored and third-party libraries are exempt and must not be modified. This includes the libraries bundled with Cacti core (jQuery, jQuery UI, and the other third-party files under `include/js/`). `js/cards.js` is a copy of Cacti core's shared card library (`include/js/cards.js`); keep it identical to core and make changes there.
- In new or edited code, use jQuery for DOM selection and manipulation, and always reference it through the `$` alias, for example `$('#id')`, `$('.class').addClass('active')`, and `$(document).on('click', '.selector', handler)`.
- In new or edited code, do not use native DOM APIs to select or manipulate elements (`document.getElementById()`, `document.querySelector()`/`querySelectorAll()`, `getElementsByClassName()`, `innerHTML`, `classList`, `element.style`, `addEventListener()`, and similar), and do not write the long-form `jQuery(...)` in place of `$`.
- **Untrusted data:** Insert untrusted or user-supplied plain text with `.text()`, and set form control values with `.val()`. Pass untrusted values to `.attr()` only for fixed, inert attributes such as `title`, `alt`, or `aria-label`, with one exception: an untrusted URL may be assigned to `href` on an `<a>` element or `src` on an `<img>` element, but only after it is validated against an allowed scheme (for example `https:` or `http:`, never `javascript:` or `data:`) and, where appropriate, an allowed origin. Never put untrusted values in event-handler attributes (`onclick`, `onerror`, and the other `on*` attributes), `style`, or `srcdoc`, because the browser interprets those values as code. Keep the URLs of scripts, stylesheets, iframes, objects, and form `action` targets under application control. Never build them from untrusted input, because an allowed `https:` scheme does not make the fetched content safe. Use `.html()` only with markup that was already escaped server-side by Cacti's helpers (for example `html_escape()`). `$(el).html(userData)` is the same XSS sink as `innerHTML`.
- **jQuery version:** Use the jQuery bundled with Cacti core. Do not add, vendor, or load from a CDN another copy of jQuery or jQuery UI. Cacti `develop` ships jQuery 4.x and Cacti 1.2.x ships jQuery 3.x, so write code that runs on both. Avoid the APIs removed in jQuery 4, such as `$.trim()`, `$.isArray()`, `$.isFunction()`, `$.isNumeric()`, `$.type()`, `$.parseJSON()`, and `$.now()`. Use native equivalents instead, such as `String.prototype.trim()`, `Array.isArray()`, `typeof`, `JSON.parse()`, and `Date.now()`.

## Security Standards

### SQL Query Security
Prefer prepared statements for anything involving variable input:

```php
// CORRECT
db_column_exists('plugin_mikrotik_trees', 'prevPackets');
db_execute_prepared('DELETE FROM plugin_mikrotik_users WHERE host_id = ?', array($host_id));

// AVOID - raw concatenation of untrusted input
db_execute("SELECT * FROM plugin_mikrotik_users WHERE host_id = $host_id");
```
Note: several existing `db_execute("ALTER TABLE ...")` upgrade statements use static, hardcoded SQL (no user input) — this is acceptable for DDL, but any query built from request/device data must use the `_prepared` variants.

### Input Validation
Use `get_filter_request_var()` / `get_nfilter_request_var()` for request input; never read `$_GET`/`$_POST` directly.

`get_filter_request_var()` (and its `gfrv()` shorthand, where available) called with only the
`$name` argument (no regex/filter as the 2nd/3rd argument) already validates the value as numeric
and returns it as a **string** -- it does not return an int, and it halts execution if the request
value is not numeric. Because of this, do NOT cast its output to `(int)` when the result is only
used for string output (e.g. `print`/`echo`, string concatenation, embedding in HTML/JS); the cast
is redundant. Only cast when the value is genuinely used in an integer/numeric context (e.g.
arithmetic, strict `===` comparisons).

## Database Operations

### Upgrade Handling
Version-gate schema changes in `mikrotik_check_upgrade()` (`setup.php`), comparing `plugin_mikrotik_version()['version']` against the stored `plugin_config` row, and re-enable hooks via `api_plugin_enable_hooks('mikrotik')` when upgrading an enabled plugin:

```php
function mikrotik_check_upgrade() {
	global $config, $database_default;

	$info    = plugin_mikrotik_version();
	$current = $info['version'];
	$old     = db_fetch_cell("SELECT version FROM plugin_config WHERE directory='mikrotik'");

	if ($current != $old) {
		if (api_plugin_is_enabled('mikrotik')) {
			api_plugin_enable_hooks('mikrotik');
		}
		// db_column_exists()/db_table_exists() guarded ALTER/CREATE statements here
	}
}
```

## Internationalization

ALL user-facing strings MUST use `__()` with the `'mikrotik'` text domain:

```php
api_plugin_register_realm('mikrotik', 'mikrotik.php', __('MikroTik Viewer', 'mikrotik'), 1);
```

## Plugin Architecture

### Plugin Hooks
Register all plugin hooks in `plugin_mikrotik_install()` (`setup.php`):

```php
api_plugin_register_hook('mikrotik', 'config_arrays',         'mikrotik_config_arrays',         'setup.php');
api_plugin_register_hook('mikrotik', 'config_settings',       'mikrotik_config_settings',       'setup.php');
api_plugin_register_hook('mikrotik', 'draw_navigation_text',  'mikrotik_draw_navigation_text',  'setup.php');
api_plugin_register_hook('mikrotik', 'poller_bottom',         'mikrotik_poller_bottom',         'setup.php');
api_plugin_register_hook('mikrotik', 'top_header_tabs',       'mikrotik_show_tab',              'setup.php');
api_plugin_register_hook('mikrotik', 'top_graph_header_tabs', 'mikrotik_show_tab',              'setup.php');
api_plugin_register_hook('mikrotik', 'host_edit_top',         'mikrotik_host_top',              'setup.php');
api_plugin_register_hook('mikrotik', 'host_save',             'mikrotik_host_save',             'setup.php');
api_plugin_register_hook('mikrotik', 'host_delete',           'mikrotik_host_delete',            'setup.php');

api_plugin_register_realm('mikrotik', 'mikrotik.php', __('MikroTik Viewer', 'mikrotik'), 1);
api_plugin_register_realm('mikrotik', 'mikrotik_users.php', __('MikroTik Admin', 'mikrotik'), 1);
```

## Best Practices

1. Match existing filter/table/graph-URL helper patterns (`mikrotik_get_graph_url()`, `mikrotik_get_graph_template_url()`) rather than introducing new ones.
2. Always guard schema changes with `db_column_exists()`/`db_table_exists()` before altering.
3. Use Cacti's SNMP wrapper functions defensively; RouterOS devices vary in supported OIDs across firmware versions.
4. Wrap all user-facing strings with `__('text', 'mikrotik')`.

## Common Pitfalls to Avoid

```php
// WRONG - unfiltered request var
$host_id = $_GET['host_id'];

// CORRECT
$host_id = get_filter_request_var('host_id');

// WRONG - unconditional ALTER TABLE on every load
db_execute("ALTER TABLE plugin_mikrotik_trees ADD COLUMN prevPackets ...");

// CORRECT - guarded
if (!db_column_exists('plugin_mikrotik_trees', 'prevPackets')) {
	db_execute("ALTER TABLE plugin_mikrotik_trees ADD COLUMN prevPackets BIGINT UNSIGNED default NULL AFTER prevBytes");
}
```

## Version Control

Document all changes in `CHANGELOG.md`; use descriptive commit messages referencing issue/PR numbers when applicable.

## CI & Dependency Baselines

- Do not commit a `composer.json` or `composer.lock` in this plugin's own repo root — the shared CI workflow installs Pest/dev dependencies into Cacti's own Composer-managed vendor tree (checked out alongside the plugin). Use Cacti's `composer.json`, not a plugin-local one.
- Do not add a plugin-local `.phpstan.neon`/`phpstan.neon` or `.php-cs-fixer.php`/`.php-cs-fixer.dist.php` — lint/static-analysis steps run against Cacti's own config from the Cacti core checkout, targeting this plugin's directory. Use the Cacti version, not a plugin-local config.
- Prefer Cacti's `cacti_count()`/`cacti_sizeof()` wrappers over the raw `count()`/`sizeof()` builtins in new or edited code.

## Internationalization (i18n)

- Translatable strings are managed with GNU gettext via `locales/build_gettext.sh`. `locales/po/cacti.pot` is the source template; Weblate owns syncing the per-language `.po`/`.mo` files from it.
- **Never commit the per-language `.po` or compiled `.mo` files** (`locales/po/*.po`, `locales/LC_MESSAGES/*.mo`) in a plugin PR. Weblate is the sole owner of those catalogs, and regenerating them here produces spurious diffs and merge conflicts. `locales/po/cacti.pot` is the ONLY translation artifact a PR may add or modify.
- When a pull request adds or changes a string wrapped in `__()`/`__n()`/`__esc()`/`__x()`/`__xn()`/`__gettext()`, run `locales/build_gettext.sh` before pushing and stage `locales/po/cacti.pot` only. `build_gettext.sh` also rewrites the `.po`/`.mo` files as a side effect — revert those before committing (`git checkout -- locales/po/*.po locales/LC_MESSAGES`), or run only the `xgettext` step that targets `cacti.pot`.

## References

- [Cacti main repo](https://github.com/Cacti/cacti/tree/1.2.x)
- [Cacti Documentation](https://www.github.com/Cacti/documentation)
- `README.md` for feature descriptions
- `CHANGELOG.md` for version history

## Security & Quality Conventions

These conventions apply across the Cacti plugin fleet and should be followed whenever touching
existing code or adding new code, not just in dedicated cleanup passes:

- **No hardcoded third-party hosts.** Never hardcode a third-party IP address, hostname, or URL
  in plugin code (even for tooling/download helpers). Expose it as a plugin setting instead, with
  secure-by-default values (e.g. an SSL-verification setting that defaults to verify-on).
- **Prepared statements over `db_qstr()`.** Build dynamic `WHERE` clauses using the
  `$sql_where`/`$sql_params` prepared-statement pattern, not string concatenation via `db_qstr()`.
- **Use `html_escape_request_var()`.** Prefer it over the `html_escape(get_request_var(...))` call
  chain.
- **Harden `unserialize()`.** Always pass `['allowed_classes' => false]` as the second argument.
- **i18n text domain.** Every `__()`/`__esc()` call must include this plugin's text domain as the
  final argument, except when deliberately comparing against a literal, untranslated Cacti-core
  label.
- **Plugin table-creation API.** Use `api_plugin_db_table_create()`/`api_plugin_db_add_column()`
  (from Cacti core's `lib/plugins.php`) instead of raw `CREATE TABLE`/`ALTER TABLE ... ADD COLUMN`.
  Both are idempotent (safe no-ops when already applied), so the same call can run unconditionally
  from both the install AND upgrade paths.
- **PHPDoc shape.** Every function gets a PHPDoc block: a one-line description, a blank comment
  line, `@param` lines, a blank comment line, then `@return`. Infer parameter/return types from
  actual usage; don't change the function's real type-hints in the same pass (let static analysis
  flag mismatches separately). Skip vendored third-party library files.

## File manifest & upgrade pruning

The plugin ships a root `manifest.json` with three arrays: `tombstones` (files/directories older versions shipped that have since moved or been removed), `expected` (the top-level files and directories that ship today, directories written with a trailing `/`), and `whitelist` (paths holding user data that must never be touched). Keep `expected` current: CI runs `tests/bin/validate-manifest.php`, which fails on any drift between `expected` and the real top-level tree (it ignores `tests/`, `phpunit.xml`, `.git*`, `.md*`, and whitelisted paths). Custom customer CSS/theme files belong in `expected`, and stylesheets live in `css/` (not `themes/`). On upgrade, `mikrotik_prune_files()` deletes the tombstoned paths, the dev-only `tests/` tree, and the `phpunit.xml` test config, leaves `whitelist`, `.git*`, and `.md*` alone, and logs (without removing) any top-level entry the manifest does not account for. As a safety measure it refuses any tombstone that resolves outside the plugin directory (a tampered manifest.json) and logs a warning for any file or directory it cannot remove. When you move or delete a shipped file, add its old path to `tombstones` and update `expected` in the same change.

## Packaging templates (do this LAST)

Updating the bundled packages in `templates/` — the exported Cacti graph/device template `*.xml.gz` files, which embed copies of the `scripts/` backends and reference the `resource/script_server/` data queries — is the **final step of any change. Perform it only once every other change is complete and verified**: schema (`includes/database.php`), poller/collector logic (`poller_mikrotik.php`), UI (`mikrotik.php`), the `scripts/` data backends, and the `resource/script_server/` data query XML.

During development the plugin tree itself is the source of truth and your guidestick for assessing the impact of a change:

- `scripts/ss_mikrotik_*.php` — the script-server data backends that read the `plugin_mikrotik_*` tables for graph data sources.
- `resource/script_server/mikrotik_*.xml` — the data query definitions whose `query_name` fields are the contract between a graph's data source and the backing script/column.

Keep these three in agreement: data query `query_name` → script `get`/field handling → actual table column. When you change a table column, add a collector, or alter a metric, update the matching `scripts/` backend and `resource/script_server/` data query XML first and verify the data path end to end. Only then regenerate/repackage the `templates/` `*.xml.gz` bundles, so the exported packages carry the corrected scripts and queries.
