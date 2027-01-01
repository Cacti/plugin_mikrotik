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
*/

describe('mikrotik_api_open() transport selection', function () {
	it('keeps the configured transport', function (string $ssl, bool $connected, bool $socket_connected, string $message, string $entered_for = 'router.example') {
		$bootstrap = dirname(__DIR__) . '/bootstrap-unit.php';
		$script    = <<<'PHP'
require $argv[1];

final class RouterosAPI {
	public bool $ssl                        = false;
	public bool $ssl_allow_self_signed      = true;
	public bool $debug                      = false;
	public bool $socket_connected           = false;
	public int $port                        = 8728;
	public int $attempts                    = 5;
	public static bool $connected           = false;
	public static bool $transport_connected = false;
	public static array $attempted          = [];

	public function connect($host, $user, $password): bool {
		self::$attempted[]      = [$this->ssl, $this->port];
		$this->socket_connected = self::$transport_connected;

		return self::$connected;
	}
}

$ssl                                                      = $argv[2];
RouterosAPI::$connected                                   = $argv[3] === '1';
RouterosAPI::$transport_connected                         = $argv[4] === '1';
$GLOBALS['__test_config_options']['mikrotik_api_enabled'] = 'on';
$GLOBALS['__test_cacti_log']                              = [];
$GLOBALS['__test_db_calls']                               = [];
mikrotik_test_mock_db('db_fetch_row_prepared', 'plugin_mikrotik_credentials', ['user' => 'test-user', 'password' => 'test-value', 'ssl' => $ssl, 'hostname' => $argv[5]]);
mikrotik_test_load_function('poller_mikrotik.php', 'mikrotik_api_apply_ssl');
mikrotik_test_load_function('setup.php', 'mikrotik_api_port');
mikrotik_test_load_function('setup.php', 'mikrotik_api_password_applies');
mikrotik_test_load_function('poller_mikrotik.php', 'mikrotik_api_open');

$result = mikrotik_api_open(['id' => 8, 'hostname' => 'router.example']);

echo json_encode([
	'connected'             => $result !== false,
	'ssl_allow_self_signed' => $result !== false ? $result->ssl_allow_self_signed : null,
	'log'                   => $GLOBALS['__test_cacti_log'],
	'attempted'             => RouterosAPI::$attempted,
	'db_writes'             => array_values(array_filter($GLOBALS['__test_db_calls'], static fn ($call) => $call['fn'] === 'db_execute_prepared')),
], JSON_THROW_ON_ERROR);
PHP;

		$descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
		$process     = proc_open(
			[PHP_BINARY, '-r', $script, $bootstrap, $ssl, $connected ? '1' : '0', $socket_connected ? '1' : '0', $entered_for],
			$descriptors,
			$pipes
		);
		expect(is_resource($process))->toBeTrue();
		fclose($pipes[0]);
		$stdout = stream_get_contents($pipes[1]);
		$stderr = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$exit_code = proc_close($process);

		expect($exit_code)->toBe(0, (string) $stderr)
			->and($stderr)->toBe('');

		$payload = json_decode((string) $stdout, true, 512, JSON_THROW_ON_ERROR);

		expect($payload['connected'])->toBe($connected)
			->and($payload['log'])->toHaveCount($connected ? 0 : 1);

		if (!$connected) {
			expect($payload['log'][0])->toContain($message)
				->not->toContain('test-value')
				->not->toContain('test-user');
		}

		if ($payload['connected']) {
			expect($payload['ssl_allow_self_signed'])->toBeFalse();
		}

		expect($payload['attempted'])->toBe($entered_for === 'router.example' ? [[$ssl === 'on', $ssl === 'on' ? 8729 : 8728]] : [])
			->and($payload['db_writes'])->toBe([]);
	})->with([
		'TLS unavailable'          => ['on', false, false, 'TLS connection failed.'],
		'TLS login rejected'       => ['on', false, true, 'Login failed or timed out after connecting.'],
		'TLS success'              => ['on', true, true, ''],
		'configured plaintext'     => ['', true, true, ''],
		'plaintext login rejected' => ['', false, true, 'Login failed or timed out after connecting.'],
		'plaintext unavailable'    => ['', false, false, 'Connection failed.'],
		'another address'          => ['on', false, false, 'Enter the API password again', 'old.example'],
		'waiting for the password' => ['', false, false, 'Enter the API password again', ''],
	]);
});
