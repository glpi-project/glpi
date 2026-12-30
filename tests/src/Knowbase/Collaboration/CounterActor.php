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

use Glpi\DBAL\QueryExpression;
use Glpi\Exception\Database\StatementException;
use KnowbaseItem;

/**
 * Adds one to the view counter of an article, a given number of times, by reading the value and
 * writing it back. With `lock`, the row is locked by the first statement of each transaction;
 * without it, concurrent actors overwrite each other or are refused.
 */
final class CounterActor implements RaceActor
{
    public function run(array $arguments): array
    {
        global $DB;

        $table = KnowbaseItem::getTable();
        $where = ['id' => (int) $arguments['article_id']];

        $conflicts = 0;
        for ($i = 0; $i < (int) $arguments['iterations']; $i++) {
            $DB->beginTransaction();
            try {
                if ($arguments['lock']) {
                    $DB->update($table, ['view' => new QueryExpression($DB::quoteName('view'))], $where);
                }
                $current = (int) $DB->request(['SELECT' => 'view', 'FROM' => $table, 'WHERE' => $where])->current()['view'];
                usleep(200);
                $DB->update($table, ['view' => $current + 1], $where);
                $DB->commit();
            } catch (StatementException) {
                // Depending on the database engine, an unlocked concurrent write is either
                // silently overwritten or refused.
                $DB->rollBack();
                $conflicts++;
            }
        }

        return ['process_id' => getmypid(), 'conflicts' => $conflicts];
    }
}
