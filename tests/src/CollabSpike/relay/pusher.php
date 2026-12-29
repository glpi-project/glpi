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

// P0.5 spike: editors pushing through the normal PHP path (the P0.3 relay prototype).
// Usage: pusher.php <start time> <seconds> <pushes per second per editor> <payload bytes> <json list of tokens>
// Each payload starts with the time it was sent, so that the receivers can compute the latency.

use Glpi\Application\Environment;
use Glpi\Kernel\Kernel;
use Glpi\Tests\CollabSpike\Relay;

require_once dirname(__DIR__, 4) . '/vendor/autoload.php';

[, $start, $seconds, $rate, $bytes, $tokens] = $argv;
$tokens = json_decode($tokens, true);

$kernel = new Kernel(Environment::TESTING->value);
$kernel->boot();
$relay = new Relay();
$relay->size_limit = PHP_INT_MAX;

$period = 1 / (float) $rate;
$next = [];
foreach ($tokens as $index => $token) {
    // Editors do not type in step, nor in step with the relay.
    $next[$index] = (float) $start + $period * mt_rand(0, 1000) / 1000;
}
$end = (float) $start + (float) $seconds;
$pushed = 0;
$late = 0;
$time = 0.0;
$filler = str_repeat('x', max(0, (int) $bytes - 8));
while (true) {
    $index = array_search(min($next), $next, true);
    if ($next[$index] >= $end) {
        break;
    }
    $wait = $next[$index] - microtime(true);
    if ($wait > 0) {
        usleep((int) ($wait * 1_000_000));
    } elseif ($wait < -$period) {
        $late++;
    }
    $before = microtime(true);
    $answer = $relay->push($tokens[$index], pack('E', $before) . $filler);
    $time += microtime(true) - $before;
    if ($answer['ok']) {
        $pushed++;
    }
    $next[$index] += $period * mt_rand(700, 1300) / 1000;
}
echo json_encode(['pushed' => $pushed, 'late' => $late, 'push_ms' => $pushed ? round($time / $pushed * 1000, 2) : null]), "\n";
