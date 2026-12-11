<?php
/*
 *
 * RouterOS PHP API class v1.6
 * Author: Denis Basta
 * Contributors:
 *    Nick Barnes
 *    Ben Menking (ben [at] infotechsc [dot] com)
 *    Jeremy Jefferson (http://jeremyj.com)
 *    Cristian Deluxe (djcristiandeluxe [at] gmail [dot] com)
 *    Mikhail Moskalev (mmv.rus [at] gmail [dot] com)
 *
 * http://www.mikrotik.com
 * http://wiki.mikrotik.com/wiki/API_PHP_class
 *
 */

class RouterosAPI {
	var $debug     = false; //  Show debug information
	var $connected = false; //  Connection state
	var $port      = 8728;  //  Port to connect to (default 8729 for ssl)
	var $ssl       = false; //  Connect using SSL (must enable api-ssl in IP/Services)
	var $ssl_allow_self_signed = false; //  Skip certificate verification; callers opt in through the plugin's TLS compatibility setting
	var $timeout   = 3;     //  Connection attempt timeout and data read timeout
	var $attempts  = 5;     //  Connection attempt count
	var $delay     = 3;     //  Delay between connection attempts in seconds
	var $max_word_bytes  = 8388608;   //  Largest single reply word accepted (8 MiB)
	var $max_reply_bytes = 67108864;  //  Largest whole reply accepted (64 MiB, word_overhead included): parseResponse() roughly doubles it under the pollers' 256M memory_limit
	var $word_overhead   = 96;        //  Bytes charged per word for its PHP string and array entry
	var $reply_timeout   = 300;       //  Seconds a whole reply may take, however steadily data arrives
	private $read_deadline = 0.0;     //  microtime() by which the current reply must be complete

	var $socket;            //  Variable for storing socket resource
	var $socket_connected = false; //  True once the transport (incl. TLS handshake) opened on a connect() attempt
	var $error_no;          //  Variable for storing connection error number, if any
	var $error_str;         //  Variable for storing connection error text, if any

	// Check, can be var used in foreach
	public function isIterable($var) {
		return $var !== null
				&& (is_array($var)
				|| $var instanceof Traversable
				|| $var instanceof Iterator
				|| $var instanceof IteratorAggregate
				);
	}

	/**
	 * Print text for debug purposes
	 *
	 * @param string $text Text to print
	 *
	 * @return void
	 */
	public function debug($text) {
		if ($this->debug) {
			print $text . "\n";
		}
	}

	/**
	 *
	 *
	 * @param string $length
	 *
	 * @return void
	 */
	public function encodeLength($length) {
		if ($length < 0x80) {
			$length = chr($length);
		} elseif ($length < 0x4000) {
			$length |= 0x8000;
			$length = chr(($length >> 8) & 0xFF) . chr($length & 0xFF);
		} elseif ($length < 0x200000) {
			$length |= 0xC00000;
			$length = chr(($length >> 16) & 0xFF) . chr(($length >> 8) & 0xFF) . chr($length & 0xFF);
		} elseif ($length < 0x10000000) {
			$length |= 0xE0000000;
			$length = chr(($length >> 24) & 0xFF) . chr(($length >> 16) & 0xFF) . chr(($length >> 8) & 0xFF) . chr($length & 0xFF);
		} elseif ($length >= 0x10000000) {
			$length = chr(0xF0) . chr(($length >> 24) & 0xFF) . chr(($length >> 16) & 0xFF) . chr(($length >> 8) & 0xFF) . chr($length & 0xFF);
		}

		return $length;
	}

