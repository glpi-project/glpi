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

use Throwable;

/**
 * Thrown when a CRUD operation is refused for a business reason: an input that does not pass
 * the validation rules, a unicity constraint, or a plugin hook that cancelled the operation.
 *
 * Unlike the other CRUD exceptions, this one does not (yet) reach the callers: it is caught by
 * `CommonDBTM`, which keeps returning `false` for such refusals. Refused fields, when known,
 * are exposed through `getFieldErrors()` and kept available on the item itself through
 * `CommonDBTM::getValidationErrors()`.
 */
class ValidationException extends CrudException
{
    /** @var array<string,string> */
    private array $field_errors;

    /**
     * @param array<string,string> $field_errors Error messages indexed by field name.
     */
    public function __construct(
        string $message = '',
        string $user_message = '',
        array $field_errors = [],
        int $code = 0,
        ?Throwable $previous = null
    ) {
        $this->field_errors = $field_errors;

        parent::__construct($message, $user_message, $code, $previous);
    }

    /**
     * Get the error messages indexed by field name.
     *
     * @return array<string,string>
     */
    public function getFieldErrors(): array
    {
        return $this->field_errors;
    }
}
