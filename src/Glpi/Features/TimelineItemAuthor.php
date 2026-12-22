<?php

/**
 * ---------------------------------------------------------------------
 *
 * GLPI - Gestionnaire Libre de Parc Informatique
 *
 * http://glpi-project.org
 *
 * @copyright 2015-2026 Teclib' and contributors.
 * @copyright 2003-2014 by the INDEPNET Development Team.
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

namespace Glpi\Features;

use Session;

/**
 * Ensures the author fields of a timeline item are computed from the logged-in user.
 */
trait TimelineItemAuthor
{
    /**
     * Whether the author fields given in the input must be kept as is.
     *
     * Only server-side code that legitimately sets another author (ticket merge, mail collector, ...)
     * should enable it. Unlike input keys, it cannot be set from a request.
     */
    public bool $keep_input_author = false;

    /**
     * Remove the author fields (`AUTHOR_FIELDS` constant of the using class) from the input
     * when a user is logged in and the caller is not trusted,
     * so that they are computed from the logged-in user instead of being taken from the input.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    protected function removeUntrustedAuthorFields(array $input): array
    {
        if (
            $this->keep_input_author
            // Internal code run with right checks disabled (user purge, form destinations, ...)
            || Session::isRightChecksDisabled()
            || Session::getLoginUserID() === false
        ) {
            return $input;
        }

        foreach (self::AUTHOR_FIELDS as $field) {
            unset($input[$field]);
        }

        return $input;
    }
}