	/**
	 * Login to RouterOS
	 *
	 * @param string $ip       Hostname (IP or domain) of the RouterOS server
	 * @param string $login    The RouterOS username
	 * @param string $password The RouterOS password
	 *
	 * @return boolean If we are connected or not
	 */
	public function connect($ip, $login, $password) {
		$this->socket_connected = false;

		for ($ATTEMPT = 1; $ATTEMPT <= $this->attempts; $ATTEMPT++) {
			$this->connected = false;
			$PROTOCOL        = ($this->ssl ? 'ssl://' : '');
			$this->debug('Connection attempt #' . $ATTEMPT . ' to ' . $PROTOCOL . $ip . ':' . $this->port . '...');

			if ($this->ssl) {
				// fsockopen() cannot carry a stream context, so use
				// stream_socket_client() for SSL. Certificates are verified
				// unless the caller sets $ssl_allow_self_signed.
				$context = stream_context_create([
					'ssl' => [
						'verify_peer'       => !$this->ssl_allow_self_signed,
						'verify_peer_name'  => !$this->ssl_allow_self_signed,
						'allow_self_signed' => $this->ssl_allow_self_signed,
					],
				]);

				// A closed port or a failed TLS handshake raises warnings that
				// Cacti's error handler logs even behind '@'. The caller already
				// reports connection failures, so swallow the low-level noise.
				set_error_handler(static function () { return true; });
				$this->socket = @stream_socket_client($PROTOCOL . $ip . ':' . $this->port, $this->error_no, $this->error_str, $this->timeout, STREAM_CLIENT_CONNECT, $context);
				restore_error_handler();
			} else {
				set_error_handler(static function () { return true; });
				$this->socket = @fsockopen($PROTOCOL . $ip, $this->port, $this->error_no, $this->error_str, $this->timeout);
				restore_error_handler();
			}

			if ($this->socket) {
				$this->socket_connected = true;

				stream_set_timeout($this->socket, $this->timeout);

				// Try new post-v6.43 API first
				$this->write('/login', false);
				$this->write('=name=' . $login, false);
				$this->write('=password=' . $password);
				$RESPONSE = $this->read(false);

				if (isset($RESPONSE[0]) && $RESPONSE[0] == '!done') {
					$this->connected = true;

					break;
				}

				// Try legacy pre-v6.43 API next
				$this->write('/login');
				$RESPONSE = $this->read(false);

				if (isset($RESPONSE[0]) && $RESPONSE[0] == '!done') {
					$MATCHES = [];

					if (preg_match_all('/[^=]+/i', $RESPONSE[1], $MATCHES)) {
						if ($MATCHES[0][0] == 'ret' && strlen($MATCHES[0][1]) == 32) {
							$this->write('/login', false);
							$this->write('=name=' . $login, false);
							$this->write('=response=00' . md5(chr(0) . $password . pack('H*', $MATCHES[0][1])));
							$RESPONSE = $this->read(false);

							if (isset($RESPONSE[0]) && $RESPONSE[0] == '!done') {
								$this->connected = true;

								break;
							}
						}
					}
				}
				fclose($this->socket);
			}
			sleep($this->delay);
		}

		if ($this->connected) {
			$this->debug('Connected...');
		} else {
			$this->debug('Error...');
		}

		return $this->connected;
	}

	/**
	 * Disconnect from RouterOS
	 *
	 * @return void
	 */
	public function disconnect() {
		// let's make sure this socket is still valid.  it may have been closed by something else
		if (is_resource($this->socket)) {
			fclose($this->socket);
		}
		$this->connected = false;
		$this->debug('Disconnected...');
	}

	/**
	 * Split a reply attribute word ('=key=value' or '.tag=value') into its
	 * key and value at the first separator after the key, so values that
	 * themselves contain '=' are kept whole.
	 *
	 * @param string $word The attribute word
	 *
	 * @return array|null [key, value], or null when the word has no key
	 */
	public function parseWord($word) {
		if (substr($word, 0, 1) === '=') {
			$word = substr($word, 1);
		}

		$parts = explode('=', $word, 2);

		if ($parts[0] === '') {
			return null;
		}

		return [$parts[0], $parts[1] ?? ''];
	}

	/**
	 * Parse response from Router OS
	 *
	 * @param array $response Response data
	 *
	 * @return array Array with parsed data
	 */
	public function parseResponse($response) {
		if (is_array($response)) {
			$PARSED      = [];
			$CURRENT     = null;
			$singlevalue = null;

			foreach ($response as $x) {
				if (in_array($x, ['!fatal', '!re', '!trap'], true)) {
					if ($x == '!re') {
						$CURRENT = & $PARSED[];
					} else {
						$CURRENT = & $PARSED[$x][];
					}
				} elseif ($x != '!done') {
					$word = $this->parseWord($x);

					if ($word !== null) {
						if ($word[0] == 'ret') {
							$singlevalue = $word[1];
						}
						$CURRENT[$word[0]] = $word[1];
					}
				}
			}

			if (empty($PARSED) && !is_null($singlevalue)) {
				$PARSED = $singlevalue;
			}

			return $PARSED;
		} else {
			return [];
		}
	}

