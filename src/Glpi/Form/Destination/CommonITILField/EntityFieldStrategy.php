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

use Entity;
use Glpi\DBAL\QuerySubQuery;
use Glpi\Form\AnswersSet;
use Glpi\Form\QuestionType\QuestionTypeItem;
use Profile;
use Profile_User;
use Session;
use User;

enum EntityFieldStrategy: string
{
    case FORM_FILLER          = 'form_filler';
    case FROM_FORM            = 'from_form';
    case SPECIFIC_VALUE       = 'specific_value';
    case SPECIFIC_ANSWER      = 'specific_answer';
    case LAST_VALID_ANSWER    = 'last_valid_answer';
    case REQUESTER_ENTITY     = 'requester_entity';

    public function getLabel(): string
    {
        return match ($this) {
            self::FORM_FILLER       => __("Active entity of the form filler"),
            self::FROM_FORM         => __("From form"),
            self::SPECIFIC_VALUE    => __("Specific entity"),
            self::SPECIFIC_ANSWER   => __("Answer from a specific question"),
            self::LAST_VALID_ANSWER => __('Answer to last "Entity" item question'),
            self::REQUESTER_ENTITY  => __('Entity of the requester'),
        };
    }

    public function getEntityID(
        EntityFieldConfig $config,
        AnswersSet $answers_set,
        // TODO: remove default value on 12.0, it was only added to prevent BC breaks
        array $input = [],
    ): int {
        return match ($this) {
            self::FORM_FILLER          => $this->getFormFillerEntityID(),
            self::FROM_FORM            => $answers_set->getItem()->fields['entities_id'],
            self::SPECIFIC_VALUE       => $config->getSpecificEntityId() ?? $this->getFormFillerEntityID(),
            self::SPECIFIC_ANSWER      => $this->getEntityIDForSpecificAnswer(
                $config->getSpecificQuestionId(),
                $answers_set
            ),
            self::LAST_VALID_ANSWER => $this->getEntityIDForLastValidAnswer($answers_set),
            self::REQUESTER_ENTITY  => $this->getEntityIdFromRequester($input) ?? $this->getFormFillerEntityID(),
        };
    }

    private function getFormFillerEntityID(): int
    {
        if (Session::isAuthenticated()) {
            return Session::getActiveEntity();
        } else {
            return 0;
        }
    }

    private function getEntityIDForSpecificAnswer(
        ?int $question_id,
        AnswersSet $answers_set,
    ): int {
        if ($question_id === null) {
            return $this->getFormFillerEntityID();
        }

        $answer = $answers_set->getAnswerByQuestionId($question_id);
        if ($answer === null) {
            return $this->getFormFillerEntityID();
        }

        $value = $answer->getRawAnswer();
        if ($value['itemtype'] !== Entity::getType() || !is_numeric($value['items_id'])) {
            return $this->getFormFillerEntityID();
        }

        return $this->getAccessibleEntityIDOrFormFillerEntityID((int) $value['items_id']);
    }

    public function getEntityIDForLastValidAnswer(
        AnswersSet $answers_set,
    ): int {
        $valid_answers = array_filter(
            $answers_set->getAnswersByType(
                QuestionTypeItem::class
            ),
            fn($answer)
                => $answer->getRawAnswer()['itemtype'] === Entity::getType()
                && is_numeric($answer->getRawAnswer()['items_id'])
                && $answer->getRawAnswer()['items_id'] > -1
                // An answer is valid only if the form filler can access the entity
                && Session::haveAccessToEntity((int) $answer->getRawAnswer()['items_id'])
        );

        if (count($valid_answers) == 0) {
            return $this->getFormFillerEntityID();
        }

        $answer = end($valid_answers);

        return (int) $answer->getRawAnswer()['items_id'];
    }

    /**
     * The entity ID comes from a user answer and must not be trusted: the form
     * filler must have access to it, as the entity dropdown only offers
     * accessible entities.
     */
    private function getAccessibleEntityIDOrFormFillerEntityID(int $entity_id): int
    {
        if (!Session::haveAccessToEntity($entity_id)) {
            return $this->getFormFillerEntityID();
        }

        return $entity_id;
    }

    /**
     * @param array{_users_id_requester?: int[]} $input
     * @return int|null
     */
    public function getEntityIdFromRequester(array $input): ?int
    {
        global $DB;

        // Load requesters from input
        $requesters = $input['_users_id_requester'] ?? null;
        if (!$requesters) {
            return null;
        }

        // Get ID of the first requester
        $requester_id = current($requesters);
        $requester = User::getById($requester_id);
        if (!$requester) {
            return null;
        }

        $it = $DB->request([
            'SELECT' => ['entities_id'],
            'FROM'   => Profile_User::getTable(),
            'WHERE'  => [
                'users_id' => $requester->getID(),
            ],
        ]);

        // User has no entity
        if (count($it) === 0) {
            return null;
        }
        $entities = array_map('intval', array_column(iterator_to_array($it), 'entities_id'));

        // If only one profile, use its entity
        if (count($entities) === 1) {
            return $entities[0];
        }

        // Prefer the requester's own configured default entity (Preferences >
        // Default entity), if they are actually assigned to it. This mirrors
        // the entity GLPI itself would activate for that user on login.
        $default_entity = $requester->fields['entities_id'];
        if ($default_entity !== null && in_array((int) $default_entity, $entities, true)) {
            return (int) $default_entity;
        }

        $default_profiles = $DB->request([
            'SELECT' => ['entities_id'],
            'FROM'   => Profile_User::getTable(),
            'WHERE'  => [
                'users_id' => $requester->getID(),
                'profiles_id' => new QuerySubQuery([
                    'SELECT' => 'id',
                    'FROM'   => Profile::getTable(),
                    'WHERE'  => [
                        'interface'  => 'helpdesk',
                        'is_default' => 1,
                    ],
                ]),
            ],
            'LIMIT' => 1,
        ]);

        if (count($default_profiles) === 1) {
            return $default_profiles->current()['entities_id'];
        }

        $helpdesk_profiles = $DB->request([
            'SELECT' => ['entities_id'],
            'FROM'   => Profile_User::getTable(),
            'WHERE'  => [
                'users_id' => $requester->getID(),
                'profiles_id' => new QuerySubQuery([
                    'SELECT' => 'id',
                    'FROM'   => Profile::getTable(),
                    'WHERE'  => ['interface' => 'helpdesk'],
                ]),
            ],
            'LIMIT' => 1,
        ]);

        if (count($helpdesk_profiles) === 1) {
            return $helpdesk_profiles->current()['entities_id'];
        }

        // Fallback to first profile
        return $entities[0];
    }
}
