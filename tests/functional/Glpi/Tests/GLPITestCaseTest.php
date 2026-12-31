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

namespace tests\units\Glpi\Tests;

use Glpi\Tests\GLPITestCase;
use PHPUnit\Framework\AssertionFailedError;
use Session;

class GLPITestCaseTest extends GLPITestCase
{
    public function testHasSessionMessageThatContains(): void
    {
        Session::addMessageAfterRedirect('Something went wrong', false, ERROR);

        $this->hasSessionMessageThatContains('went wrong', ERROR);
        $this->hasNoSessionMessage(ERROR);
    }

    public function testHasSessionMessageThatContainsFailsOnMissingMessage(): void
    {
        Session::addMessageAfterRedirect('Something went wrong', false, ERROR);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Message not found in session messages');
        $this->hasSessionMessageThatContains('Another message', ERROR);
    }
}
