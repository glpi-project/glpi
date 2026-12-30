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

namespace tests\units\Glpi\Api\HL\Middleware;

use Glpi\Http\Request;
use Glpi\Tests\HLAPITestCase;
use PHPUnit\Framework\Attributes\TestWith;

class ResultFormatterMiddlewareTest extends HLAPITestCase
{
    #[TestWith(['text/csv'])]
    #[TestWith(['application/xml'])]
    public function testPartialResultsKeepStatusAndHeaders(string $accept): void
    {
        $this->login();

        $request = new Request('GET', '/Assets/Computer', ['Accept' => $accept]);
        $request->setParameter('limit', 1);
        $this->api->call($request, function ($call) use ($accept) {
            $call->response
                ->status(fn($status) => $this->assertSame(206, $status))
                ->headers(function ($headers) use ($accept) {
                    $this->assertSame($accept, $headers['Content-Type']);
                    $this->assertMatchesRegularExpression('#^0-0/\d+$#', $headers['Content-Range'] ?? '');
                });
        });
    }
}
