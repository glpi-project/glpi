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

namespace Glpi\Tests;

use CommonITILActor;
use CommonITILObject;
use Entity;
use Glpi\Urgency;
use Group;
use ITILCategory;
use ITILTemplate;
use ITILTemplatePredefinedField;
use ITILTemplateReadonlyField;
use Psr\Log\LogLevel;
use Session;
use Ticket;
use User;

abstract class AbstractITILTemplateReadonlyFieldTest extends DbTestCase
{
    abstract public function getITILClass(): CommonITILObject;

    /**
     * Helper to create a template and a category associated with it.
     *
     * @param array $readonly   Array of field names to be readonly.
     * @param array $predefined Array of predefined field values.
     *
     * @return int The ID of the created category.
     */
    protected function createTemplateAndCategory(array $readonly = [], array $predefined = []): int
    {
        $itil_object = $this->getITILClass();
        $template_id = $this->createTemplate($readonly, $predefined);

        // Create Category and associate template
        $category = new ITILCategory();
        $cat_id = $category->add(['name' => 'test_cat_' . mt_rand(), 'entities_id' => 0, 'is_recursive' => 1]);
        $this->assertGreaterThan(0, $cat_id, 'Category creation failed');

        $type = null;
        if ($itil_object instanceof Ticket) {
            $type = Ticket::INCIDENT_TYPE;
        } else {
            // For Change and Problem, the template is not type-specific in the same way.
            $type = true;
        }
        $template_field_name = $itil_object->getTemplateFieldName($type);

        $category->update([
            'id' => $cat_id,
            $template_field_name => $template_id,
        ]);

        return $cat_id;
    }

    /**
     * Helper to create a template.
     *
     * @param array $readonly   Array of field names to be readonly.
     * @param array $predefined Array of predefined field values.
     *
     * @return int The ID of the created template.
     */
    protected function createTemplate(array $readonly = [], array $predefined = []): int
    {
        $itil_object = $this->getITILClass();
        $itil_type = $itil_object->getType();

        // Create Template
        $template_class = $itil_type . 'Template';
        $template = new $template_class();
        $this->assertInstanceOf(ITILTemplate::class, $template);

        $template_input = [
            'name'        => 'test_template_' . mt_rand(),
            'is_active'   => 1,
            'entities_id' => 0,
            'is_recursive' => 1,
        ];
        $template_id = $template->add($template_input);
        $this->assertGreaterThan(0, $template_id, 'Template creation failed');

        // Add Readonly Fields
        if (!empty($readonly)) {
            $readonly_field_class = $itil_type . 'TemplateReadonlyField';
            $readonly_field = new $readonly_field_class();
            $this->assertInstanceOf(ITILTemplateReadonlyField::class, $readonly_field);

            $foreign_key_field = $readonly_field::$items_id;

            foreach ($readonly as $field_name) {
                $result = $readonly_field->add([
                    $foreign_key_field => $template_id,
                    'num'              => $this->getIdFromSearchOptions($field_name),
                ]);
                $this->assertNotFalse($result, "Failed to add readonly field '$field_name'");
            }
        }

        // Add Predefined Fields
        if (!empty($predefined)) {
            $predefined_field_class = $itil_type . 'TemplatePredefinedField';
            $predefined_field = new $predefined_field_class();
            $this->assertInstanceOf(ITILTemplatePredefinedField::class, $predefined_field);

            $foreign_key_field = $predefined_field::$items_id;

            foreach ($predefined as $field_name => $field_value) {
                $result = $predefined_field->add([
                    $foreign_key_field => $template_id,
                    'num'            => $this->getIdFromSearchOptions($field_name),
                    'value'          => $field_value,
                ]);
                $this->assertNotFalse($result, "Failed to add predefined field '$field_name'");
            }
        }

        return $template_id;
    }

    private function setEntityTemplate(int $entities_id, int $template_id): void
    {
        $template_field = getForeignKeyFieldForItemType($this->getITILClass()::getTemplateClass());
        $this->updateItem(Entity::class, $entities_id, [$template_field => $template_id]);
    }