	/**
	 * Parse response from Router OS
	 *
	 * @param array $response Response data
	 *
	 * @return array Array with parsed data
	 */
	public function parseResponse4Smarty($response) {
		if (is_array($response)) {
			$PARSED      = [];
			$CURRENT     = null;

			foreach ($response as $x) {
				if (in_array($x, ['!fatal', '!re', '!trap'], true)) {
					if ($x == '!re') {
						$CURRENT = & $PARSED[];
					} else {
						$CURRENT = & $PARSED[$x][];
					}
				} elseif ($x != '!done') {
					$word = $this->parseWord($x);

					if ($word !== null) {
						$CURRENT[$word[0]] = $word[1];
					}
				}
			}

			foreach ($PARSED as $key => $value) {
				$PARSED[$key] = $this->arrayChangeKeyName($value);
			}

			return $PARSED;
		} else {
			return [];
		}
	}

	/**
	 * Change "-" and "/" from array key to "_"
	 *
	 * @param array $array Input array
	 *
	 * @return array Array with changed key names
	 */
	public function arrayChangeKeyName(&$array) {
		if (is_array($array)) {
			$array_new = [];

			foreach ($array as $k => $v) {
				$tmp = str_replace('-', '_', $k);
				$tmp = str_replace('/', '_', $tmp);

				if ($tmp) {
					$array_new[$tmp] = $v;
				} else {
					$array_new[$k] = $v;
				}
			}

			return $array_new;
		} else {
			return $array;
		}
	}

	/**
	 * Read exactly $length bytes of a reply. A blocking read returns an empty
	 * string only at end of stream or when the read timeout expires, so
	 * either one ends the reply instead of being read again forever.
	 *
	 * @param int $length The number of bytes to read
	 *
	 * @throws RuntimeException When the connection closes or times out first
	 *
	 * @return string The bytes read
	 */
	private function readBytes($length) {
		$data = '';

		while (strlen($data) < $length) {
			if ($this->read_deadline > 0 && microtime(true) >= $this->read_deadline) {
				throw new RuntimeException('RouterOS API reply took longer than ' . $this->reply_timeout . ' seconds');
			}

			$chunk = fread($this->socket, $length - strlen($data));

			if ($chunk === false || $chunk === '') {
				$meta = stream_get_meta_data($this->socket);

				if ($chunk === false || feof($this->socket) || !empty($meta['timed_out'])) {
					throw new RuntimeException('RouterOS API connection closed or timed out after ' . strlen($data) . '/' . $length . ' bytes');
				}
			}

			$data .= $chunk;
		}

		return $data;
	}

