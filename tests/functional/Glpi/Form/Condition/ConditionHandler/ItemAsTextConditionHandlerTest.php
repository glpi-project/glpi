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

use Computer;
use Glpi\Form\Condition\ValueOperator;
use Glpi\Form\QuestionType\QuestionTypeItem;
use Glpi\Form\QuestionType\QuestionTypeItemDropdown;
use Glpi\Form\QuestionType\QuestionTypeItemDropdownExtraDataConfig;
use Glpi\Form\QuestionType\QuestionTypeItemExtraDataConfig;
use Glpi\Tests\AbstractConditionHandlerTest;
use Location;
use Override;
use SoftwareCategory;

final class ItemAsTextConditionHandlerTest extends AbstractConditionHandlerTest
{
    public static function getConditionHandler(): ConditionHandlerInterface
    {
        return new ItemAsTextConditionHandler('Computer');
    }

    private static function getDefaultExtraDataConfig(string $question_type): QuestionTypeItemExtraDataConfig
    {
        switch ($question_type) {
            case QuestionTypeItem::class:
                return new QuestionTypeItemExtraDataConfig(
                    itemtype: Computer::class,
                );
            case QuestionTypeItemDropdown::class:
                return new QuestionTypeItemDropdownExtraDataConfig(
                    itemtype: SoftwareCategory::class,
                );
            default:
                throw new \InvalidArgumentException("Unsupported question type: $question_type");
        }
    }

    public function testComparisonIsDoneOnCompleteNameForTreeDropdowns(): void
    {
        $this->login();

        // Arrange: create a location with a parent
        $parent = $this->createItem(Location::class, ['name' => 'Parent location']);
        $child  = $this->createItem(Location::class, [
            'name'         => 'Child location',
            'locations_id' => $parent->getID(),
        ]);

        // Act: compare the child with its parent name
        $handler = new ItemAsTextConditionHandler(Location::class);
        $answer  = ['itemtype' => Location::class, 'items_ids' => [$child->getID()]];

        // Assert: the complete name of the child contains the parent name
        $this->assertTrue($handler->applyValueOperator(
            $answer,
            ValueOperator::CONTAINS,
            'Parent location > Child location',
            null,
        ));

        // Assert: the parent name is part of the child complete name
        $this->assertTrue($handler->applyValueOperator(
            [$answer],
            ValueOperator::CONTAINS,
            'Parent location',
            null,
        ));
        $this->assertTrue($handler->applyValueOperator(
            $answer,
            ValueOperator::CONTAINS,
            'Parent location',
            null,
        ));
        $this->assertFalse($handler->applyValueOperator(
            $answer,
            ValueOperator::NOT_CONTAINS,
            'Parent location',
            null,
        ));
    }

    public function testComparisonIsCaseAndAccentInsensitive(): void
    {
        $this->login();

        // Arrange: create a location with multibyte characters in its name
        $location = $this->createItem(Location::class, ['name' => 'Écôle Приветствие ΟΣ Чай']);
        $handler  = new ItemAsTextConditionHandler(Location::class);
        $answer   = ['itemtype' => Location::class, 'items_ids' => [$location->getID()]];

        // Assert: matching ignores the case of multibyte characters
        $this->assertTrue($handler->applyValueOperator($answer, ValueOperator::CONTAINS, 'ÉCÔLE', null));
        $this->assertTrue($handler->applyValueOperator($answer, ValueOperator::CONTAINS, 'ПРИВЕТСТВИЕ', null));
        $this->assertFalse($handler->applyValueOperator($answer, ValueOperator::NOT_CONTAINS, 'écôle', null));

        // Assert: marks that distinguish Cyrillic letters are kept (й is not и)
        $this->assertTrue($handler->applyValueOperator($answer, ValueOperator::CONTAINS, 'чай', null));
        $this->assertFalse($handler->applyValueOperator($answer, ValueOperator::CONTAINS, 'чаи', null));
        $this->assertTrue($handler->applyValueOperator($answer, ValueOperator::NOT_CONTAINS, 'чаи', null));

        // Assert: final sigma is folded
        $this->assertTrue($handler->applyValueOperator($answer, ValueOperator::CONTAINS, 'Σ', null));
        $this->assertFalse($handler->applyValueOperator($answer, ValueOperator::NOT_CONTAINS, 'Σ', null));

        // Assert: accents are ignored
        $this->assertTrue($handler->applyValueOperator($answer, ValueOperator::CONTAINS, 'ecole', null));
        $this->assertFalse($handler->applyValueOperator($answer, ValueOperator::NOT_CONTAINS, 'ecole', null));
    }

    #[Override]
    public static function conditionHandlerProvider(): iterable
    {
        $extra_data = self::getDefaultExtraDataConfig(QuestionTypeItem::class);
        $type = QuestionTypeItem::class;

        // Test item answers with the CONTAINS operator
        yield "Contains check - case 1 for $type" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::CONTAINS,
            'condition_value'     => '_test_pc0',
            'submitted_answer'    => [
                'itemtype' => Computer::class,
                'items_ids' => [getItemByTypeName(Computer::class, "_test_pc01", true)],
            ],
            'expected_result'     => true,
            'question_extra_data' => $extra_data,
        ];
        yield "Contains check - case 2 for $type" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::CONTAINS,
            'condition_value'     => '_test_pc02',
            'submitted_answer'    => [
                'itemtype' => Computer::class,
                'items_ids' => [getItemByTypeName(Computer::class, "_test_pc01", true)],
            ],
            'expected_result'     => false,
            'question_extra_data' => $extra_data,
        ];

        // Test item answers with the NOT_CONTAINS operator
        yield "Not contains check - case 1 for $type" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::NOT_CONTAINS,
            'condition_value'     => '_test_pc0',
            'submitted_answer'    => [
                'itemtype' => Computer::class,
                'items_ids' => [getItemByTypeName(Computer::class, "_test_pc01", true)],
            ],
            'expected_result'     => false,
            'question_extra_data' => $extra_data,
        ];
        yield "Not contains check - case 2 for $type" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::NOT_CONTAINS,
            'condition_value'     => '_test_pc02',
            'submitted_answer'    => [
                'itemtype' => Computer::class,
                'items_ids' => [getItemByTypeName(Computer::class, "_test_pc01", true)],
            ],
            'expected_result'     => true,
            'question_extra_data' => $extra_data,
        ];
    }
}
