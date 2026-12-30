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

/**
 * What one process of a race does. Each actor runs in its own PHP process, with its own
 * database connection, once every actor of the race is ready.
 */
interface RaceActor
{
    /** Line a process prints once it has booted. */
    public const READY = 'RACE_ACTOR_READY';

    /** Line the runner sends to release every process together. */
    public const GO = 'RACE_ACTOR_GO';

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed> What the actor did, for the test to check against the database.
     */
    public function run(array $arguments): array;
}
