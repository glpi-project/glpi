--
-- ---------------------------------------------------------------------
--
-- GLPI - Gestionnaire Libre de Parc Informatique
--
-- http://glpi-project.org
--
-- @copyright 2015-2026 Teclib' and contributors.
-- @licence   https://www.gnu.org/licenses/gpl-3.0.html
--
-- ---------------------------------------------------------------------
--
-- LICENSE
--
-- This file is part of GLPI.
--
-- This program is free software: you can redistribute it and/or modify
-- it under the terms of the GNU General Public License as published by
-- the Free Software Foundation, either version 3 of the License, or
-- (at your option) any later version.
--
-- This program is distributed in the hope that it will be useful,
-- but WITHOUT ANY WARRANTY; without even the implied warranty of
-- MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
-- GNU General Public License for more details.
--
-- You should have received a copy of the GNU General Public License
-- along with this program.  If not, see <https://www.gnu.org/licenses/>.
--
-- ---------------------------------------------------------------------
--

-- Plugin modes: -2 inherited, 1 disabled, 2 global, 3 per user
-- Plugin actor types: 1 requester, 2 technician, 3 observer

INSERT INTO `glpi_plugin_unread_models_entityconfigs` (`entities_id`, `mode`, `actor_types`) VALUES
(0, 3, '["2","3"]');

-- Inherited mode and actor types
INSERT INTO `glpi_plugin_unread_models_entityconfigs` (`entities_id`, `mode`, `actor_types`)
SELECT `id`, -2, '-2' FROM `glpi_entities` WHERE `name` = '_test_root_entity';

-- Two configurations: the plugin only reads the first one
INSERT INTO `glpi_plugin_unread_models_entityconfigs` (`entities_id`, `mode`, `actor_types`)
SELECT `id`, 2, '[]' FROM `glpi_entities` WHERE `name` = '_test_child_1';
INSERT INTO `glpi_plugin_unread_models_entityconfigs` (`entities_id`, `mode`, `actor_types`)
SELECT `id`, 1, '[1]' FROM `glpi_entities` WHERE `name` = '_test_child_1';

-- Single actor type stored by the 1.2.0 version of the plugin
INSERT INTO `glpi_plugin_unread_models_entityconfigs` (`entities_id`, `mode`, `actor_types`)
SELECT `id`, 3, '1' FROM `glpi_entities` WHERE `name` = '_test_child_2';

-- Per user mode with the actor types of the parent entity, itself inheriting from the root entity
INSERT INTO `glpi_plugin_unread_models_entityconfigs` (`entities_id`, `mode`, `actor_types`)
SELECT `id`, 3, '-2' FROM `glpi_entities` WHERE `name` = '_test_child_3';

-- Deleted entity and unknown mode: ignored
INSERT INTO `glpi_plugin_unread_models_entityconfigs` (`entities_id`, `mode`, `actor_types`) VALUES
(999999, 3, '[1]');

INSERT INTO `glpi_plugin_unread_models_unreadmessages`
    (`users_id`, `parent_itemtype`, `parent_items_id`, `itemtype`, `items_id`, `date`, `flags`, `is_read`)
VALUES
-- Migrated
(2, 'Ticket', 100, 'ITILFollowup', 1001, '2026-01-02 10:00:00', 0, 0),
(4, 'Ticket', 100, 'ITILFollowup', 1001, '2026-01-02 10:00:00', 0, 0),
(4, 'Ticket', 100, 'TicketValidation', 1002, '2026-01-02 11:00:00', 1, 0),
(4, 'Change', 200, 'ChangeTask', 2001, '2026-01-03 10:00:00', NULL, 0),
(0, 'Problem', 300, 'ITILSolution', 3001, '2026-01-04 10:00:00', 0, 0),
-- Already read: not migrated
(2, 'Ticket', 100, 'ITILFollowup', 1003, '2026-01-02 12:00:00', 0, 1),
-- Not supported by the core: not migrated
(2, 'PluginFooBar', 400, 'ITILFollowup', 4001, '2026-01-05 10:00:00', 0, 0),
(2, 'Ticket', 100, 'PluginFooItem', 1004, '2026-01-02 13:00:00', 0, 0),
-- Already in the core, read or not: not migrated again
(2, 'Ticket', 101, 'ITILFollowup', 1101, '2026-01-06 10:00:00', 0, 0),
(2, 'Ticket', 101, 'ITILFollowup', 1102, '2026-01-06 11:00:00', 0, 0);