    protected function getIdFromSearchOptions(string $field): ?string
    {
        $item = $this->getITILClass();
        foreach ($item->getSearchOptionsMain() as $option) {
            if (isset($option['field']) && $option['field'] === $field) {
                return (string) $option['id'];
            }
        }

        // actor fields have no matching search option
        $num = array_search($field, $item::getTemplateClass()::getAllowedFields(), true);

        return $num === false ? null : (string) $num;
    }

    private function getItilObjectInput(int $category_id): array
    {
        $itil_object = $this->getITILClass();
        $input = $this->getMinimalCreationInput($itil_object::class) + ['itilcategories_id' => $category_id];
        if ($itil_object instanceof Ticket) {
            // the category template of a ticket depends on its type
            $input['type'] = Ticket::INCIDENT_TYPE;
        }

        return $input;
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->login();
    }

    public function testHandleReadonlyFieldsWithNoTemplate(): void
    {
        $itil_object = $this->getITILClass();
        $input = [
            'urgency'           => Urgency::LOW->value,
            'name'              => 'Some content',
            'status'            => CommonITILObject::INCOMING,
            'entities_id'       => 0,
        ];
        if ($itil_object instanceof Ticket) {
            $input['type'] = Ticket::INCIDENT_TYPE;
        }

        $processed_input = $itil_object->enforceReadonlyFields($input, true);

        $this->assertEquals(Urgency::LOW->value, $processed_input['urgency']);
        $this->assertEquals('Some content', $processed_input['name']);
    }

    public function testHandleReadonlyFieldsOnAddWithPredefined(): void
    {
        $cat_id = $this->createTemplateAndCategory(['urgency'], ['urgency' => Urgency::HIGH->value]);

        $itil_object = $this->getITILClass();
        $input = [
            'urgency'           => Urgency::LOW->value,
            'name'              => 'Some content',
            'status'            => CommonITILObject::INCOMING,
            'itilcategories_id' => $cat_id,
            'entities_id'       => 0,
        ];
        if ($itil_object instanceof Ticket) {
            $input['type'] = Ticket::INCIDENT_TYPE;
        }

        $processed_input = $itil_object->enforceReadonlyFields($input, true);

        $this->assertEquals(Urgency::HIGH->value, $processed_input['urgency']);
        $this->assertEquals('Some content', $processed_input['name']);
    }

    public function testHandleReadonlyFieldsOnAddWithoutPredefined(): void
    {
        $cat_id = $this->createTemplateAndCategory(['urgency']);

        $itil_object = $this->getITILClass();
        $input = [
            'urgency'           => Urgency::LOW->value,
            'name'              => 'Some content',
            'status'            => CommonITILObject::INCOMING,
            'itilcategories_id' => $cat_id,
            'entities_id'       => 0,
        ];
        if ($itil_object instanceof Ticket) {
            $input['type'] = Ticket::INCIDENT_TYPE;
        }

        $processed_input = $itil_object->enforceReadonlyFields($input, true);

        $this->assertArrayNotHasKey('urgency', $processed_input); // Default value
        $this->assertEquals('Some content', $processed_input['name']);
    }

    public function testHandleReadonlyFieldsOnUpdateWithExistingValue(): void
    {
        $cat_id = $this->createTemplateAndCategory(['urgency']);

        $itil_object = $this->getITILClass();
        $add_input = [
            'name'              => 'Initial content',
            'status'            => CommonITILObject::ASSIGNED,
            'itilcategories_id' => $cat_id,
            'entities_id'       => 0,
        ];
        if ($itil_object instanceof Ticket) {
            $add_input['type'] = Ticket::INCIDENT_TYPE;
        }
        $item_id = $itil_object->add($add_input);
        $this->assertGreaterThan(0, $item_id);

        $itil_object->getFromDB($item_id);

        $update_input = [
            'id'      => $item_id,
            'urgency' => Urgency::HIGH->value,
            'name'    => 'Updated content',
            'status'  => CommonITILObject::ASSIGNED,
            'itilcategories_id' => $cat_id,
            'entities_id'       => 0,
        ];
        if ($itil_object instanceof Ticket) {
            $update_input['type'] = Ticket::INCIDENT_TYPE;
        }

        $processed_input = $itil_object->enforceReadonlyFields($update_input);

        $this->assertEquals(Urgency::MEDIUM->value, $processed_input['urgency']);
        $this->assertEquals('Updated content', $processed_input['name']);
    }

