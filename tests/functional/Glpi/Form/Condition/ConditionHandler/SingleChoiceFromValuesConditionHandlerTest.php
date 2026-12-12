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
use Glpi\Form\Migration\UnresolvedConditionValueException;
use Glpi\Form\QuestionType\QuestionTypeDropdown;
use Glpi\Form\QuestionType\QuestionTypeDropdownExtraDataConfig;
use Glpi\Form\QuestionType\QuestionTypeRadio;
use Glpi\Form\QuestionType\QuestionTypeSelectableExtraDataConfig;
use Glpi\Tests\AbstractConditionHandlerTest;
use Override;

final class SingleChoiceFromValuesConditionHandlerTest extends AbstractConditionHandlerTest
{
    public static function getConditionHandler(): ConditionHandlerInterface
    {
        return new SingleChoiceFromValuesConditionHandler(['opt']);
    }

    #[Override]
    public static function conditionHandlerProvider(): iterable
    {
        $options = [
            "option_a" => "option A",
            "option_b" => "option B",
            "option_c" => "option C",
            "option_d" => "option D",
            "fsefes-1" => 1,
            "zzdzdd-2" => 2,
            "abcdef-3" => 3,
        ];

        yield from self::getCasesForTypeAndConfig(
            type: QuestionTypeRadio::class,
            extra_data: new QuestionTypeSelectableExtraDataConfig(
                options: $options,
            )
        );

        yield from self::getCasesForTypeAndConfig(
            type: QuestionTypeDropdown::class,
            extra_data: new QuestionTypeDropdownExtraDataConfig(
                options: $options,
                is_multiple_dropdown: false,
            )
        );
    }

