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

// Performance harness for the knowledge base live collaboration.
//
// Before collaboration exists, it measures an existing page (a ticket) as a baseline, to prove
// that fixtures, measurements and the description of the machine work. Later issues add their
// own scenarios to this entry point.
//
// Usage: performance.php --hardware=<name of the machine> [--requests=50] [--base-url=http://...]
// The instance at the base URL must run in the testing environment, on the test database.
// Prints one JSON report. It contains figures only: no content, token or cookie.

use Glpi\Application\Environment;
use Glpi\Kernel\Kernel;
use Glpi\Tests\Knowbase\Collaboration\PerformanceRun;

require_once dirname(__DIR__, 5) . '/vendor/autoload.php';

$options = getopt('', ['hardware:', 'requests::', 'base-url::']);
$hardware = trim((string) ($options['hardware'] ?? ''));
$requests = (int) ($options['requests'] ?? 50);
$base_url = rtrim((string) ($options['base-url'] ?? (getenv('GLPI_URI') ?: 'http://localhost')), '/');

if ($hardware === '' || $requests < 1) {
    fwrite(STDERR, "Usage: performance.php --hardware=<name of the machine> [--requests=50] [--base-url=http://...]\n");
    fwrite(STDERR, "The figures describe one machine: name it.\n");
    exit(2);
}

$kernel = new Kernel(Environment::TESTING->value);
$kernel->boot();

global $DB;

$ticket = new Ticket();
$ticket_id = (int) $ticket->add([
    'name'        => 'Performance baseline',
    'content'     => 'Performance baseline',
    'entities_id' => getItemByTypeName(Entity::class, '_test_root_entity', true),
]);
if ($ticket_id < 1) {
    fwrite(STDERR, "Unable to create the ticket to measure.\n");
    exit(1);
}

// Also runs when the script stops on a fatal error, which a `finally` block does not cover.
$removed = false;
$remove_ticket = static function () use ($ticket, $ticket_id, &$removed): void {
    if (!$removed) {
        $ticket->delete(['id' => $ticket_id], true);
        $removed = !$ticket->getFromDB($ticket_id);
    }
};
register_shutdown_function($remove_ticket);

$exit_code = 0;
try {
    $run = new PerformanceRun($base_url, $hardware);
    $run->logIn('_test_user', 'PhpUnit_4');

    $report = [
        'date'      => gmdate('c'),
        'hardware'  => $run->hardware(),
        'target'    => ['base_url' => $base_url],
        'scenarios' => [
            'ticket page (baseline, no collaboration)' => $run->measurePage('/front/ticket.form.php?id=' . $ticket_id, $requests),
        ],
    ];
} catch (Throwable $e) {
    fwrite(STDERR, $e::class . ': ' . $e->getMessage() . "\n");
    $exit_code = 1;
} finally {
    $remove_ticket();
}

if ($exit_code === 0) {
    $report['fixtures'] = ['created' => 1, 'removed' => (int) $removed];
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
}
if (!$removed) {
    fwrite(STDERR, "The ticket $ticket_id was not removed.\n");
    $exit_code = 1;
}

exit($exit_code);