    public function testHandleReadonlyFieldsOnUpdateWithoutExistingValue(): void
    {
        $cat_id = $this->createTemplateAndCategory(['urgency']);

        $itil_object = $this->getITILClass();
        $add_input = [
            'name'              => 'Initial content',
            'status'            => CommonITILObject::ASSIGNED,
            'itilcategories_id' => $cat_id,
            'entities_id'       => 0,
        ];
        if ($itil_object instanceof Ticket) {
            $add_input['type'] = Ticket::INCIDENT_TYPE;
        }
        $item_id = $itil_object->add($add_input);
        $this->assertGreaterThan(0, $item_id);

        $itil_object->getFromDB($item_id);

        $update_input = [
            'id'      => $item_id,
            'urgency' => Urgency::LOW->value,
            'name'    => 'Updated content',
            'status'  => CommonITILObject::ASSIGNED,
            'itilcategories_id' => $cat_id,
            'entities_id'       => 0,
        ];
        if ($itil_object instanceof Ticket) {
            $update_input['type'] = Ticket::INCIDENT_TYPE;
        }

        $processed_input = $itil_object->enforceReadonlyFields($update_input);

        $this->assertEquals(Urgency::MEDIUM->value, $processed_input['urgency']); // Default value
        $this->assertEquals('Updated content', $processed_input['name']);
    }

    /**
     * Update using `_users_id_assign`
     */
    public function testUpdateReadonlyAssigneeThroughHistoricalKeyIsIgnored(): void
    {
        // --- arrange ---
        $itil_object = $this->getITILClass();
        $category_id = $this->createTemplateAndCategory(['_users_id_assign']);
        $item = $this->createItem($itil_object::class, $this->getItilObjectInput($category_id));
        $new_assignee_id = getItemByTypeName(User::class, 'tech')->getID();
        assert(!$item->isUser(CommonITILActor::ASSIGN, $new_assignee_id), 'the user must not be assigned before the update');

        $new_name = 'Updated name';

        // --- act ---
        $input = $item->enforceReadonlyFields(['id' => $item->getID(), 'name' => $new_name, '_users_id_assign' => $new_assignee_id]);
        $this->updateItem($itil_object::class, $item->getID(), $input);

        // --- assert ---
        $item = $this->reloadItem($item);
        $this->assertFalse($item->isUser(CommonITILActor::ASSIGN, $new_assignee_id));
    }

    /**
     * Update using `_additional_assigns`
     */
    public function testAddReadonlyAssigneeThroughAdditionalKey(): void
    {
        // --- arrange ---
        $itil_object = $this->getITILClass();
        $category_id = $this->createTemplateAndCategory(['_users_id_assign']);
        $item = $this->createItem($itil_object::class, $this->getItilObjectInput($category_id));
        $new_assignee_id = getItemByTypeName(User::class, 'tech')->getID();
        assert(!$item->isUser(CommonITILActor::ASSIGN, $new_assignee_id), 'the user must not be assigned before the update');

        $new_name = 'Updated name';

        // --- act ---
        $input = $item->enforceReadonlyFields(['id' => $item->getID(), 'name' => $new_name, '_additional_assigns' => [$new_assignee_id]]);
        $this->updateItem($itil_object::class, $item->getID(), $input);

        // --- assert ---
        $item = $this->reloadItem($item);
        $this->assertFalse($item->isUser(CommonITILActor::ASSIGN, $new_assignee_id));
    }

