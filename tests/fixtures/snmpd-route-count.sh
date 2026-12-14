#!/bin/sh
# snmpd "pass" handler for tests/fixtures/snmpd-mikrotik-e2e.conf. The agent's own
# IP forwarding module owns ipCidrRouteNumber and answers "No Such Object" for it,
# and an "override" cannot replace it, so this reports a device with no routes.
oid=.1.3.6.1.2.1.4.24.3.0

# True when the dotted OID $1 sorts strictly before $oid, comparing numerically
# arc by arc (a string compare would put .10 before .4).
sorts_before_target() {
	a=${1#.}
	b=${oid#.}
	while [ -n "$a" ] && [ -n "$b" ]; do
		x=${a%%.*}
		y=${b%%.*}
		[ "$x" -lt "$y" ] && return 0
		[ "$x" -gt "$y" ] && return 1
		case "$a" in *.*) a=${a#*.} ;; *) a= ;; esac
		case "$b" in *.*) b=${b#*.} ;; *) b= ;; esac
	done
	# Equal prefix: a request that is a proper prefix of the target precedes it.
	[ -z "$a" ] && [ -n "$b" ]
}

case "$1" in
	-g)
		if [ "$2" = "$oid" ]; then
			printf '%s\ngauge\n0\n' "$oid"
		fi
		;;
	-n)
		# The only object here is $oid, so a GETNEXT answers with it for any
		# request that sorts before it, and with nothing (end of subtree) otherwise.
		if sorts_before_target "$2"; then
			printf '%s\ngauge\n0\n' "$oid"
		fi
		;;
esac
exit 0
