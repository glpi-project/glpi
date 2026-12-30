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

namespace Glpi\Form\Export\Context;

use CommonDBTM;
use CommonTreeDropdown;
use Entity;
use Glpi\Form\Comment;
use Glpi\Form\Export\Specification\DataRequirementSpecification;
use Glpi\Form\Question;
use Glpi\Form\Section;
use Glpi\Toolbox\MapperInterface;
use InvalidArgumentException;
use LogicException;
use Override;
use User;

final class DatabaseMapper implements MapperInterface
{
    // Store itemtype => [name => id] relations.
    /** @var array<string, array<string, int>> $values */
    private array $values = [];

    /** @var array<int> $entities_restrictions */
    private array $entities_restrictions;

    public function __construct(array $entities_restrictions)
    {
        if ($entities_restrictions === []) {
            throw new InvalidArgumentException("Must specify at least one entity");
        }

        $this->entities_restrictions = $entities_restrictions;
    }

    #[Override]
    public function addMappedItem(string $itemtype, string|int $key, int $id): void
    {
        if (!$this->isValidItemtype($itemtype)) {
            return;
        }

        // Ignore entities that are not allowed, as the replacements submitted by
        // the user must not be trusted
        if (
            $itemtype === Entity::class
            && !in_array($id, $this->entities_restrictions)
        ) {
            return;
        }

        if (!isset($this->values[$itemtype])) {
            $this->values[$itemtype] = [];
        }

        $this->values[$itemtype][$key] = $id;
    }

    #[Override]
    public function getItemId(string $itemtype, string|int $key): int
    {
        if (!$this->contextExist($itemtype, $key)) {
            // Can't recover from this point, it is the serializer
            // responsability to validate that all requirements are found in the
            // context before attempting to import the forms.
            throw new LogicException("Unknown item: {$itemtype}::{$key}");
        }

        return $this->values[$itemtype][$key];
    }

    /**
     * Unlike `getItemId()`, questions, sections and comments are not assumed
     * to be mapped.
     */
    public function tryGetItemId(string $itemtype, string|int $key): ?int
    {
        return $this->values[$itemtype][$key] ?? null;
    }

    /** @param DataRequirementSpecification[] $data_requirements */
    public function validateRequirements(array $data_requirements): bool
    {
        foreach ($data_requirements as $requirement) {
            $itemtype = $requirement->itemtype;
            $name = $requirement->name;

            if (!$this->contextExist($itemtype, $name)) {
                return false;
            }
        }

        return true;
    }

    /** @param DataRequirementSpecification[] $data_requirements */
    public function mapExistingItemsForRequirements(
        array $data_requirements
    ): bool {
        foreach ($data_requirements as $requirement) {
            $itemtype = $requirement->itemtype;
            $name = $requirement->name;

            // Skip if already defined
            if ($this->contextExist($itemtype, $name)) {
                continue;
            }

            // Skip if invalid type
            if (!$this->isValidItemtype($itemtype)) {
                continue;
            }

            // Try to find exactly one item
            $item = $this->tryTofindOneRowByName($itemtype, $name);
            if ($item === null) {
                continue;
            }

            $this->addMappedItem($itemtype, $name, $item['id']);
        }

        return true;
    }

    private function isValidItemtype(string $itemtype): bool
    {
        return is_a($itemtype, CommonDBTM::class, true);
    }

    private function contextExist(string $itemtype, string $name): bool
    {
        if (
            $itemtype === Question::class
            || $itemtype === Comment::class
            || $itemtype === Section::class
        ) {
            return true;
        }

        return isset($this->values[$itemtype][$name]);
    }

    private function tryTofindOneRowByName(string $itemtype, string $name): ?array
    {
        if (!$this->isValidItemtype($itemtype)) {
            throw new InvalidArgumentException();
        }

        $item = getItemForItemtype($itemtype);
        if ($item === false) {
            throw new InvalidArgumentException();
        }

        if ($item instanceof CommonTreeDropdown) {
            return $this->findOneRow($item, ['completename' => $name]);
        }

        if ($item instanceof User) {
            // Users without a real name are exported using their login, look
            // for it first so that another user displayed with the same name
            // does not make it ambiguous
            return $this->findOneRow($item, ['name' => $name])
                ?? $this->findOneRow($item, $this->getUserFriendlyNameCriteria($name));
        }

        return $this->findOneRow($item, ['name' => $name]);
    }

    /**
     * @param array<mixed> $condition
     * @return array<string, mixed>|null
     */
    private function findOneRow(CommonDBTM $item, array $condition): ?array
    {
        global $DB;

        $query = [
            'FROM' => $item::getTable(),
        ];

        // Check entities
        if ($item->isEntityAssign()) {
            $entities_restrictions = getEntitiesRestrictCriteria(
                $item::getTable(),
                value: $this->entities_restrictions
            );
            $condition[] = $entities_restrictions;
        }
        $query['WHERE'] = $condition;

        // Find item
        $rows = $DB->request($query);
        $rows = iterator_to_array($rows);
        if (count($rows) !== 1) {
            return null;
        }
        return current($rows);
    }

    /**
     * Users with a real name are exported using their friendly name, which is
     * their real name followed or preceded by their first name (depending on
     * the names format preference of the exporting user).
     *
     * As both names may contain spaces, every split of the name on a space is
     * tried, so that the criteria only rely on the indexed name columns.
     *
     * @return array<mixed>
     */
    private function getUserFriendlyNameCriteria(string $name): array
    {
        $criteria = [
            [
                'realname' => $name,
                'OR' => [
                    ['firstname' => null],
                    ['firstname' => ''],
                ],
            ],
        ];

        $parts = explode(' ', $name);
        $nb_parts = count($parts);
        for ($i = 1; $i < $nb_parts; $i++) {
            $before = implode(' ', array_slice($parts, 0, $i));
            $after = implode(' ', array_slice($parts, $i));
            if ($before === '' || $after === '') {
                continue;
            }

            $criteria[] = ['realname' => $before, 'firstname' => $after];
            $criteria[] = ['firstname' => $before, 'realname' => $after];
        }

        return ['OR' => $criteria];
    }

    /**
     * Get requirements with invalid context.
     *
     * @param DataRequirementSpecification[] $data_requirements
     * @return DataRequirementSpecification[]
     */
    public function getInvalidRequirements(array $data_requirements): array
    {
        $invalid_requirements = [];

        foreach ($data_requirements as $requirement) {
            $itemtype = $requirement->itemtype;
            $name = $requirement->name;

            if (!$this->contextExist($itemtype, $name)) {
                $invalid_requirements[] = $requirement;
            }
        }

        return $invalid_requirements;
    }
}