    /**
     * Update using `_actors`
     */
    public function testAddReadonlyObserverThroughActors(): void
    {
        // --- arrange ---
        $itil_object = $this->getITILClass();
        $category_id = $this->createTemplateAndCategory(['_users_id_observer']);
        $item = $this->createItem($itil_object::class, $this->getItilObjectInput($category_id));
        $new_observer_id = getItemByTypeName(User::class, 'tech')->getID();
        assert(!$item->isUser(CommonITILActor::OBSERVER, $new_observer_id), 'the user must not be an observer before the update');

        $new_name = 'Updated name';

        // --- act ---
        $input = $item->enforceReadonlyFields([
            'id'      => $item->getID(),
            'name'    => $new_name,
            '_actors' => [
                'requester' => [],
                'observer'  => [['itemtype' => User::class, 'items_id' => $new_observer_id]],
                'assign'    => [],
            ],
        ]);
        $this->updateItem($itil_object::class, $item->getID(), $input);

        // --- assert ---
        $item = $this->reloadItem($item);
        $this->assertFalse($item->isUser(CommonITILActor::OBSERVER, $new_observer_id));
    }

    public function testRemoveReadonlyRequesterGroupThroughActors(): void
    {
        // --- arrange ---
        $itil_object = $this->getITILClass();
        $category_id = $this->createTemplateAndCategory(['_groups_id_requester']);
        $initial_requester_group_id = getItemByTypeName(Group::class, '_test_group_1')->getID();
        // add() does not apply read-only fields, only the form does
        $item = $this->createItem($itil_object::class, $this->getItilObjectInput($category_id) + ['_groups_id_requester' => $initial_requester_group_id]);
        assert($item->isGroup(CommonITILActor::REQUESTER, $initial_requester_group_id), 'the group must be a requester before trying to remove it');

        $new_name = 'Updated name';

        // --- act ---
        $input = $item->enforceReadonlyFields([
            'id'      => $item->getID(),
            'name'    => $new_name,
            '_actors' => [
                'requester' => [],
                'observer'  => [],
                'assign'    => [],
            ],
        ]);
        $this->updateItem($itil_object::class, $item->getID(), $input);

        // --- assert ---
        $item = $this->reloadItem($item);
        $this->assertTrue($item->isGroup(CommonITILActor::REQUESTER, $initial_requester_group_id));
    }

    public function testRemoveReadonlyRequesterThroughForgedDeletedKey(): void
    {
        // --- arrange ---
        $itil_object = $this->getITILClass();
        $category_id = $this->createTemplateAndCategory(['_users_id_requester']);
        $initial_requester_id = getItemByTypeName(User::class, 'normal')->getID();
        // add() does not apply read-only fields, only the form does
        $item = $this->createItem($itil_object::class, $this->getItilObjectInput($category_id) + ['_users_id_requester' => $initial_requester_id]);
        $user_link = $item->getActorObjectForItem(User::class);
        $is_link_found = $user_link->getFromDBByCrit([
            $itil_object::getForeignKeyField() => $item->getID(),
            'users_id'                         => $initial_requester_id,
            'type'                             => CommonITILActor::REQUESTER,
        ]);
        assert($is_link_found, 'the requester link must exist to be targeted by the deletion');

        $new_name = 'Updated name';

        // --- act ---
        $input = $item->enforceReadonlyFields([
            'id'                          => $item->getID(),
            'name'                        => $new_name,
            '_users_id_requester_deleted' => [['itemtype' => User::class, 'id' => $user_link->getID()]],
        ]);
        $this->updateItem($itil_object::class, $item->getID(), $input);

        // --- assert ---
        $item = $this->reloadItem($item);
        $this->assertTrue($item->isUser(CommonITILActor::REQUESTER, $initial_requester_id));
    }

