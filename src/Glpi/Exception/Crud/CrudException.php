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

namespace Glpi\Exception\Crud;

use RuntimeException;
use Throwable;

/**
 * Base exception for failures occurring in the CRUD flow of a `CommonDBTM` instance.
 *
 * The exception message is intended for logs and developers; it must not be displayed to the
 * end user. Use `getUserMessage()` to get a message that can safely be displayed.
 *
 * It extends `RuntimeException` so that the callers that already catch the database errors raised
 * by the CRUD methods keep catching them now that they are wrapped into a `CrudException`.
 */
class CrudException extends RuntimeException
{
    private string $user_message;

    public function __construct(
        string $message = '',
        string $user_message = '',
        int $code = 0,
        ?Throwable $previous = null
    ) {
        if ($user_message === '') {
            $user_message = __('An error occurred while processing your request.');
        }
        if ($message === '') {
            $message = $user_message;
        }
        $this->user_message = $user_message;

        parent::__construct($message, $code, $previous);
    }

    /**
     * Get the message to display to the end user when an operation is refused because the
     * database is a read-only replica.
     */
    public static function getReadOnlyDatabaseUserMessage(): string
    {
        return __('The database is in read-only mode, the changes cannot be saved.');
    }

    /**
     * Get a message that can be displayed to the end user.
     */
    public function getUserMessage(): string
    {
        return $this->user_message;
    }
}
