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

/**
 * @var DBmysql $DB
 * @var Migration $migration
 */
$default_charset = DBConnection::getDefaultCharset();
$default_collation = DBConnection::getDefaultCollation();
$default_key_sign = DBConnection::getDefaultPrimaryKeySignOption();

$migration->addField('glpi_knowbaseitems', 'content_version', "int unsigned NOT NULL DEFAULT '1'");
$migration->addField('glpi_knowbaseitemtranslations', 'content_version', "int unsigned NOT NULL DEFAULT '1'");

if (!$DB->tableExists('glpi_knowbases_collaborations_rooms')) {
    $query = "CREATE TABLE `glpi_knowbases_collaborations_rooms` (
        `id` int {$default_key_sign} NOT NULL AUTO_INCREMENT,
        `knowbaseitems_id` int {$default_key_sign} NOT NULL,
        `language` varchar(10) NOT NULL DEFAULT '',
        `generation` int unsigned NOT NULL DEFAULT '1',
        `last_sequence` int NOT NULL DEFAULT '-1',
        `last_save_sequence` int NOT NULL DEFAULT '0',
        `room_content_version` int unsigned NOT NULL DEFAULT '0',
        `state` varchar(16) NOT NULL DEFAULT 'active',
        `stored_bytes` int unsigned NOT NULL DEFAULT '0',
        `date_generation` timestamp NULL DEFAULT NULL,
        `restart_grace_end` timestamp NULL DEFAULT NULL,
        `last_restart_key` varchar(64) DEFAULT NULL,
        `users_id_last_restart` int {$default_key_sign} NOT NULL DEFAULT '0',
        `last_restart_tab` varchar(64) DEFAULT NULL,
        `last_restart_result` json,
        `date_creation` timestamp NULL DEFAULT NULL,
        `date_mod` timestamp NULL DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `unicity` (`knowbaseitems_id`,`language`),
        KEY `users_id_last_restart` (`users_id_last_restart`),
        KEY `date_creation` (`date_creation`),
        KEY `date_mod` (`date_mod`)
      ) ENGINE=InnoDB DEFAULT CHARSET={$default_charset} COLLATE={$default_collation} ROW_FORMAT=DYNAMIC";
    $DB->doQuery($query);
}

if (!$DB->tableExists('glpi_knowbases_collaborations_updates')) {
    $query = "CREATE TABLE `glpi_knowbases_collaborations_updates` (
        `id` bigint {$default_key_sign} NOT NULL AUTO_INCREMENT,
        `knowbases_collaborations_rooms_id` int {$default_key_sign} NOT NULL,
        `generation` int unsigned NOT NULL,
        `sequence` int unsigned NOT NULL,
        `protocol_version` smallint unsigned NOT NULL,
        `kind` varchar(16) NOT NULL,
        `control_type` varchar(32) DEFAULT NULL,
        `payload` mediumblob,
        `control` json,
        `payload_bytes` int unsigned NOT NULL DEFAULT '0',
        `users_id` int {$default_key_sign} NOT NULL DEFAULT '0',
        `tab` varchar(64) NOT NULL,
        `content_version` int unsigned DEFAULT NULL,
        `save_key` varchar(64) DEFAULT NULL,
        `request_fingerprint` char(64) DEFAULT NULL,
        `date` timestamp NULL DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `unicity` (`knowbases_collaborations_rooms_id`,`generation`,`sequence`),
        KEY `save_key` (`knowbases_collaborations_rooms_id`,`generation`,`users_id`,`tab`,`save_key`),
        KEY `users_id` (`users_id`)
      ) ENGINE=InnoDB DEFAULT CHARSET={$default_charset} COLLATE={$default_collation} ROW_FORMAT=DYNAMIC";
    $DB->doQuery($query);
}

if (!$DB->tableExists('glpi_knowbases_collaborations_presences')) {
    $query = "CREATE TABLE `glpi_knowbases_collaborations_presences` (
        `id` int {$default_key_sign} NOT NULL AUTO_INCREMENT,
        `knowbases_collaborations_rooms_id` int {$default_key_sign} NOT NULL,
        `generation` int unsigned NOT NULL,
        `users_id` int {$default_key_sign} NOT NULL,
        `tab` varchar(64) NOT NULL,
        `display_name` varchar(255) NOT NULL DEFAULT '',
        `is_admitted` tinyint NOT NULL DEFAULT '0',
        `is_visible` tinyint NOT NULL DEFAULT '0',
        `cursor_state` json,
        `date_last_activity` timestamp NULL DEFAULT NULL,
        `date_last_seen` timestamp NULL DEFAULT NULL,
        `date_expiration` timestamp NULL DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `unicity` (`knowbases_collaborations_rooms_id`,`generation`,`users_id`,`tab`),
        KEY `users_id` (`users_id`),
        KEY `date_expiration` (`date_expiration`)
      ) ENGINE=InnoDB DEFAULT CHARSET={$default_charset} COLLATE={$default_collation} ROW_FORMAT=DYNAMIC";
    $DB->doQuery($query);
}
