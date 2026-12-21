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
use Glpi\Form\QuestionType\QuestionTypeUserDevice;
use Glpi\Form\QuestionType\QuestionTypeUserDevicesConfig;
use Glpi\Tests\AbstractConditionHandlerTest;
use Override;
use Phone;
use Printer;
use Session;

final class UserDevicesConditionHandlerTest extends AbstractConditionHandlerTest
{
    #[Override]
    public function setUp(): void
    {
        parent::setUp();
        $this->assignTestDevicesToTestUser();
    }

    public static function getConditionHandler(): array
    {
        return [
            new UserDevicesConditionHandler(is_multiple_devices: false),
            new UserDevicesConditionHandler(is_multiple_devices: true),
        ];
    }

    #[Override]
    public static function conditionHandlerProvider(): iterable
    {
        $type = QuestionTypeUserDevice::class;
        $single_config = new QuestionTypeUserDevicesConfig(false);
        $multiple_config = new QuestionTypeUserDevicesConfig(true);

        // Devices assigned to the test user, see `assignTestDevicesToTestUser()`
        $computer_1 = 'Computer_' . getItemByTypeName(Computer::class, '_test_pc01', true);
        $computer_2 = 'Computer_' . getItemByTypeName(Computer::class, '_test_pc02', true);
        $printer_1 = 'Printer_' . getItemByTypeName(Printer::class, '_test_printer_ent0', true);
        $printer_2 = 'Printer_' . getItemByTypeName(Printer::class, '_test_printer_all', true);
        $phone = 'Phone_' . getItemByTypeName(Phone::class, '_test_phone_1', true);

        // Device of another user, that cannot be selected by the test user
        $other_user_computer = 'Computer_' . getItemByTypeName(Computer::class, '_test_pc03', true);

        yield "IS_ITEMTYPE check - device of another user for $type" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::IS_ITEMTYPE,
            'condition_value'     => Computer::class,
            'submitted_answer'    => $other_user_computer,
            'expected_result'     => false,
            'question_extra_data' => $single_config,
        ];
        yield "IS_NOT_ITEMTYPE check - device of another user for $type" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::IS_NOT_ITEMTYPE,
            'condition_value'     => Computer::class,
            'submitted_answer'    => $other_user_computer,
            'expected_result'     => true,
            'question_extra_data' => $single_config,
        ];
        yield "AT_LEAST_ONE_ITEM_OF_ITEMTYPE check - device of another user for $type" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::AT_LEAST_ONE_ITEM_OF_ITEMTYPE,
            'condition_value'     => [Computer::class],
            'submitted_answer'    => [$other_user_computer, $printer_1],
            'expected_result'     => false,
            'question_extra_data' => $multiple_config,
        ];
        yield "ALL_ITEMS_OF_ITEMTYPE check - device of another user for $type" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::ALL_ITEMS_OF_ITEMTYPE,
            'condition_value'     => [Computer::class],
            'submitted_answer'    => [$other_user_computer],
            'expected_result'     => false,
            'question_extra_data' => $multiple_config,
        ];

        // Test user device answers with the IS_ITEMTYPE operator (Computer)
        yield "IS_ITEMTYPE check - case 1 for $type (Computer)" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::IS_ITEMTYPE,
            'condition_value'     => Computer::class,
            'submitted_answer'    => $computer_1,
            'expected_result'     => true,
            'question_extra_data' => $single_config,
        ];
        yield "IS_ITEMTYPE check - case 2 for $type (Computer)" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::IS_ITEMTYPE,
            'condition_value'     => Computer::class,
            'submitted_answer'    => $printer_1,
            'expected_result'     => false,
            'question_extra_data' => $single_config,
        ];
        yield "IS_ITEMTYPE check - case 3 for $type (Computer)" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::IS_ITEMTYPE,
            'condition_value'     => Computer::class,
            'submitted_answer'    => $phone,
            'expected_result'     => false,
            'question_extra_data' => $single_config,
        ];

        // Test user device answers with the IS_NOT_ITEMTYPE operator (Computer)
        yield "IS_NOT_ITEMTYPE check - case 1 for $type (Computer)" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::IS_NOT_ITEMTYPE,
            'condition_value'     => Computer::class,
            'submitted_answer'    => $computer_1,
            'expected_result'     => false,
            'question_extra_data' => $single_config,
        ];
        yield "IS_NOT_ITEMTYPE check - case 2 for $type (Computer)" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::IS_NOT_ITEMTYPE,
            'condition_value'     => Computer::class,
            'submitted_answer'    => $printer_1,
            'expected_result'     => true,
            'question_extra_data' => $single_config,
        ];
        yield "IS_NOT_ITEMTYPE check - case 3 for $type (Computer)" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::IS_NOT_ITEMTYPE,
            'condition_value'     => Computer::class,
            'submitted_answer'    => $phone,
            'expected_result'     => true,
            'question_extra_data' => $single_config,
        ];

        // Test invalid format cases for single device
        yield "IS_ITEMTYPE check - invalid format case 1 for $type" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::IS_ITEMTYPE,
            'condition_value'     => Computer::class,
            'submitted_answer'    => "invalid_value",
            'expected_result'     => false,
            'question_extra_data' => $single_config,
        ];
        yield "IS_ITEMTYPE check - invalid format case 2 for $type" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::IS_ITEMTYPE,
            'condition_value'     => Computer::class,
            'submitted_answer'    => "Computer",
            'expected_result'     => false,
            'question_extra_data' => $single_config,
        ];
        yield "IS_ITEMTYPE check - invalid format case 3 for $type" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::IS_ITEMTYPE,
            'condition_value'     => Computer::class,
            'submitted_answer'    => "42",
            'expected_result'     => false,
            'question_extra_data' => $single_config,
        ];
        yield "IS_ITEMTYPE check - invalid format case 4 for $type" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::IS_ITEMTYPE,
            'condition_value'     => Computer::class,
            'submitted_answer'    => "",
            'expected_result'     => false,
            'question_extra_data' => $single_config,
        ];

        // Test multiple devices with the AT_LEAST_ONE_ITEM_OF_ITEMTYPE operator
        yield "AT_LEAST_ONE_ITEM_OF_ITEMTYPE check - case 1 (contains Computer)" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::AT_LEAST_ONE_ITEM_OF_ITEMTYPE,
            'condition_value'     => [Computer::class],
            'submitted_answer'    => [$computer_1, $printer_2],
            'expected_result'     => true,
            'question_extra_data' => $multiple_config,
        ];
        yield "AT_LEAST_ONE_ITEM_OF_ITEMTYPE check - case 2 (no Computer)" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::AT_LEAST_ONE_ITEM_OF_ITEMTYPE,
            'condition_value'     => [Computer::class],
            'submitted_answer'    => [$printer_2, $phone],
            'expected_result'     => false,
            'question_extra_data' => $multiple_config,
        ];
        yield "AT_LEAST_ONE_ITEM_OF_ITEMTYPE check - case 3 (multiple conditions, some match)" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::AT_LEAST_ONE_ITEM_OF_ITEMTYPE,
            'condition_value'     => [Computer::class, "Phone"],
            'submitted_answer'    => [$printer_2, $phone],
            'expected_result'     => true,
            'question_extra_data' => $multiple_config,
        ];
        yield "AT_LEAST_ONE_ITEM_OF_ITEMTYPE check - case 4 (empty submission)" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::AT_LEAST_ONE_ITEM_OF_ITEMTYPE,
            'condition_value'     => [Computer::class],
            'submitted_answer'    => [],
            'expected_result'     => false,
            'question_extra_data' => $multiple_config,
        ];

        // Test multiple devices with the ALL_ITEMS_OF_ITEMTYPE operator
        yield "ALL_ITEMS_OF_ITEMTYPE check - case 1 (all computers)" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::ALL_ITEMS_OF_ITEMTYPE,
            'condition_value'     => [Computer::class],
            'submitted_answer'    => [$computer_1, $computer_2],
            'expected_result'     => true,
            'question_extra_data' => $multiple_config,
        ];
        yield "ALL_ITEMS_OF_ITEMTYPE check - case 2 (mixed types)" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::ALL_ITEMS_OF_ITEMTYPE,
            'condition_value'     => [Computer::class],
            'submitted_answer'    => [$computer_1, $printer_2],
            'expected_result'     => false,
            'question_extra_data' => $multiple_config,
        ];
        yield "ALL_ITEMS_OF_ITEMTYPE check - case 3 (multiple allowed types)" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::ALL_ITEMS_OF_ITEMTYPE,
            'condition_value'     => [Computer::class, "Printer"],
            'submitted_answer'    => [$computer_1, $printer_2],
            'expected_result'     => true,
            'question_extra_data' => $multiple_config,
        ];
        yield "ALL_ITEMS_OF_ITEMTYPE check - case 4 (empty submission)" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::ALL_ITEMS_OF_ITEMTYPE,
            'condition_value'     => [Computer::class],
            'submitted_answer'    => [],
            'expected_result'     => false,
            'question_extra_data' => $multiple_config,
        ];
        yield "ALL_ITEMS_OF_ITEMTYPE check - case 5 (invalid format with valid item)" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::ALL_ITEMS_OF_ITEMTYPE,
            'condition_value'     => [Computer::class],
            'submitted_answer'    => ["invalid_format", $computer_1],
            'expected_result'     => true,
            'question_extra_data' => $multiple_config,
        ];
        yield "ALL_ITEMS_OF_ITEMTYPE check - case 6 (invalid format)" => [
            'question_type'       => $type,
            'condition_operator'  => ValueOperator::ALL_ITEMS_OF_ITEMTYPE,
            'condition_value'     => [Computer::class],
            'submitted_answer'    => ["invalid_format"],
            'expected_result'     => false,
            'question_extra_data' => $multiple_config,
        ];
    }

    public function testCustomAssetItemtypeIsMatched(): void
    {
        $this->login();

        $asset_class = $this->initAssetDefinition()->getAssetClassName();
        // The asset must be allowed for the helpdesk to be offered as a user device
        $_SESSION['glpiactiveprofile']['helpdesk_item_type'][] = $asset_class;
        $asset = $this->createItem($asset_class, [
            'name'        => 'My custom asset',
            'entities_id' => $this->getTestRootEntity(true),
            'users_id'    => Session::getLoginUserID(),
        ]);
        $asset_key = $asset_class . '_' . $asset->getID();
        $computer_key = 'Computer_' . getItemByTypeName(Computer::class, '_test_pc01', true);

        // Single device
        $handler = new UserDevicesConditionHandler(is_multiple_devices: false);
        $this->assertTrue($handler->applyValueOperator($asset_key, ValueOperator::IS_ITEMTYPE, $asset_class));
        $this->assertFalse($handler->applyValueOperator($asset_key, ValueOperator::IS_NOT_ITEMTYPE, $asset_class));
        $this->assertFalse($handler->applyValueOperator($asset_key, ValueOperator::IS_ITEMTYPE, Computer::class));

        // Multiple devices
        $handler = new UserDevicesConditionHandler(is_multiple_devices: true);
        $devices = [$computer_key, $asset_key];
        $this->assertTrue($handler->applyValueOperator(
            $devices,
            ValueOperator::AT_LEAST_ONE_ITEM_OF_ITEMTYPE,
            [$asset_class]
        ));
        $this->assertFalse($handler->applyValueOperator(
            $devices,
            ValueOperator::ALL_ITEMS_OF_ITEMTYPE,
            [Computer::class]
        ));
        $this->assertTrue($handler->applyValueOperator(
            $devices,
            ValueOperator::ALL_ITEMS_OF_ITEMTYPE,
            [Computer::class, $asset_class]
        ));
    }
}
