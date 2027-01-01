# MikroTik

This plugin provides support for the MikroTik RouterOS available from
[MikroTik](https://mikrotik.com) and other router and switch hardware suppliers.
It is not a replacement for MikroTik's GUI interface, but provides nice Cacti
Graphs for multiple MikroTik features including, but not limited to:

* Automatic Discovery of Cacti Devices that are MikroTik's

* Enhanced Traffic Graphs

* Graphs of Wireless and PPPoE Users

* Table views of Wireless and PPPoE User utilization

* Graphs of MikroTik environmental data such as temperature and voltage

* Viewing of Devices and summary statistics, Users, Queue Trees, Access Points,
  HotSpots, Interfaces, Wireless Station, and Health (sensor) information

* A Fleet Dashboard across every MikroTik device (or the selected Cacti Sites) and a
  per-device Device Dashboard, opened from the dashboard glyph in the Devices
  tab's Actions column. Both use the shared Cacti Card API: cards can be
  reordered, removed, re-added, expanded, maximized and refreshed, and the
  layout and auto-refresh interval are remembered per user. Cards for optional
  collectors (DHCP, PPPoE, HotSpot, Simple Queues, Queue Trees, Wireless) and
  for each health category (temperature, power supplies, fans) appear only
  when that data has been collected. The Site filter lists "All Sites" first,
  then "No Site" and the Sites holding MikroTik devices, and selects any
  combination of them: choosing All Sites clears the other choices, choosing
  any other entry clears All Sites, and clearing everything selects All Sites.
  It uses Cacti's own "N Selected" multi-select where Cacti ships select2, and
  jQuery UI MultiSelect on older Cacti releases. Status tiles (device,
  interface, queue, wireless, user and DHCP counts) open the matching tab
  filtered to the rows they count; the tabs have no Site filter, so under a
  Site scope they list every Site

* Every Fleet Dashboard card as an Intropage panel (see Intropage integration)

## Versions and compatibility

This README describes the `develop` source branch.

| Code | Plugin version | Minimum Cacti declared in `INFO` |
| --- | --- | --- |
| [Source branch](https://github.com/Cacti/plugin_mikrotik/blob/develop/INFO) | 3.7 | 1.2.29 |
| [Published v3.6](https://github.com/Cacti/plugin_mikrotik/releases/tag/v3.6) | 3.6 | 1.2.29 |
| [Published v3.5](https://github.com/Cacti/plugin_mikrotik/releases/tag/v3.5) | 3.5 | 1.2.29 |
| [Published v3.1](https://github.com/Cacti/plugin_mikrotik/releases/tag/v3.1) | 3.1 | 1.2.24 |

Use the published release’s assets and tagged documentation when installing that
package. Branch code can include later changes, even when its version number
matches the release. Cacti’s own PHP and database requirements also apply.

Install this plugin in **`<cacti-root>/plugins/mikrotik`**, using the directory
name `mikrotik` rather than `plugin_mikrotik`.

See [CHANGELOG.md](https://github.com/Cacti/plugin_mikrotik/blob/develop/CHANGELOG.md) for the version history.

## Cacti compatibility

If you are running a version of Cacti below 1.2.31, please add the function
below to the `applySkin()` function in `include/layout.js` to enable the Cancel
buttons on forms to work:

```js
$(document).off('click.cactiReturnTo', '.cactiReturnTo')
    .on('click.cactiReturnTo', '.cactiReturnTo', function(event) {
        event.preventDefault();
        cactiReturnTo($(this).attr('data-url'));
    });
```

## Installation

Just like any other Cacti plugin, untar the package to the Cacti plugins
directory, rename the directory to 'mikrotik', and then from Cacti's Plugin
Management interface, Install and Enable the plugin.

With this version of MikroTik, we are also including a Device Template Cacti
Package that includes everything you need to create all the included Cacti
Graphs for this device type.  To import that package, you must use the Cacti
'import_package.php' CLI script.  The MikroTik package is included in the
'templates' sub-directory of the MikroTik plugin.

The 'templates' sub-directory also holds
'MikroTik_Interfaces_Traffic_bits.xml', which adds a 'MikroTik - Interfaces -
Traffic (bits/sec)' Graph Template to the 'MikroTik - Interfaces' Data Query.
It graphs the same Data Sources as 'MikroTik - Interfaces - Bytes Tx/Rx', in
bits per second.  Import it after the Device Package with Console > Import/Export
> Import Templates, or 'cli/import_template.php'.  It leaves every existing
template unchanged, and it can be added to existing interfaces from 'New Graphs'
without creating new Data Sources.

Once this is done, you have to configure the mikrotik plugin under Cacti's
Console Settings option, and then select the 'Mikrotik' tab.  From there, you
can enable the MikroTik data collection, set the level of parallelization, and
the various collection frequencies for all of the items that the MikroTik will
poll over time.

MikroTik's 'auto-discovery' feature will look for Cacti devices that are
MikroTiks and recognize them as such.  If you are using a different Cacti Device
Template for these Devices, you may want to change them to user the new Cacti
Device Template made exclusively for the MikroTik devices.

## Device credentials

Each MikroTik device has a 'MikroTik Credentials' section on its Cacti Device
edit page.  Provide a read only RouterOS user ('Read Only User') and its
password.  The 'SSL' option connects to the RouterOS API over api-ssl (port
8729) instead of the plain API port.  Enable the api-ssl service on the device
(IP > Services) first; the edit page reports when it cannot reach it, and an
SSL device is never polled over the plain API port.  'API Port' sets a
non-default API service port for the device; leave it at 0 to use 8728, or
8729 with SSL.  With SSL enabled, the edit page checks api-ssl on the
configured API Port; with SSL off, a custom port belongs to the plain API, so
it checks the api-ssl default (8729) instead.  A port outside 0-65535 is
reported and stored as 0.

The password belongs to the address, API port, user and SSL setting it was
entered for.  When one of them changes, on this page or by another tool, Cacti
does not log in until you enter the password again.
An address changed by another tool is noticed once the upgrade to this release
has run, which happens when the Plugins or MikroTik page is opened.

## HotSpot user collection

Under Console > Settings > MikroTik, 'HotSpot Users Collection Method' selects
how HotSpot active user statistics are gathered.  'SNMP' (the default) walks the
MikroTik HotSpot active user table, one column at a time.  'RouterOS API' reads
every active user with a single `/ip/hotspot/active/print` request, which is
much faster and uses far less poller CPU on routers with many HotSpot users.
It works on RouterOS 6.x and 7.x, and needs 'API Polling Enabled' plus device
credentials (above).  A device without working API access is collected with
SNMP instead.

## Retention settings

Under Console > Settings > MikroTik, the 'Data Retention' section sets how long
'DHCP Retention', 'DNS Retention', 'Address List Retention', and 'Wireless
Registration Retention' history is kept.  When a wireless registration has not
been seen for longer than its retention period it is removed along with the
Graphs and Data Sources created for it.

## Intropage integration

When the Intropage plugin is installed, every Fleet Dashboard card is
registered as an Intropage panel through Intropage's panel registration API.
The panels are registered when MikroTik is installed, re-synced on every Cacti
poller run (a cheap no-op unless the definitions or the plugin version
changed) and withdrawn when MikroTik is uninstalled. Without Intropage nothing
is registered and the plugin works as before.

* Panel ids are `mikrotik_fleet_<card>`, one for each card: `overview`,
  `status`, `resources`, `gauges`, `traffic`, `top_interfaces`, `dhcp`,
  `dhcp_servers`, `pppoe`, `hotspot`, `queues`, `trees`, `wireless`,
  `health_temp`, `health_power`, `health_fans`, `firmware`, `polling` and
  `devices`.

* The panels are user panels (`PANEL_USER`) refreshed every 5 minutes. Each
  user's panel is rendered for that user, and a user without the MikroTik
  Viewer realm (directly or through a user group) gets a short permission
  notice instead of fleet data, so an Intropage panel grant cannot bypass the
  realm. When an existing install re-registers the panels, every dashboard
  placement of the shared data row they kept as system panels moves, keeping
  its position and height, to a data row of its own user (the user's existing
  row, or a new one the next poll fills), and the shared row and its render
  cache entries are deleted; running again changes nothing. Re-registering keeps a panel an
  administrator disabled in Intropage disabled, updating its definition in
  place so its data and dashboard placements are kept. A panel holds the card body without the dashboard card
  toolbar; its alarm follows the card's severity (down red, warning yellow, up
  green, otherwise grey). Each panel links `css/intropage.css`, which holds
  only the card body rules, scoped to `mikrotik*` classes.

* Panels register with the standard `normal` height (users can grow them) and
  size their content like Intropage's own panels: they show as many rows as
  the user's Intropage "Number of lines" setting allows (doubled or tripled
  for taller panels). Tables, lists and secondary sections are cut to fit,
  and a single "+N more" line links to the Fleet Dashboard. The Fleet
  Dashboard itself is not limited.

* A card for an optional collector, or a health category, that has no data
  for the selected Sites shows a short "not in use" notice with a grey alarm.
  A card too large for an Intropage panel (for example a Devices table of a
  large fleet) shows a short summary and a link to the Fleet Dashboard
  instead.

* Every panel declares a `site` request variable (type `numeric_list` when the
  installed Intropage supports it, otherwise `string`; default `-1`) that
  scopes it like the Fleet Dashboard's Site filter: `-1` or empty for all
  Sites, `0` for devices without a Site, a positive value for that Site, and
  comma separated combinations such as `3,7,0`. Intropage passes it to the
  panel as `$panel['vars']['site']` (an array of site ids or a comma separated
  string); poller runs render all Sites.

## Permissions

The plugin registers two realms that can be assigned to users or groups:

* MikroTik Viewer - access to the MikroTik viewing pages.

* MikroTik Admin - access to the MikroTik user management pages.

## Bugs and Feature Enhancements

Bug and feature enhancements for the MikroTik plugin are handled in GitHub.  If
you find a first search the Cacti forums for a solution before creating an issue
in GitHub.

-----------------------------------------------
Copyright (c) 2004-2026 - The Cacti Group, Inc.
