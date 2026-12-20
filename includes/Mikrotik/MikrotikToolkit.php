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

namespace Cacti\Plugin\Mikrotik;

use InvalidArgumentException;

/**
 * Namespaced toolkit for MikroTik core compatibility and RouterOS helpers.
 */
final class MikrotikToolkit {
	/**
	 * Capability negotiation with Cacti core (falls back cleanly on 1.2.x).
	 */
	public static function coreSupports(string $capability): bool {
		if (function_exists('cacti_supports')) {
			return cacti_supports($capability);
		}

		return false;
	}

	/**
	 * Safe database reconnect wrapper avoiding pass-by-reference literal issues.
	 */
	public static function dbReconnect(bool $log = true): bool {
		if (function_exists('cacti_db_reconnect')) {
			return cacti_db_reconnect($log);
		}

		if (!function_exists('db_check_reconnect')) {
			return false;
		}

		$conn = false;

		return (bool) db_check_reconnect($conn, $log);
	}

	/**
	 * Strict sql_save() result check (false/null vs valid id).
	 */
	public static function sqlSaveOk(mixed $result): bool {
		if (function_exists('cacti_sql_save_ok')) {
			return cacti_sql_save_ok($result);
		}

		return $result !== false && $result !== null && is_numeric($result) && (int) $result >= 0;
	}

	/**
	 * Renders a theme-consistent, escaped MikroTik status pill.
	 */
	public static function statusPill(string $label, string $state = 'unknown', string $title = ''): string {
		if (function_exists('cacti_status_pill')) {
			return cacti_status_pill($label, $state, $title);
		}

		$allowed = [
			'up'         => 'deviceUp',
			'down'       => 'deviceDown',
			'recovering' => 'deviceRecovering',
			'disabled'   => 'deviceDisabled',
			'error'      => 'deviceError',
			'unknown'    => 'deviceUnknown',
		];
		$cls      = $allowed[$state] ?? 'deviceUnknown';
		$escLabel = htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
		$escTitle = $title !== '' ? ' title=\'' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '\'' : '';

		return '<span class=\'deviceStatus ' . $cls . '\'' . $escTitle . '>' . $escLabel . '</span>';
	}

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
	public static function restEndpoint(string $host, int $port = 443, string $path = '/rest/system/resource', bool $use_tls = true): ?string {
		if ($host === '' || preg_match('/[\x00-\x20\x7F]/', $host) === 1) {
			return null;
		}

		if ($port < 1 || $port > 65535) {
			return null;
		}

		if (preg_match('/[\x00-\x20\x7F\\\\]/', $path) === 1) {
			return null;
		}

		$bare_host = $host;

		if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
			$bare_host = substr($host, 1, -1);

			if ($bare_host === '' || filter_var($bare_host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
				return null;
			}

			$formatted_host = '[' . $bare_host . ']';
		} elseif (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
			$formatted_host = '[' . $host . ']';
		} elseif (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
			$formatted_host = $host;
		} elseif (filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false && strlen($host) <= 253) {
			$formatted_host = $host;
		} else {
			return null;
		}

		$normalized_path = preg_replace('#/+#', '/', '/' . ltrim($path, '/'));

		if ($normalized_path === null) {
			return null;
		}

		$scheme = $use_tls ? 'https' : 'http';

		return $scheme . '://' . $formatted_host . ':' . $port . $normalized_path;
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
	public static function tlsContextOptions(bool $verify_peer = true, string $ca_file = ''): array {
		if ($ca_file !== '' && preg_match('/[\x00-\x1F\x7F]/', $ca_file) === 1) {
			throw new InvalidArgumentException('CA file path must not contain NUL or control characters.');
		}

		$crypto_method = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;

		if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
			$crypto_method |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
		}

		$ssl = [
			'verify_peer'       => $verify_peer,
			'verify_peer_name'  => $verify_peer,
			'allow_self_signed' => false,
			'crypto_method'     => $crypto_method,
		];

		if ($ca_file !== '') {
			$ssl['cafile'] = $ca_file;
		}

		return [
			'ssl' => $ssl,
		];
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
	public static function pollBackoffDue(int $failures, int $last_attempt, int $now, int $base_seconds = 60, int $max_seconds = 3600): bool {
		if ($failures <= 0 || $last_attempt <= 0) {
			return true;
		}

		if ($now < $last_attempt) {
			return false;
		}

		$base = max(1, $base_seconds);
		$max  = max($base, $max_seconds);
		$exp  = min($failures - 1, 30);
		$step = $base * (2 ** $exp);
		$wait = (int) min($max, $step);

		return ($now - $last_attempt) >= $wait;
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
	public static function deviceDataset(array $devices, array $filters = []): array {
		$filter_status  = isset($filters['status']) ? strtolower(trim((string) $filters['status'])) : '';
		$filter_site_id = isset($filters['site_id']) && $filters['site_id'] !== '' ? (int) $filters['site_id'] : 0;

		$allowed_states = ['up', 'down', 'recovering', 'disabled', 'error', 'unknown'];
		$dataset        = [];

		foreach ($devices as $device) {
			if (!is_array($device)) {
				continue;
			}

			$raw_status = strtolower(trim((string) ($device['status'] ?? 'unknown')));
			$status     = in_array($raw_status, $allowed_states, true) ? $raw_status : 'unknown';
			$site_id    = (int) ($device['site_id'] ?? 0);

			if ($filter_status !== '' && $status !== $filter_status) {
				continue;
			}

			if ($filter_site_id > 0 && $site_id !== $filter_site_id) {
				continue;
			}

			$hostname    = (string) ($device['hostname'] ?? '');
			$description = (string) ($device['description'] ?? '');
			$title       = $description !== '' ? $description : $hostname;

			$dataset[] = [
				'host_id'     => (int) ($device['host_id'] ?? ($device['id'] ?? 0)),
				'hostname'    => $hostname,
				'description' => $description,
				'site_id'     => $site_id,
				'status'      => $status,
				'status_pill' => self::statusPill(ucfirst($status), $status, $title),
				'failures'    => (int) ($device['failures'] ?? 0),
			];
		}

		return $dataset;
	}
}