    /**
     * A read-only requester group cannot be removed through the deleted key of requester users.
     */
    public function testRemoveReadonlyRequesterGroupThroughDeletedKeyOfAnotherType(): void
    {
        // --- arrange ---
        $itil_object = $this->getITILClass();
        $category_id = $this->createTemplateAndCategory(['_groups_id_requester']);
        $initial_requester_group_id = getItemByTypeName(Group::class, '_test_group_1')->getID();
        // add() does not apply read-only fields, only the form does
        $item = $this->createItem($itil_object::class, $this->getItilObjectInput($category_id) + ['_groups_id_requester' => $initial_requester_group_id]);
        $group_link = $item->getActorObjectForItem(Group::class);
        $is_link_found = $group_link->getFromDBByCrit([
            $itil_object::getForeignKeyField() => $item->getID(),
            'groups_id'                        => $initial_requester_group_id,
            'type'                             => CommonITILActor::REQUESTER,
        ]);
        assert($is_link_found, 'the requester group link must exist to be targeted by the deletion');

        $new_name = 'Updated name';

        // --- act ---
        $input = $item->enforceReadonlyFields([
            'id'                          => $item->getID(),
            'name'                        => $new_name,
            // group link sent in the key of requester users, which is not read-only
            '_users_id_requester_deleted' => [['itemtype' => Group::class, 'id' => $group_link->getID()]],
        ]);
        $this->updateItem($itil_object::class, $item->getID(), $input);

        // --- assert ---
        $item = $this->reloadItem($item);
        $this->assertTrue($item->isGroup(CommonITILActor::REQUESTER, $initial_requester_group_id));
        // the forged entry is reported
        $this->hasPhpLogRecordThatContains('Invalid itemtype "Group" found for actor in "_users_id_requester_deleted".', LogLevel::WARNING);
    }

    /**
     * A read-only requester cannot be changed by sending an inaccessible entity whose template does not protect it.
     *
     * The move to that entity is refused, so the template of the item's current entity applies.
     */
    public function testCannotChangeReadonlyRequesterThroughForgedEntity(): void
    {
        // --- arrange ---
        $itil_object = $this->getITILClass();
        $initial_entities_id = getItemByTypeName(Entity::class, '_test_child_1', true);
        $forged_entities_id = getItemByTypeName(Entity::class, '_test_child_2', true);
        $this->setEntityTemplate($initial_entities_id, $this->createTemplate(readonly: ['_users_id_requester']));
        $this->setEntityTemplate($forged_entities_id, $this->createTemplate());
        $initial_requester_id = getItemByTypeName(User::class, 'normal')->getID();
        $new_requester_id = getItemByTypeName(User::class, 'tech')->getID();
        // no category: the template comes from the entity
        $item = $this->createItem($itil_object::class, ['entities_id' => $initial_entities_id, '_users_id_requester' => $initial_requester_id] + $this->getItilObjectInput(0));
        $this->setEntity('_test_child_1', false);
        assert(!Session::haveAccessToEntity($forged_entities_id), 'the forged entity must not be accessible, so that the move to it is refused');
        assert(array_key_exists('_users_id_requester', $item->getITILTemplateFromInput()->readonly), 'the template of the item entity must make the requester read-only');

        $new_name = 'Updated name';

        // --- act ---
        $input = $item->enforceReadonlyFields(['id' => $item->getID(), 'name' => $new_name, 'entities_id' => $forged_entities_id, '_users_id_requester' => $new_requester_id]);
        // the forged entity is refused, so it is not stored
        $this->updateItem($itil_object::class, $item->getID(), $input, ['entities_id']);

        // --- assert ---
        $item = $this->reloadItem($item);
        $this->assertSame($initial_entities_id, $item->fields['entities_id']);
        $this->assertTrue($item->isUser(CommonITILActor::REQUESTER, $initial_requester_id));
        $this->assertFalse($item->isUser(CommonITILActor::REQUESTER, $new_requester_id));
    }

