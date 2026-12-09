<?php

/**
 * ---------------------------------------------------------------------
 *
 * GLPI - Gestionnaire Libre de Parc Informatique
 *
 * http://glpi-project.org
 *
 * @copyright 2015-2026 Teclib' and contributors.
 * @licence   https://www.gnu.org/licenses/gpl-3.0.html
 *
 * ---------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of GLPI.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * ---------------------------------------------------------------------
 */

namespace Glpi\Tests;

use PHPUnit\Framework\Attributes\After;

/**
 * Helpers to send the outgoing HTTP requests to a local fake proxy.
 * The proxy is stopped after each test.
 */
trait FakeHttpProxyTrait
{
    /** @var resource|null */
    private $fake_proxy = null;

    /** @var array<int, resource> */
    private array $fake_proxy_pipes = [];

    /**
     * Start a fake HTTP proxy that returns the same raw response for any request,
     * and configure GLPI to use it.
     */
    protected function startFakeProxy(string $raw_response): void
    {
        global $CFG_GLPI;

        $process = proc_open(
            [PHP_BINARY, '-r', <<<'PHP'
                $response = stream_get_contents(STDIN);
                $server = stream_socket_server('tcp://127.0.0.2:0');
                echo explode(':', stream_socket_get_name($server, false))[1], "\n";
                while ($conn = stream_socket_accept($server, 10)) {
                    // Read the whole request: closing with unread data would reset the connection.
                    $length = 0;
                    while (($line = fgets($conn)) !== false && trim($line) !== '') {
                        if (stripos($line, 'Content-Length:') === 0) {
                            $length = (int) substr($line, 15);
                        }
                    }
                    if ($length > 0) {
                        stream_get_contents($conn, $length);
                    }
                    fwrite($conn, $response);
                    fclose($conn);
                }
            PHP],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($process);
        $this->fake_proxy = $process;
        $this->fake_proxy_pipes = $pipes;

        fwrite($pipes[0], $raw_response);
        fclose($pipes[0]);

        $port = (int) fgets($pipes[1]);
        $this->assertGreaterThan(0, $port, 'The fake proxy did not start.');

        $CFG_GLPI['proxy_name'] = '127.0.0.2';
        $CFG_GLPI['proxy_port'] = $port;
        $CFG_GLPI['proxy_user'] = '';
    }

    #[After]
    protected function stopFakeProxy(): void
    {
        if ($this->fake_proxy !== null) {
            fclose($this->fake_proxy_pipes[1]);
            proc_terminate($this->fake_proxy);
            proc_close($this->fake_proxy);
            $this->fake_proxy = null;
            $this->fake_proxy_pipes = [];
        }
    }
}
