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

// P0.4 spike: one process asking for admission in a room, with its own database connection.
// Usage: joiner.php <article id> <user id> <tab> <start time> <cap>
// Prints one JSON line.

use Glpi\Application\Environment;
use Glpi\Kernel\Kernel;
use Glpi\Tests\CollabSpike\Admission;

require_once dirname(__DIR__, 4) . '/vendor/autoload.php';

[, $article_id, $user, $tab, $start, $cap] = $argv;

$kernel = new Kernel(Environment::TESTING->value);
$kernel->boot();

$admission = new Admission();
$admission->cap = (int) $cap;
while (microtime(true) < (float) $start) {
    usleep(200);
}
try {
    $answer = $admission->admit((int) $article_id, (int) $user, $tab, microtime(true));
    echo json_encode(['user' => (int) $user, 'tab' => $tab, 'ok' => $answer['ok'], 'error' => null]), "\n";
} catch (Throwable $e) {
    echo json_encode(['user' => (int) $user, 'tab' => $tab, 'ok' => false, 'error' => $e::class . ': ' . $e->getMessage()]), "\n";
}
