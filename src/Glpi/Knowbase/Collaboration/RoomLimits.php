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

namespace Glpi\Knowbase\Collaboration;

/**
 * Limits of a room. The default values are the starting values measured by the capacity test.
 */
final readonly class RoomLimits
{
    public function __construct(
        /** Stored bytes at which a room accepts no ordinary update. */
        public int $max_stored_bytes = 4 * 1024 * 1024,
        /** Number of envelopes at which a room accepts no ordinary update. */
        public int $max_envelopes = 200_000,
        /** Largest update that one push may hold. */
        public int $max_update_bytes = 256 * 1024,
        /** Bytes kept above the limit, so that a save and a restart can always complete. */
        public int $headroom_bytes = 512 * 1024,
        /** Seconds given to the editors to push their last edits before a restarting save. */
        public int $restart_grace_period = 5,
        /** Seconds after its seed at which a room accepts no ordinary update. */
        public int $max_age = 24 * 3600,
        /** Number of envelopes that one read returns. */
        public int $page_size = 5000,
        /** Largest cursor and selection state of a tab, as JSON. */
        public int $max_cursor_bytes = 2048,
        /** Seconds a presence lives without a new push or pull. */
        public int $presence_lifetime = 30,
    ) {}
}