	/**
	 * Read data from Router OS
	 *
	 * @param boolean $parse Parse the data? default: true
	 *
	 * @return array Array with parsed or unparsed data
	 */
	public function read($parse = true) {
		$RESPONSE     = [];
		$receiveddone = false;
		$total        = 0;

		if (!is_resource($this->socket)) {
			return $parse ? $this->parseResponse(['!fatal']) : ['!fatal'];
		}

		$this->read_deadline = $this->reply_timeout > 0 ? microtime(true) + $this->reply_timeout : 0.0;

		try {
			while (true) {
				// Read the first byte of input which gives us some or all of the length
				// of the remaining reply.
				$BYTE   = ord($this->readBytes(1));
				$LENGTH = 0;

				// If the first bit is set then we need to remove the first four bits, shift left 8
				// and then read another byte in.
				// We repeat this for the second and third bits.
				// If the fourth bit is set, we need to remove anything left in the first byte
				// and then read in yet another byte.
				if ($BYTE & 128) {
					if (($BYTE & 192) == 128) {
						$LENGTH = (($BYTE & 63) << 8) + ord($this->readBytes(1));
					} else {
						if (($BYTE & 224) == 192) {
							$LENGTH = (($BYTE & 31) << 8) + ord($this->readBytes(1));
							$LENGTH = ($LENGTH << 8) + ord($this->readBytes(1));
						} else {
							if (($BYTE & 240) == 224) {
								$LENGTH = (($BYTE & 15) << 8) + ord($this->readBytes(1));
								$LENGTH = ($LENGTH << 8) + ord($this->readBytes(1));
								$LENGTH = ($LENGTH << 8) + ord($this->readBytes(1));
							} else {
								$LENGTH = ord($this->readBytes(1));
								$LENGTH = ($LENGTH << 8) + ord($this->readBytes(1));
								$LENGTH = ($LENGTH << 8) + ord($this->readBytes(1));
								$LENGTH = ($LENGTH << 8) + ord($this->readBytes(1));
							}
						}
					}
				} else {
					$LENGTH = $BYTE;
				}

				// A device controls these lengths: refuse one that would exhaust memory
				if ($LENGTH > $this->max_word_bytes) {
					throw new RuntimeException('RouterOS API reply word of ' . $LENGTH . ' bytes exceeds the ' . $this->max_word_bytes . ' byte limit');
				}

				// Every word, even an empty one, costs a PHP string and an array entry
				$total += $LENGTH + $this->word_overhead;

				if ($total > $this->max_reply_bytes) {
					throw new RuntimeException('RouterOS API reply exceeds the ' . $this->max_reply_bytes . ' byte limit');
				}

				$_ = '';

				// If we have got more characters to read, read them in.
				if ($LENGTH > 0) {
					$_          = $this->readBytes($LENGTH);
					$retlen     = strlen($_);
					$RESPONSE[] = $_;
					$this->debug('>>> [' . $retlen . '/' . $LENGTH . '] bytes read.');
				}

				// If we get a !done, make a note of it.
				if ($_ == '!done') {
					$receiveddone = true;
				}

				$STATUS = socket_get_status($this->socket);

				if ($LENGTH > 0) {
					$this->debug('>>> [' . $LENGTH . ', ' . $STATUS['unread_bytes'] . ']' . $_);
				}

				if ((!$this->connected && !$STATUS['unread_bytes']) || ($this->connected && !$STATUS['unread_bytes'] && $receiveddone)) {
					break;
				}
			}
		} catch (RuntimeException $e) {
			// The reply ended early. Report it as RouterOS does a closing
			// connection, so callers treat the reply as failed, not as data.
			$this->debug('>>> ' . $e->getMessage());
			$RESPONSE[] = '!fatal';

			// A reply that timed out may still arrive, and would be read as
			// the answer to the next command; connect() closes its own socket.
			if ($this->connected) {
				$this->disconnect();
			}
		}

		if ($parse) {
			$RESPONSE = $this->parseResponse($RESPONSE);
		}

		return $RESPONSE;
	}

	/**
	 * Write (send) data to Router OS
	 *
	 * @param string $command A string with the command to send
	 * @param mixed  $param2  If we set an integer, the command will send this data as a "tag"
	 *                        If we set it to boolean true, the funcion will send the comand and finish
	 *                        If we set it to boolean false, the funcion will send the comand and wait for next command
	 *                        Default: true
	 *
	 * @return boolean Return false if no command especified or the connection is closed
	 */
	public function write($command, $param2 = true) {
		if ($command && is_resource($this->socket)) {
			$data = explode("\n", $command);

			foreach ($data as $com) {
				$com = trim($com);
				fwrite($this->socket, $this->encodeLength(strlen($com)) . $com);
				$this->debug('<<< [' . strlen($com) . '] ' . $com);
			}

			if (gettype($param2) == 'integer') {
				fwrite($this->socket, $this->encodeLength(strlen('.tag=' . $param2)) . '.tag=' . $param2 . chr(0));
				$this->debug('<<< [' . strlen('.tag=' . $param2) . '] .tag=' . $param2);
			} elseif (gettype($param2) == 'boolean') {
				fwrite($this->socket, ($param2 ? chr(0) : ''));
			}

			return true;
		} else {
			return false;
		}
	}

	/**
	 * Write (send) data to Router OS
	 *
	 * @param string $com A string with the command to send
	 * @param array  $arr An array with arguments or queries
	 *
	 * @return array Array with parsed
	 */
	public function comm($com, $arr = []) {
		$count = count($arr);
		$this->write($com, !$arr);
		$i = 0;

		if ($this->isIterable($arr)) {
			foreach ($arr as $k => $v) {
				switch ($k[0]) {
					case '?':
						$el = "$k=$v";

						break;
					case '~':
						$el = "$k~$v";

						break;
					default:
						$el = "=$k=$v";

						break;
				}

				$last = ($i++ == $count - 1);
				$this->write($el, $last);
			}
		}

		return $this->read();
	}

	/**
	 * Standard destructor
	 *
	 * @return void
	 */
	public function __destruct() {
		$this->disconnect();
	}
}
