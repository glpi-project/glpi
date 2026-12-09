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

namespace Glpi\Form\Destination\CommonITILField;

use Glpi\Form\AnswersSet;
use Glpi\Form\QuestionType\QuestionTypeItemDropdown;
use Location;

enum LocationFieldStrategy: string
{
    case FROM_TEMPLATE = 'from_template';
    case SPECIFIC_VALUE = 'specific_value';
    case SPECIFIC_ANSWER = 'specific_answer';
    case LAST_VALID_ANSWER = 'last_valid_answer';

    public function getLabel(): string
    {
        return match ($this) {
            self::FROM_TEMPLATE     => __("From template"),
            self::SPECIFIC_VALUE    => __("Specific location"),
            self::SPECIFIC_ANSWER   => __("Answer from a specific question"),
            self::LAST_VALID_ANSWER => __('Answer to last "Location" dropdown question'),
        };
    }

    public function getLocationID(
        LocationFieldConfig $config,
        AnswersSet $answers_set,
    ): ?int {
        return match ($this) {
            self::FROM_TEMPLATE => null, // Let the template apply its default value by itself.
            self::SPECIFIC_VALUE => $config->getSpecificLocationID(),
            self::SPECIFIC_ANSWER => $this->getLocationIDForSpecificAnswer(
                $config->getSpecificQuestionId(),
                $answers_set
            ),
            self::LAST_VALID_ANSWER => $this->getLocationIDForLastValidAnswer($answers_set),
        };
    }

    private function getLocationIDForSpecificAnswer(
        ?int $question_id,
        AnswersSet $answers_set,
    ): ?int {
        if ($question_id === null) {
            return null;
        }

        $answer = $answers_set->getAnswerByQuestionId($question_id);
        if ($answer === null) {
            return null;
        }

        $value = $answer->getRawAnswer();
        if ($value['itemtype'] !== Location::class) {
            return null;
        }

        $items_ids = $value['items_ids'] ?? [];
        if (!is_array($items_ids)) {
            $items_ids = [$items_ids];
        }

        foreach ($items_ids as $items_id) {
            if (is_numeric($items_id) && $items_id > -1) {
                return (int) $items_id;
            }
        }

        return null;
    }

    private function getLocationIDForLastValidAnswer(
        AnswersSet $answers_set,
    ): ?int {
        $location_answers = array_filter(
            $answers_set->getAnswersByType(
                QuestionTypeItemDropdown::class
            ),
            fn($answer): bool => $answer->getRawAnswer()['itemtype'] === Location::class
                && array_filter(
                    (array) ($answer->getRawAnswer()['items_ids'] ?? []),
                    fn($id): bool => is_numeric($id) && $id > -1
                ) !== []
        );
        if (count($location_answers) == 0) {
            return null;
        }

        $answer = end($location_answers);
        $value = $answer->getRawAnswer();

        $items_ids = $value['items_ids'] ?? [];
        if (!is_array($items_ids)) {
            $items_ids = [$items_ids];
        }

        foreach ($items_ids as $items_id) {
            if (is_numeric($items_id) && $items_id > -1) {
                return (int) $items_id;
            }
        }

        return null;
    }
}
