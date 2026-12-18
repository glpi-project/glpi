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

/**
 * @var DBmysql $DB
 * @var Migration $migration
 */

// Replace PDF fonts that are no longer shipped by their closest shipped equivalent
$replaced_pdf_fonts = [
    'dejavusanscondensed'   => 'dejavusans',
    'dejavusansextralight'  => 'dejavusans',
    'dejavuserifcondensed'  => 'dejavuserif',
    'freemono'              => 'dejavusansmono',
    'freesans'              => 'dejavusans',
    'freeserif'             => 'dejavuserif',
];
foreach ($replaced_pdf_fonts as $old_font => $new_font) {
    $migration->addPostQuery(
        $DB->buildUpdate(
            'glpi_configs',
            ['value' => $new_font],
            [
                'context' => 'core',
                'name'    => 'pdffont',
                'value'   => $old_font,
            ]
        )
    );
    $migration->addPostQuery(
        $DB->buildUpdate(
            'glpi_users',
            ['pdffont' => $new_font],
            ['pdffont' => $old_font]
        )
    );
}
