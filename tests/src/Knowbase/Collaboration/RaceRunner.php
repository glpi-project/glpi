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

namespace Glpi\Tests\Knowbase\Collaboration;

use RuntimeException;

use function Safe\json_decode;
use function Safe\json_encode;

/**
 * Runs several actors at the same moment, each in its own PHP process and database connection.
 *
 * This is what makes a race real: a test that uses one connection, or the transaction of
 * `DbTestCase`, cannot show a lock or an ordering problem. A test using this runner therefore
 * extends `GLPITestCase`, commits what it creates and deletes it in `tearDown`.
 */
final class RaceRunner
{
    private const WORKER = __DIR__ . '/bin/race_worker.php';

    /** Longest time a process may take to boot before the race is abandoned. */
    private const BOOT_TIMEOUT = 30;

    /**
     * @param list<array{class-string<RaceActor>, array<string, mixed>}> $actors
     * @return list<array<string, mixed>> One report per actor, in the order given.
     */
    public function run(array $actors): array
    {
        $processes = [];
        foreach ($actors as [$class, $arguments]) {
            // Errors go to a file: a pipe nobody reads would block the process once full.
            $errors = tmpfile();
            $pipes = [];
            $process = proc_open(
                [PHP_BINARY, self::WORKER, $class, json_encode($arguments, JSON_FORCE_OBJECT)],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => $errors],
                $pipes
            );
            if ($process === false) {
                throw new RuntimeException("Unable to start a process for $class.");
            }
            $processes[] = [$class, $process, $pipes, $errors];
        }

        // Every process says when it has booted, then all are released together: no actor can
        // start before the others are ready, however slow the machine is.
        $ready = [];
        foreach ($processes as [, , $pipes]) {
            $ready[] = $this->waitUntilReady($pipes[1]);
        }
        if (!in_array(false, $ready, true)) {
            foreach ($processes as [, , $pipes]) {
                fwrite($pipes[0], RaceActor::GO . "\n");
            }
        }

        $reports = [];
        $failure = null;
        foreach ($processes as [$class, $process, $pipes, $errors]) {
            fclose($pipes[0]);
            $output = (string) stream_get_contents($pipes[1]);
            $exit_code = proc_close($process);
            rewind($errors);
            $error_output = (string) stream_get_contents($errors);

            $lines = explode("\n", trim($output));
            $report = $exit_code === 0 ? json_decode((string) end($lines), true) : null;
            if (!is_array($report)) {
                $failure ??= "$class failed (exit code $exit_code): $output $error_output";
                continue;
            }
            $reports[] = $report;
        }
        if ($failure !== null) {
            throw new RuntimeException($failure);
        }

        return $reports;
    }

    /** @param resource $output */
    private function waitUntilReady($output): bool
    {
        $deadline = microtime(true) + self::BOOT_TIMEOUT;
        $received = '';
        stream_set_blocking($output, false);
        while (!str_contains($received, RaceActor::READY) && !feof($output) && microtime(true) < $deadline) {
            $read = [$output];
            $write = $except = null;
            if (stream_select($read, $write, $except, 1) > 0) {
                $received .= (string) fread($output, 8192);
            }
        }
        stream_set_blocking($output, true);

        return str_contains($received, RaceActor::READY);
    }
}