    /**
     * The requester can be changed while moving the item to an entity whose template does not make it read-only.
     *
     * The move is allowed, so the template of the target entity applies.
     */
    public function testChangeRequesterWhenMovingToEntityWhoseTemplateAllowsIt(): void
    {
        // --- arrange ---
        $itil_object = $this->getITILClass();
        $initial_entities_id = getItemByTypeName(Entity::class, '_test_child_1', true);
        $new_entities_id = getItemByTypeName(Entity::class, '_test_child_2', true);
        $this->setEntityTemplate($initial_entities_id, $this->createTemplate(['_users_id_requester']));
        $this->setEntityTemplate($new_entities_id, $this->createTemplate());
        $initial_requester_id = getItemByTypeName(User::class, 'normal')->getID();
        $new_requester_id = getItemByTypeName(User::class, 'tech')->getID();
        // no category: the template comes from the entity
        $item = $this->createItem($itil_object::class, ['entities_id' => $initial_entities_id, '_users_id_requester' => $initial_requester_id] + $this->getItilObjectInput(0));
        assert(Session::haveAccessToEntity($new_entities_id), 'the target entity must be accessible, so that the move to it is allowed');
        assert(array_key_exists('_users_id_requester', $item->getITILTemplateFromInput()->readonly), 'the template of the item entity must make the requester read-only');

        $new_name = 'Updated name';

        // --- act ---
        $input = $item->enforceReadonlyFields(['id' => $item->getID(), 'name' => $new_name, 'entities_id' => $new_entities_id, '_users_id_requester' => $new_requester_id]);
        $this->updateItem($itil_object::class, $item->getID(), $input);

        // --- assert ---
        $item = $this->reloadItem($item);
        $this->assertSame($new_entities_id, $item->fields['entities_id']);
        $this->assertTrue($item->isUser(CommonITILActor::REQUESTER, $new_requester_id));
    }

    public function testCreateWithReadonlyAssigneeAppliesPredefinedAssignee(): void
    {
        // --- arrange ---
        $predefined_assignee_id = getItemByTypeName(User::class, 'tech')->getID();
        $new_assignee_id = getItemByTypeName(User::class, 'normal')->getID();
        $category_id = $this->createTemplateAndCategory(['_users_id_assign'], ['_users_id_assign' => (string) $predefined_assignee_id]);

        // --- act ---
        $input = $this->getITILClass()->enforceReadonlyFields($this->getItilObjectInput($category_id) + ['_users_id_assign' => $new_assignee_id], true);
        $item = $this->createItem($this->getITILClass()::class, $input);

        // --- assert ---
        $this->assertTrue($item->isUser(CommonITILActor::ASSIGN, $predefined_assignee_id)); // predefined user kept
        $this->assertFalse($item->isUser(CommonITILActor::ASSIGN, $new_assignee_id)); // input assignee not applied
    }

    /**
     * add using `_additional_groups_assigns`
     */
    public function testCreateWithReadonlyAssignedGroupThroughAdditionalKey(): void
    {
        // --- arrange ---
        $category_id = $this->createTemplateAndCategory(['_groups_id_assign']);
        $new_assigned_group_id = getItemByTypeName(Group::class, '_test_group_1')->getID();

        // --- act ---
        $input = $this->getITILClass()->enforceReadonlyFields($this->getItilObjectInput($category_id) + ['_additional_groups_assigns' => [$new_assigned_group_id]], true);
        $item = $this->createItem($this->getITILClass()::class, $input);

        // --- assert ---
        $this->assertFalse($item->isGroup(CommonITILActor::ASSIGN, $new_assigned_group_id));
    }

    public function testCreateWithReadonlyAssigneeThroughActors(): void
    {
        // --- arrange ---
        $category_id = $this->createTemplateAndCategory(['_users_id_assign']);
        $new_assignee_id = getItemByTypeName(User::class, 'tech')->getID();

        // --- act ---
        $input = $this->getITILClass()->enforceReadonlyFields($this->getItilObjectInput($category_id) + [
            '_actors' => [
                'requester' => [],
                'observer'  => [],
                'assign'    => [['itemtype' => User::class, 'items_id' => $new_assignee_id]],
            ],
        ], true);
        $item = $this->createItem($this->getITILClass()::class, $input);

        // --- assert ---
        $this->assertFalse($item->isUser(CommonITILActor::ASSIGN, $new_assignee_id));
    }

