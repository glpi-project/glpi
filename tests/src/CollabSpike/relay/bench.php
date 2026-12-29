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

// P0.5 spike: load measurement of one relay library.
// Usage: bench.php <react|amp|workerman> <editors> <rooms> <seconds> <pushes per second per editor> [discovery interval] [payload bytes]
// With COLLAB_PROXY_PORT set, the stream clients connect to that port under /collab-relay (reverse proxy).
// Prints one JSON line.

use Glpi\Application\Environment;
use Glpi\Kernel\Kernel;
use Glpi\Tests\CollabSpike\Relay;
use Glpi\Tests\CollabSpike\Relay\Harness;

require_once dirname(__DIR__, 4) . '/vendor/autoload.php';
require_once __DIR__ . '/Core.php';
require_once __DIR__ . '/Harness.php';

[, $library, $editors, $rooms, $seconds, $rate] = $argv;
$interval = (float) ($argv[6] ?? 0.05);
$bytes = (int) ($argv[7] ?? 28);

$kernel = new Kernel(Environment::TESTING->value);
$kernel->boot();
Relay::createSchema();

$harness = new Harness($library);
if (getenv('COLLAB_PROXY_PORT')) {
    // The stream clients go through a reverse proxy; the relay stays on its own port.
    $harness->client_port = (int) getenv('COLLAB_PROXY_PORT');
    $harness->client_prefix = '/collab-relay';
}
$harness->start($interval);
try {
    $tokens = [];
    for ($room = 0; $room < (int) $rooms; $room++) {
        array_push($tokens, ...$harness->room(980000 + $room, (int) ((int) $editors / (int) $rooms), 100 + $room * 100));
    }
    foreach ($tokens as $token) {
        $harness->connect($token, -1);
    }
    // Everybody receives the seed.
    $harness->read(microtime(true) + 2, static fn() => array_sum(array_column($harness->clients, 'received')) >= count($tokens));

    // Connected, nobody types.
    $idle_stats = $harness->stats();
    $idle_usage = $harness->usage();
    $harness->read(microtime(true) + 5);
    $idle_queries = ($harness->stats()['queries'] - $idle_stats['queries']) / 5;
    $idle_cpu = ($harness->usage()['cpu_seconds'] - $idle_usage['cpu_seconds']) / 5;

    $start = microtime(true) + 1.5;
    $pushers = [];
    foreach (array_chunk($tokens, 5) as $chunk) {
        $pipes = [];
        $pushers[] = [
            proc_open([PHP_BINARY, '-d', 'xdebug.mode=off', __DIR__ . '/pusher.php', (string) $start, $seconds, $rate, (string) $bytes, json_encode($chunk)], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['XDEBUG_MODE' => 'off', 'PATH' => getenv('PATH')]),
            $pipes,
        ];
    }
    $harness->read($start);
    $before_stats = $harness->stats();
    $before_usage = $harness->usage();
    $harness->latencies = [];
    $harness->read($start + (float) $seconds + 1);
    $after_usage = $harness->usage();
    $after_stats = $harness->stats();

    $pushed = 0;
    $push_ms = [];
    $late = 0;
    foreach ($pushers as [$process, $pipes]) {
        $report = json_decode((string) stream_get_contents($pipes[1]), true);
        proc_close($process);
        $pushed += $report['pushed'] ?? 0;
        $late += $report['late'] ?? 0;
        $push_ms[] = $report['push_ms'] ?? 0;
    }
    $per_room = (int) $editors / (int) $rooms;
    $expected = $pushed * $per_room;
    echo json_encode([
        'library' => $library,
        'editors' => (int) $editors,
        'rooms' => (int) $rooms,
        'interval_ms' => $interval * 1000,
        'pushes' => $pushed,
        'pushes_per_second' => round($pushed / (float) $seconds, 1),
        'push_ms' => round(array_sum($push_ms) / count($push_ms), 2),
        'late_pushes' => $late,
        'deliveries_expected' => $expected,
        'deliveries_measured' => $harness->latency()['count'],
        'gaps' => array_sum(array_column($harness->clients, 'gaps')),
        'duplicates' => array_sum(array_column($harness->clients, 'duplicates')),
        'latency_ms' => $harness->latency(),
        'relay_cpu_percent' => round(($after_usage['cpu_seconds'] - $before_usage['cpu_seconds']) / ((float) $seconds + 1) * 100, 1),
        'relay_rss_mb' => $after_usage['rss_mb'],
        'queries_per_second' => round(($after_stats['queries'] - $before_stats['queries']) / ((float) $seconds + 1), 1),
        'idle_queries_per_second' => round($idle_queries, 1),
        'idle_cpu_percent' => round($idle_cpu * 100, 1),
        'tick_ms_max' => $after_stats['tick_ms_max'],
        'still_connected' => count(array_filter(array_column($harness->clients, 'open'))),
    ]), "\n";
} finally {
    $harness->stop();
    Relay::dropSchema();
}
