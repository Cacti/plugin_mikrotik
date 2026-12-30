--- develop ---

* issue#204: Ask for the MikroTik API password again when the address, API port, user or SSL setting of a device changes, and do not log in until it is entered. Before, the stored password was used for the new connection. This also holds when another tool changes the address, once the upgrade of this release has run: it runs when the Console > Configuration > Plugins or the MikroTik page is opened, and keeps the passwords of existing devices
* issue#196: Ship the MikroTik Device package re-signed in Cacti 1.2.x, whose MikroTik - Queue - Traffic data template no longer caps the queue traffic data sources at 1 Gbyte/s, so queues passing more than 8 Gbit/s are graphed instead of recorded as unknown (Cacti issue#8801)
* issue#200: Run the Intropage fallback and permission tests consistently across Pest workers


--- 3.7 ---

* issue#190: Fix the PHP 8 `sizeof(): Argument #1 ($value) must be of type Countable|array, false given` fatal error at the end of a MikroTik poller run when the device list query fails
* issue#192: Ship the current MikroTik Device and MikroTik Switch SWOS device packages from Cacti 1.2.x, so the bundled templates carry the current embedded scripts, the storage, health sensor and wireless AP queries and the current interface query, and importing them no longer replaces core files with older copies
* feature#186: Open the matching list from each Fleet and Device Dashboard status tile (also in the Intropage panels): the device counts open the Devices tab for that status, the interface, Simple Queue and Queue Tree counts and their 'Passing Traffic' counts open the Interfaces, Queues and Queue Trees tabs, the Access Point and wireless client counts open the Wireless tabs, the PPPoE and HotSpot user counts open the Users tab and the DHCP counts open the DHCP tab, with every filter of the tab set so the list shows exactly the rows counted. The Devices tab's Status filter now classifies devices like the dashboards (a disabled device is Disabled; the others by their current Cacti status; Disabled previously matched nothing); the Interfaces, Queues, Queue Trees and Wireless tabs gain a 'Present Only' filter, the Queue Trees tab an 'Active' filter and the DHCP tab a 'State' filter (Active, Static, Dynamic, Blocked / Disabled); and the dashboards count only the named interfaces and users and the indexed wireless clients those tabs list. The tabs have no Site filter, so under a Site scope the tiles list every Site, which the Fleet Dashboard and the tile tooltips note
* feature#191: Open the Fleet Dashboard by default: the MikroTik console tab and mikrotik.php without an action now land on the Fleet Dashboard instead of the Devices tab, and the Devices breadcrumb links to the Devices tab explicitly


--- 3.6.1 ---

* security#182: Run graph automation's add_graphs.php, add_device.php and poller_reindex_hosts.php calls as an argument list through proc_open() instead of a shell command line, so device-supplied names (PPPoE/HotSpot users, queues, interfaces) cannot inject commands on Windows, where cmd.exe ignores the quoting cacti_escapeshellarg() applies
* security#182: Limit the MikroTik list views (Devices, Interfaces, Queues, Queue Trees, Wireless, Users, Health, DHCP, DNS, Address Lists and their CSV exports), the device filter dropdowns, the Fleet and Device Dashboards and the Intropage panels (rendered for each user) to the devices Cacti's device and graph permissions allow the user to see; previously any MikroTik Viewer saw every MikroTik device
* security#182: Build the DNS cache and address list CSV exports with quoted cells and neutralise values a spreadsheet would run as formulas; the DNS export now includes its Static column and the address list export no longer misplaces a quote around Timeout
* security#182: Default a device without stored MikroTik credentials to SSL when its api-ssl service answers, and warn on the device form that the RouterOS API sends the password unencrypted without SSL
* security#182: Cap a RouterOS API reply at 8 MiB per word, 64 MiB in total (charging each word's PHP allocation overhead, so a flood of tiny words is caught too) and 300 seconds overall, so a misbehaving or malicious router cannot exhaust a poller child's memory or hold it by trickling data
* issue#58: Graph interface traffic on CHR and other virtual NICs: mtxrInterfaceStatsTable reports zero for every byte counter on interfaces it has no Ethernet statistics for, so the poller now fills those interfaces' byte and packet counters from the standard 64-bit IF-MIB ifXTable counters; interfaces with MikroTik counters are unchanged
* issue#60: Graph PPPoE sessions and other dynamic or virtual interfaces (VLANs, bridges) that mtxrInterfaceStatsTable does not list, using their IF-MIB counters and name (a name over 40 characters is stored as its first 31 characters, '~' and a short hash, so long names that share a prefix stay distinct); interfaces neither table reports are marked absent, a PPPoE session that reconnects under a new ifIndex keeps its row and moves to the new index with its rate baseline restarted, and a failed IF-MIB walk keeps the IF-MIB-sourced interfaces present with their previous counters instead of storing 0 or marking them absent
* issue#97: Fix the blank MikroTik Graphs page and the PHP 8 `filter_var(): Option must be a valid callback` fatal error on Cacti develop by validating the Graphs view's request variables in the plugin instead of through core's html_graph_validate_preview_request_vars(), clamping a '-1' or out-of-range page size to the preview default so the LIMIT is never negative, applying the Search box (sent as `rfilter`) as the regular expression it is, and parsing the selected Graph Templates into integers

