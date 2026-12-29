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

namespace Glpi\Tests\CollabSpike;

use Doctrine\DBAL\Connection;
use Throwable;

/**
 * P0.4 spike: admission of editors under the per-room cap (D10, D19, D38).
 *
 * A slot belongs to a user and a tab. The cap counts distinct users holding a qualifying slot:
 * visible tab, a push or pull within 30 seconds, user activity within 30 minutes.
 */
final class Admission
{
    public const SLOTS = 'glpi_spike_collab_slots';
    public const RESERVATION = 30;
    public const IDLE = 1800;

    public int $cap = 5;
    private Connection $db;

    public function __construct()
    {
        global $DB;
        $this->db = $DB->getConnection();
    }

    public static function createSchema(): void
    {
        global $DB;
        self::dropSchema();
        $DB->getConnection()->executeStatement('CREATE TABLE ' . self::SLOTS . ' (
            knowbaseitems_id int unsigned NOT NULL,
            users_id int unsigned NOT NULL,
            tab varchar(64) NOT NULL,
            last_seen double NOT NULL,
            last_activity double NOT NULL,
            PRIMARY KEY (knowbaseitems_id, users_id, tab)
        ) ENGINE=InnoDB');
    }

    public static function dropSchema(): void
    {
        global $DB;
        $DB->getConnection()->executeStatement('DROP TABLE IF EXISTS ' . self::SLOTS);
    }

    /**
     * Join, or renewal by a visible and active tab.
     *
     * @return array{ok: true, scope: 'edit'}|array{ok: false, code: 'ROOM_FULL'}
     */
    public function admit(int $article_id, int $user, string $tab, float $now): array
    {
        return $this->locked($article_id, function () use ($article_id, $user, $tab, $now) {
            $others = (int) $this->db->fetchOne(
                'SELECT COUNT(DISTINCT users_id) FROM ' . self::SLOTS
                . ' WHERE knowbaseitems_id = ? AND users_id <> ? AND last_seen > ? AND last_activity > ?',
                [$article_id, $user, $now - self::RESERVATION, $now - self::IDLE]
            );
            if ($others >= $this->cap) {
                // A refused join leaves nothing behind, not even an expired slot of this tab.
                $this->remove($article_id, $user, $tab);
                return ['ok' => false, 'code' => 'ROOM_FULL'];
            }
            $this->db->executeStatement(
                'INSERT INTO ' . self::SLOTS . ' (knowbaseitems_id, users_id, tab, last_seen, last_activity) VALUES (?, ?, ?, ?, ?)'
                . ' ON DUPLICATE KEY UPDATE last_seen = VALUES(last_seen), last_activity = VALUES(last_activity)',
                [$article_id, $user, $tab, $now, $now]
            );
            return ['ok' => true, 'scope' => 'edit'];
        });
    }

    /**
     * Renewal by a hidden or idle tab (D38): no slot, a token that only allows Pull.
     *
     * @return array{ok: true, scope: 'pull'}
     */
    public function renewWithoutSlot(int $article_id, int $user, string $tab): array
    {
        return $this->locked($article_id, function () use ($article_id, $user, $tab) {
            $this->remove($article_id, $user, $tab);
            return ['ok' => true, 'scope' => 'pull'];
        });
    }

    /** A push or a pull of a visible tab keeps its slot; `$active` is true when the user typed or moved the cursor. */
    public function touch(int $article_id, int $user, string $tab, float $now, bool $active): void
    {
        $this->db->executeStatement(
            'UPDATE ' . self::SLOTS . ' SET last_seen = ?, last_activity = IF(?, ?, last_activity)'
            . ' WHERE knowbaseitems_id = ? AND users_id = ? AND tab = ?',
            [$now, (int) $active, $now, $article_id, $user, $tab]
        );
    }

    public function leave(int $article_id, int $user, string $tab): void
    {
        $this->remove($article_id, $user, $tab);
    }

    /** @return list<int> users holding a qualifying slot */
    public function editors(int $article_id, float $now): array
    {
        return array_map('intval', $this->db->fetchFirstColumn(
            'SELECT DISTINCT users_id FROM ' . self::SLOTS
            . ' WHERE knowbaseitems_id = ? AND last_seen > ? AND last_activity > ? ORDER BY users_id',
            [$article_id, $now - self::RESERVATION, $now - self::IDLE]
        ));
    }

    private function remove(int $article_id, int $user, string $tab): void
    {
        $this->db->executeStatement(
            'DELETE FROM ' . self::SLOTS . ' WHERE knowbaseitems_id = ? AND users_id = ? AND tab = ?',
            [$article_id, $user, $tab]
        );
    }

    private function locked(int $article_id, callable $callable): array
    {
        // The room row exists before the transaction and its lock is the first statement (D72).
        $this->db->executeStatement('INSERT IGNORE INTO ' . Relay::ROOMS . ' (knowbaseitems_id) VALUES (?)', [$article_id]);
        $this->db->beginTransaction();
        try {
            $this->db->fetchOne('SELECT id FROM ' . Relay::ROOMS . ' WHERE knowbaseitems_id = ? FOR UPDATE', [$article_id]);
            $result = $callable();
            $this->db->commit();
            return $result;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
