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

namespace Glpi\Knowbase;

use Glpi\DBAL\QueryExpression;
use Throwable;

/**
 * Keeps the `content_version` counter of an article or of a translation.
 *
 * The counter changes each time the saved answer changes, whatever the code path: every write of
 * the answer ends in `updateInDB()`. It is only compared for equality.
 */
trait ContentVersionTrait
{
    public function addToDB()
    {
        // A new item never takes a version from its fields, also when it is a clone. The answer may
        // then be rewritten when its images are handled, so the first version seen is not always 1.
        unset($this->fields['content_version']);

        return parent::addToDB();
    }

    public function updateInDB($updates, $oldvalues = [])
    {
        global $DB;

        // The counter is computed here only: a value received in the input is never written.
        $received = in_array('content_version', $updates, true);
        $updates = array_values(array_diff($updates, ['content_version']));
        unset($oldvalues['content_version']);

        if (!in_array('answer', $updates, true) || !array_key_exists('answer', $this->fields)) {
            $result = $updates === [] ? false : parent::updateInDB($updates, $oldvalues);
            if ($received) {
                $this->fields['content_version'] = $this->readContentVersion() ?? $this->fields['content_version'];
            }

            return $result;
        }

        // One transaction: no reader sees the new answer with the old version, or the reverse.
        $DB->beginTransaction();
        try {
            // First statement: it locks the row until the commit, and changes it only when the answer
            // differs.
            $DB->update(
                static::getTable(),
                ['content_version' => new QueryExpression('`content_version` + 1')],
                [
                    'id' => $this->fields['id'],
                    new QueryExpression('NOT (BINARY `answer` <=> ?)', values: [$this->fields['answer']]),
                ]
            );

            if ($DB->getAffectedRows() === 0) {
                // The stored answer is already this one: there is nothing to write for it.
                $updates = array_values(array_diff($updates, ['answer']));
                unset($oldvalues['answer']);
            }

            $result = $updates === [] ? true : parent::updateInDB($updates, $oldvalues);
            $content_version = $this->readContentVersion();
        } catch (Throwable $e) {
            try {
                $DB->rollBack();
            } catch (Throwable) {
                // The database has already ended the transaction. The first error is the one to report.
            }
            throw $e;
        }
        $DB->commit();

        if ($content_version !== null) {
            $this->fields['content_version'] = $content_version;
        }

        return $result;
    }

    /** @return int|null Null when the row does not exist anymore. */
    private function readContentVersion(): ?int
    {
        global $DB;

        $row = $DB->request([
            'SELECT' => 'content_version',
            'FROM'   => static::getTable(),
            'WHERE'  => ['id' => $this->fields['id']],
        ])->current();

        return $row === null ? null : (int) $row['content_version'];
    }
}
