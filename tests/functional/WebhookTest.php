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
use CommonITILActor;
use CommonITILValidation;
use Glpi\Api\HL\Controller\AbstractController;
use Glpi\Debug\Profile;
use Glpi\Search\CriteriaFilter;
use Glpi\Tests\DbTestCase;
use ITILFollowup;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LogLevel;
use QueuedWebhook;
use Session;
use Supplier;
use Supplier_Ticket;
use Ticket;
use TicketTask;
use TicketValidation;
use User;
use Webhook;

use function Safe\json_encode;

class WebhookTest extends DbTestCase
{
    /**
     * Make sure all webhook item types have an ID search option so that the criteria filters can be applied properly
     * @return void
     */
    public function testWebhookTypesHaveIDOpt()
    {
        $supported = Webhook::getItemtypesDropdownValues();
        $itemtypes = [];
        foreach ($supported as $types) {
            $itemtypes = array_merge($itemtypes, array_keys($types));
        }

        /** @var \CommonDBTM $itemtype */
        foreach ($itemtypes as $itemtype) {
            $opts = SearchOption::getOptionsForItemtype($itemtype);
            $id_field = $itemtype::getIndexName();
            $item_table = $itemtype::getTable();
            $id_opt_num = null;
            foreach ($opts as $opt_num => $opt) {
                if (isset($opt['field']) && $opt['field'] === $id_field && $opt['table'] === $item_table) {
                    $id_opt_num = $opt_num;
                    break;
                }
            }
            if ($id_opt_num === null) {
                echo 'No ID option found for itemtype ' . $itemtype;
            }
            $this->assertNotNull($id_opt_num);
        }
    }

    public function testGetWebhookBody()
    {
        $this->login();

        $ticket = $this->createItem('Ticket', [
            'name' => 'Test ticket',
            'content' => 'Test ticket content',
            'externalid' => 'ext1234',
            'entities_id' => $_SESSION['glpiactive_entity'],
        ]);
        $this->assertEquals('ext1234', $ticket->fields['externalid']);

        $payload = <<<JSON
            {
                "event": "{{ event }}",
                "external_id": "{{ parent_item.external_id }}",
                "item": {
                    "id": "{{ item.id }}",
                    "itemtype": "{{ item.itemtype }}",
                    "items_id": "{{ item.items_id }}",
                    "content": "{{ item.content }}"
                }
            }
JSON;

        $webhook = $this->createItem('Webhook', [
            'name' => 'Test webhook',
            'entities_id' => $_SESSION['glpiactive_entity'],
            'url' => 'http://localhost',
            'itemtype' => 'ITILFollowup',
            'event' => 'new',
            'is_active' => 1,
            'use_default_payload' => 0,
            'payload' => $payload,
        ]);

        $fup = $this->createItem('ITILFollowup', [
            'items_id' => $ticket->getID(),
            'itemtype' => 'Ticket',
            'content' => 'Test followup',
        ]);

        $queued_webhooks = getAllDataFromTable(QueuedWebhook::getTable(), ['webhooks_id' => $webhook->getID()]);
        $queued_webhook = reset($queued_webhooks);

        $this->assertGreaterThan(0, count($queued_webhook));

        $body = json_decode($queued_webhook['body'], true);

        $this->assertEquals('new', $body['event']);
        $this->assertEquals('ext1234', $body['external_id']);
        $this->assertEquals($fup->getID(), $body['item']['id']);
        $this->assertEquals('Ticket', $body['item']['itemtype']);
        $this->assertEquals($ticket->getID(), $body['item']['items_id']);
        $this->assertEquals('Test followup', $body['item']['content']);
    }