    public function testAddReadonlyAssigneeThroughActorsWithLowercaseItemtype(): void
    {
        // --- arrange ---
        $itil_object = $this->getITILClass();
        $category_id = $this->createTemplateAndCategory(['_users_id_assign']);
        $item = $this->createItem($itil_object::class, $this->getItilObjectInput($category_id));
        $new_assignee_id = getItemByTypeName(User::class, 'tech')->getID();
        assert(!$item->isUser(CommonITILActor::ASSIGN, $new_assignee_id), 'the user must not be assigned before the update');

        $new_name = 'Updated name';

        // --- act ---
        $input = $item->enforceReadonlyFields([
            'id'      => $item->getID(),
            'name'    => $new_name,
            '_actors' => [
                'requester' => [],
                'observer'  => [],
                // lowercase itemtype, accepted later by transformActorsInput()
                'assign'    => [['itemtype' => 'user', 'items_id' => $new_assignee_id]],
            ],
        ]);
        $this->updateItem($itil_object::class, $item->getID(), $input);

        // --- assert ---
        $item = $this->reloadItem($item);
        $this->assertFalse($item->isUser(CommonITILActor::ASSIGN, $new_assignee_id));
    }

    /**
     * Update using `_itil_assign`
     *
     * No creation counterpart: `_itil_<type>` keys are only applied on update, they set no actor
     * on creation.
     */
    public function testAddReadonlyAssigneeThroughSingleActorKey(): void
    {
        // --- arrange ---
        $itil_object = $this->getITILClass();
        $category_id = $this->createTemplateAndCategory(['_users_id_assign']);
        $item = $this->createItem($itil_object::class, $this->getItilObjectInput($category_id));
        $new_assignee_id = getItemByTypeName(User::class, 'tech')->getID();
        assert(!$item->isUser(CommonITILActor::ASSIGN, $new_assignee_id), 'the user must not be assigned before the update');

        $new_name = 'Updated name';

        // --- act ---
        $input = $item->enforceReadonlyFields([
            'id'           => $item->getID(),
            'name'         => $new_name,
            // single actor format (massive action, button), not sent by the main form
            '_itil_assign' => ['_type' => 'user', 'users_id' => $new_assignee_id],
        ]);
        $this->updateItem($itil_object::class, $item->getID(), $input);

        // --- assert ---
        $item = $this->reloadItem($item);
        $this->assertFalse($item->isUser(CommonITILActor::ASSIGN, $new_assignee_id));
    }

    /**
     * A user who cannot assign creates the item with the assignee predefined by the template and sent back by the form.
     *
     * The predefined value is set by the administrator, not by the user: the rights filter must not drop it.
     */
    public function testCreateWithoutAssignRightKeepsPredefinedAssignee(): void
    {
        // --- arrange ---
        $itil_object = $this->getITILClass();
        $predefined_assignee_id = getItemByTypeName(User::class, 'tech')->getID();
        // not read-only, so that the assignee comes from the form input, not from enforceReadonlyFields()
        $category_id = $this->createTemplateAndCategory(predefined: ['_users_id_assign' => (string) $predefined_assignee_id]);
        $this->removeAssignRight();
        assert(!$itil_object->canAssign(), 'the user must not be allowed to assign, so that only the predefined value can explain the assignee');

        // --- act ---
        // same flow as the creation form: the predefined assignee is prefilled and sent in `_actors`
        $input = $itil_object->enforceReadonlyFields($this->getItilObjectInput($category_id) + [
            '_actors' => [
                'requester' => [],
                'observer'  => [],
                'assign'    => [['itemtype' => User::class, 'items_id' => $predefined_assignee_id, 'use_notification' => 1, 'alternative_email' => '']],
            ],
        ], true);
        $item = $this->createItem($itil_object::class, $input);

        // --- assert ---
        $this->assertTrue($item->isUser(CommonITILActor::ASSIGN, $predefined_assignee_id));
    }

