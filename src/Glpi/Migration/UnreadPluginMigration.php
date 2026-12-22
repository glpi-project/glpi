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

namespace Glpi\Migration;

use CommonITILActor;
use Entity;
use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QueryFunction;
use Glpi\DBAL\QueryIdentifier;
use Glpi\DBAL\QuerySubQuery;
use Glpi\DBAL\QueryValue;
use Glpi\Message\MessageType;
use JsonException;
use Override;
use Session;
use UnreadItem;

use function Safe\json_decode;

class UnreadPluginMigration extends AbstractPluginMigration
{
    /**
     * Plugin mode => core mode
     */
    private const MODES = [
        -2 => Entity::CONFIG_PARENT,
        1  => Entity::UNREAD_ITEMS_DISABLED,
        2  => Entity::UNREAD_ITEMS_GLOBAL,
        3  => Entity::UNREAD_ITEMS_PER_USER,
    ];

    #[Override]
    protected function getHasBeenExecutedConfigurationKey(): string
    {
        return 'glpi_13_unread_items_migration';
    }

    /**
     * @return string[]
     */
    #[Override]
    protected function getMainPluginTables(): array
    {
        return [
            'glpi_plugin_unread_models_entityconfigs',
            'glpi_plugin_unread_models_unreadmessages',
        ];
    }

    #[Override]
    protected function validatePrerequisites(): bool
    {
        // actor_types is not required: it does not exist before the 1.2.0 version of the plugin
        return $this->checkDbFieldsExists([
            'glpi_plugin_unread_models_entityconfigs' => ['id', 'entities_id', 'mode'],
            'glpi_plugin_unread_models_unreadmessages' => [
                'id',
                'users_id',
                'parent_itemtype',
                'parent_items_id',
                'itemtype',
                'items_id',
                'date',
                'flags',
                'is_read',
            ],
        ]);
    }

    #[Override]
    protected function processMigration(): bool
    {
        // Two steps: the unread items are copied by a single query
        $this->progress_indicator?->setMaxSteps(2);

        if (!$this->importEntityConfigs()) {
            return false;
        }
        $this->progress_indicator?->advance();

        if (!$this->importUnreadItems()) {
            return false;
        }
        $this->progress_indicator?->advance();
        $this->progress_indicator?->finish();

        return true;
    }

    private function importEntityConfigs(): bool
    {
        $has_actor_types = $this->db->fieldExists('glpi_plugin_unread_models_entityconfigs', 'actor_types');

        // Like the plugin, only the first configuration of each entity is used
        $configs = [];
        $iterator = $this->db->request([
            'FROM'  => 'glpi_plugin_unread_models_entityconfigs',
            'ORDER' => 'id ASC',
        ]);
        foreach ($iterator as $config) {
            $configs[(int) $config['entities_id']] ??= $config;
        }

        foreach ($configs as $entities_id => $config) {
            $mode = self::MODES[(int) $config['mode']] ?? null;
            if ($mode === null) {
                // unknown value: the entity keeps the core default
                continue;
            }

            $entity = new Entity();
            if (!$entity->getFromDB($entities_id)) {
                // the entity has been deleted since
                continue;
            }

            $input = [
                'id'                => $entity->getID(),
                'unread_items_mode' => $mode,
            ];
            if ($mode !== Entity::CONFIG_PARENT) {
                // The core reads the actor types on the entity that defines the mode
                $input['unread_items_actor_types'] = $has_actor_types
                    ? $this->getActorTypes($entity, $configs)
                    // before the 1.2.0 version of the plugin, there was no setting: all the actors were notified
                    : [CommonITILActor::REQUESTER, CommonITILActor::ASSIGN, CommonITILActor::OBSERVER];
            }

            // The core validates the values, see Entity::handleUnreadItemsFields().
            // Without the system rights, the fields are dropped: the command runs without a user session.
            if (!Session::callAsSystem(static fn() => $entity->update($input))) {
                throw new MigrationException(
                    sprintf(
                        __('Unable to update %s "%s" (%d).'),
                        Entity::getTypeName(1),
                        $entity->getFriendlyName() ?: NOT_AVAILABLE,
                        $entity->getID(),
                    ),
                    'Update operation failed.'
                );
            }
            $this->result->markItemAsReused(Entity::class, $entity->getID());
        }

        return true;
    }