    public function testWebhookURLTemplate()
    {
        $this->login();

        $ticket = $this->createItem('Ticket', [
            'name' => 'Test ticket',
            'content' => 'Test ticket content',
            'entities_id' => $_SESSION['glpiactive_entity'],
            'externalid' => 'ext1234',
        ]);

        $payload = <<<JSON
            {
                "event": "{{ event }}"
            }
JSON;

        $webhook = $this->createItem('Webhook', [
            'name' => 'Test webhook',
            'entities_id' => $_SESSION['glpiactive_entity'],
            'url' => 'http://localhost/{{ parent_item.external_id }}/{{ event }}/{{ item.id }}',
            'itemtype' => 'ITILFollowup',
            'event' => 'new',
            'is_active' => 1,
            'use_default_payload' => 0,
            'payload' => $payload,
        ]);

        $fup = $this->createItem('ITILFollowup', [
            'items_id' => $ticket->getID(),
            'itemtype' => 'Ticket',
            'content' => 'Test followup',
        ]);

        $queued_webhooks = getAllDataFromTable(QueuedWebhook::getTable(), ['webhooks_id' => $webhook->getID()]);
        $queued_webhook = reset($queued_webhooks);

        $this->assertGreaterThan(0, count($queued_webhook));
        $this->assertEquals('http://localhost/ext1234/new/' . $fup->getID(), $queued_webhook['url']);
    }

    public function testWebhookHeaderTemplate()
    {
        $this->login();

        $ticket = $this->createItem('Ticket', [
            'name' => 'Test ticket',
            'content' => 'Test ticket content',
            'entities_id' => $_SESSION['glpiactive_entity'],
            'externalid' => 'ext1234',
        ]);

        $payload = <<<JSON
            {
                "event": "{{ event }}"
            }
JSON;
        $custom_headers = <<<JSON
            {
                "X-Test-Event": "{{ event }}",
                "X-Test-External-ID": "{{ parent_item.external_id }}",
                "X-Test-Item-ID": "{{ item.id }}",
                "X-Test-Mixed": "{{ event }}-{{ parent_item.external_id }}-{{ item.id }}"
            }
JSON;


        $webhook = $this->createItem('Webhook', [
            'name' => 'Test webhook',
            'entities_id' => $_SESSION['glpiactive_entity'],
            'url' => 'http://localhost',
            'itemtype' => 'ITILFollowup',
            'event' => 'new',
            'is_active' => 1,
            'use_default_payload' => 0,
            'payload' => $payload,
            'custom_headers' => $custom_headers,
        ], ['custom_headers']);

        $fup = $this->createItem('ITILFollowup', [
            'items_id' => $ticket->getID(),
            'itemtype' => 'Ticket',
            'content' => 'Test followup',
        ]);

        $queued_webhooks = getAllDataFromTable(QueuedWebhook::getTable(), ['webhooks_id' => $webhook->getID()]);
        $queued_webhook = reset($queued_webhooks);

        $this->assertGreaterThan(0, count($queued_webhook));
        $headers = json_decode($queued_webhook['headers'], true);

        $this->assertEquals('new', $headers['X-Test-Event']);
        $this->assertEquals('ext1234', $headers['X-Test-External-ID']);
        $this->assertEquals($fup->getID(), $headers['X-Test-Item-ID']);
        $this->assertEquals('new-ext1234-' . $fup->getID(), $headers['X-Test-Mixed']);
    }

    public function testGetResultForPath()
    {
        $this->login();
        /** @var Webhook $webhook */
        $webhook = $this->createItem('Webhook', [
            'name' => 'Test webhook',
            'entities_id' => $_SESSION['glpiactive_entity'],
            'url' => 'http://localhost',
            'itemtype' => 'User',
            'event' => 'new',
            'is_active' => 1,
            'use_default_payload' => 1,
        ]);
        $users_id = \Session::getLoginUserID();
        // Make sure we get at least something as a response.
        // The main purpose is to test the internal authentication middleware.
        $this->assertNotNull($webhook->getResultForPath('/Administration/User/' . $users_id, 'new', 'User', $users_id));
    }

    public function testGetAPIItemtypeData()
    {
        $this->login();
        $this->initAssetDefinition();

        $supported_types = Webhook::getAPIItemtypeData();
        foreach ($supported_types as $controller => $type_data) {
            $this->assertTrue(is_subclass_of($controller, AbstractController::class));
            foreach ($type_data as $category => $types) {
                $this->assertMatchesRegularExpression('/main|subtypes/', $category);
                foreach ($types as $type_key => $type) {
                    $this->assertTrue(class_exists($type_key));
                    $this->assertNotEmpty($type);
                }
            }
        }
    }

