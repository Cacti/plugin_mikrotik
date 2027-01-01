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
*/

// A stand-in for the plain RouterOS API service: api-listener.php <port> <file>.
// Accepts every login, answers each command with an empty result, and appends
// what it was sent to the file. The end-to-end test starts and stops it.
if (PHP_SAPI !== 'cli') {
	exit(1);
}

$server = stream_socket_server('tcp://127.0.0.1:' . $argv[1]);

if ($server === false) {
	exit(1);
}

print "listening\n";

while (($peer = @stream_socket_accept($server, 120)) !== false) {
	stream_set_timeout($peer, 3);

	// A sentence ends with a word of length zero.
	while (($data = (string) fread($peer, 4096)) !== '') {
		file_put_contents($argv[2], $data, FILE_APPEND);

		if (str_ends_with($data, "\0")) {
			fwrite($peer, "\x05!done\0");
		}
	}

	fclose($peer);
}
