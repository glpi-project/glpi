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

// P0.5 spike: resident relay on ReactPHP (react/http).

use Glpi\Tests\CollabSpike\Relay\Core;

require getenv('COLLAB_VENDOR') . '/autoload.php';
require dirname(__DIR__) . '/Token.php';
require __DIR__ . '/Core.php';

$port = (int) ($argv[1] ?? 9701);
$core = Core::fromEnvironment();
const SSE_HEADERS = ['Content-Type' => 'text/event-stream', 'Cache-Control' => 'no-store', 'X-Accel-Buffering' => 'no'];

use Psr\Http\Message\ServerRequestInterface;
use React\EventLoop\Loop;
use React\Http\HttpServer;
use React\Http\Message\Response;
use React\Socket\SocketServer;
use React\Stream\ThroughStream;

$http = new HttpServer(function (ServerRequestInterface $request) use ($core) {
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
    $stream = new ThroughStream();
    $full = false;
    $stream->on('drain', static function () use (&$full): void {
        $full = false;
    });
    $answer = $core->open(
        $request->getHeaderLine('X-Glpi-Collab-Token'),
        $request->getQueryParams(),
        static function (string $event) use ($stream, &$full): bool {
            $full = !$stream->write($event) || $full;
            return !$full;
        },
        static fn() => $stream->end(),
        static function () use (&$full): bool {
            return $full;
        },
    );
    if ($answer['status'] !== 200) {
        return new Response($answer['status'], ['Content-Type' => 'application/json'], $answer['body']);
    }
    $stream->on('close', static fn() => $core->closed($answer['id']));
    return new Response(200, SSE_HEADERS, $stream);
});
$http->on('error', static fn(Throwable $e) => fwrite(STDERR, $e->getMessage() . "\n"));
$http->listen(new SocketServer("0.0.0.0:$port"));
Loop::addPeriodicTimer(Core::interval(), static fn() => $core->tick());
Loop::addSignal(SIGTERM, static fn() => Loop::stop());
echo "READY\n";
Loop::run();
