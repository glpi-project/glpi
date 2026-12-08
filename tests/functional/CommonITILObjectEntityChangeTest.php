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

namespace tests\units;

use Change;
use CommonITILObject;
use Entity;
use Glpi\Tests\DbTestCase;
use Glpi\Tests\RuleBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use Problem;
use Rule;
use RuleChange;
use RuleCommonITILObject;
use RuleProblem;
use Session;
use Ticket;

/**
 * Entity change of open ITIL objects: the target entity must be accessible to the user.
 */
class CommonITILObjectEntityChangeTest extends DbTestCase
{
    #[DataProvider('itilClassProvider')]
    public function testMoveOpenItilToAnotherEntity(string $itil_class): void
    {
        // --- arrange ---
        $itil = $this->createOpenItil($itil_class, '_test_child_1');
        $new_entities_id = getItemByTypeName(Entity::class, '_test_child_2')->getID();
        assert((new $itil_class())->can($itil->getID(), UPDATE), 'Update right on the item is required: only the target entity access must decide');
        assert(Session::haveAccessToEntity($new_entities_id), 'Target entity access is required: the move must be allowed');

        // --- act ---
        $itil->update(['id' => $itil->getID(), 'entities_id' => $new_entities_id]);

        // --- assert ---
        $this->assertSame($new_entities_id, $this->reloadItem($itil)->fields['entities_id'], 'Entity should be changed');
    }

    #[DataProvider('itilClassProvider')]
    public function testMoveOpenItilToEntityWithoutAccess(string $itil_class): void
    {
        // --- arrange ---
        $itil = $this->createOpenItil($itil_class, '_test_child_1');
        $initial_entities_id = $itil->fields['entities_id'];
        $new_entities_id = $this->getTestRootEntity(true);
        $this->setEntity('_test_child_1', false);
        assert((new $itil_class())->can($itil->getID(), UPDATE), 'Update right on the item is required: only the target entity access must block the move');
        assert(!Session::haveAccessToEntity($new_entities_id), 'Parent entity must not be accessible: only the active entity is');

        // --- act ---
        $itil->update(['id' => $itil->getID(), 'entities_id' => $new_entities_id]);

        // --- assert ---
        $this->assertSame($initial_entities_id, $this->reloadItem($itil)->fields['entities_id'], 'Entity should not be changed');
    }

    #[DataProvider('itilClassProvider')]
    public function testMoveOpenItilToNonexistentEntity(string $itil_class): void
    {
        // --- arrange ---
        $itil = $this->createOpenItil($itil_class, '_test_child_1');
        $initial_entities_id = $itil->fields['entities_id'];
        $new_entities_id = 999999;
        $this->setEntity('_test_child_1', false);
        assert((new $itil_class())->can($itil->getID(), UPDATE), 'Update right on the item is required: only the target entity must block the move');
        assert(!(new Entity())->getFromDB($new_entities_id), 'Target entity must not exist');

        // --- act ---
        $itil->update(['id' => $itil->getID(), 'entities_id' => $new_entities_id]);

        // --- assert ---
        $this->assertSame($initial_entities_id, $this->reloadItem($itil)->fields['entities_id'], 'Entity should not be changed');
    }

    /**
     * Moving an open change or problem to an accessible entity applies the update rules of the target entity.
     *
     * Witness of testMoveOpenItilToEntityWithoutAccessDoesNotApplyTargetEntityRules: the rule does apply when the move is allowed.
     *
     * @param class-string<CommonITILObject> $itil_class
     * @param class-string<RuleCommonITILObject> $rule_class
     */
    #[DataProvider('itilWithRuleClassProvider')]
    public function testMoveOpenItilToAnotherEntityAppliesTargetEntityRules(string $itil_class, string $rule_class): void
    {
        // --- arrange ---
        $itil = $this->createOpenItil($itil_class, '_test_child_1');
        $new_entities_id = getItemByTypeName(Entity::class, '_test_child_2')->getID();
        $new_urgency = 5;
        $this->createTargetEntityUrgencyRule($rule_class, $new_entities_id, $new_urgency);
        assert((int) $itil->fields['urgency'] !== $new_urgency, 'The item urgency must differ from the one set by the rule, otherwise the rule effect cannot be seen');
        assert(Session::haveAccessToEntity($new_entities_id), 'Target entity access is required: the move must be allowed');

        // --- act ---
        $itil->update(['id' => $itil->getID(), 'entities_id' => $new_entities_id]);

        // --- assert ---
        $itil = $this->reloadItem($itil);
        $this->assertSame($new_entities_id, $itil->fields['entities_id'], 'Entity should be changed');
        $this->assertSame($new_urgency, (int) $itil->fields['urgency'], 'The update rule of the target entity should be applied');
    }

