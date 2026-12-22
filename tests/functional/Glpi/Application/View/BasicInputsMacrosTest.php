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

namespace tests\units\Glpi\Application\View;

use Glpi\Application\View\TemplateRenderer;
use Glpi\Tests\GLPITestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class BasicInputsMacrosTest extends GLPITestCase
{
    public static function timeStepProvider(): iterable
    {
        yield 'configured step' => [30, 'minuteIncrement: 30,'];
        yield 'another configured step' => [15, 'minuteIncrement: 15,'];
        yield 'no configured step' => [null, 'minuteIncrement: 5,'];
    }

    #[DataProvider('timeStepProvider')]
    public function testDatetimeFieldUsesConfiguredTimeStep(?int $time_step, string $expected): void
    {
        global $CFG_GLPI;

        if ($time_step === null) {
            unset($CFG_GLPI['time_step']);
        } else {
            $CFG_GLPI['time_step'] = $time_step;
        }

        $html = TemplateRenderer::getInstance()->renderFromStringTemplate(
            "{% import 'components/form/fields_macros.html.twig' as fields %}{{ fields.datetimeField('plan[begin]', '2026-12-18 10:00:00', 'Start date') }}"
        );

        self::assertStringContainsString($expected, $html);
    }

    public function testDatetimeFieldTimeStepOptionOverridesConfig(): void
    {
        global $CFG_GLPI;

        $CFG_GLPI['time_step'] = 30;

        $html = TemplateRenderer::getInstance()->renderFromStringTemplate(
            "{% import 'components/form/fields_macros.html.twig' as fields %}{{ fields.datetimeField('max_closedate', '2026-12-18 10:00:00', 'Closed after', {timestep: 1}) }}"
        );

        self::assertStringContainsString('minuteIncrement: 1,', $html);
    }
}