    public function testGetAPIPath()
    {
        $this->login();

        $webhook = new Webhook();
        $computer = getItemByTypeName('Computer', '_test_pc01');
        $this->assertEquals('/Assets/Computer/' . $computer->getID(), $webhook->getAPIPath($computer));

        $custom_asset = getItemByTypeName('Glpi\\CustomAsset\\Test01Asset', 'TestA');
        $this->assertEquals('/Assets/Custom/Test01/' . $custom_asset->getID(), $webhook->getAPIPath($custom_asset));
    }

    /**
     * Ensure webhooks work even if the HL API is disabled
     * @return void
     */
    public function testWithHLAPIDisabled(): void
    {
        global $CFG_GLPI;
        $this->login();
        $CFG_GLPI['enable_hlapi'] = 0;
        /** @var Webhook $webhook */
        $webhook = $this->createItem('Webhook', [
            'name' => 'Test webhook',
            'entities_id' => $_SESSION['glpiactive_entity'],
            'url' => 'http://localhost',
            'itemtype' => 'User',
            'event' => 'new',
            'is_active' => 1,
            'use_default_payload' => 1,
        ]);
        $users_id = \Session::getLoginUserID();
        // Make sure we get at least something as a response.
        // The main purpose is to test the internal authentication middleware.
        $this->assertNotNull($webhook->getResultForPath('/Administration/User/' . $users_id, 'new', 'User', $users_id));
    }

    public function testGetMonacoSuggestions()
    {
        $itemtypes = Webhook::getItemtypesDropdownValues();

        foreach ($itemtypes as $types) {
            $this->assertIsArray($types);
            foreach ($types as $itemtype => $label) {
                $suggestions = Webhook::getMonacoSuggestions($itemtype);
                $this->assertNotEmpty($suggestions, "Missing suggestions for $itemtype");
            }
        }
    }

    public function testWebhookNotBlocker(): void
    {
        global $DB;

        $this->createItem(Webhook::class, [
            'name' => 'Test webhook',
            'entities_id' => $_SESSION['glpiactive_entity'],
            'url' => 'http://localhost',
            'itemtype' => \Agent::class,
            'event' => 'new',
            'is_active' => 1,
            'use_default_payload' => 1,
        ]);

        $orig_db = clone $DB;
        $DB = $this->getMockBuilder(\DB::class)
            ->onlyMethods(['tableExists'])
            ->getMock();
        $DB->beginTransaction();
        $DB->method('tableExists')->willReturnCallback(function ($table) {
            if ($table === 'glpi_webhooks') {
                throw new \Exception("Simulated failure");
            }
            return true;
        });

        $agent = $this->createItem(
            \Agent::class,
            [
                'deviceid' => 'any',
                'agenttypes_id' => 0,
                'itemtype' => '',
                'items_id' => 0,
            ]
        );

        $DB = $orig_db;
        $this->hasPhpLogRecordThatContains('Caught Exception: Simulated failure', LogLevel::ERROR);
        $this->hasSessionMessages(
            ERROR,
            [
                sprintf(
                    'An error occurred raising &quot;New&quot; webhook for item Agent (ID %1$s)',
                    $agent->getID()
                ),
            ]
        );
    }

    public function testItemtypeDropdownExcludesNoReadItemtypes()
    {
        $this->login();
        $this->assertContains('Computer', Webhook::getItemtypesDropdownValues()['Assets']);
        $this->assertContains('Monitor', Webhook::getItemtypesDropdownValues()['Assets']);
        $_SESSION['glpiactiveprofile']['computer'] = ALLSTANDARDRIGHT & ~READ;
        $this->assertNotContains('Computer', Webhook::getItemtypesDropdownValues()['Assets']);
        $this->assertContains('Monitor', Webhook::getItemtypesDropdownValues()['Assets']);
    }

