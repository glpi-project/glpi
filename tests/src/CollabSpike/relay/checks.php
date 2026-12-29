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

// P0.5 spike: behaviour checks of one relay library.
// Usage: checks.php <react|amp|workerman>
// Prints one line per check: OK or FAIL, with the figures observed.

use Glpi\Application\Environment;
use Glpi\Kernel\Kernel;
use Glpi\Tests\CollabSpike\Relay;
use Glpi\Tests\CollabSpike\Relay\Harness;
use Glpi\Tests\CollabSpike\Token;

require_once dirname(__DIR__, 4) . '/vendor/autoload.php';
require_once __DIR__ . '/Core.php';
require_once __DIR__ . '/Harness.php';

$library = $argv[1];
$kernel = new Kernel(Environment::TESTING->value);
$kernel->boot();
Relay::createSchema();

$harness = new Harness($library);
$check = static function (string $name, bool $ok, array $figures = []) use ($library): void {
    echo ($ok ? 'OK   ' : 'FAIL ') . "$library: $name " . json_encode($figures) . "\n";
};
$status = static fn(Harness $harness, int $id): string => strtok((string) $harness->clients[$id]['head'], "\r\n");
$push = static function (Harness $harness, array $token, int $count, int $bytes = 28): void {
    $filler = str_repeat('x', max(0, $bytes - 8));
    for ($i = 0; $i < $count; $i++) {
        $harness->relay->push($token, pack('E', microtime(true)) . $filler);
    }
};
$total = static fn(Harness $harness, array $ids): int => array_sum(array_map(static fn(int $id): int => $harness->clients[$id]['received'], $ids));