--- 3.6 ---

* security#181: Check the MikroTik Viewer realm for the Intropage panels: they become user panels (`PANEL_USER`) rendered per user, a user without the realm gets a short permission notice instead of fleet data, re-registering an existing install retires the shared system-panel data row (moving each dashboard placement, with its position and height, to the user's own row, then deleting the shared row and its render cache entries) and keeps a panel an administrator disabled in Intropage disabled
* issue#69: Add a per-device 'API Port' to the MikroTik Credentials so the RouterOS API (and api-ssl) can run on a non-default port; 0 keeps 8728, or 8729 with SSL. SSL stays selectable when the api-ssl probe fails (it is reported, not enforced), so SSL and a custom port can be saved together without a plaintext connection test in between. With SSL off, the api-ssl probe uses the default 8729 rather than the custom (plain API) port, an out-of-range port is reported rather than silently stored as 0, and saving a device before the upgrade has added the column no longer fails. Adds a `port` column to plugin_mikrotik_credentials (schema version 3.6)
* issue#74: Add 'templates/MikroTik_Interfaces_Traffic_bits.xml', an importable 'MikroTik - Interfaces - Traffic (bits/sec)' Graph Template for the 'MikroTik - Interfaces' Data Query that graphs the existing interface byte Data Sources in bits per second, and 'tests/bin/build-interface-bits-template.py' to rebuild it from the signed Device Package
* issue#80: Compute simple queue, queue tree, interface, HotSpot/PPPoE user and wireless registration rates over the real time since the previous collection instead of the configured frequency, which overstated every rate by the ratio between the two whenever collections ran less often than configured (for example a 1 minute frequency under a 5 minute poller); rows not collected in a cycle (device down or not answering) have their counter baseline cleared, so the first rate after an outage is not inflated by the missed intervals; also stop the queue and user outbound byte rates from depending on the inbound counter
* issue#82: Keep a renamed Simple Queue's Graphs and history: RouterOS keeps a queue's SNMP index across a rename, so the poller now moves the queue's Data Sources, Graphs, data query cache and poller items from the old name to the new one instead of leaving them on a name that no longer returns data; only a queue seen within the last two collection intervals counts as renamed, so a long-deleted queue cannot hand its Graphs to an unrelated queue that later reuses its index
* issue#141: Store NULL instead of 0 for the wireless registration fields the RouterOS API does not report (SNR and per-chain strengths), also over values left by an earlier SNMP collection, and graph them as unknown (U) instead of 0
* issue#163: Add a 'HotSpot Users Collection Method' setting that collects HotSpot active users through the RouterOS API (`/ip/hotspot/active/print`, RouterOS 6.x and 7.x) in one request instead of a per-column SNMP walk, cutting poller CPU and run time on routers with many users; devices without working API access fall back to SNMP, and SNMP remains the default
* issue#168: Allow the MikroTik Users page to delete users whose names are not uppercase letters and digits, and stop escaping the checkbox title twice
* issue#173: Stop a RouterOS API read at end of stream or when the read times out, instead of hanging the poller child; the Address List, DNS Cache, DHCP Lease and PPPoE API collectors keep their previous data when a reply is cut off (#174)
* issue#179: Re-sign the 'MikroTik Device' package with an RRD minimum of U for the Board, CPU, Processor, Sensor and Temperature health data templates, so sub-zero temperatures are graphed instead of being discarded
* feature#176: Share the MikroTik Fleet Dashboard cards with Intropage: register every Fleet Dashboard card as an Intropage panel (`mikrotik_fleet_<card>`, refreshed every 5 minutes; per user and checked against the MikroTik Viewer realm since #181) when Intropage is installed: the panels register on install, re-sync on each poller run when their definitions change, and unregister on uninstall; a panel shows the card body and an alarm from the card's severity, a "not in use" notice for an optional card without data, and a summary with a link to the Fleet Dashboard when the card is too large for a panel. The Fleet Dashboard's Site filter becomes a multi-select (any combination of Sites and "No Site", none selected for all Sites), remembered per user; a previously remembered single Site still applies, and each panel accepts the same `site` list
* feature#178: Normalize the MikroTik Graph Templates and graph the RouterOS wireless access points (clients, noise floor, CCQ), storage usage and health sensors through three new script-server data queries (`ss_mikrotik_wireless_aps.php`, `ss_mikrotik_storage.php`, `ss_mikrotik_health_sensors.php`), add Fan 1/Fan 2 Speed, Board Temperature and CPU Frequency health graphs and Wireless Registration Signal Strength and Signal to Noise graphs, and ship them (Test Data Source on, 1 minute profile) in a re-exported, Cacti-signed 'MikroTik Device' package (which now also contains the 'MikroTik - Interfaces - Traffic (bits/sec)' template); the poller creates the new graphs automatically. A wireless registration field the router reports as empty is graphed as unknown (U), while a registration that is no longer present reads 0. The Wireless APs CCQ column now defaults to NULL and the RouterOS wifi API collector stores NULL for noise floor and CCQ (which it does not report), so they graph as unknown instead of 0 or a stale SNMP reading; a fan reporting 0 RPM now gets its Fan Speed graph; the new Signal Strength and Signal to Noise graphs are listed and pruned with the other wireless registration graphs; and the 'MikroTik Switch (SWOS)' package is re-signed without the two orphaned 'Interface - Traffic (bits/sec, 95th)' input items that made Cacti 1.2.x refuse to import it (Cacti/cacti#9499, Cacti/cacti#9500)
* feature#180: Add an Emerald theme stylesheet (css/emerald.css) that matches the Emerald core theme's www.cacti.net palette

