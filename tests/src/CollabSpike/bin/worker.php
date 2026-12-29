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

// P0.3 spike: one process = one browser tab (or one background actor) with its own database connection.
// Usage: worker.php <role> <article id> <user id> <tab> <start time> <iterations> <seed> [json options]
// Prints one JSON line describing what happened.

use Glpi\Application\Environment;
use Glpi\Kernel\Kernel;
use Glpi\Tests\CollabSpike\Client;
use Glpi\Tests\CollabSpike\Relay;

require_once dirname(__DIR__, 4) . '/vendor/autoload.php';

[, $role, $article_id, $user, $tab, $start, $iterations, $seed] = $argv;
$options = json_decode($argv[8] ?? '{}', true);

$kernel = new Kernel(Environment::TESTING->value);
$kernel->boot();
$_SESSION['glpiID'] = (int) $user;
mt_srand((int) $seed);

$relay = new Relay();
foreach (['size_limit', 'headroom', 'grace_period'] as $setting) {
    if (isset($options[$setting])) {
        $relay->$setting = $options[$setting];
    }
}
$report = ['role' => $role, 'tab' => $tab, 'accepted' => [], 'saves' => [], 'codes' => [], 'errors' => [], 'events' => []];
$count = static function (array $answer) use (&$report): void {
    if (!$answer['ok']) {
        $report['codes'][$answer['code']] = ($report['codes'][$answer['code']] ?? 0) + 1;
    }
};
$wait = static function () use ($start): void {
    while (microtime(true) < (float) $start) {
        usleep(1000);
    }
};

try {
    if ($role === 'purger') {
        $wait();
        for ($i = 0; $i < (int) $iterations; $i++) {
            if ($relay->purge((int) $article_id)) {
                $report['events'][] = ['purged_at' => microtime(true)];
            }
            usleep(mt_rand(0, 3000));
        }
    } elseif ($role === 'restorer') {
        $wait();
        usleep((int) ($options['delay'] * 1_000_000));
        $relay->restore((int) $article_id, (int) $options['revision'], (int) $user);
        $report['events'][] = ['restored_at' => microtime(true)];
    } else {
        $client = new Client($relay, (int) $article_id, (int) $user, $tab);
        $client->join();
        $wait();
        for ($i = 0; $i < (int) $iterations && $client->state !== 'reset_required'; $i++) {
            $dice = mt_rand(1, 100);
            if ($role === 'initiator' && $client->state === 'read_only') {
                // The room is full: ask for a restart, wait for the grace period, save everything.
                $restart = $relay->restart($client->token);
                $count($restart);
                if (!$restart['ok']) {
                    break;
                }
                usleep((int) max(0, ($restart['grace_end'] - microtime(true)) * 1_000_000) + 5000);
                $client->pull();
                $answer = $client->save(['restart' => true]);
                $count($answer);
                if ($answer['ok']) {
                    $report['saves'][] = ['content_version' => $answer['content_version'], 'restart' => true, 'at' => microtime(true)];
                }
                break;
            }
            if ($client->state === 'read_only' || $client->state === 'restarting') {
                // Read-only: only pending edits may still go, during the grace period.
                $client->pull();
                if ($client->unsent() !== []) {
                    $count($client->push());
                }
                usleep(2000);
                continue;
            }
            if ($dice <= ($options['save_share'] ?? 15)) {
                $answer = $client->save();
                $count($answer);
                if ($answer['ok']) {
                    $report['saves'][] = ['content_version' => $answer['content_version'], 'replayed' => $answer['replayed'], 'at' => microtime(true)];
                }
            } elseif ($dice <= 40) {
                $count($client->pull());
            } else {
                $client->edit();
                if (mt_rand(1, 4) > 1) {
                    $count($client->push());
                }
            }
            if (isset($options['leave_after']) && $i === (int) $options['leave_after']) {
                $relay->leave($client->token);
                $report['events'][] = ['left_at' => microtime(true)];
                break;
            }
            usleep(mt_rand(0, 2000));
        }
        // Edits typed during the last grace period are still sent if the room accepts them.
        if (!in_array($client->state, ['reset_required'], true) && $client->unsent() !== [] && $role !== 'initiator') {
            $count($client->push());
        }
        foreach ($client->own as $id => $sequence) {
            if ($sequence !== null) {
                $report['accepted'][$id] = $sequence;
            }
        }
        $report['state'] = $client->state;
        $report['generation'] = $client->token['generation'];
        $report['own'] = array_keys($client->own);
        $report['claims_saved'] = array_keys($client->saved);
    }
} catch (Throwable $e) {
    $frames = array_filter($e->getTrace(), static fn(array $frame): bool => str_contains($frame['file'] ?? '', 'CollabSpike'));
    $report['errors'][] = $e::class . ': ' . $e->getMessage() . ' @ ' . implode(' < ', array_map(
        static fn(array $frame): string => basename($frame['file']) . ':' . $frame['line'],
        $frames
    ));
}

echo json_encode($report), "\n";
