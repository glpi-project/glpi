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

// One actor of a race: boots GLPI on the test database, says it is ready, waits to be released, runs.
// Usage: race_worker.php <actor class> <json arguments>
// Prints the actor's report as one JSON line.

use Glpi\Application\Environment;
use Glpi\Kernel\Kernel;
use Glpi\Tests\Knowbase\Collaboration\RaceActor;

require_once dirname(__DIR__, 5) . '/vendor/autoload.php';

[, $class, $arguments] = $argv;

if (!is_a($class, RaceActor::class, true)) {
    fwrite(STDERR, "$class is not a race actor.\n");
    exit(1);
}

$kernel = new Kernel(Environment::TESTING->value);
$kernel->boot();

$actor = new $class();
echo RaceActor::READY . "\n";
if (trim((string) fgets(STDIN)) !== RaceActor::GO) {
    fwrite(STDERR, "The race was abandoned before its start.\n");
    exit(1);
}

try {
    $report = $actor->run(json_decode($arguments, true, 512, JSON_THROW_ON_ERROR));
} catch (Throwable $e) {
    fwrite(STDERR, $e::class . ': ' . $e->getMessage() . "\n");
    exit(1);
}

echo "\n" . json_encode($report, JSON_THROW_ON_ERROR) . "\n";