    /**
     * A user who cannot assign creates the item with the assigned group predefined and made read-only by the template.
     *
     * The predefined value is set by the administrator, not by the user: the rights filter must not drop it.
     */
    public function testCreateWithoutAssignRightKeepsReadonlyPredefinedAssignedGroup(): void
    {
        // --- arrange ---
        $itil_object = $this->getITILClass();
        $predefined_assigned_group_id = getItemByTypeName(Group::class, '_test_group_1')->getID();
        $category_id = $this->createTemplateAndCategory(['_groups_id_assign'], ['_groups_id_assign' => (string) $predefined_assigned_group_id]);
        $this->removeAssignRight();
        assert(!$itil_object->canAssign(), 'the user must not be allowed to assign, so that the predefined group is the only way to get an assigned group');

        // --- act ---
        // same flow as the creation form
        $input = $itil_object->enforceReadonlyFields($this->getItilObjectInput($category_id), true);
        $item = $this->createItem($itil_object::class, $input);

        // --- assert ---
        $this->assertTrue($item->isGroup(CommonITILActor::ASSIGN, $predefined_assigned_group_id));
    }

    /**
     * A user who cannot assign cannot assign a group other than the one predefined by the template.
     *
     * Only the predefined value is kept: a group chosen by the user is still removed by the rights filter.
     */
    public function testCreateWithoutAssignRightDoesNotAssignGroupNotPredefined(): void
    {
        // --- arrange ---
        $itil_object = $this->getITILClass();
        $predefined_assigned_group_id = getItemByTypeName(Group::class, '_test_group_1')->getID();
        $new_assigned_group_id = getItemByTypeName(Group::class, '_test_group_2')->getID();
        // not read-only, so that the group chosen by the user reaches the rights filter
        $category_id = $this->createTemplateAndCategory(predefined: ['_groups_id_assign' => (string) $predefined_assigned_group_id]);
        $this->removeAssignRight();
        assert(!$itil_object->canAssign(), 'the user must not be allowed to assign, so that the group chosen by the user is refused');

        // --- act ---
        // same flow as the creation form
        $input = $itil_object->enforceReadonlyFields($this->getItilObjectInput($category_id) + ['_groups_id_assign' => $new_assigned_group_id], true);
        $item = $this->createItem($itil_object::class, $input);

        // --- assert ---
        $this->assertFalse($item->isGroup(CommonITILActor::ASSIGN, $new_assigned_group_id));
    }

    /**
     * A user who cannot assign does not get the read-only predefined assigned group when that group cannot be assigned.
     *
     * The predefined value bypasses the rights filter only: the group must still be eligible as assigned group.
     */
    public function testCreateWithoutAssignRightDoesNotAssignReadonlyPredefinedGroupWithoutAssignFlag(): void
    {
        // --- arrange ---
        $itil_object = $this->getITILClass();
        // no existing test group has is_assign = 0; recursive in the test root entity so only the flag makes it ineligible
        $predefined_group = $this->createItem(Group::class, [
            'name'         => __FUNCTION__,
            'entities_id'  => $this->getTestRootEntity(true),
            'is_recursive' => 1,
            'is_assign'    => 0,
        ]);
        assert((int) $predefined_group->fields['is_assign'] === 0, 'the predefined group must not be allowed as assigned group');
        $category_id = $this->createTemplateAndCategory(['_groups_id_assign'], ['_groups_id_assign' => (string) $predefined_group->getID()]);
        $this->removeAssignRight();
        assert(!$itil_object->canAssign(), 'the user must not be allowed to assign, so that the predefined group skips the rights filter');

        // --- act ---
        // same flow as the creation form
        $input = $itil_object->enforceReadonlyFields($this->getItilObjectInput($category_id), true);
        $item = $this->createItem($itil_object::class, $input);

        // --- assert ---
        $this->assertFalse($item->isGroup(CommonITILActor::ASSIGN, $predefined_group->getID()));
    }

    /**
     * Remove from the current profile the right checked by canAssign(): Ticket ASSIGN for tickets, UPDATE for changes and problems.
     */
    private function removeAssignRight(): void
    {
        $itil_object = $this->getITILClass();
        $assign_right = $itil_object instanceof Ticket ? Ticket::ASSIGN : UPDATE;
        $_SESSION['glpiactiveprofile'][$itil_object::$rightname] &= ~$assign_right;
    }
}