--- 3.5 ---

* security#GHSA-hgr6-gh7p-pc75: Require POST for the MikroTik Users delete action, bind the selected user names as prepared statement parameters instead of building the IN() list with array_to_sql_or() (which Cacti 1.2.29 and 1.2.30 do not quote), and reject nested or non-string selections
* security: Add a version-safe CSP nonce (`plugin_mikrotik_csp_nonce()`) to every inline `<script>` tag so pages stay compatible with Cacti's Content-Security-Policy nonce enforcement, while falling back cleanly on older Cacti releases that lack the `CactiSecureHeaders` class
* security: Escape RouterOS-supplied address list names and DNS record types in the filter dropdowns, user names in the Users list attributes, and device descriptions in the device dropdowns and links
* security: Move every page's inline event handlers to CSP-safe jQuery bindings so the pages no longer trip Cacti's Content-Security-Policy script-src-attr directive: the per-view filter selects, checkboxes, Go/Clear/Export buttons are bound in each view's ready block, and the confirmation Cancel/Return buttons use the `cactiReturnTo` class. `mikrotik.php`/`mikrotik_users.php` move from the phpunit measured `<source>` set into the patch-coverage allowlist (matching the rest of the plugin fleet) because they are web UI entry points that cannot be loaded into the isolated unit process; their pure helpers remain covered via `mikrotik_test_load_function()`
* security: Verify API TLS certificates and hostnames by default, with an explicit compatibility setting for unverified certificates
* security: Verify RouterOS api-ssl certificates by default in the bundled API client, and remove the unauthenticated RouterOS/examples scripts (pruned on upgrade)
* issue#78: SQL Syntax Error in poller_mikrotik.php
* issue#84: Update the bundled MikroTik MIBs to the latest by major RouterOS version, replacing MIKROTIK-MIB.txt with mikrotik-6.mib and mikrotik-7.mib (tombstoned in manifest.json and loaded by the poller)
* issue#134: Fix a 404 (`The requested URL was not found on this server`) when using the Device/Template filters on the MikroTik Graphs page by rendering the preview filter with a plugin-local wrapper that uses a plain Device dropdown and an absolute page URL, so it works on both Cacti 1.2.x and the develop branch regardless of the sub-directory the plugin is served from
* issue: Add a Health tab that lists the RouterOS 7 health sensors (mtxrGaugeTable) collected into `plugin_mikrotik_health_sensors` per device, and bring the `ss_mikrotik_*.php` script-server data backends into the plugin under a version-controlled `scripts/` directory. Fix `ss_mikrotik_health.php` to read the real schema — mapping each graph metric to its gauge sensor name (preferred) and legacy `plugin_mikrotik_system_health` column (fallback) — so the health graph templates can gather data on RouterOS 7 (and continue to work on pre-7.x) once the templates are repackaged with the corrected scripts (the final step)
* issue: Add an SSL option (Yes/No, default No) to the MikroTik host edit form, directly above the Read Only User, and connect to the RouterOS API over api-ssl (port 8729) when enabled, accepting the device's self-signed api-ssl certificate by default; adds an `ssl` column to plugin_mikrotik_credentials (schema version bump to 3.2)
* issue: Align `ss_mikrotik_wireless_reg.php`'s `get` handler with the `mikrotik_wireless_reg.xml` data query contract so the wireless registration graphs can gather data once the templates are repackaged (the final step): it now maps each data-query field (`TxBytes`, `RxBytes`, `TxPackets`, `RxPackets`, `Strength`, `SignalToNoise`, `TxRate`, `RxRate`, `Uptime`, `TxStrengthCh*`/`RxStrengthCh*`, `TxStrength`, and `macAddress`→`index`) to the real `plugin_mikrotik_wireless_registrations` column, replacing the previous `ap*`-prefixed whitelist whose columns do not exist (and handling the historical `RxStrengthChl` column-name typo)
* issue: Bring all plugin code to PHPStan level 8 with accurate native and PHPDoc types
* issue: Bring the MikroTik script-server data query definitions (`resource/script_server/mikrotik_*.xml`) into the plugin as a version-controlled `resource/` directory, alongside the `scripts/` backends they drive, so the data-query-to-script-to-schema contract can be audited in one place. (The `mikrotik_wireless_reg.xml` query_name fields — `TxBytes`, `Strength`, `SignalToNoise`, … — match the real `plugin_mikrotik_wireless_registrations` columns, confirming the `ss_mikrotik_wireless_reg.php` script's `ap*` whitelist is the drifted side.)
* issue: Collect WifiWave2 wireless data from either the modern `/interface/wifi` menu (RouterOS 7.13+) or the older `/interface/wifiwave2` menu used by the wifiwave2 package on RouterOS 7.1-7.12, falling back to SNMP only when neither answers
* issue: Data Query Graphs with spaces in their indexes not working.  This is Cacti issue fixed in 1.2.280
* issue: Detect SSL availability with a real TLS handshake instead of a plain TCP connect, so a device whose api-ssl port is open but whose TLS handshake fails is correctly treated as SSL-unavailable; in that case the SSL dropdown cannot enable SSL but preserves a saved `on` preference (shown as "Yes (currently unreachable)") so saving unrelated host settings never silently downgrades a TLS-only device to cleartext, and the low-level `stream_socket_client()`/`fsockopen()` connection warnings in the RouterOS client are suppressed so a failed SSL handshake no longer floods the Cacti log from the device edit page or the poller
* issue: Distinguish RouterOS connection and TLS failures from login failures in the poller log
* issue: Don't captitalize everything including Queues, etc.
* issue: Enforce patch coverage of changed lines in CI and remove the inert COMPOSER_ROOT_VERSION env from the Pest step
* issue: Fix an uncaught TypeError that disabled the plugin when mikrotik_graphs_url_by_template_hashs() received a null hash list (unpopulated wireless AP station hashes), and wire the Wireless Registrations view to the correctly-named $wireless_reg_hashes global so its graph links resolve
* issue: Fix db_fetch_assoc() used with prepared parameters in poller_graphs.php
* issue: Fix issues with Mikrotik Graph Automation throwing warnings
* issue: Fix issues with Mikrotik Interfaces polling and re-indexing
* issue: Fix some PHP8 errors in Graph Automation
* issue: Fix stale/invalid html_start_box() and html_header_sort() arguments
* issue: Fix the MikroTik device credential save failing with a SQL syntax error (`ssl`, `user` and `password` are reserved words) so the SSL selection and credentials persist again; bump the schema version to 3.3 so installations that recorded the broken 3.2 migration retry and add the missing `ssl` column
* issue: Fix uptime/TTL arithmetic on SNMP string values and a double strlen() typo
* issue: Harden the RouterOS 7 health gauge collection: store a missing/non-numeric `mtxrGaugeValue` as NULL (unknown) rather than a misleading 0, NULL every overlay-managed legacy health column not seen in a poll so a removed sensor stops flatlining on its last value, skip the collection (so the legacy-scalar fallback runs) when `plugin_mikrotik_health_sensors` does not exist yet on a fresh upgrade, and HTML-escape the device description in the Health view
* issue: Harmonize CI workflow, issue/PR templates, and PHP-compatibility test structure with the shared Cacti plugin baseline
* issue: Leaving the Device or Fleet Dashboard with Refresh set no longer lets Cacti's page timer load the dashboard over another page; once the dashboard leaves the screen the timer is put back to Cacti's default
* issue: Load the RouterOS 7 MIB (mikrotik-7.mib) by default in the poller, as RouterOS 7 is now the current stable series
* issue: Make the `scripts/ss_mikrotik_*.php` data collection scripts identical to the copies shipped with Cacti 1.2.x and develop. `ss_mikrotik_health.php` accepts the `Hl*` column names the health graph templates pass again, reads the RouterOS 7 gauge sensor from `plugin_mikrotik_health_sensors` when that table exists (schema 3.4) and falls back to the legacy column for pre RouterOS 7 devices and older plugin versions; `ss_mikrotik_interfaces.php` is indexed by the interface index used by the shipped templates and reads the real `cur*` counter columns; every script returns U when the plugin is not installed or there is no data, validates the requested column against an allow-list, and returns the `num_indexes` count; `ss_mikrotik_wireless_reg.php` graphs the registration uptime in seconds for both the SNMP and RouterOS API collectors
* issue: Normalize nullable/config-string inputs to runCollector() and mikrotik_memory() so unset last-run settings and NULL wireless AP rate columns no longer raise a TypeError under PHP 8.2
* issue: Obfuscate the MikroTik device password field: render it as a single masked input that is no longer pre-populated with the stored value, keep the stored password when the field is submitted blank, and update it only when a new value is entered
* issue: Pin the CI database image and shared test dependencies, disable persisted checkout credentials, and limit workflow permissions and runtime
* issue: Preserve the previous indexed SNMP snapshot when a required table walk fails
* issue: Probe the MikroTik api-ssl port (8729) when editing a device and, when it is not reachable, disable the SSL dropdown (shown as "Not Available") while preserving the saved SSL preference, and skip the SSL connection test rather than falling back to plaintext, so the Cacti log is no longer flooded with `stream_socket_client()` TLS handshake warnings and a TLS-only password is never sent over port 8728
* issue: Query MikroTik's current RouterOS 7 stable update feed (NEWESTa7.stable) over HTTPS so the "Latest MikroTik Version" header and per-device firmware comparison report the real latest release; the legacy LATEST.6/LATEST.7 files are frozen (stuck at 7.12.1) and no longer reflect releases
* issue: Refresh README release/source compatibility, installation guidance and source-checked behavior
* issue: Remove the tracked Arabic catalog editor swap file and unreachable scalar fallback code from the Smarty response parser.
* issue: Rename the 'DHCP/DNS/List Settings' section to 'Data Retention' and drop the redundant 'MikroTik' prefix from the settings section and option labels on the MikroTik settings tab, and the redundant 'Wireless' prefix from the frequency options under 'Wireless Collection Frequencies'
* issue: Replace the Signal to Noise column on the Wireless Registrations page with the client signal strength (dBm), which both RouterOS 7 (API) and pre-7 (SNMP) devices report. RouterOS 7 (WifiWave2) reports only `signal`, not signal-to-noise, so the column was empty; SNR is still collected on pre-7 devices for graphs, and stale SNMP-era SNR values are cleared on API-polled rows
* issue: Resolve wireless client names when no DHCP host-name is available: use the registration table's `dhcp-hostname` on routers, and otherwise take the client's IP from `dhcp-address` or a currently bound, enabled DHCP lease and look it up in the DNS cache collected from the device that supplied that address, then reverse DNS (Cacti's configured DNS servers, else the system resolver), so access-point clients and clients that send no host-name get a name. DNS-derived names are recorded with a new `plugin_mikrotik_mac2hostname.source` column so DHCP names always win (schema version bump to 3.5), and only one name per MAC is shown, so a MAC with several cached names no longer duplicates rows
* issue: Restore System Health data on RouterOS 7+ devices: v7 reports sensors through the dynamic `mtxrGaugeTable` (mtxrHealth.100, keyed by sensor name) rather than the fixed `mtxrHealth.1..18` scalars the poller read, which are mostly empty on v7. The poller now collects the gauge table on 7.x+ (falling back to the fixed scalars when it is unavailable, and keeping the fixed scalars for pre-7.x), storing every discovered sensor (name, scaled value by unit, and unit) in a new `plugin_mikrotik_health_sensors` table so multi-sensor hardware (multiple temperatures/fans/PSUs) is represented, and overlaying the well-known single-instance sensors onto the legacy `plugin_mikrotik_system_health` columns so the existing per-metric health graphs keep working (schema version bump to 3.4)
* issue: Restore the Wireless Aps and Wireless Registrations views for RouterOS 7+ devices: the legacy wireless SNMP tables (mtxrWlApTable/mtxrWlRtabTable) are no longer populated by the v7 WifiWave2 (`/interface/wifi`) driver, so the poller now checks each device's RouterOS version and collects wireless AP and client registration data through the RouterOS API (`/interface/wifi/print` and `/interface/wifi/registration-table/print`) on 7.x, falling back to SNMP collection when the API is unavailable; pre-7.x devices continue to use SNMP
* issue: Return 0 rather than U from `ss_mikrotik_interfaces.php`, `ss_mikrotik_queues.php`, `ss_mikrotik_qtrees.php`, `ss_mikrotik_qusers.php` and `ss_mikrotik_wireless_reg.php` when a row is missing or a value is not numeric, to prevent excess logging (matches Cacti 1.2.x #8915)
* issue: Right-justify the Unit column on the Health tab
* issue: Run the CI poller with `runuser -u www-data -g runner` so RRD files it creates get the runner group that owns the tree, clearing the "collaborative owner/group/mode arrangement could not be fully applied" warnings that failed the Cacti log check
* issue: Show the CPU % column header with one percent sign instead of CPU %%: use %% instead of %%% in the translatable text, mark it as plain text for xgettext
* issue: Store the DHCP lease's active address; the poller checked a misspelled `active_address` key so the value was always empty
* issue: Update Data Queries to allow Spaces and Underscores
* issue: Use Cacti's prepared statement API for the values the poller, the graph automation and the page lookups put into SQL, which also fixes the interface graph links for names containing a quote; quote the script paths and arguments of the poller's background commands with `cacti_escapeshellarg()`; start `poller_mikrotik.php` and `poller_graphs.php` through `include/cli_check.php` like the other command line scripts; and replace the `${var}` string interpolation deprecated in PHP 8.2
* issue: When the api-ssl TLS connection to a device set to SSL cannot be established, the poller logs one specific error and skips the device instead of falling back to the plaintext api port (8728), so the credentials are never sent in cleartext and the stored SSL setting is only changed from the host edit form
* feature: Add a 'Wireless Registration Retention' setting (same choices and 4 week default as the other retention settings). Wireless registrations not seen for longer than that are pruned with the DHCP/DNS/Address List history, along with the Graphs and Data Sources created for them
* feature: Add a Fleet Dashboard (with a Site picker) and a per-device Device Dashboard built on the shared Cacti Card API, mirroring the apcupsd dashboards. The Fleet Dashboard rolls up device availability, CPU/memory/disk, interface traffic, DHCP addresses (total, active, static, dynamic) per server, PPPoE and HotSpot clients, Simple Queues, Queue Trees, wireless, RouterOS versions, collector polling status and, only where the devices report them, temperature, power supply and fan health. The Device Dashboard shows the device's identity, resource gauges, processors, storage, interfaces, DHCP leases (static first), PPPoE/HotSpot sessions, queues, trees, wireless, health readings, polling state and device-level graphs. Cards can be reordered, removed, re-added, expanded, maximized and refreshed, and the layout and auto-refresh interval persist per user. The Devices tab gains a Device Dashboard glyph as the first Actions icon. The Card API library (`js/cards.js`, `css/cards.css`, `css/card-widgets.css`) is bundled and loaded only when Cacti core does not ship it

--- 3.1 ---

* issue: Devices packages pointing to incorrect locations

--- 3.0 ---

* issue#61: PLUGIN WARNING: Function does not exist config_form with function mikrotik_config_form
* issue#62: PHP DEPRECATED warnings in mikrotik plugin
* issue#63: ERROR PHP DEPRECATED in Plugin 'mikrotik': str_replace() in poller_graphs.php on line: 386
* issue: Move the package location for scripts and resource files to the correct location
* issue: When combined with Cacti's new test data source, errors in scripts are thrown
* feature: Add Address Lists to MikroTik Plugin
* feature: Add Device ID's to MikroTik API stats to track password failures
* feature: Add DHCP Leases to Device Template
* feature: Add DNS Cache to MikroTik Plugin
* feature: Add the Mikrotik Switch OS Device Package
* feature: Minimum Cacti version 1.2.24

--- 2.5 ---

* issue#36: Mikrotik Plugin -- simple queue issue
* issue: Internationalization issues on console
* feature: Allow disablement of API data collection
* feature: Minimum version Cacti 1.2.11
* feature: Moving from images to glyphs

--- 2.4 ---

* issue: Do not log when a device does not have DHCP enabled
* issue: Properly display uptime for Wireless Registrations
* issue: Workaround issues with the SNMP client and voltage, power, ampere and temperature reporting
* feature: Specify a retention time for DHCP Registrations

--- 2.3 ---

* issue#31: Handle case where 'dhcp' package is not installed
* issue#32: No Uptime and a non mikrotik device detected
* issue#35: Login Failure for RouterOS Login method post-v6.43
* feature: PHP 7.2 compatibility

--- 2.2 ---

* issue#23: The health values are showed without dot
* issue: MikroTik Uptime not reporting correctly
* issue: Undefined offset when attempting to connect to Mikrotik
* feature: Add DHCP table to view DHCP registrations

--- 2.1 ---

* issue: Properly remove aged Wireless AP interfaces
* issue: Remove dependency on custom snmp.php module
* issue: Resolve issues when you attempt to sort on reserved word
* feature: Add wireless registrations table view to show all registrations
* feature: Roll out Cacti sort API to support multiple column sort

--- 2.0 ---

* issue#10: SQL Error when sorting from the Wireless Aps page
* issue#12: All pages lack navigation
* feature: Lot's of new features
* feature: Support for Cacti 1.0
* feature: Update text domain for i18n

--- 1.01 ---

* bug#0002318: Invalid round robin archive

--- 1.0 ---

* Initial release

-----------------------------------------------
Copyright (c) 2004-2026 - The Cacti Group, Inc.
