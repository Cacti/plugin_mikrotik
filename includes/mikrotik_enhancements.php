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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 |                                                                         |
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require_once __DIR__ . '/core_compat.php';
require_once __DIR__ . '/Mikrotik/MikrotikToolkit.php';

/**
 * Builds and validates a RouterOS REST API endpoint URL.
 *
 * Rejects empty hosts, NUL/whitespace/control characters, out-of-range ports,
 * and path backslashes. Forces https when $use_tls is true.
 *
 * @param string $host    Device hostname or IPv4/IPv6 address.
 * @param int    $port    TCP port in 1..65535.
 * @param string $path    REST resource path (normalized with leading slash).
 * @param bool   $use_tls True for HTTPS, false for HTTP.
 *
 * @return string|null Validated endpoint URL, or null on invalid input.
 */
function mikrotik_rest_endpoint(string $host, int $port = 443, string $path = '/rest/system/resource', bool $use_tls = true): ?string {
	return Cacti\Plugin\Mikrotik\MikrotikToolkit::restEndpoint($host, $port, $path, $use_tls);
}

/**
 * Returns stream context SSL options for RouterOS TLS connections.
 *
 * @param bool   $verify_peer Whether to verify peer certificate and hostname.
 * @param string $ca_file     Optional path to a PEM CA bundle file.
 *
 * @return array Stream context options array suitable for stream_context_create().
 *
 * @throws InvalidArgumentException When $ca_file contains NUL or control characters.
 */
function mikrotik_tls_context_options(bool $verify_peer = true, string $ca_file = ''): array {
	return Cacti\Plugin\Mikrotik\MikrotikToolkit::tlsContextOptions($verify_peer, $ca_file);
}

/**
 * Determines whether an unreachable router is due for a poll retry using
 * capped exponential backoff.
 *
 * @param int $failures     Consecutive failure count (<= 0 means always due).
 * @param int $last_attempt Unix timestamp of last attempt (<= 0 means always due).
 * @param int $now          Current Unix timestamp.
 * @param int $base_seconds Initial backoff interval in seconds.
 * @param int $max_seconds  Maximum backoff cap in seconds.
 *
 * @return bool True when polling should be attempted at $now.
 */
function mikrotik_poll_backoff_due(int $failures, int $last_attempt, int $now, int $base_seconds = 60, int $max_seconds = 3600): bool {
	return Cacti\Plugin\Mikrotik\MikrotikToolkit::pollBackoffDue($failures, $last_attempt, $now, $base_seconds, $max_seconds);
}

/**
 * Builds a typed, filtered dataset of MikroTik devices with rendered status pills.
 *
 * Supported filters:
 * - 'status': string status to match (case-insensitive)
 * - 'site_id': positive integer site ID to match
 *
 * @param array $devices Raw device rows.
 * @param array $filters Optional filter criteria ('status', 'site_id').
 *
 * @return array<int, array<string, mixed>> Normalized device dataset.
 */
function mikrotik_device_dataset(array $devices, array $filters = []): array {
	return Cacti\Plugin\Mikrotik\MikrotikToolkit::deviceDataset($devices, $filters);
}