    private static function getCasesForTypeAndConfig(
        string $type,
        QuestionTypeSelectableExtraDataConfig $extra_data
    ): iterable {
        // Test with the EQUALS operator
        yield "Equals check - case 1 for $type" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::EQUALS,
            'condition_value'     => "option_c",
            'submitted_answer'    => "option_b",
            'expected_result'     => false,
            'question_extra_data' => $extra_data,
        ];
        yield "Equals check - case 2 for $type" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::EQUALS,
            'condition_value'     => "option_c",
            'submitted_answer'    => "option_c",
            'expected_result'     => true,
            'question_extra_data' => $extra_data,
        ];

        // Test with the NOT EQUALS operator
        yield "Not equals check - case 1 for $type" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::NOT_EQUALS,
            'condition_value'     => "option_c",
            'submitted_answer'    => "option_b",
            'expected_result'     => true,
            'question_extra_data' => $extra_data,
        ];
        yield "Not equals check - case 2 for $type" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::NOT_EQUALS,
            'condition_value'     => "option_c",
            'submitted_answer'    => "option_c",
            'expected_result'     => false,
            'question_extra_data' => $extra_data,
        ];

        // Test with the LESS_THAN operator
        yield "Less than check - case 1 for $type" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::LESS_THAN,
            'condition_value'     => "zzdzdd-2", // Fake UUID for the "2" value
            'submitted_answer'    => "fsefes-1", // Fake UUID for the "1" value
            'expected_result'     => true,
            'question_extra_data' => $extra_data,
        ];
        yield "Less than check - case 2 for $type" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::LESS_THAN,
            'condition_value'     => "zzdzdd-2", // Fake UUID for the "2" value
            'submitted_answer'    => "zzdzdd-2", // Fake UUID for the "2" value
            'expected_result'     => false,
            'question_extra_data' => $extra_data,
        ];
        yield "Less than check - case 3 for $type" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::LESS_THAN,
            'condition_value'     => "zzdzdd-2", // Fake UUID for the "2" value
            'submitted_answer'    => "abcdef-3", // Fake UUID for the "3" value
            'expected_result'     => false,
            'question_extra_data' => $extra_data,
        ];

        // Test with the LESS_THAN_OR_EQUALS operator
        yield "Less than or equals check - case 1 for $type" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::LESS_THAN_OR_EQUALS,
            'condition_value'     => "zzdzdd-2",  // Fake UUID for the "2" value
            'submitted_answer'    => "fsefes-1",  // Fake UUID for the "1" value
            'expected_result'     => true,
            'question_extra_data' => $extra_data,
        ];
        yield "Less than or equals check - case 2 for $type" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::LESS_THAN_OR_EQUALS,
            'condition_value'     => "zzdzdd-2", // Fake UUID for the "2" value
            'submitted_answer'    => "zzdzdd-2", // Fake UUID for the "2" value
            'expected_result'     => true,
            'question_extra_data' => $extra_data,
        ];
        yield "Less than or equals check - case 3 for $type" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::LESS_THAN_OR_EQUALS,
            'condition_value'     => "zzdzdd-2", // Fake UUID for the "2" value
            'submitted_answer'    => "abcdef-3", // Fake UUID for the "3" value
            'expected_result'     => false,
            'question_extra_data' => $extra_data,
        ];

        // Test with the GREATER_THAN operator
        yield "Greater than check - case 1 for $type" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::GREATER_THAN,
            'condition_value'     => "zzdzdd-2", // Fake UUID for the "2" value
            'submitted_answer'    => "fsefes-1", // Fake UUID for the "1" value
            'expected_result'     => false,
            'question_extra_data' => $extra_data,
        ];
        yield "Greater than check - case 2 for $type" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::GREATER_THAN,
            'condition_value'     => "zzdzdd-2", // Fake UUID for the "2" value
            'submitted_answer'    => "zzdzdd-2", // Fake UUID for the "2" value
            'expected_result'     => false,
            'question_extra_data' => $extra_data,
        ];
        yield "Greater than check - case 3 for $type" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::GREATER_THAN,
            'condition_value'     => "zzdzdd-2", // Fake UUID for the "2" value
            'submitted_answer'    => "abcdef-3", // Fake UUID for the "3" value
            'expected_result'     => true,
            'question_extra_data' => $extra_data,
        ];

        // Test with the GREATER_THAN_OR_EQUALS operator
        yield "Greater than or equals check - case 1 for $type" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::GREATER_THAN_OR_EQUALS,
            'condition_value'     => "zzdzdd-2", // Fake UUID for the "2" value
            'submitted_answer'    => "fsefes-1", // Fake UUID for the "1" value
            'expected_result'     => false,
            'question_extra_data' => $extra_data,
        ];
        yield "Greater than or equals check - case 2 for $type" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::GREATER_THAN_OR_EQUALS,
            'condition_value'     => "zzdzdd-2", // Fake UUID for the "2" value
            'submitted_answer'    => "zzdzdd-2", // Fake UUID for the "2" value
            'expected_result'     => true,
            'question_extra_data' => $extra_data,
        ];
        yield "Greater than or equals check - case 3 for $type" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::GREATER_THAN_OR_EQUALS,
            'condition_value'     => "zzdzdd-2", // Fake UUID for the "2" value
            'submitted_answer'    => "abcdef-3", // Fake UUID for the "3" value
            'expected_result'     => true,
            'question_extra_data' => $extra_data,
        ];
    }

    public function testComparisonIsCaseAndAccentInsensitive(): void
    {
        $handler = new SingleChoiceFromValuesConditionHandler(['Éléphant', 'Привет']);

        $this->assertTrue($handler->applyValueOperator('ÉLÉPHANT', ValueOperator::EQUALS, 'éléphant', null));
        $this->assertTrue($handler->applyValueOperator('привет', ValueOperator::EQUALS, 'ПРИВЕТ', null));
        $this->assertTrue($handler->applyValueOperator(['ÉLÉPHANT'], ValueOperator::EQUALS, ['éléphant'], null));
        $this->assertFalse($handler->applyValueOperator('ÉLÉPHANT', ValueOperator::NOT_EQUALS, 'éléphant', null));

        // Accents are ignored
        $this->assertTrue($handler->applyValueOperator('éléphant', ValueOperator::EQUALS, 'elephant', null));
        $this->assertFalse($handler->applyValueOperator('éléphant', ValueOperator::NOT_EQUALS, 'elephant', null));
    }

    public function testConvertConditionValue(): void
    {
        $handler = new SingleChoiceFromValuesConditionHandler(['Option A', 'Option B']);

        $this->assertSame(0, $handler->convertConditionValue('Option A'));
        $this->assertSame(1, $handler->convertConditionValue('Option B'));

        // Stale/renamed legacy value: must not fall back to an index.
        $this->expectException(UnresolvedConditionValueException::class);
        $handler->convertConditionValue('Deleted option');
    }
}