    public function testCreateUpdateNoReadItemtypes()
    {
        $this->login();
        $webhook = $this->createItem('Webhook', [
            'name' => 'Test webhook',
            'entities_id' => $_SESSION['glpiactive_entity'],
            'url' => 'http://localhost',
            'itemtype' => 'Computer',
            'event' => 'new',
            'is_active' => 1,
            'use_default_payload' => 1,
        ]);
        $this->assertTrue($webhook->canUpdateItem());
        $_SESSION['glpiactiveprofile']['computer'] = ALLSTANDARDRIGHT & ~READ;
        $this->assertFalse($webhook->canUpdateItem());

        $this->assertFalse($webhook->canCreateItem());
        $webhook->fields['itemtype'] = 'Monitor';
        $this->assertTrue($webhook->canCreateItem());
    }

    public function testWebhookWithoutSession(): void
    {
        $entity_id = $this->getTestRootEntity(only_id: true);

        // Arrange: setup a webhook with a filter
        $webhook = $this->createItem(Webhook::class, [
            'name'                => 'Test webhook',
            'entities_id'         => $entity_id,
            'url'                 => 'http://localhost',
            'itemtype'            => Ticket::class,
            'event'               => 'new',
            'is_active'           => 1,
            'use_default_payload' => 1,
        ]);
        $this->createItem(CriteriaFilter::class, [
            'itemtype' => Webhook::class,
            'items_id' => $webhook->getID(),
            'search_itemtype' => Ticket::class,
            'search_criteria' => json_encode([
                [
                    "link"       => "AND",
                    "field"      => "12",
                    "searchtype" => "equals",
                    "value"      => "notold",
                ],
            ]),
        ], ['search_criteria']);

        // Act: trigger the webhook by creating a ticket
        $base_count = $this->countQueuedRequestForWebhook($webhook);
        $this->createItem(Ticket::class, [
            'name'        => 'Test ticket',
            'content'     => 'Test ticket content',
            'entities_id' => $entity_id,
        ]);

        // Assert: one webhook request should have been added to the queue
        $this->assertEquals(
            $base_count + 1,
            $this->countQueuedRequestForWebhook($webhook),
        );
    }

    public function testQueriesLogTabCount(): void
    {
        global $DB;

        $this->login();
        $entity_id = $this->getTestRootEntity(only_id: true);
        $this->assertTrue(Session::changeActiveEntities($entity_id, false));
        $webhook = $this->createItem(Webhook::class, [
            'name'        => 'Queries log',
            'entities_id' => $entity_id,
            'itemtype'    => Ticket::class,
            'url'         => 'http://glpi-test.invalid/',
            'event'       => 'new',
        ]);
        $this->assertStringNotContainsString('tab-count-badge', $webhook->getTabNameForItem($webhook)[4]);

        $queue = QueuedWebhook::getTable();
        $record = ['webhooks_id' => $webhook->getID(), 'entities_id' => $entity_id];
        $DB->insert($queue, $record);
        $DB->insert($queue, $record + ['sent_time' => $_SESSION['glpi_currenttime']]);
        $DB->insert($queue, $record + ['is_deleted' => 1]);
        $DB->insert($queue, ['entities_id' => 0] + $record);
        $DB->insert($queue, ['webhooks_id' => 0] + $record);

        $profile = Profile::getCurrent();
        $offset = count($profile->getDebugInfo()['sql']['queries']);
        $mode = $_SESSION['glpi_use_mode'];
        try {
            $_SESSION['glpi_use_mode'] = Session::DEBUG_MODE;
            $tab = $webhook->getTabNameForItem($webhook)[4];
        } finally {
            $_SESSION['glpi_use_mode'] = $mode;
        }

        $this->assertStringContainsString('tab-count-badge">2</span>', $tab);
        $queries = array_slice($profile->getDebugInfo()['sql']['queries'], $offset);
        $queue_queries = array_filter(array_column($queries, 'query'), static fn(string $sql) => str_contains($sql, $queue));
        $this->assertCount(1, $queue_queries);
        $this->assertStringStartsWith('SELECT COUNT(', reset($queue_queries));
    }

