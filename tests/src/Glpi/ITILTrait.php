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

namespace Glpi\Tests\Glpi;

trait ITILTrait
{
    /**
     * @param $data array additionnal data (override default data (@see getMinimalCreationInput())
     */
    private function createTicket(array $data = [], array $skip_fields = []): \Ticket
    {
        return $this->createItem(
            \Ticket::class,
            $data + $this->getMinimalCreationInput(\Ticket::class),
            $skip_fields
        );
    }

    /**
     * @param class-string<\CommonITILSatisfaction> $survey_type
     */
    private function createSurveyForParent(string $survey_type, int $entity, ?int $requester = null): \CommonITILSatisfaction
    {
        $parent = $survey_type::getItemInstance();
        $item = $this->createItem($parent::class, [
            'name' => __FUNCTION__,
            'content' => __FUNCTION__,
            'entities_id' => $entity,
            'status' => \CommonITILObject::CLOSED,
            'solvedate' => $_SESSION['glpi_currenttime'],
            'users_id_recipient' => \Session::getLoginUserID(),
            '_users_id_requester' => $requester ?? \Session::getLoginUserID(),
            '_skip_auto_assign' => true,
        ], ['content']);

        return $this->createItem($survey_type, [
            $survey_type::getIndexName() => $item->getID(),
            'type' => \CommonITILSatisfaction::TYPE_INTERNAL,
            'date_begin' => $_SESSION['glpi_currenttime'],
            'satisfaction' => 5,
            'comment' => 'Survey feedback',
        ]);
    }
}
