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
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+

/*
 * tests/ ships inside the plugin directory, so this file must do nothing when
 * a web server is asked for it, or when PHP runs it outside the test runner.
 * It reads no request data and takes every setting from the environment.
 */
if (!function_exists('beforeAll')) {
	if (PHP_SAPI !== 'cli') {
		http_response_code(404);
	}

	exit;
}

/*
 * End-to-end coverage against a running Cacti with this plugin installed:
 * the real poller scripts run as command line subprocesses against the Cacti
 * database and an SNMP agent loaded with tests/fixtures/snmpd-mikrotik-e2e.conf
 * (a stand-in for a RouterOS device), the plugin's lookup helpers run inside
 * Cacti through tests/fixtures/e2e-driver.php, and real HTTP requests go to
 * the web server. It is skipped unless these environment variables are set:
 *
 *   MIKROTIK_E2E_HOST       host and port the web server listens on
 *   MIKROTIK_E2E_SCHEME     scheme for that host, defaults to http
 *   MIKROTIK_E2E_DB_HOST    database host
 *   MIKROTIK_E2E_DB_NAME    database name
 *   MIKROTIK_E2E_DB_USER    database user
 *   MIKROTIK_E2E_DB_PASS    database password
 *   MIKROTIK_E2E_CACTI      Cacti root directory; defaults to two levels
 *                           above the plugin
 *   MIKROTIK_E2E_SNMP_HOST  address of the fixture SNMP agent, defaults to
 *                           127.0.0.1
 *
 * The test adds a device named e2e-mikrotik, a local user named e2e_mikrotik
 * and a few plugin rows, and removes them again. Do not run it against a
 * production installation.
 */

const MIKROTIK_E2E_PASS      = 'e2e-pass-1';
const MIKROTIK_E2E_COMMUNITY = 'mikrotik-e2e';

/**
 * Reads the environment configuration for the end-to-end tests.
 *
 * @return array|null The settings, or null when the stack is not configured.
 */
function mikrotik_e2e_config(): ?array {
	$host = getenv('MIKROTIK_E2E_HOST');
	$db   = getenv('MIKROTIK_E2E_DB_NAME');

	if ($host === false || $host === '' || $db === false || $db === '') {
		return null;
	}

	return [
		'base'  => (getenv('MIKROTIK_E2E_SCHEME') ?: 'http') . '://' . $host,
		'dsn'   => 'mysql:host=' . (getenv('MIKROTIK_E2E_DB_HOST') ?: '127.0.0.1') . ';dbname=' . $db,
		'user'  => (string) getenv('MIKROTIK_E2E_DB_USER'),
		'pass'  => (string) getenv('MIKROTIK_E2E_DB_PASS'),
		'cacti' => getenv('MIKROTIK_E2E_CACTI') ?: dirname(__DIR__, 4),
		'snmp'  => getenv('MIKROTIK_E2E_SNMP_HOST') ?: '127.0.0.1',
	];
}

/**
 * Minimal cookie-keeping HTTP client; redirects are reported, not followed.
 */
final class MikrotikE2eClient {
	/** @var array<string, string> */
	private array $cookies = [];

	private string $base;

	public function __construct(string $base) {
		$this->base = $base;
	}

	/**
	 * @param array<string, mixed> $fields
	 *
	 * @return array{status: int, location: string, body: string}
	 */
	public function request(string $method, string $path, array $fields = []): array {
		$header = "User-Agent: mikrotik-e2e\r\n";

		foreach ($this->cookies as $name => $value) {
			$header .= "Cookie: $name=$value\r\n";
		}

		$http = [
			'method'          => $method,
			'ignore_errors'   => true,
			'follow_location' => 0,
			'timeout'         => 120,
		];

		if ($method === 'POST') {
			$header .= "Content-Type: application/x-www-form-urlencoded\r\n";
			$http['content'] = http_build_query($fields);
		}

		$http['header'] = $header;

		$body = file_get_contents($this->base . $path, false, stream_context_create(['http' => $http]));

		$status   = 0;
		$location = '';

		foreach ($http_response_header ?? [] as $line) {
			if (preg_match('#^HTTP/\S+ (\d+)#', $line, $m)) {
				$status = (int) $m[1];
			} elseif (stripos($line, 'Location:') === 0) {
				$location = trim(substr($line, 9));
			} elseif (stripos($line, 'Set-Cookie:') === 0 && preg_match('/^Set-Cookie:\s*([^=;\s]+)=([^;]*)/i', $line, $m)) {
				$this->cookies[$m[1]] = $m[2];
			}
		}

		return ['status' => $status, 'location' => $location, 'body' => (string) $body];
	}