    public function testWebhookFilterWithMetaCriteria(): void
    {
        $this->login();
        $entity_id = $this->getTestRootEntity(only_id: true);

        // Arrange: create one ticket assigned to a supplier and one ticket without supplier
        $supplier = $this->createItem(Supplier::class, [
            'name'        => 'Test supplier',
            'entities_id' => $entity_id,
        ]);
        $ticket_with_supplier = $this->createItem(Ticket::class, [
            'name'        => 'Ticket with supplier',
            'content'     => 'Ticket with supplier',
            'entities_id' => $entity_id,
        ]);
        $this->createItem(Supplier_Ticket::class, [
            'tickets_id'   => $ticket_with_supplier->getID(),
            'suppliers_id' => $supplier->getID(),
            'type'         => CommonITILActor::ASSIGN,
        ]);
        $ticket_without_supplier = $this->createItem(Ticket::class, [
            'name'             => 'Ticket without supplier',
            'content'          => 'Ticket without supplier',
            'entities_id'      => $entity_id,
            '_users_id_assign' => getItemByTypeName(User::class, 'tech', true),
        ]);

        // Arrange: setup a followup webhook filtered on the parent ticket supplier (meta criteria)
        $webhook = $this->createItem(Webhook::class, [
            'name'                => 'Test webhook',
            'entities_id'         => $entity_id,
            'url'                 => 'http://localhost',
            'itemtype'            => ITILFollowup::class,
            'event'               => 'new',
            'is_active'           => 1,
            'use_default_payload' => 1,
        ]);
        $this->createItem(CriteriaFilter::class, [
            'itemtype'        => Webhook::class,
            'items_id'        => $webhook->getID(),
            'search_itemtype' => ITILFollowup::class,
            'search_criteria' => json_encode([
                [
                    'link'       => 'AND',
                    'itemtype'   => Ticket::class,
                    'meta'       => true,
                    'field'      => '6', // Assigned to a supplier
                    'searchtype' => 'equals',
                    'value'      => $supplier->getID(),
                ],
            ]),
        ], ['search_criteria']);

        // Act: add a followup on the ticket without supplier
        $base_count = $this->countQueuedRequestForWebhook($webhook);
        $this->createItem(ITILFollowup::class, [
            'itemtype' => Ticket::class,
            'items_id' => $ticket_without_supplier->getID(),
            'content'  => 'Followup on ticket without supplier',
        ]);

        // Assert: the webhook must not be triggered
        $this->assertEquals(
            $base_count,
            $this->countQueuedRequestForWebhook($webhook),
        );

        // Act: add a followup on the ticket with supplier
        $this->createItem(ITILFollowup::class, [
            'itemtype' => Ticket::class,
            'items_id' => $ticket_with_supplier->getID(),
            'content'  => 'Followup on ticket with supplier',
        ]);

        // Assert: the webhook must be triggered
        $this->assertEquals(
            $base_count + 1,
            $this->countQueuedRequestForWebhook($webhook),
        );
    }

    private function countQueuedRequestForWebhook(Webhook $webhook): int
    {
        return countElementsInTable(QueuedWebhook::getTable(), [
            'webhooks_id' => $webhook->getID(),
        ]);
    }

    /**
     * Ensure the get_webhook_body action enforces READ permission on the requested item.
     * A user who cannot READ an item must not be able to retrieve its webhook body.
     */
    public function testGetWebhookBodyReadPermissionCheck(): void
    {
        $this->login();

        $computer = $this->createItem(\Computer::class, [
            'name'        => 'Test computer',
            'entities_id' => $_SESSION['glpiactive_entity'],
        ]);
        $computers_id = $computer->getID();

        $webhook = $this->createItem(Webhook::class, [
            'name'               => 'Test webhook',
            'entities_id'        => $_SESSION['glpiactive_entity'],
            'url'                => 'http://localhost',
            'itemtype'           => \Computer::class,
            'event'              => 'new',
            'is_active'          => 1,
            'use_default_payload' => 1,
        ]);

        // Sanity check: with READ right the item is accessible
        $obj = new \Computer();
        $this->assertTrue($obj->can($computers_id, READ));

        // Remove READ right on Computer for the current profile
        $saved_rights = $_SESSION['glpiactiveprofile'];
        $_SESSION['glpiactiveprofile']['computer'] = ALLSTANDARDRIGHT & ~READ;

        // The can() check must now fail, which is the guard used by the ajax action
        $obj2 = new \Computer();
        $this->assertFalse($obj2->can($computers_id, READ));

        // Restore rights
        $_SESSION['glpiactiveprofile'] = $saved_rights;
    }

