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

-- Tables of the 1.3.0 version of the Unread plugin

CREATE TABLE `glpi_plugin_unread_models_entityconfigs` (
  `id`          int unsigned NOT NULL AUTO_INCREMENT,
  `entities_id` int unsigned NOT NULL DEFAULT '0',
  `mode`        int NOT NULL DEFAULT '-2',
  `actor_types` TEXT,
  PRIMARY KEY (`id`),
  KEY `entities_id` (`entities_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;

CREATE TABLE `glpi_plugin_unread_models_unreadmessages` (
  `id`              int unsigned NOT NULL AUTO_INCREMENT,
  `users_id`        int unsigned NOT NULL DEFAULT '0',
  `parent_itemtype` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `parent_items_id` int unsigned NOT NULL DEFAULT '0',
  `itemtype`        varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `items_id`        int unsigned NOT NULL DEFAULT '0',
  `date`            timestamp NOT NULL,
  `flags`           int unsigned DEFAULT '0',
  `is_read`         tinyint DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `users_id`       (`users_id`),
  KEY `item`           (`itemtype`,`items_id`),
  KEY `items_id`       (`items_id`),
  KEY `parent_item`    (`parent_itemtype`,`parent_items_id`),
  KEY `parent_items_id`(`parent_items_id`),
  KEY `is_read`        (`is_read`),
  KEY `date`           (`date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