    /**
     * Actor types used by the plugin for the given entity, read like the plugin 1.2.4 and later versions do
     * (`EntityConfig::getUsedConfig('actor_types')`): an entity without configuration, with the -2 value
     * or with an inherited mode uses the actor types of its parent.
     *
     * @param array<int, array<string, mixed>> $configs Plugin configurations, by entity
     *
     * @return int[]
     */
    private function getActorTypes(Entity $entity, array $configs): array
    {
        $entities_id = $entity->getID();
        $value       = null;
        while (true) {
            $config = $configs[$entities_id] ?? null;
            $value  = $config['actor_types'] ?? null;
            $inherited = $config === null
                || (is_numeric($value) && (int) $value === Entity::CONFIG_PARENT)
                || ($entities_id !== 0 && (int) $config['mode'] === Entity::CONFIG_PARENT);

            $current = new Entity();
            if (!$inherited || $entities_id === 0 || !$current->getFromDB($entities_id)) {
                break;
            }
            $entities_id = (int) $current->fields['entities_id'];
        }

        // Value of the 1.2.0 version of the plugin: a single actor type
        if (is_numeric($value)) {
            return [(int) $value];
        }

        try {
            $actor_types = json_decode((string) $value, true);
        } catch (JsonException) {
            $actor_types = null;
        }

        // The plugin form saves strings (["1","3"]) and the plugin does not validate the values on save:
        // validated like Entity::handleUnreadItemsFields() does. Like the plugin, an empty or invalid value notifies nobody
        return is_array($actor_types)
            ? array_values(array_filter(
                array_map(static fn($actor_type) => filter_var($actor_type, FILTER_VALIDATE_INT), $actor_types),
                is_int(...)
            ))
            : [];
    }

    private function importUnreadItems(): bool
    {
        $this->db->insert(UnreadItem::getTable(), new QuerySubQuery([
            'SELECT' => [
                new QueryExpression('NULL', 'id'),
                'plugin.users_id',
                'plugin.parent_itemtype AS itemtype_parent',
                'plugin.parent_items_id AS items_id_parent',
                'plugin.itemtype',
                'plugin.items_id',
                'plugin.date',
                // the plugin column accepts NULL, not the core one
                QueryFunction::ifnull('plugin.flags', new QueryValue(0), 'flags'),
                new QueryExpression('0', 'is_read'),
            ],
            'FROM'      => 'glpi_plugin_unread_models_unreadmessages AS plugin',
            // the feature may have been enabled in the core before the migration: an item
            // already in the core, read or not, is more recent than the plugin one
            'LEFT JOIN' => [
                UnreadItem::getTable() . ' AS core' => [
                    'ON' => [
                        'core'   => 'items_id',
                        'plugin' => 'items_id',
                        [
                            'AND' => [
                                'core.itemtype' => new QueryIdentifier('plugin.itemtype'),
                                'core.users_id' => new QueryIdentifier('plugin.users_id'),
                            ],
                        ],
                    ],
                ],
            ],
            'WHERE'     => [
                // the read messages are not migrated
                'plugin.is_read'         => 0,
                'plugin.itemtype'        => UnreadItem::getSupportedTypes(),
                'plugin.parent_itemtype' => UnreadItem::getSupportedParentTypes(),
                'core.id'                => null,
            ],
        ]));

        $this->result->addMessage(
            MessageType::Success,
            sprintf(__('%1$d unread items migrated.'), $this->db->getAffectedRows())
        );

        return true;
    }
}