try {
    $harness->start();

    // 1. Nobody connected: no query.
    sleep(2);
    $stats = $harness->stats();
    $check('no query while nobody is connected', $stats['queries'] === 0 && $stats['ticks'] > 20, ['ticks' => $stats['ticks'], 'queries' => $stats['queries']]);
    $check('health gives the protocol version only', $harness->get('/health') === '{"protocol":1}');

    // 2. Tokens.
    $tokens = $harness->room(981000, 3);
    $other = $harness->room(981001, 1, 500);
    $refused = [
        'no token' => $harness->connect($tokens[0], -1, ''),
        'altered token' => $harness->connect($tokens[0], -1, $harness->signedToken($tokens[0]) . 'A'),
        'token of another room' => $harness->connect($tokens[0], -1, $harness->signedToken($other[0])),
        'token of another tab' => $harness->connect($tokens[0], -1, $harness->signedToken($tokens[1])),
        'expired token' => $harness->connect($tokens[0], -1, $harness->signedToken($tokens[0], microtime(true) - 200)),
        'other protocol version' => $harness->connect($tokens[0], -1, $harness->signedToken($tokens[0], null, ['v' => 2])),
        'signed with another key' => $harness->connect($tokens[0], -1, (new Token(Token::deriveKey(random_bytes(32))))->issue(['v' => 1, 'uid' => 1, 'pid' => 1, 'art' => 981000, 'lang' => '', 'room' => $tokens[0]['room'], 'gen' => 1, 'tab' => 't0'], microtime(true))),
    ];
    $harness->read(microtime(true) + 1);
    $codes = [];
    foreach ($refused as $name => $id) {
        $codes[$name] = substr($status($harness, $id), 9, 3) . ' ' . $harness->clients[$id]['buffer'];
        $harness->disconnect($id);
    }
    $check('seven wrong tokens are refused and receive nothing', array_filter($codes, static fn(string $code): bool => !str_starts_with($code, '401')) === [] && $total($harness, array_values($refused)) === 0, $codes);

    // 3. Connection limit per user and room.
    $same_user = [];
    for ($i = 0; $i < 6; $i++) {
        $same_user[] = $harness->connect($tokens[0], -1);
    }
    $harness->read(microtime(true) + 1);
    $statuses = array_map(static fn(int $id): string => substr($status($harness, $id), 9, 3), $same_user);
    $check('the sixth stream of one user in one room is refused', $statuses === ['200', '200', '200', '200', '200', '429'], $statuses);
    array_map($harness->disconnect(...), $same_user);
    $harness->read(microtime(true) + 0.3);

    // 4. Token expiry, then reconnection from the last sequence received.
    $short = $harness->connect($tokens[1], -1, $harness->signedToken($tokens[1], microtime(true) - Token::LIFETIME - Token::LEEWAY + 4));
    $push($harness, $tokens[0], 20);
    $harness->read(microtime(true) + 6, static fn() => !$harness->clients[$short]['open']);
    $at_expiry = $harness->clients[$short];
    $push($harness, $tokens[0], 20);
    $again = $harness->connect($tokens[1], $at_expiry['after']);
    $harness->read(microtime(true) + 1);
    $check(
        'an expired token closes the stream; the client resumes from its last sequence',
        $at_expiry['events'] === ['token_expired'] && !$at_expiry['open'] && $at_expiry['received'] === 21
            && $harness->clients[$again]['received'] === 20 && $harness->clients[$again]['gaps'] === 0 && $harness->clients[$again]['duplicates'] === 0,
        ['before' => $at_expiry['received'], 'events' => $at_expiry['events'], 'after_reconnect' => $harness->clients[$again]['received']]
    );
    $harness->disconnect($again);

    // 5. The relay is killed while editors push; the clients reconnect.
    $a = $harness->connect($tokens[0], -1);
    $b = $harness->connect($tokens[2], -1);
    $harness->read(microtime(true) + 0.5);
    $push($harness, $tokens[0], 50);
    $harness->read(microtime(true) + 0.03);
    $harness->stop(SIGKILL);
    $harness->read(microtime(true) + 0.5);
    $seen = [$harness->clients[$a]['after'], $harness->clients[$b]['after']];
    $closed = !$harness->clients[$a]['open'] && !$harness->clients[$b]['open'];
    // Pushing does not need the relay.
    $push($harness, $tokens[0], 50);
    $harness->start();
    $a2 = $harness->connect($tokens[0], $seen[0]);
    $b2 = $harness->connect($tokens[2], $seen[1]);
    $harness->read(microtime(true) + 1.5);
    $last = (int) $harness->relay->pull($tokens[0], -1)['last_sequence'];
    $check(
        'relay killed during pushes: nothing lost, nothing twice after reconnection',
        $closed && $harness->clients[$a2]['after'] === $last && $harness->clients[$b2]['after'] === $last
            && $harness->clients[$a2]['gaps'] + $harness->clients[$b2]['gaps'] + $harness->clients[$a2]['duplicates'] + $harness->clients[$b2]['duplicates'] === 0
            && $harness->clients[$a]['received'] + $harness->clients[$a2]['received'] === $last + 1,
        ['received_before_kill' => $seen, 'last_sequence' => $last, 'received_after' => [$harness->clients[$a2]['received'], $harness->clients[$b2]['received']]]
    );

    // 6. The room is reset (purge, restore or restart): the stream says so and closes.
    $harness->relay->reset(981000);
    $harness->read(microtime(true) + 1, static fn() => !$harness->clients[$a2]['open'] && !$harness->clients[$b2]['open']);
    $check('a new generation ends the streams of the old one', $harness->clients[$a2]['events'] === ['generation_changed'] && !$harness->clients[$a2]['open'] && !$harness->clients[$b2]['open'], $harness->clients[$a2]['events']);

    // 7. A client that stops reading is disconnected; the others are not affected.
    $tokens = $harness->room(981002, 2, 600);
    $reader = $harness->connect($tokens[0], -1);
    $slow = $harness->connect($tokens[1], -1);
    $harness->read(microtime(true) + 0.5);
    $before = $harness->usage()['rss_mb'];
    $peak = $before;
    for ($round = 0; $round < 12; $round++) {
        // 12 x 250 pushes of 16 KB: 48 MB that the slow client never reads.
        $push($harness, $tokens[0], 250, 16 * 1024);
        $harness->read(microtime(true) + 0.5, null, [$slow]);
        $peak = max($peak, $harness->usage()['rss_mb']);
    }
    $harness->read(microtime(true) + 3, null, [$slow]);
    $stats = $harness->stats();
    $check(
        'a client that stops reading is disconnected, the other one receives everything',
        $stats['dropped_slow'] === 1 && $harness->clients[$reader]['received'] === 3001 && $harness->clients[$reader]['gaps'] === 0,
        ['dropped' => $stats['dropped_slow'], 'reader_received' => $harness->clients[$reader]['received'], 'rss_mb_before' => $before, 'rss_mb_peak' => $peak, 'rss_mb_after' => $harness->usage()['rss_mb']]
    );
    $harness->disconnect($reader);
    $harness->disconnect($slow);

    // 8. Five newcomers join a room that holds a four-hour session (78,000 updates of 20 bytes).
    global $DB;
    $tokens = $harness->room(981003, 5, 700);
    $db = $DB->getConnection();
    for ($from = 1; $from <= 78000; $from += 2000) {
        $values = [];
        for ($sequence = $from; $sequence < $from + 2000; $sequence++) {
            $values[] = "({$tokens[0]['room']}, 1, $sequence, 'update', '700:t0', 'xxxxxxxxxxxxxxxxxxxx')";
        }
        $db->executeStatement('INSERT INTO ' . Relay::ENVELOPES . ' (rooms_id, generation, sequence, kind, owner, payload) VALUES ' . implode(',', $values));
    }
    $db->executeStatement('UPDATE ' . Relay::ROOMS . ' SET last_sequence = 78000 WHERE id = ?', [$tokens[0]['room']]);
    $usage = $harness->usage();
    $start = microtime(true);
    $newcomers = array_map(static fn(array $token): int => $harness->connect($token, -1), $tokens);
    $harness->read($start + 60, static fn() => $total($harness, $newcomers) >= 5 * 78001);
    $elapsed = microtime(true) - $start;
    $after = $harness->usage();
    $check(
        'five newcomers receive a four-hour history',
        $total($harness, $newcomers) === 5 * 78001 && array_sum(array_map(static fn(int $id): int => $harness->clients[$id]['gaps'], $newcomers)) === 0,
        ['seconds' => round($elapsed, 2), 'relay_cpu_seconds' => round($after['cpu_seconds'] - $usage['cpu_seconds'], 2), 'rss_mb' => $after['rss_mb'], 'tick_ms_max' => $harness->stats()['tick_ms_max']]
    );
} catch (Throwable $e) {
    echo "FAIL $library: exception " . $e::class . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
} finally {
    $harness->stop();
    Relay::dropSchema();
}
