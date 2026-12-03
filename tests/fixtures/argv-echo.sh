#!/bin/sh
# Stand-in for the PHP binary in the command tests: prints each argument the
# shell passed it on its own line, so a test can see how a command was split.
for arg in "$@"; do
	printf '%s\n' "$arg"
done
