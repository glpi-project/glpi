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

namespace tests\units\Glpi\Toolbox;

use Config;
use Glpi\Tests\GLPITestCase;
use Glpi\Toolbox\HttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\Exception\TransportException;

class HttpClientTest extends GLPITestCase
{
    /** @var resource|null */
    private $fake_proxy = null;

    /** @return iterable<string, array{string}> */
    public static function proxiedRequestProvider(): iterable
    {
        // Only the proxy can resolve this host.
        yield 'host unresolvable locally' => ['http://glpi-test.invalid/'];
        // The proxy is trusted to filter private networks.
        yield 'private IP' => ['http://10.0.0.5/'];
        yield 'localhost' => ['http://localhost/'];
    }

    #[DataProvider('proxiedRequestProvider')]
    public function testRequestIsSentToProxy(string $url): void
    {
        $this->setProxy($this->startFakeProxy());

        $this->assertSame('proxied', (new HttpClient())->get($url)->getContent());
    }

    /** @return iterable<string, array{proxy_name: string, context: class-string<\CommonGLPI>|null, bypass_proxy: bool}> */
    public static function proxyNotUsedProvider(): iterable
    {
        yield 'no proxy configured' => [
            'proxy_name'     => '',
            'context'        => null,
            'bypass_proxy'   => false,
        ];
        yield 'proxy bypassed' => [
            'proxy_name'     => '127.0.0.2',
            'context'        => null,
            'bypass_proxy'   => true,
        ];
        yield 'context excluded from proxy' => [
            'proxy_name'     => '127.0.0.2',
            'context'        => Config::class,
            'bypass_proxy'   => false,
        ];
    }

    /**
     * When the proxy is not used, the host must be resolved locally and checked against private networks.
     *
     * @param class-string<\CommonGLPI>|null $context
     */
    #[DataProvider('proxyNotUsedProvider')]
    public function testUnresolvableHostIsBlockedWhenProxyIsNotUsed(
        string $proxy_name,
        ?string $context,
        bool $bypass_proxy
    ): void {
        global $CFG_GLPI;
        $this->setProxy($this->startFakeProxy());
        $CFG_GLPI['proxy_name'] = $proxy_name;
        $CFG_GLPI['proxy_exclusions'] = [Config::class];

        $this->expectException(TransportException::class);
        $this->expectExceptionMessageMatches('/Host "glpi-test\.invalid" is blocked/');

        (new HttpClient(context: $context, bypass_proxy: $bypass_proxy))
            ->get('http://glpi-test.invalid/');
    }

    public function tearDown(): void
    {
        if ($this->fake_proxy !== null) {
            proc_terminate($this->fake_proxy);
            $this->fake_proxy = null;
        }
        parent::tearDown();
    }

    /**
     * Start a fake HTTP proxy that serves `proxied` for any request.
     *
     * @return int The proxy port.
     */
    private function startFakeProxy(): int
    {
        $process = proc_open(
            [PHP_BINARY, '-r', <<<'PHP'
                $server = stream_socket_server('tcp://127.0.0.2:0');
                echo explode(':', stream_socket_get_name($server, false))[1], "\n";
                while ($conn = stream_socket_accept($server, 10)) {
                    while (($line = fgets($conn)) !== false && trim($line) !== '');
                    fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Length: 7\r\nConnection: close\r\n\r\nproxied");
                    fclose($conn);
                }
            PHP],
            [1 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($process);
        $this->fake_proxy = $process;

        return (int) fgets($pipes[1]);
    }

    private function setProxy(int $port): void
    {
        global $CFG_GLPI;
        $CFG_GLPI['proxy_name'] = '127.0.0.2';
        $CFG_GLPI['proxy_port'] = $port;
        $CFG_GLPI['proxy_user'] = '';
    }
}
