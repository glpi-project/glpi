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

namespace Glpi\Form\Condition\ConditionHandler;

use Glpi\Form\Condition\ValueOperator;
use Glpi\Form\QuestionType\QuestionTypeEmail;
use Glpi\Form\QuestionType\QuestionTypeShortText;
use Glpi\Tests\AbstractConditionHandlerTest;
use Override;

final class StringConditionHandlerTest extends AbstractConditionHandlerTest
{
    public static function getConditionHandler(): ConditionHandlerInterface
    {
        return new StringConditionHandler();
    }

    #[Override]
    public static function conditionHandlerProvider(): iterable
    {
        $types = [
            QuestionTypeShortText::class,
            QuestionTypeEmail::class,
        ];

        foreach ($types as $type) {
            // Test string answers with the EQUALS operator
            yield "Equals check - case 1 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::EQUALS,
                'condition_value'    => "Exact answer",
                'submitted_answer'   => "unexpected answer",
                'expected_result'    => false,
            ];
            yield "Equals check - case 2 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::EQUALS,
                'condition_value'    => "Exact answer",
                'submitted_answer'   => "Exact",
                'expected_result'    => false,
            ];
            yield "Equals check - case 3 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::EQUALS,
                'condition_value'    => "Exact answer",
                'submitted_answer'   => "answer",
                'expected_result'    => false,
            ];
            yield "Equals check - case 4 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::EQUALS,
                'condition_value'    => "Exact answer",
                'submitted_answer'   => "Exact answer",
                'expected_result'    => true,
            ];
            yield "Equals check - case 5 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::EQUALS,
                'condition_value'    => "Exact answer",
                'submitted_answer'   => "exact ANSWER",
                'expected_result'    => true,
            ];

            // Test string answers with the NOT_EQUALS operator
            yield "Not equals check - case 1 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::NOT_EQUALS,
                'condition_value'    => "Exact answer",
                'submitted_answer'   => "unexpected answer",
                'expected_result'    => true,
            ];
            yield "Not equals check - case 2 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::NOT_EQUALS,
                'condition_value'    => "Exact answer",
                'submitted_answer'   => "Exact",
                'expected_result'    => true,
            ];
            yield "Not equals check - case 3 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::NOT_EQUALS,
                'condition_value'    => "Exact answer",
                'submitted_answer'   => "answer",
                'expected_result'    => true,
            ];
            yield "Not equals check - case 4 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::NOT_EQUALS,
                'condition_value'    => "Exact answer",
                'submitted_answer'   => "Exact answer",
                'expected_result'    => false,
            ];
            yield "Not equals check - case 5 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::NOT_EQUALS,
                'condition_value'    => "Exact answer",
                'submitted_answer'   => "exact ANSWER",
                'expected_result'    => false,
            ];

            // Test string answers with the CONTAINS operator
            yield "Contains check - case 1 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::CONTAINS,
                'condition_value'    => "Exact answer",
                'submitted_answer'   => "unexpected answer",
                'expected_result'    => false,
            ];
            yield "Contains check - case 2 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::CONTAINS,
                'condition_value'    => "Exact",
                'submitted_answer'   => "Exact answer",
                'expected_result'    => true,
            ];
            yield "Contains check - case 3 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::CONTAINS,
                'condition_value'    => "answer",
                'submitted_answer'   => "Exact answer",
                'expected_result'    => true,
            ];
            yield "Contains check - case 4 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::CONTAINS,
                'condition_value'    => "Exact answer",
                'submitted_answer'   => "Exact answer",
                'expected_result'    => true,
            ];
            yield "Contains check - case 5 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::CONTAINS,
                'condition_value'    => "exact ANSWER",
                'submitted_answer'   => "Exact answer",
                'expected_result'    => true,
            ];

            // Test string answers with the NOT_CONTAINS operator
            yield "Not contains check - case 1 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::NOT_CONTAINS,
                'condition_value'    => "Exact answer",
                'submitted_answer'   => "unexpected answer",
                'expected_result'    => true,
            ];
            yield "Not contains check - case 2 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::NOT_CONTAINS,
                'condition_value'    => "Exact",
                'submitted_answer'   => "Exact answer",
                'expected_result'    => false,
            ];
            yield "Not contains check - case 3 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::NOT_CONTAINS,
                'condition_value'    => "answer",
                'submitted_answer'   => "Exact answer",
                'expected_result'    => false,
            ];
            yield "Not contains check - case 4 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::NOT_CONTAINS,
                'condition_value'    => "Exact answer",
                'submitted_answer'   => "Exact answer",
                'expected_result'    => false,
            ];
            yield "Not contains check - case 5 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::NOT_CONTAINS,
                'condition_value'    => "exact ANSWER",
                'submitted_answer'   => "Exact answer",
                'expected_result'    => false,
            ];

            // Test string answers with the LENGTH_GREATER_THAN operator
            yield "Length greater than check - case 1 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::LENGTH_GREATER_THAN,
                'condition_value'    => 10,
                'submitted_answer'   => "short",
                'expected_result'    => false,
            ];
            yield "Length greater than check - case 2 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::LENGTH_GREATER_THAN,
                'condition_value'    => 10,
                'submitted_answer'   => "longer than ten characters",
                'expected_result'    => true,
            ];
            yield "Length greater than check - case 3 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::LENGTH_GREATER_THAN,
                'condition_value'    => 10,
                'submitted_answer'   => "exactlyten",
                'expected_result'    => false,
            ];
            yield "Length greater than check - case 4 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::LENGTH_GREATER_THAN,
                'condition_value'    => 3,
                'submitted_answer'   => "für", // multi byte string
                'expected_result'    => false,
            ];
            yield "Length greater than check - case 5 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::LENGTH_GREATER_THAN,
                'condition_value'    => 2,
                'submitted_answer'   => "für", // multi byte string
                'expected_result'    => true,
            ];

            // Test string answers with the LENGTH_GREATER_THAN_OR_EQUALS operator
            yield "Length greater than or equals check - case 1 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::LENGTH_GREATER_THAN_OR_EQUALS,
                'condition_value'    => 10,
                'submitted_answer'   => "short",
                'expected_result'    => false,
            ];
            yield "Length greater than or equals check - case 2 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::LENGTH_GREATER_THAN_OR_EQUALS,
                'condition_value'    => 10,
                'submitted_answer'   => "longer than ten characters",
                'expected_result'    => true,
            ];
            yield "Length greater than or equals check - case 3 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::LENGTH_GREATER_THAN_OR_EQUALS,
                'condition_value'    => 10,
                'submitted_answer'   => "exactlyten",
                'expected_result'    => true,
            ];
            yield "Length greater than or equals check - case 4 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::LENGTH_GREATER_THAN_OR_EQUALS,
                'condition_value'    => 10,
                'submitted_answer'   => "nine",
                'expected_result'    => false,
            ];
            yield "Length greater than or equals check - case 5 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::LENGTH_GREATER_THAN_OR_EQUALS,
                'condition_value'    => 3,
                'submitted_answer'   => "für", // multi byte string
                'expected_result'    => true,
            ];
            yield "Length greater than or equals check - case 6 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::LENGTH_GREATER_THAN_OR_EQUALS,
                'condition_value'    => 4,
                'submitted_answer'   => "für", // multi byte string
                'expected_result'    => false,
            ];

            // Test string answers with the LENGTH_LESS_THAN operator
            yield "Length less than check - case 1 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::LENGTH_LESS_THAN,
                'condition_value'    => 10,
                'submitted_answer'   => "longer than ten characters",
                'expected_result'    => false,
            ];
            yield "Length less than check - case 2 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::LENGTH_LESS_THAN,
                'condition_value'    => 10,
                'submitted_answer'   => "short",
                'expected_result'    => true,
            ];
            yield "Length less than check - case 3 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::LENGTH_LESS_THAN,
                'condition_value'    => 10,
                'submitted_answer'   => "exactlyten",
                'expected_result'    => false,
            ];
            yield "Length less than check - case 4 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::LENGTH_LESS_THAN,
                'condition_value'    => 4,
                'submitted_answer'   => "für", // multi byte string
                'expected_result'    => true,
            ];
            yield "Length less than check - case 5 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::LENGTH_LESS_THAN,
                'condition_value'    => 3,
                'submitted_answer'   => "für", // multi byte string
                'expected_result'    => false,
            ];

            // Test string answers with the LENGTH_LESS_THAN_OR_EQUALS operator
            yield "Length less than or equals check - case 1 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::LENGTH_LESS_THAN_OR_EQUALS,
                'condition_value'    => 10,
                'submitted_answer'   => "longer than ten characters",
                'expected_result'    => false,
            ];
            yield "Length less than or equals check - case 2 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::LENGTH_LESS_THAN_OR_EQUALS,
                'condition_value'    => 10,
                'submitted_answer'   => "short",
                'expected_result'    => true,
            ];
            yield "Length less than or equals check - case 3 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::LENGTH_LESS_THAN_OR_EQUALS,
                'condition_value'    => 10,
                'submitted_answer'   => "exactlyten",
                'expected_result'    => true,
            ];
            yield "Length less than or equals check - case 4 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::LENGTH_LESS_THAN_OR_EQUALS,
                'condition_value'    => 10,
                'submitted_answer'   => "nine",
                'expected_result'    => true,
            ];
            yield "Length less than or equals check - case 5 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::LENGTH_LESS_THAN_OR_EQUALS,
                'condition_value'    => 3,
                'submitted_answer'   => "für", // multi byte string
                'expected_result'    => true,
            ];
            yield "Length less than or equals check - case 6 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::LENGTH_LESS_THAN_OR_EQUALS,
                'condition_value'    => 2,
                'submitted_answer'   => "für", // multi byte string
                'expected_result'    => false,
            ];

            // Test multibyte characters are compared case and accent insensitively
            yield "Equals check - multibyte case 1 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::EQUALS,
                'condition_value'    => "ÉCOLE PRIMAIRE",
                'submitted_answer'   => "école primaire", // multibyte case-insensitive (accented)
                'expected_result'    => true,
            ];
            yield "Equals check - multibyte case 2 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::EQUALS,
                'condition_value'    => "ПРИВЕТ",
                'submitted_answer'   => "привет", // multibyte case-insensitive (cyrillic)
                'expected_result'    => true,
            ];
            yield "Equals check - multibyte case 3 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::EQUALS,
                'condition_value'    => "école",
                'submitted_answer'   => "ecole", // accents are ignored
                'expected_result'    => true,
            ];
            yield "Not equals check - multibyte case 4 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::NOT_EQUALS,
                'condition_value'    => "ÉCOLE PRIMAIRE",
                'submitted_answer'   => "école primaire", // multibyte case-insensitive (accented)
                'expected_result'    => false,
            ];
            yield "Not equals check - multibyte case 5 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::NOT_EQUALS,
                'condition_value'    => "école",
                'submitted_answer'   => "ecole", // accents are ignored
                'expected_result'    => false,
            ];
            yield "Contains check - multibyte case 6 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::CONTAINS,
                'condition_value'    => "ÉCOLE",
                'submitted_answer'   => "Une école primaire", // multibyte case-insensitive (accented)
                'expected_result'    => true,
            ];
            yield "Contains check - multibyte case 7 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::CONTAINS,
                'condition_value'    => "ПРИВЕТ",
                'submitted_answer'   => "Скажи привет миру", // multibyte case-insensitive (cyrillic)
                'expected_result'    => true,
            ];
            yield "Contains check - multibyte case 8 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::CONTAINS,
                'condition_value'    => "ecole",
                'submitted_answer'   => "Une école primaire", // accents are ignored
                'expected_result'    => true,
            ];
            yield "Not contains check - multibyte case 9 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::NOT_CONTAINS,
                'condition_value'    => "ÉCOLE",
                'submitted_answer'   => "Une école primaire", // multibyte case-insensitive (accented)
                'expected_result'    => false,
            ];
            yield "Not contains check - multibyte case 10 for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::NOT_CONTAINS,
                'condition_value'    => "ecole",
                'submitted_answer'   => "Une école primaire", // accents are ignored
                'expected_result'    => false,
            ];
            yield "Equals check - accent-insensitive reversed for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::EQUALS,
                'condition_value'    => "ecole primaire",
                'submitted_answer'   => "ÉCOLE PRIMAIRE", // accents are ignored
                'expected_result'    => true,
            ];
            yield "Not equals check - accent-insensitive reversed for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::NOT_EQUALS,
                'condition_value'    => "ecole primaire",
                'submitted_answer'   => "ÉCOLE PRIMAIRE", // accents are ignored
                'expected_result'    => false,
            ];
            yield "Contains check - accent-insensitive reversed for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::CONTAINS,
                'condition_value'    => "Ecole",
                'submitted_answer'   => "Une école primaire", // accents are ignored
                'expected_result'    => true,
            ];
            yield "Not contains check - accent-insensitive reversed for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::NOT_CONTAINS,
                'condition_value'    => "ecole",
                'submitted_answer'   => "Une école primaire", // accents are ignored
                'expected_result'    => false,
            ];
            yield "Contains check - final sigma for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::CONTAINS,
                'condition_value'    => "Σ",
                'submitted_answer'   => "ΟΣ", // final sigma folds to the same letter
                'expected_result'    => true,
            ];
            yield "Not contains check - final sigma for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::NOT_CONTAINS,
                'condition_value'    => "Σ",
                'submitted_answer'   => "ΟΣ", // final sigma folds to the same letter
                'expected_result'    => false,
            ];
            yield "Contains check - cyrillic marks are kept (чаи) for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::CONTAINS,
                'condition_value'    => "чаи",
                'submitted_answer'   => "Чай", // й is not и
                'expected_result'    => false,
            ];
            yield "Not contains check - cyrillic marks are kept (чаи) for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::NOT_CONTAINS,
                'condition_value'    => "чаи",
                'submitted_answer'   => "Чай", // й is not и
                'expected_result'    => true,
            ];
            yield "Equals check - cyrillic marks are kept (чаи) for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::EQUALS,
                'condition_value'    => "чаи",
                'submitted_answer'   => "ЧАЙ", // й is not и
                'expected_result'    => false,
            ];
            yield "Contains check - cyrillic marks are kept (чай) for $type" => [
                'question_type'      => $type,
                'condition_operator' => ValueOperator::CONTAINS,
                'condition_value'    => "чай",
                'submitted_answer'   => "ЧАЙ", // й is not и
                'expected_result'    => true,
            ];
        }
    }
}