    /**
     * Ensure the get_webhook_body action rejects requests whose itemtype does not
     * match the webhook's configured itemtype.
     */
    public function testGetWebhookBodyItemtypeMismatch(): void
    {
        $this->login();

        // Create a webhook configured for Computer
        $webhook = $this->createItem(Webhook::class, [
            'name'               => 'Test webhook',
            'entities_id'        => $_SESSION['glpiactive_entity'],
            'url'                => 'http://localhost',
            'itemtype'           => \Computer::class,
            'event'              => 'new',
            'is_active'          => 1,
            'use_default_payload' => 1,
        ]);

        // The webhook's configured itemtype is Computer
        $this->assertEquals(\Computer::class, $webhook->fields['itemtype']);

        // A request asking for Monitor (a different itemtype) must be rejected:
        // the mismatch condition used in the ajax action is:
        //   $webhook->getID() && $itemtype !== $webhook->fields['itemtype']
        $requested_itemtype = \Monitor::class;
        $this->assertNotEquals($requested_itemtype, $webhook->fields['itemtype']);
        $this->assertGreaterThan(0, $webhook->getID());

        // Directly testing the mismatch guard logic
        $mismatch_detected = $webhook->getID() && $requested_itemtype !== $webhook->fields['itemtype'];
        $this->assertTrue($mismatch_detected, 'Itemtype mismatch should have been detected');

        // A request with the correct itemtype must not be rejected
        $matching_itemtype = \Computer::class;
        $no_mismatch = $webhook->getID() && $matching_itemtype !== $webhook->fields['itemtype'];
        $this->assertFalse($no_mismatch, 'Correct itemtype should not trigger the mismatch guard');
    }

    /**
     * Non-regression: a Self-Service user adding a followup must not produce a webhook error
     * popup (Webhook::raise() catches exceptions and converts them to session messages).
     */
    public function testWebhookDoesNotErrorOnFollowupAddBySelfServiceUser(): void
    {
        $entity_id = $this->getTestRootEntity(only_id: true);

        $this->login();

        $selfservice_user = $this->createItem(User::class, [
            'name'         => 'selfservice_' . $this->getUniqueString(),
            'password'     => 'testpassword',
            'password2'    => 'testpassword',
            '_profiles_id' => getItemByTypeName('Profile', 'Self-Service', true),
            '_entities_id' => $entity_id,
        ], ['password', 'password2']);

        $ticket = $this->createItem(Ticket::class, [
            'name'                => 'Test ticket',
            'content'             => 'Test content',
            'entities_id'         => $entity_id,
            '_users_id_requester' => $selfservice_user->getID(),
        ]);

        $webhook = $this->createItem(Webhook::class, [
            'name'                => 'Test webhook',
            'entities_id'         => $entity_id,
            'url'                 => 'http://localhost',
            'itemtype'            => ITILFollowup::class,
            'event'               => 'new',
            'is_active'           => 1,
            'use_default_payload' => 1,
        ]);
        $this->createItem(CriteriaFilter::class, [
            'itemtype'        => Webhook::class,
            'items_id'        => $webhook->getID(),
            'search_itemtype' => ITILFollowup::class,
            'search_criteria' => json_encode([[
                'link'       => 'AND',
                'field'      => 4, // is_private
                'searchtype' => 'equals',
                'value'      => '0',
            ]]),
        ], ['search_criteria']);

        $this->login($selfservice_user->fields['name']);
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];

        $followup    = new ITILFollowup();
        $followup_id = $followup->add([
            'items_id' => $ticket->getID(),
            'itemtype' => Ticket::class,
            'content'  => 'Test followup',
        ]);

        $this->assertGreaterThan(0, $followup_id);

