#!/bin/sh
# snmpd "pass" handler for tests/fixtures/snmpd-mikrotik-e2e.conf. The agent's own
# IP forwarding module owns ipCidrRouteNumber and answers "No Such Object" for it,
# and an "override" cannot replace it, so this reports a device with no routes.
oid=.1.3.6.1.2.1.4.24.3.0
case "$1" in
	-g)
		if [ "$2" = "$oid" ]; then
			printf '%s\ngauge\n0\n' "$oid"
		fi
		;;
	-n)
		if [ "$2" = .1.3.6.1.2.1.4.24.3 ] || [ "$2" = .1.3.6.1.2.1.4.24 ]; then
			printf '%s\ngauge\n0\n' "$oid"
		fi
		;;
esac
exit 0
