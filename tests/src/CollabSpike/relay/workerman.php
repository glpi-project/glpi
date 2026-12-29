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

// P0.5 spike: resident relay on Workerman.

use Glpi\Tests\CollabSpike\Relay\Core;

require getenv('COLLAB_VENDOR') . '/autoload.php';
require dirname(__DIR__) . '/Token.php';
require __DIR__ . '/Core.php';

$port = (int) ($argv[1] ?? 9701);
$core = Core::fromEnvironment();
const SSE_HEADERS = ['Content-Type' => 'text/event-stream', 'Cache-Control' => 'no-store', 'X-Accel-Buffering' => 'no'];

use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request;
use Workerman\Protocols\Http\Response;
use Workerman\Timer;
use Workerman\Worker;

// Workerman reads its command from the command line.
$argv = [$argv[0], 'start'];
Worker::$pidFile = sys_get_temp_dir() . "/collab-relay-workerman-$port.pid";
Worker::$logFile = '/dev/null';
Worker::$statusFile = sys_get_temp_dir() . "/collab-relay-workerman-$port.status";

$worker = new Worker("http://0.0.0.0:$port");
$worker->count = 1;
$worker->onWorkerStart = static function () use ($core): void {
    Timer::add(Core::interval(), static fn() => $core->tick());
    echo "READY\n";
};
$worker->onMessage = static function (TcpConnection $connection, Request $request) use ($core): void {
    $path = $request->path();
    if ($path === '/health' || $path === '/stats') {
        $connection->close(new Response(200, ['Content-Type' => 'application/json', 'Connection' => 'close'], $path === '/health' ? $core->health() : $core->stats()));
        return;
    }
    if ($path !== '/stream') {
        $connection->close(new Response(404));
        return;
    }
    $connection->maxSendBufferSize = 64 * 1024 * 1024;
    $answer = $core->open(
        $request->header('x-glpi-collab-token'),
        $request->get(),
        static function (string $event) use ($connection): bool {
            $connection->send($event, true);
            return $connection->getSendBufferQueueSize() < 1024 * 1024;
        },
        static fn() => $connection->close(),
        static fn(): bool => $connection->getSendBufferQueueSize() >= 1024 * 1024,
    );
    if ($answer['status'] !== 200) {
        $connection->close(new Response($answer['status'], ['Content-Type' => 'application/json'], $answer['body']));
        return;
    }
    $connection->onClose = static fn() => $core->closed($answer['id']);
    $head = "HTTP/1.1 200 OK\r\nConnection: close\r\n";
    foreach (SSE_HEADERS as $name => $value) {
        $head .= "$name: $value\r\n";
    }
    $connection->send($head . "\r\n", true);
};
Worker::runAll();