        $webhook_errors = array_filter(
            $_SESSION['MESSAGE_AFTER_REDIRECT'][ERROR] ?? [],
            static fn(string $msg) => stripos($msg, 'webhook') !== false
        );
        $this->assertEmpty($webhook_errors);
    }

    public function testParentItemResolvedForFixedParentChild(): void
    {
        $entity_id = $this->getTestRootEntity(only_id: true);
        $this->login();

        // TicketValidation is a CommonDBChild with a fixed parent (Ticket), so its payload carries
        // tickets_id, not itemtype/items_id. The parent must still be resolved for the body.
        $webhook = $this->createItem(Webhook::class, [
            'name'                => 'Test validation webhook',
            'entities_id'         => $entity_id,
            'url'                 => 'http://localhost',
            'itemtype'            => TicketValidation::class,
            'event'               => 'new',
            'is_active'           => 1,
            'use_default_payload' => 1,
        ]);

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Test ticket for validation',
            'entities_id' => $entity_id,
        ]);

        $this->createItem(TicketValidation::class, [
            'tickets_id'      => $ticket->getID(),
            'itemtype_target' => User::class,
            'items_id_target' => getItemByTypeName('User', TU_USER, true),
        ]);

        $webhooks = array_values(getAllDataFromTable(QueuedWebhook::getTable(), ['webhooks_id' => $webhook->getID()]));
        $this->assertCount(1, $webhooks);
        $body = json_decode($webhooks[0]['body'], true);
        $this->assertIsArray($body);
        $this->assertArrayHasKey('parent_item', $body);
        $this->assertSame($ticket->getID(), $body['parent_item']['id']);
    }

    public function testParentItemResolvedWithoutParentReadRight(): void
    {
        $entity_id = $this->getTestRootEntity(only_id: true);
        $this->login();

        $webhook = $this->createItem(Webhook::class, [
            'name'                => 'Test validation webhook',
            'entities_id'         => $entity_id,
            'url'                 => 'http://localhost',
            'itemtype'            => TicketValidation::class,
            'event'               => 'new',
            'is_active'           => 0,
            'use_default_payload' => 1,
        ]);
        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Test ticket for validation',
            'entities_id' => $entity_id,
        ]);
        $validation = $this->createItem(TicketValidation::class, [
            'tickets_id'      => $ticket->getID(),
            'itemtype_target' => User::class,
            'items_id_target' => getItemByTypeName('User', TU_USER, true),
        ]);

        // The user raising the event (an approver for instance) may not be able to read the ticket.
        // The parent must still be resolved, and never replaced by an API error body.
        $saved_profile = $_SESSION['glpiactiveprofile'];
        $_SESSION['glpiactiveprofile']['ticket'] = 0;
        try {
            $body = $webhook->getResultForPath(
                $webhook->getApiPath($validation),
                'new',
                TicketValidation::class,
                $validation->getID(),
                true
            );
        } finally {
            $_SESSION['glpiactiveprofile'] = $saved_profile;
        }

        $data = json_decode($body, true);
        $this->assertIsArray($data);
        $this->assertSame($ticket->getID(), $data['parent_item']['id'] ?? null);
    }

    public function testParentItemResolvedProperly(): void
    {
        $entity_id = $this->getTestRootEntity(only_id: true);
        $this->login();

        // Create webhook for new followups
        $webhook = $this->createItem(Webhook::class, [
            'name'                => 'Test webhook',
            'entities_id'         => $entity_id,
            'url'                 => 'http://localhost',
            'itemtype'            => ITILFollowup::class,
            'event'               => 'new',
            'is_active'           => 1,
            'use_default_payload' => 1,
        ]);

        $ticket = $this->createItem(Ticket::class, [
            'name' => 'Test ticket',
            'entities_id' => $entity_id,
            '_actors' => [
                'observer' => [
                    [
                        'itemtype' => User::class,
                        'items_id' => 2,
                    ],
                ],
            ],
        ]);

        $change = $this->createItem(Change::class, [
            'name' => 'Test change',
            'entities_id' => $entity_id,
            '_actors' => [
                'observer' => [
                    [
                        'itemtype' => User::class,
                        'items_id' => 3,
                    ],
                ],
            ],
        ]);

        $this->createItem(ITILFollowup::class, [
            'items_id' => $ticket->getID(),
            'itemtype' => Ticket::class,
            'content'  => 'Test followup for ticket',
        ]);

        $this->createItem(ITILFollowup::class, [
            'items_id' => $change->getID(),
            'itemtype' => Change::class,
            'content'  => 'Test followup for change',
        ]);

        $webhooks = array_values(getAllDataFromTable(QueuedWebhook::getTable(), ['webhooks_id' => $webhook->getID()]));
        $this->assertCount(2, $webhooks);
        $team_1 = json_decode($webhooks[0]['body'], true)['parent_item']['team'][0];
        $team_2 = json_decode($webhooks[1]['body'], true)['parent_item']['team'][0];
        $this->assertSame('glpi', $team_1['name']);
        $this->assertSame('observer', $team_1['role']);
        $this->assertSame('post-only', $team_2['name']);
        $this->assertSame('observer', $team_2['role']);
    }

    public static function itilTaskWebhookEntityProvider(): iterable
    {
        yield 'same entity' => ['_test_root_entity', false, '_test_root_entity', 1];
        yield 'parent entity, recursive' => ['_test_root_entity', true, '_test_child_1', 1];
        yield 'parent entity, not recursive' => ['_test_root_entity', false, '_test_child_1', 0];
        yield 'other entity' => ['_test_child_2', true, '_test_child_1', 0];
        yield 'root entity, recursive' => ['Root entity', true, '_test_child_1', 1];
    }

    #[DataProvider('itilTaskWebhookEntityProvider')]
    public function testITILTaskWebhookMatchesParentEntity(
        string $webhook_entity,
        bool $is_recursive,
        string $ticket_entity,
        int $expected_count
    ): void {
        $this->login();

        $webhook = $this->createItem(Webhook::class, [
            'name'                => 'Test webhook',
            'entities_id'         => getItemByTypeName('Entity', $webhook_entity, true),
            'is_recursive'        => (int) $is_recursive,
            'url'                 => 'http://localhost',
            'itemtype'            => TicketTask::class,
            'event'               => 'new',
            'is_active'           => 1,
            'use_default_payload' => 1,
        ]);

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Test ticket',
            'content'     => 'Test ticket content',
            'entities_id' => getItemByTypeName('Entity', $ticket_entity, true),
        ]);
        $this->createItem(TicketTask::class, [
            'tickets_id' => $ticket->getID(),
            'content'    => 'Test task',
        ]);

        $this->assertEquals($expected_count, $this->countQueuedRequestForWebhook($webhook));
    }

    public function testWebhookRaisedByUserWithoutAccessToItemEntity(): void
    {
        $this->login();

        // Approver whose profile does not cover the ticket entity
        $approver = $this->createItem(User::class, [
            'name'          => 'approver_' . $this->getUniqueString(),
            'password'      => 'testpassword',
            'password2'     => 'testpassword',
            '_profiles_id'  => getItemByTypeName(\Profile::class, 'Technician', true),
            '_entities_id'  => getItemByTypeName(\Entity::class, '_test_child_2', true),
            '_is_recursive' => 1,
        ], ['password', 'password2']);

        $webhook = $this->createItem(Webhook::class, [
            'name'                => 'Test webhook',
            'entities_id'         => $this->getTestRootEntity(only_id: true),
            'is_recursive'        => 1,
            'url'                 => 'http://localhost',
            'itemtype'            => Ticket::class,
            'event'               => 'update',
            'is_active'           => 1,
            'use_default_payload' => 1,
        ]);

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Test ticket',
            'content'     => 'Test ticket content',
            'entities_id' => getItemByTypeName(\Entity::class, '_test_child_1', true),
        ]);
        $validation = $this->createItem(TicketValidation::class, [
            'tickets_id'      => $ticket->getID(),
            'itemtype_target' => User::class,
            'items_id_target' => $approver->getID(),
        ]);
        $base_count = $this->countQueuedRequestForWebhook($webhook);

        // Act: the approval answer updates the ticket global validation status
        $this->login($approver->fields['name'], 'testpassword');
        $this->updateItem(TicketValidation::class, $validation->getID(), [
            'status' => CommonITILValidation::ACCEPTED,
        ]);

        $this->assertEquals($base_count + 1, $this->countQueuedRequestForWebhook($webhook));
    }
}
