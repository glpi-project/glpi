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

namespace Glpi\Form\QuestionType;

use CommonDBTM;
use CommonItilObject_Item;
use Glpi\Application\View\TemplateRenderer;
use Glpi\DBAL\JsonFieldInterface;
use Glpi\Form\Condition\ConditionHandler\UserDevicesAsTextConditionHandler;
use Glpi\Form\Condition\ConditionHandler\UserDevicesConditionHandler;
use Glpi\Form\Condition\ConditionValueTransformerInterface;
use Glpi\Form\Condition\UsedAsCriteriaInterface;
use Glpi\Form\Question;
use Glpi\Form\ValidationResult;
use InvalidArgumentException;
use Override;
use Safe\Exceptions\JsonException;
use Session;

use function Safe\json_decode;
use function Safe\json_encode;
use function Safe\preg_match;

final class QuestionTypeUserDevice extends AbstractQuestionType implements
    UsedAsCriteriaInterface,
    ConditionValueTransformerInterface,
    QuestionTypeValidationInterface
{
    /**
     * Devices that can be selected, by user, active entities and profile.
     *
     * @var array<string, array<string, true>>
     */
    private static array $selectable_devices_keys_cache = [];

    #[Override]
    public function validateExtraDataInput(array $input): bool
    {
        // Only one key is allowed and optional: 'is_multiple_devices'.
        // This key must be a valid boolean.
        return (
            isset($input['is_multiple_devices'])
            && count($input) === 1
            && filter_var($input['is_multiple_devices'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== null
        ) || $input === [];
    }

    /**
     * Check if the question allows multiple devices
     *
     * @param ?Question $question
     * @return bool
     */
    public function isMultipleDevices(?Question $question): bool
    {
        if ($question === null) {
            return false;
        }

        try {
            /** @var ?QuestionTypeUserDevicesConfig $config */
            $config = $this->getExtraDataConfig(json_decode($question->fields['extra_data'] ?? '', true) ?? []);
            if ($config === null) {
                return false;
            }
            return $config->isMultipleDevices();
        } catch (JsonException $e) {
            return false;
        }
    }

    #[Override]
    public function renderAdministrationTemplate(?Question $question): string
    {
        $template = <<<TWIG
            {% import 'components/form/fields_macros.html.twig' as fields %}

            {{ fields.dropdownArrayField(
                'default_value',
                '',
                [],
                '',
                {
                    'init'               : init,
                    'no_label'           : true,
                    'field_class'        : [
                        'col-12',
                        'col-sm-6',
                        'devices-dropdown',
                        is_multiple_devices ? '' : 'd-none'
                    ]|join(' '),
                    'multiple'           : true,
                    'disabled'           : true,
                    'aria_label'         : aria_label_multiple_devices,
                    'mb'                 : '',
                }
            ) }}

            {{ fields.dropdownArrayField(
                'default_value',
                '',
                [],
                '',
                {
                    'init'               : init,
                    'no_label'           : true,
                    'field_class'        : [
                        'col-12',
                        'col-sm-6',
                        'devices-dropdown',
                        is_multiple_devices ? 'd-none' : ''
                    ]|join(' '),
                    'display_emptychoice': true,
                    'disabled'           : true,
                    'aria_label'         : aria_label_single_device,
                    'mb'                 : '',
                }
            ) }}

            {% if not init %}
                <script nonce="{{ csp_nonce() }}">
                    import("/js/modules/Forms/QuestionUserDevice.js").then((m) => {
                        new m.GlpiFormQuestionTypeUserDevice();
                    });
                </script>
            {% endif %}
TWIG;

        $twig = TemplateRenderer::getInstance();
        return $twig->renderFromStringTemplate($template, [
            'init'                => $question !== null,
            'is_multiple_devices' => $this->isMultipleDevices($question),
            'aria_label_multiple_devices' => _n('Select device...', 'Select devices...', 2),
            'aria_label_single_device' => _n('Select device...', 'Select devices...', 1),
        ]);
    }

    #[Override]
    public function renderAdministrationOptionsTemplate(?Question $question): string
    {
        $template = <<<TWIG
            <div class="d-flex gap-2">
                <label class="form-check form-switch mb-0">
                    <input type="hidden" name="is_multiple_devices" value="0"
                    data-glpi-form-editor-specific-question-extra-data>
                    <input class="form-check-input" type="checkbox" name="is_multiple_devices"
                        value="1" {{ is_multiple_devices ? 'checked' : '' }}
                        data-glpi-form-question-user-device-multiple-toggle
                        data-glpi-form-editor-specific-question-extra-data>
                    <span class="form-check-label">{{ is_multiple_devices_label }}</span>
                </label>
            </div>
TWIG;

        $twig = TemplateRenderer::getInstance();
        return $twig->renderFromStringTemplate($template, [
            'is_multiple_devices' => $this->isMultipleDevices($question),
            'is_multiple_devices_label' => __('Allow multiple devices'),
        ]);
    }

    #[Override]
    public function renderEndUserTemplate(Question $question): string
    {
        $template = <<<TWIG
            {% import 'components/form/fields_macros.html.twig' as fields %}

            {{ fields.dropdownArrayField(
                question.getEndUserInputName(),
                '',
                items,
                '',
                {
                    'no_label'           : true,
                    'field_class'        : 'col-12 col-sm-6',
                    'display_emptychoice': true,
                    'multiple'           : is_multiple_devices,
                    'aria_label'         : aria_label,
                    'mb'                 : '',
                }
            ) }}
TWIG;

        $twig = TemplateRenderer::getInstance();
        return $twig->renderFromStringTemplate($template, [
            'question' => $question,
            'items'    => CommonItilObject_Item::getMyDevices(Session::getLoginUserID(), Session::getActiveEntities()),
            'is_multiple_devices' => $this->isMultipleDevices($question),
            'aria_label' => $question->fields['name'],
        ]);
    }

    #[Override]
    public function prepareEndUserAnswer(Question $question, mixed $answer): mixed
    {
        if (!is_array($answer)) {
            $answer = [$answer];
        }

        // Only the devices offered by the question dropdown can be selected.
        $selectable_devices = $this->getSelectableDevicesKeys();

        $devices = [];
        foreach ($answer as $device) {
            $device_parts = [];
            if (
                !is_string($device)
                || !isset($selectable_devices[$device])
                || preg_match('/^(?<itemtype>.+)_(?<id>\d+)$/', $device, $device_parts) !== 1
                || !is_a($device_parts['itemtype'], CommonDBTM::class, true)
                || $device_parts['itemtype']::getById((int) $device_parts['id']) === false
            ) {
                continue;
            }

            $devices[] = [
                'itemtype' => $device_parts['itemtype'],
                'items_id' => $device_parts['id'],
            ];
        }

        return $devices;
    }

    #[Override]
    public function validateAnswer(Question $question, mixed $answer): ValidationResult
    {
        $result = new ValidationResult(true);

        if (!is_array($answer)) {
            $answer = [$answer];
        }

        // The submitted values must be devices offered by the question dropdown.
        $selectable_devices = null;
        foreach ($answer as $device) {
            // Empty choice of the dropdown
            if ($device === '' || $device === '0' || $device === 0 || $device === null) {
                continue;
            }

            $selectable_devices ??= $this->getSelectableDevicesKeys();
            if (!is_string($device) || !isset($selectable_devices[$device])) {
                $result->addError($question, __('Item not found'));
                break;
            }
        }

        return $result;
    }

    /**
     * Get the keys (`<itemtype>_<id>`) of the devices offered to the current user
     * by the question dropdown.
     *
     * The result is cached for the request, as `getMyDevices()` runs many queries
     * and conditions may be evaluated several times.
     *
     * @return array<string, true>
     */
    public function getSelectableDevicesKeys(): array
    {
        $users_id = Session::getLoginUserID();
        if (!is_numeric($users_id)) {
            return [];
        }

        // `getMyDevices()` result depends on the user, its active entities and its active profile.
        $entities = Session::getActiveEntities();
        $cache_key = json_encode([
            (int) $users_id,
            $entities,
            $_SESSION['glpiactiveprofile']['helpdesk_item_type'] ?? [],
            Session::haveRight('show_group_hardware', READ),
        ]);

        if (!isset(self::$selectable_devices_keys_cache[$cache_key])) {
            $keys = [];
            $grouped_devices = CommonItilObject_Item::getMyDevices((int) $users_id, $entities);
            foreach ($grouped_devices as $devices) {
                foreach (array_keys($devices) as $key) {
                    $keys[$key] = true;
                }
            }
            self::$selectable_devices_keys_cache[$cache_key] = $keys;
        }

        return self::$selectable_devices_keys_cache[$cache_key];
    }

    /**
     * Clear the selectable devices computed by `getSelectableDevicesKeys()`.
     */
    public static function resetSelectableDevicesKeysCache(): void
    {
        self::$selectable_devices_keys_cache = [];
    }

    /**
     * Get the `<itemtype>_<id>` key of a device, whatever its format: submitted by
     * the end user (`Computer_1`), saved in the answers set
     * (`['itemtype' => 'Computer', 'items_id' => 1]`) or as an `[itemtype, id]` pair.
     */
    public static function getDeviceKey(mixed $device): ?string
    {
        if (is_string($device)) {
            return $device;
        }

        if (!is_array($device)) {
            return null;
        }

        if (isset($device['itemtype'], $device['items_id'])) {
            $itemtype = $device['itemtype'];
            $items_id = $device['items_id'];
        } elseif (isset($device[0], $device[1]) && count($device) === 2) {
            $itemtype = $device[0];
            $items_id = $device[1];
        } else {
            return null;
        }

        if (!is_string($itemtype) || !is_numeric($items_id)) {
            return null;
        }

        return $itemtype . '_' . (int) $items_id;
    }

    #[Override]
    public function formatRawAnswer(mixed $answer, Question $question): string
    {
        global $CFG_GLPI;

        if (is_string($answer)) {
            $answer = [$answer];
        }

        // Only devices types that can be linked to an assistance object can be selected.
        $allowed_itemtypes = array_merge($CFG_GLPI['ticket_types'], $CFG_GLPI['assignable_types']);

        $formatted_devices = [];
        foreach ($answer as $device) {
            if (
                !is_array($device)
                || !isset($device['itemtype'], $device['items_id'])
                || !in_array($device['itemtype'], $allowed_itemtypes, true)
                || !is_a($device['itemtype'], CommonDBTM::class, true)
            ) {
                continue;
            }

            $item = $device['itemtype']::getById($device['items_id']);
            if ($item !== false) {
                $formatted_devices[] = $item->getName();
            }
        }

        return implode(', ', $formatted_devices);
    }

    #[Override]
    public function getName(): string
    {
        return _n('User Device', 'User Devices', Session::getPluralNumber());
    }

    #[Override]
    public function getIcon(): string
    {
        return 'ti ti-devices';
    }

    #[Override]
    public function getCategory(): QuestionTypeCategoryInterface
    {
        return QuestionTypeCategory::ITEM;
    }

    #[Override]
    public function isAllowedForUnauthenticatedAccess(): bool
    {
        return false;
    }

    #[Override]
    public function getExtraDataConfigClass(): string
    {
        return QuestionTypeUserDevicesConfig::class;
    }

    #[Override]
    public function getConditionHandlers(
        ?JsonFieldInterface $question_config
    ): array {
        if (!$question_config instanceof QuestionTypeUserDevicesConfig) {
            throw new InvalidArgumentException();
        }

        return array_merge(
            parent::getConditionHandlers($question_config),
            [
                new UserDevicesConditionHandler($question_config->isMultipleDevices()),
                new UserDevicesAsTextConditionHandler($question_config),
            ]
        );
    }

    #[Override]
    public function transformConditionValueForComparisons(mixed $value, ?JsonFieldInterface $question_config): array
    {
        if (!is_array($value)) {
            $value = [$value];
        }

        $selectable_devices = null;

        $devices = [];
        foreach ($value as $device) {
            $device_key = self::getDeviceKey($device);
            if (
                $device_key === null
                || preg_match('/^(?<itemtype>.+)_(?<id>\d+)$/', $device_key, $matches) !== 1
                || !isset($matches['itemtype'], $matches['id'])
            ) {
                continue;
            }

            // Only the devices offered by the question dropdown can be selected.
            $selectable_devices ??= $this->getSelectableDevicesKeys();
            if (!isset($selectable_devices[$device_key])) {
                continue;
            }

            $item = getItemForItemtype($matches['itemtype']);
            if ($item instanceof CommonDBTM && $item->getFromDB((int) $matches['id'])) {
                $devices[] = $item->getName();
            }
        }

        return $devices;
    }
}
