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

// P0.5 spike: resident relay on AMPHP (amphp/http-server).

use Glpi\Tests\CollabSpike\Relay\Core;

require getenv('COLLAB_VENDOR') . '/autoload.php';
require dirname(__DIR__) . '/Token.php';
require __DIR__ . '/Core.php';

$port = (int) ($argv[1] ?? 9701);
$core = Core::fromEnvironment();
const SSE_HEADERS = ['Content-Type' => 'text/event-stream', 'Cache-Control' => 'no-store', 'X-Accel-Buffering' => 'no'];

use Amp\ByteStream\ReadableIterableStream;
use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\SocketHttpServer;
use Amp\Pipeline\Queue;
use Psr\Log\NullLogger;
use Revolt\EventLoop;

use function Amp\trapSignal;

$server = SocketHttpServer::createForDirectAccess(new NullLogger(), false, 4000, 4000, 4000);
$server->expose("0.0.0.0:$port");
$server->start(new ClosureRequestHandler(function (Request $request) use ($core): Response {
    $path = $request->getUri()->getPath();
    if ($path === '/health') {
        return new Response(200, ['Content-Type' => 'application/json'], $core->health());
    }
    if ($path === '/stats') {
        return new Response(200, ['Content-Type' => 'application/json'], $core->stats());
    }
    if ($path !== '/stream') {
        return new Response(404);
    }
    parse_str($request->getUri()->getQuery(), $query);
    $queue = new Queue();
    $pending = 0;
    $answer = $core->open(
        $request->getHeader('X-Glpi-Collab-Token'),
        $query,
        static function (string $event) use ($queue, &$pending): bool {
            if ($queue->isComplete()) {
                return false;
            }
            $pending++;
            $queue->pushAsync($event)->map(static function () use (&$pending): void {
                $pending--;
            })->ignore();
            // Events the connection has not taken yet.
            return $pending < 2000;
        },
        static function () use ($queue): void {
            if (!$queue->isComplete()) {
                $queue->complete();
            }
        },
        static function () use (&$pending): bool {
            return $pending >= 2000;
        },
    );
    if ($answer['status'] !== 200) {
        return new Response($answer['status'], ['Content-Type' => 'application/json'], $answer['body']);
    }
    $request->getClient()->onClose(static fn() => $core->closed($answer['id']));
    return new Response(200, SSE_HEADERS, new ReadableIterableStream($queue->iterate()));
}), new DefaultErrorHandler());
EventLoop::repeat(Core::interval(), static fn() => $core->tick());
echo "READY\n";
trapSignal([SIGTERM, SIGINT]);
$server->stop();