	public function login(string $user, string $pass): bool {
		$page = $this->request('GET', '/index.php');

		if (!preg_match('/name=.__csrf_magic. value="([^"]+)"/', $page['body'], $m)) {
			return false;
		}

		$result = $this->request('POST', '/index.php', [
			'__csrf_magic'   => $m[1],
			'action'         => 'login',
			'login_username' => $user,
			'login_password' => $pass,
		]);

		return $result['status'] === 302;
	}
}

function mikrotik_e2e_db(): PDO {
	static $pdo = null;

	if ($pdo === null) {
		$config = mikrotik_e2e_config();

		$pdo = new PDO($config['dsn'], $config['user'], $config['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	}

	return $pdo;
}

function mikrotik_e2e_cell(string $sql, array $params = []) {
	$stmt = mikrotik_e2e_db()->prepare($sql);
	$stmt->execute($params);

	return $stmt->fetchColumn();
}

function mikrotik_e2e_row(string $sql, array $params = []): array {
	$stmt = mikrotik_e2e_db()->prepare($sql);
	$stmt->execute($params);

	return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
}

function mikrotik_e2e_exec(string $sql, array $params = []): void {
	mikrotik_e2e_db()->prepare($sql)->execute($params);
}

/**
 * Runs a PHP script from the Cacti root as a separate process.
 *
 * @param array<int, string> $args Script path relative to the Cacti root, then its arguments.
 *
 * @return array{status: int, output: string}
 */
function mikrotik_e2e_php(array $args, int $timeout = 180): array {
	$process = proc_open(
		array_merge([PHP_BINARY], $args),
		[1 => ['pipe', 'w'], 2 => ['redirect', 1]],
		$pipes,
		mikrotik_e2e_config()['cacti'],
		array_merge(getenv(), ['MIKROTIK_E2E' => '1'])
	);

	stream_set_blocking($pipes[1], false);

	$output   = '';
	$deadline = time() + $timeout;

	do {
		$output .= (string) stream_get_contents($pipes[1]);
		$status  = proc_get_status($process);

		if (!$status['running']) {
			break;
		}

		usleep(100000);
	} while (time() < $deadline);

	if ($status['running']) {
		proc_terminate($process);
	}

	$output .= (string) stream_get_contents($pipes[1]);
	fclose($pipes[1]);
	proc_close($process);

	return ['status' => $status['running'] ? -1 : $status['exitcode'], 'output' => $output];
}

/**
 * Calls a plugin helper inside Cacti through tests/fixtures/e2e-driver.php.
 *
 * @return mixed The helper's return value.
 */
function mikrotik_e2e_driver(string $action, array $args = []) {
	$run  = mikrotik_e2e_php(array_merge(['plugins/mikrotik/tests/fixtures/e2e-driver.php', $action], array_map('strval', $args)));
	$line = trim((string) strrchr("\n" . trim($run['output']), "\n"));
	$data = json_decode($line, true);

	if (!is_array($data) || !array_key_exists('result', $data)) {
		throw new RuntimeException("e2e driver '$action' failed: " . $run['output']);
	}

	return $data['result'];
}

function mikrotik_e2e_log(): string {
	$file = mikrotik_e2e_config()['cacti'] . '/log/cacti.log';

	return is_readable($file) ? (string) file_get_contents($file) : '';
}

function mikrotik_e2e_setting(string $name, ?string $value): void {
	if ($value === null) {
		mikrotik_e2e_exec('DELETE FROM settings WHERE name = ?', [$name]);
	} else {
		mikrotik_e2e_exec('REPLACE INTO settings (name, value) VALUES (?, ?)', [$name, $value]);
	}
}

/**
 * Prepares the device and settings once, runs the main poller against the
 * fixture agent, and keeps what the later tests look at.
 *
 * @return array<string, mixed>
 */
function mikrotik_e2e_state(): array {
	static $state = null;

	if ($state !== null) {
		return $state;
	}

	$config = mikrotik_e2e_config();

	if (!@snmp2_get($config['snmp'], MIKROTIK_E2E_COMMUNITY, '.1.3.6.1.4.1.14988.1.1.4.4.0', 2000000, 1)) {
		throw new RuntimeException('The fixture SNMP agent (tests/fixtures/snmpd-mikrotik-e2e.conf) does not answer on ' . $config['snmp']);
	}

	$saved = [];

	foreach (mikrotik_e2e_db()->query("SELECT name, value FROM settings WHERE name LIKE 'mikrotik\\_%'")->fetchAll(PDO::FETCH_KEY_PAIR) as $name => $value) {
		$saved[$name] = $value;
	}

	$settings = [
		'mikrotik_enabled'              => 'on',
		'mikrotik_api_enabled'          => '',
		'mikrotik_autodiscovery'        => 'on',
		'mikrotik_autodiscovery_freq'   => '300',
		'mikrotik_autopurge'            => 'on',
		'mikrotik_concurrent_processes' => '2',
		'mikrotik_latestversioncheck'   => (string) time(),
		'mikrotik_automation_frequency' => '0',
	];

	foreach (['storage', 'processor', 'trees', 'users', 'queues', 'interfaces', 'wireless_aps', 'wireless_reg'] as $collector) {
		$settings['mikrotik_' . $collector . '_freq'] = '300';
		mikrotik_e2e_setting('mikrotik_' . $collector . '_lastrun', null);
	}

	mikrotik_e2e_setting('mikrotik_autodiscovery_lastrun', null);

	foreach ($settings as $name => $value) {
		mikrotik_e2e_setting($name, $value);
	}

	mikrotik_e2e_exec('DELETE FROM plugin_mikrotik_processes');

	$add = mikrotik_e2e_php(['cli/add_device.php', '--description=e2e-mikrotik', '--ip=' . $config['snmp'], '--template=0', '--version=2', '--community=' . MIKROTIK_E2E_COMMUNITY, '--avail=none']);

	if (!preg_match('/new device-id: \((\d+)\)/', $add['output'], $m)) {
		throw new RuntimeException('cli/add_device.php failed: ' . $add['output']);
	}

	$host_id = (int) $m[1];

	// Auto discovery matches on the description Cacti caches from the device.
	mikrotik_e2e_exec('UPDATE host SET snmp_sysDescr = ? WHERE id = ?', ['RouterOS RB-e2e', $host_id]);

	$log     = strlen(mikrotik_e2e_log());
	$run     = mikrotik_e2e_php(['plugins/mikrotik/poller_mikrotik.php', '-M', '--force', '--debug']);

	$state = [
		'host_id'  => $host_id,
		'saved'    => $saved,
		'settings' => array_keys($settings),
		'run'      => $run,
		'log'      => substr(mikrotik_e2e_log(), $log),
	];

	return $state;
}

/**
 * Removes the device, user and settings the tests created.
 */
function mikrotik_e2e_cleanup(): void {
	$state = mikrotik_e2e_state();

	mikrotik_e2e_driver('remove-device', [$state['host_id']]);

	$user = (int) mikrotik_e2e_cell('SELECT id FROM user_auth WHERE username = ?', ['e2e_mikrotik']);

	if ($user > 0) {
		mikrotik_e2e_exec('DELETE FROM user_auth_realm WHERE user_id = ?', [$user]);
		mikrotik_e2e_exec('DELETE FROM settings_user WHERE user_id = ?', [$user]);
		mikrotik_e2e_exec('DELETE FROM user_auth WHERE id = ?', [$user]);
	}

	mikrotik_e2e_exec('DELETE FROM plugin_mikrotik_processes');

	foreach ($state['settings'] as $name) {
		mikrotik_e2e_setting($name, $state['saved'][$name] ?? null);
	}
}

/**
 * Creates a local user holding the administrator's realms.
 */
function mikrotik_e2e_admin(): string {
	$name = 'e2e_mikrotik';

	if (!mikrotik_e2e_cell('SELECT COUNT(*) FROM user_auth WHERE username = ?', [$name])) {
		mikrotik_e2e_exec(
			'INSERT INTO user_auth (username, password, realm, full_name, must_change_password, enabled, login_opts) VALUES (?, ?, 0, ?, ?, ?, 2)',
			[$name, password_hash(MIKROTIK_E2E_PASS, PASSWORD_DEFAULT), $name, '', 'on']
		);

		$id = (int) mikrotik_e2e_cell('SELECT id FROM user_auth WHERE username = ?', [$name]);

		mikrotik_e2e_exec('INSERT INTO user_auth_realm (user_id, realm_id) SELECT ?, realm_id FROM user_auth_realm WHERE user_id = 1', [$id]);
		mikrotik_e2e_exec('INSERT IGNORE INTO user_auth_realm (user_id, realm_id) SELECT ?, id + 100 FROM plugin_realms WHERE plugin = ?', [$id, 'mikrotik']);
	}

	return $name;
}

beforeEach(function () {
	if (mikrotik_e2e_config() === null) {
		$this->markTestSkipped('MIKROTIK_E2E_HOST and MIKROTIK_E2E_DB_NAME are not set');
	}
});

afterAll(function () {
	if (mikrotik_e2e_config() !== null) {
		mikrotik_e2e_cleanup();
	}
});

describe('main poller run against the fixture device', function () {
	it('completes and leaves no collector registered', function () {
		$state = mikrotik_e2e_state();

		expect($state['run']['status'])->toBe(0, $state['run']['output']);
		expect($state['run']['output'])->toContain('MikroTik Polling Completed');
		expect((int) mikrotik_e2e_cell('SELECT COUNT(*) FROM plugin_mikrotik_processes'))->toBe(0);
	});

	// Cacti's SNMP layer removes quotes and backslashes from string values, so
	// the expected value is whatever it returns for the same OID.
	it('discovers the device and stores its system strings as Cacti reads them', function () {
		$state = mikrotik_e2e_state();
		$row   = mikrotik_e2e_row('SELECT sysDescr, sysName, sysLocation, softwareId, licVersion, serialNumber, firmwareVersionLatest FROM plugin_mikrotik_system WHERE host_id = ?', [$state['host_id']]);

		expect($row)->toBe([
			'sysDescr'              => mikrotik_e2e_driver('snmp-get', [$state['host_id'], '.1.3.6.1.2.1.1.1.0']),
			'sysName'               => mikrotik_e2e_driver('snmp-get', [$state['host_id'], '.1.3.6.1.2.1.1.5.0']),
			'sysLocation'           => mikrotik_e2e_driver('snmp-get', [$state['host_id'], '.1.3.6.1.2.1.1.6.0']),
			'softwareId'            => mikrotik_e2e_driver('snmp-get', [$state['host_id'], '.1.3.6.1.4.1.14988.1.1.4.1.0']),
			'licVersion'            => '6.49.10',
			'serialNumber'          => mikrotik_e2e_driver('snmp-get', [$state['host_id'], '.1.3.6.1.4.1.14988.1.1.7.3.0']),
			'firmwareVersionLatest' => '6.49.11',
		]);
		expect($row['sysName'])->toContain('rtr');
	});

	it('stores the health values, scaling the numeric ones', function () {
		$state = mikrotik_e2e_state();
		$row   = mikrotik_e2e_row('SELECT HlActiveFan, HlTemperature FROM plugin_mikrotik_system_health WHERE host_id = ?', [$state['host_id']]);

		expect($row['HlActiveFan'])->toBe(mikrotik_e2e_driver('snmp-get', [$state['host_id'], '.1.3.6.1.4.1.14988.1.1.3.9.0']));
		expect((float) $row['HlTemperature'])->toBe(41.2);
	});

	// CI fails the job on any of these in the Cacti log.
	it('logs no errors or warnings', function () {
		$state = mikrotik_e2e_state();

		expect(preg_match('/FATAL:|ERROR:|WARNING:|SQL Backtrace/', $state['log']))->toBe(0, $state['log']);
	});
});

describe('per-device collector', function () {
	it('removes only the process row named by --key', function () {
		$state = mikrotik_e2e_state();

		mikrotik_e2e_exec('INSERT INTO plugin_mikrotik_processes (pid, taskid) VALUES (990001, 0), (990002, 0)');

		$run = mikrotik_e2e_php(['plugins/mikrotik/poller_mikrotik.php', '--host-id=' . $state['host_id'], '--seed=0', '--key=990001 OR 1']);

		$left = mikrotik_e2e_db()->query('SELECT pid FROM plugin_mikrotik_processes ORDER BY pid')->fetchAll(PDO::FETCH_COLUMN);

		mikrotik_e2e_exec('DELETE FROM plugin_mikrotik_processes');

		expect($run['status'])->toBe(0, $run['output']);
		expect(array_map('intval', $left))->toBe([990002]);
	});
});

describe('graph automation', function () {
	it('creates the device graphs through the quoted add_graphs.php command', function () {
		$state = mikrotik_e2e_state();

		mikrotik_e2e_setting('mikrotik_automation_frequency', '60');

		$log = strlen(mikrotik_e2e_log());
		$run = mikrotik_e2e_php(['plugins/mikrotik/poller_graphs.php', '--force']);
		$log = substr(mikrotik_e2e_log(), $log);

		mikrotik_e2e_setting('mikrotik_automation_frequency', '0');

		expect($run['status'])->toBe(0, $run['output']);
		expect(preg_match('/FATAL:|ERROR:|WARNING:|SQL Backtrace/', $log))->toBe(0, $log);
		expect($run['output'])->toContain('Template Graph command for item')
			->and($run['output'])->not->toContain('WARNING: Error for');
		expect((int) mikrotik_e2e_cell('SELECT COUNT(*) FROM graph_local WHERE host_id = ?', [$state['host_id']]))->toBeGreaterThan(0);
	});
});

describe('plugin lookups in the Cacti database', function () {
	it('treats a hash with quotes as a value, not as SQL', function () {
		mikrotik_e2e_state();

		expect(mikrotik_e2e_driver('template-by-hash', ['69ccb07edd51939407892ac334812c9a']))->not->toBeEmpty();
		expect(mikrotik_e2e_driver('template-by-hash', ["x' OR '1'='1"]))->toBeFalsy();
		expect(mikrotik_e2e_driver('data-query-by-hash', ["x' OR '1'='1"]))->toBeFalsy();
	});

	it('finds the graphs of an interface whose name carries quotes', function () {
		$state = mikrotik_e2e_state();
		$index = "ether'1 \"e2e\"";

		mikrotik_e2e_exec(
			'INSERT INTO graph_local (graph_template_id, host_id, snmp_index) SELECT id, ?, ? FROM graph_templates WHERE hash = ?',
			[$state['host_id'], $index, '69ccb07edd51939407892ac334812c9a']
		);

		$graph = (int) mikrotik_e2e_cell('SELECT id FROM graph_local WHERE host_id = ? AND snmp_index = ?', [$state['host_id'], $index]);

		expect(mikrotik_e2e_driver('graphs-url', [$state['host_id'], $index]))->toContain('graph_list=' . $graph);
		expect(mikrotik_e2e_driver('graphs-url', [$state['host_id'], "nothing' OR '1'='1"]))->toContain('Graphs Skipped by Rule');
	});

	it('deletes the stored credentials of only the removed devices', function () {
		mikrotik_e2e_exec('INSERT INTO plugin_mikrotik_credentials (host_id, `user`, `password`) VALUES (990101, ?, ?), (990102, ?, ?)', ['a', 'x', 'b', 'y']);

		mikrotik_e2e_driver('host-delete', [990101]);

		$left = mikrotik_e2e_db()->query('SELECT host_id FROM plugin_mikrotik_credentials WHERE host_id IN (990101, 990102)')->fetchAll(PDO::FETCH_COLUMN);

		mikrotik_e2e_exec('DELETE FROM plugin_mikrotik_credentials WHERE host_id = 990102');

		expect(array_map('intval', $left))->toBe([990102]);
	});
});

/**
 * Reads the device form as a browser would send it when saved.
 *
 * @return array<string, string>
 */
function mikrotik_e2e_device_form(string $html): array {
	libxml_use_internal_errors(true);

	$page = new DOMDocument();
	$page->loadHTML($html);
	libxml_clear_errors();
	$xpath  = new DOMXPath($page);
	$fields = [];

	foreach ($xpath->query('//input[@name and not(@type="submit") and not(@type="button")] | //textarea[@name]') as $input) {
		if ($input->getAttribute('type') !== 'checkbox' || $input->hasAttribute('checked')) {
			$fields[$input->getAttribute('name')] = $input->nodeName === 'textarea' ? $input->textContent : $input->getAttribute('value');
		}
	}

	foreach ($xpath->query('//select[@name]') as $select) {
		$option = $xpath->query('.//option[@selected]', $select)->item(0) ?? $xpath->query('.//option', $select)->item(0);

		$fields[$select->getAttribute('name')] = $option?->getAttribute('value') ?? '';
	}

	return $fields;
}

describe('API password', function () {
	it('is sent only to the address it was entered for', function () {
		$host = mikrotik_e2e_state()['host_id'];
		$port = 19000 + getmypid() % 1000;
		$sent = tempnam(sys_get_temp_dir(), 'mikrotik-api');
		$api  = proc_open([PHP_BINARY, __DIR__ . '/../fixtures/api-listener.php', (string) $port, $sent], [1 => ['pipe', 'w']], $pipes);
		$log  = mikrotik_e2e_log();

		// What the listener got since the last call.
		$received = function () use ($sent): string {
			$data = (string) file_get_contents($sent);
			file_put_contents($sent, '');

			return $data;
		};

		// The credential fields are shown for devices with the MikroTik template.
		$template = mikrotik_e2e_cell('SELECT host_template_id FROM host WHERE id = ?', [$host]);
		mikrotik_e2e_exec("UPDATE host SET host_template_id = (SELECT id FROM host_template WHERE hash = 'd364e2b9570f166ab33c8df8bd503887') WHERE id = ?", [$host]);

		$client = new MikrotikE2eClient(mikrotik_e2e_config()['base']);
		$edit   = fn () => $client->request('GET', '/host.php?action=edit&id=' . $host)['body'];
		$save   = fn (array $fields) => $client->request('POST', '/host.php', $fields + mikrotik_e2e_device_form($edit()));

		try {
			expect(fgets($pipes[1]))->toBe("listening\n")
				->and($client->login(mikrotik_e2e_admin(), MIKROTIK_E2E_PASS))->toBeTrue();

			$save(['mikrotik_user' => 'reader', 'mikrotik_password' => 'e2e-api-pass', 'mikrotik_port' => (string) $port, 'mikrotik_ssl' => '']);
			$page = $edit();

			expect($page)->toContain('Connected Successfully')
				->and($received())->toContain('e2e-api-pass');

			// Another tool changes the address; the listener answers there, too.
			mikrotik_e2e_exec("UPDATE host SET hostname = 'localhost' WHERE id = ?", [$host]);
			mikrotik_e2e_setting('mikrotik_api_enabled', 'on');

			$page = $edit();
			mikrotik_e2e_php(['plugins/mikrotik/poller_mikrotik.php', '-M', '--force']);

			expect($received())->toBe('')
				->and($page)->toContain('enter the password again')
				->and(substr(mikrotik_e2e_log(), strlen($log)))->toContain('Enter the API password again');

			// Saving without the password does not accept the new address.
			$save([]);
			$page = $edit();

			expect($received())->toBe('')
				->and($page)->toContain('enter the password again')
				->and(mikrotik_e2e_cell('SELECT `password` FROM plugin_mikrotik_credentials WHERE host_id = ?', [$host]))->toBe('');

			$save(['mikrotik_password' => 'e2e-api-pass']);
			$page = $edit();

			expect($page)->toContain('Connected Successfully')
				->and($received())->toContain('e2e-api-pass');

			// An unchanged save keeps it.
			$save([]);

			expect(mikrotik_e2e_cell('SELECT `password` FROM plugin_mikrotik_credentials WHERE host_id = ?', [$host]))->toBe('e2e-api-pass');
		} finally {
			proc_terminate($api);
			proc_close($api);
			unlink($sent);

			mikrotik_e2e_setting('mikrotik_api_enabled', '');
			mikrotik_e2e_exec('UPDATE host SET hostname = ?, host_template_id = ? WHERE id = ?', [mikrotik_e2e_config()['snmp'], $template, $host]);
			mikrotik_e2e_exec('DELETE FROM plugin_mikrotik_credentials WHERE host_id = ?', [$host]);
			file_put_contents(mikrotik_e2e_config()['cacti'] . '/log/cacti.log', $log);
		}
	});
});

describe('web requests', function () {
	it('stops the pollers before they run when requested over HTTP', function () {
		$client = new MikrotikE2eClient(mikrotik_e2e_config()['base']);

		foreach (['poller_mikrotik.php', 'poller_graphs.php'] as $script) {
			$page = $client->request('GET', '/plugins/mikrotik/' . $script . '?-M');

			expect($page['body'])->not->toContain('NOTE:', $script)
				->and($page['body'])->not->toContain('FATAL', $script)
				->and($page['body'])->not->toContain('WARNING: The', $script);
		}
	});

	// With register_argc_argv on, a request without a query string reaches
	// the script with an argv, so only the CLI check keeps the poller from
	// running. This starts a second built-in server with that setting.
	it('stops the pollers over HTTP even when the server registers argv', function () {
		$config = mikrotik_e2e_config();
		$port   = 18000 + getmypid() % 1000;
		$server = proc_open(
			[PHP_BINARY, '-d', 'register_argc_argv=1', '-S', '127.0.0.1:' . $port, '-t', $config['cacti']],
			[1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
			$pipes
		);

		try {
			$client = new MikrotikE2eClient('http://127.0.0.1:' . $port);

			// The built-in server reports on stderr once it is listening. Start-up
			// warnings, such as JIT being disabled under Xdebug, can come first.
			stream_set_timeout($pipes[2], 10);
			$banner = '';

			while (($line = fgets($pipes[2])) !== false) {
				if (str_contains($line, 'started')) {
					$banner = $line;

					break;
				}
			}

			expect($banner)->toContain('started');

			foreach (['poller_mikrotik.php', 'poller_graphs.php'] as $script) {
				$page = $client->request('GET', '/plugins/mikrotik/' . $script);

				expect($page['status'])->toBeGreaterThan(0, $script);
				expect($page['body'])->not->toContain('NOTE:', $script)
					->and($page['body'])->not->toContain('FATAL', $script)
					->and($page['body'])->not->toContain('WARNING: The', $script);
			}
		} finally {
			proc_terminate($server);
			proc_close($server);
		}
	});

	it('links the graphs of an interface whose name carries quotes on the Interfaces page', function () {
		$state = mikrotik_e2e_state();
		$name  = "ether'1 \"e2e\"";

		mikrotik_e2e_exec('INSERT INTO plugin_mikrotik_system (host_id) VALUES (?) ON DUPLICATE KEY UPDATE host_id = host_id', [$state['host_id']]);
		mikrotik_e2e_exec('REPLACE INTO plugin_mikrotik_interfaces (host_id, `index`, name, present) VALUES (?, 1, ?, 1)', [$state['host_id'], $name]);

		if (!mikrotik_e2e_cell('SELECT COUNT(*) FROM graph_local WHERE host_id = ? AND snmp_index = ?', [$state['host_id'], $name])) {
			mikrotik_e2e_exec(
				'INSERT INTO graph_local (graph_template_id, host_id, snmp_index) SELECT id, ?, ? FROM graph_templates WHERE hash = ?',
				[$state['host_id'], $name, '69ccb07edd51939407892ac334812c9a']
			);
		}

		$graph  = (int) mikrotik_e2e_cell('SELECT id FROM graph_local WHERE host_id = ? AND snmp_index = ?', [$state['host_id'], $name]);
		$client = new MikrotikE2eClient(mikrotik_e2e_config()['base']);

		expect($client->login(mikrotik_e2e_admin(), MIKROTIK_E2E_PASS))->toBeTrue();

		$page = $client->request('GET', '/plugins/mikrotik/mikrotik.php?action=interfaces&reset=1&active=false&device=' . $state['host_id']);

		expect($page['status'])->toBe(200);
		expect($page['body'])->toContain(htmlspecialchars($name, ENT_QUOTES))
			->and($page['body'])->toContain('graph_list=' . $graph);
	});

	it('renders the Fleet and Device Dashboards and links each device to its dashboard', function () {
		$state  = mikrotik_e2e_state();
		$client = new MikrotikE2eClient(mikrotik_e2e_config()['base']);

		expect($client->login(mikrotik_e2e_admin(), MIKROTIK_E2E_PASS))->toBeTrue();

		$devices = $client->request('GET', '/plugins/mikrotik/mikrotik.php?action=devices&clear=1');

		expect($devices['status'])->toBe(200);
		expect($devices['body'])->toContain('action=dashboard&amp;device=' . $state['host_id']);

		$fleet = $client->request('GET', '/plugins/mikrotik/mikrotik.php?action=fleet&site=-1');

		expect($fleet['status'])->toBe(200);
		expect($fleet['body'])->toContain('id="mikrotik_dashboard"')
			->and($fleet['body'])->toContain('data-card="overview"')
			->and($fleet['body'])->toContain('data-card="devices"')
			->and($fleet['body'])->not->toContain('SQL Backtrace');

		$default = $client->request('GET', '/plugins/mikrotik/mikrotik.php');

		expect($default['status'])->toBe(200);
		expect($default['body'])->toContain('data-card-action="fleet_card"')
			->and($default['body'])->not->toContain('SQL Backtrace');

		$device = $client->request('GET', '/plugins/mikrotik/mikrotik.php?action=dashboard&device=' . $state['host_id']);

		expect($device['status'])->toBe(200);
		expect($device['body'])->toContain('data-scope="' . $state['host_id'] . '"')
			->and($device['body'])->toContain('data-card="identity"')
			->and($device['body'])->toContain('data-card="polling"')
			->and($device['body'])->not->toContain('SQL Backtrace');

		preg_match('/csrfMagicToken\s*=\s*"([^"]+)"/', $device['body'], $token);

		$card = $client->request('POST', '/plugins/mikrotik/mikrotik.php', [
			'action'       => 'dashboard_card',
			'card'         => 'identity',
			'device'       => $state['host_id'],
			'__csrf_magic' => $token[1] ?? '',
		]);

		expect(json_decode($card['body'], true)['card'] ?? null)->toBe('identity');
		expect(preg_match('/FATAL:|ERROR:|WARNING:|SQL Backtrace/', mikrotik_e2e_log()))->toBe(0, mikrotik_e2e_log());
	});
});
