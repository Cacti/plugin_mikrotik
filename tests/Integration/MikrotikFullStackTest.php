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

require_once __DIR__ . '/../../includes/core_compat.php';
require_once __DIR__ . '/../../includes/mikrotik_enhancements.php';

describe('Full-stack MikroTik enhancement workflow', function () {
	it('negotiates capabilities, filters devices, schedules backoff retries, and builds TLS REST endpoints', function () {
		$now = 1_700_000_600;

		// Capability check falls back cleanly when Cacti core helper is absent.
		$supports_pills = mikrotik_core_supports('cacti_status_pill');
		expect($supports_pills)->toBeBool();

		$inventory = [
			[
				'host_id'      => 1,
				'hostname'     => 'edge-1.corp.example',
				'description'  => 'Edge Router 1',
				'site_id'      => 10,
				'status'       => 'down',
				'failures'     => 1,
				'last_attempt' => $now - 65,
				'port'         => 443,
			],
			[
				'host_id'      => 2,
				'hostname'     => 'edge-2.corp.example',
				'description'  => 'Edge Router 2',
				'site_id'      => 10,
				'status'       => 'down',
				'failures'     => 3,
				'last_attempt' => $now - 90,
				'port'         => 443,
			],
			[
				'host_id'      => 3,
				'hostname'     => 'core-1.corp.example',
				'description'  => 'Core Router 1',
				'site_id'      => 20,
				'status'       => 'down',
				'failures'     => 1,
				'last_attempt' => $now - 120,
				'port'         => 443,
			],
		];

		$site_down = mikrotik_device_dataset($inventory, ['site_id' => 10, 'status' => 'down']);
		expect($site_down)->toHaveCount(2);

		$by_id = [];
		foreach ($inventory as $raw) {
			$by_id[$raw['host_id']] = $raw;
		}

		$tls_options = mikrotik_tls_context_options(true);
		expect($tls_options['ssl']['verify_peer'])->toBeTrue();

		$due_endpoints = [];
		foreach ($site_down as $row) {
			$raw = $by_id[$row['host_id']];

			expect($row['status_pill'])->toBe(
				mikrotik_status_pill('Down', 'down', $row['description'])
			);

			if (mikrotik_poll_backoff_due($row['failures'], $raw['last_attempt'], $now)) {
				$endpoint = mikrotik_rest_endpoint($row['hostname'], $raw['port'], '/rest/system/resource', true);
				if ($endpoint !== null) {
					$due_endpoints[$row['host_id']] = $endpoint;
				}
			}
		}

		// Host 1 (1 failure, 65s >= 60s) is due; Host 2 (3 failures, 90s < 240s) is backed off.
		expect($due_endpoints)->toBe([
			1 => 'https://edge-1.corp.example:443/rest/system/resource',
		]);
	});
});