    /**
     * A refused move of an open change or problem to an entity without access does not apply the update rules of that entity.
     *
     * The rules were selected with the submitted entity before the move was refused: the item stayed in its entity but got the fields set by a rule of the target entity.
     *
     * @param class-string<CommonITILObject> $itil_class
     * @param class-string<RuleCommonITILObject> $rule_class
     */
    #[DataProvider('itilWithRuleClassProvider')]
    public function testMoveOpenItilToEntityWithoutAccessDoesNotApplyTargetEntityRules(string $itil_class, string $rule_class): void
    {
        // --- arrange ---
        $itil = $this->createOpenItil($itil_class, '_test_child_1');
        $initial_entities_id = $itil->fields['entities_id'];
        $initial_urgency = (int) $itil->fields['urgency'];
        $new_entities_id = getItemByTypeName(Entity::class, '_test_child_2')->getID();
        $new_urgency = 5;
        $this->createTargetEntityUrgencyRule($rule_class, $new_entities_id, $new_urgency);
        $this->setEntity('_test_child_1', false);
        assert($initial_urgency !== $new_urgency, 'The item urgency must differ from the one set by the rule, otherwise the rule effect cannot be seen');
        assert((new $itil_class())->can($itil->getID(), UPDATE), 'Update right on the item is required: only the target entity access must block the move');
        assert(!Session::haveAccessToEntity($new_entities_id), 'Target entity must not be accessible: only the active entity is');

        // --- act ---
        $itil->update(['id' => $itil->getID(), 'entities_id' => $new_entities_id]);

        // --- assert ---
        $itil = $this->reloadItem($itil);
        $this->assertSame($initial_entities_id, $itil->fields['entities_id'], 'Entity should not be changed');
        $this->assertSame($initial_urgency, (int) $itil->fields['urgency'], 'The update rule of the refused target entity should not be applied');
    }

    public static function itilClassProvider(): iterable
    {
        yield Ticket::class => ['itil_class' => Ticket::class];
        yield Change::class => ['itil_class' => Change::class];
        yield Problem::class => ['itil_class' => Problem::class];
    }

    public static function itilWithRuleClassProvider(): iterable
    {
        yield Change::class => ['itil_class' => Change::class, 'rule_class' => RuleChange::class];
        yield Problem::class => ['itil_class' => Problem::class, 'rule_class' => RuleProblem::class];
    }

    /**
     * Update rule defined in the target entity only (not recursive), triggered by a move to this entity.
     *
     * @param class-string<RuleCommonITILObject> $rule_class
     */
    private function createTargetEntityUrgencyRule(string $rule_class, int $entities_id, int $urgency): void
    {
        $rule_builder = new RuleBuilder(__FUNCTION__, $rule_class);
        $rule_builder->setEntity($entities_id)
            ->setIsRecursive(0)
            ->setCondtion(RuleCommonITILObject::ONUPDATE)
            ->addCriteria('entities_id', Rule::PATTERN_IS, $entities_id)
            ->addAction('assign', 'urgency', $urgency);
        $this->createRule($rule_builder);
    }

    /**
     * @param class-string<CommonITILObject> $itil_class
     */
    private function createOpenItil(string $itil_class, string $entity_name): CommonITILObject
    {
        assert(is_a($itil_class, CommonITILObject::class, true), 'Only CommonITILObject class is allowed in ' . __FUNCTION__);

        $this->login();

        return $this->createItem($itil_class, [
            'entities_id' => getItemByTypeName(Entity::class, $entity_name)->getID(),
        ] + $this->getMinimalCreationInput($itil_class));
    }
}
