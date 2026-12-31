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

use CommonDBTM;
use Computer;
use Entity;
use Glpi\Csv\ImpactCsvExport;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\BadRequestHttpException;
use Glpi\Plugin\Hooks;
use Glpi\Tests\DbTestCase;
use Group;
use Group_Item;
use Group_User;
use ImpactCompound;
use ImpactContext;
use ImpactItem;
use ImpactRelation;
use Item_Ticket;
use Profile;
use Ticket;
use User;

class ImpactTest extends DbTestCase
{
    public function setUp(): void
    {
        parent::setUp();

        foreach ($this->nodes as $node) {
            $id = $node['id'];
            $this->graph['nodes'][$id] = $node;
        }

        foreach ($this->forward as $edge) {
            $this->graph['edges'][] = [
                'source' => $edge[0],
                'target' => $edge[1],
                'flag'   => \Impact::DIRECTION_FORWARD,
            ];
        }

        foreach ($this->backward as $edge) {
            $this->graph['edges'][] = [
                'source' => $edge[0],
                'target' => $edge[1],
                'flag'   => \Impact::DIRECTION_BACKWARD,
            ];
        }

        foreach ($this->both as $edge) {
            $this->graph['edges'][] = [
                'source' => $edge[0],
                'target' => $edge[1],
                'flag'   => \Impact::DIRECTION_FORWARD | \Impact::DIRECTION_BACKWARD,
            ];
        }
    }

    protected function addDbCompound(string $name, string $color): int
    {
        $em = new ImpactCompound();
        $id = $em->add([
            'name'  => $name,
            'color' => $color,
        ]);

        $this->assertGreaterThan(0, $id);
        return $id;
    }

    protected function addDbNode(CommonDBTM $item, int $parent = 0): int
    {
        $em = new ImpactItem();
        $id = $em->add([
            'itemtype'  => $item->getType(),
            'items_id'  => $item->fields['id'],
            'parent_id' => $parent,
        ]);

        $this->assertGreaterThan(0, $id);
        return $id;
    }

    protected function addDbEdge(CommonDBTM $source, CommonDBTM $impacted): int
    {
        $em = new ImpactRelation();
        $id = $em->add([
            'itemtype_source'   => $source->getType(),
            'items_id_source'   => $source->fields['id'],
            'itemtype_impacted' => $impacted->getType(),
            'items_id_impacted' => $impacted->fields['id'],
        ]);

        $this->assertGreaterThan(0, $id);
        return $id;
    }

    public function testGetTabNameForItem_notCommonDBTM()
    {
        $impact = new \Impact();

        $notCommonDBTM = new \Impact();
        $this->expectException(\InvalidArgumentException::class);
        $impact->getTabNameForItem($notCommonDBTM);
    }

    public function testGetTabNameForItem_notEnabledOrITIL()
    {
        $impact = new \Impact();

        $not_enabled_or_itil = new ImpactCompound();
        $this->expectException(\InvalidArgumentException::class);
        $impact->getTabNameForItem($not_enabled_or_itil);
    }

    public function testGetTabNameForItem_tabCountDisabled()
    {
        $old_session = $_SESSION['glpishow_count_on_tabs'];
        $_SESSION['glpishow_count_on_tabs'] = false;

        $impact = new \Impact();
        $computer = new Computer();
        $tab_name = $impact->getTabNameForItem($computer);
        $_SESSION['glpishow_count_on_tabs'] = $old_session;

        $this->assertEquals("Impact analysis", strip_tags($tab_name));
    }

    public function testGetTabNameForItem_enabledAsset()
    {
        $old_session = $_SESSION['glpishow_count_on_tabs'];
        $_SESSION['glpishow_count_on_tabs'] = true;

        $impact = new \Impact();

        // Get computers
        $computer1 = getItemByTypeName('Computer', '_test_pc01');
        $computer2 = getItemByTypeName('Computer', '_test_pc02');
        $computer3 = getItemByTypeName('Computer', '_test_pc03');

        // Create an impact graph
        $this->addDbEdge($computer1, $computer2);
        $this->addDbEdge($computer2, $computer3);
        $this->assertEquals("Impact analysis 2", strip_tags($impact->getTabNameForItem($computer2)));
        $this->assertEquals("Impact analysis 2", strip_tags($impact->getTabNameForItem($computer2, '')));
        $this->assertEquals("Impact analysis 2", strip_tags($impact->getTabNameForItem($computer2, '0')));
        $this->assertEquals("Impact analysis 2", strip_tags($impact->getTabNameForItem($computer2, 0)));
        $this->assertEquals('', $impact->getTabNameForItem($computer2, 1));
        $this->assertEquals('', $impact->getTabNameForItem($computer2, '1'));
        $this->assertEquals('', $impact->getTabNameForItem($computer2, 2));
        $this->assertEquals('', $impact->getTabNameForItem($computer2, '2'));
        $_SESSION['glpishow_count_on_tabs'] = $old_session;
    }

    public function testGetTabNameForItem_ITILObject()
    {
        $old_session = $_SESSION['glpishow_count_on_tabs'];
        $_SESSION['glpishow_count_on_tabs'] = true;

        $impact = new \Impact();
        $ticket_em = new Ticket();
        $item_ticket_em = new Item_Ticket();

        // Get computers
        $computer1 = getItemByTypeName('Computer', '_test_pc01');
        $computer2 = getItemByTypeName('Computer', '_test_pc02');
        $computer3 = getItemByTypeName('Computer', '_test_pc03');

        // Create an impact graph
        $this->addDbEdge($computer1, $computer2);
        $this->addDbEdge($computer2, $computer3);

        // Create a ticket and link it to the computer
        $ticket_id = $ticket_em->add(['name' => "test", 'content' => "test"]);
        $this->assertGreaterThan(0, $ticket_id);
        $this->assertGreaterThan(
            0,
            $item_ticket_em->add([
                'itemtype'   => "Computer",
                'items_id'   => $computer2->fields['id'],
                'tickets_id' => $ticket_id,
            ])
        );

        // Get the actual ticket
        $ticket = new Ticket();
        $this->assertTrue($ticket->getFromDB($ticket_id));

        $tab_name = $impact->getTabNameForItem($ticket);
        $_SESSION['glpishow_count_on_tabs'] = $old_session;

        $this->assertEquals("Impact analysis", strip_tags($tab_name));
    }

    public function testBuildGraph_empty()
    {
        $computer = getItemByTypeName('Computer', '_test_pc01');
        $graph = \Impact::buildGraph($computer);

        $this->assertArrayHasKey("nodes", $graph);
        $this->assertArrayHasKey("edges", $graph);

        // Nodes should contain only _test_pc01
        $id = $computer->fields['id'];
        $this->assertCount(1, $graph["nodes"]);
        $this->assertEquals(
            "_test_pc01",
            $graph["nodes"]["Computer::$id"]['label']
        );

        // Edges should be empty
        $this->assertCount(0, $graph["edges"]);
    }

    public function testBuildGraph_complex()
    {
        $this->login();

        $computer1 = getItemByTypeName('Computer', '_test_pc01');
        $computer2 = getItemByTypeName('Computer', '_test_pc02');
        $computer3 = getItemByTypeName('Computer', '_test_pc03');
        $computer4 = getItemByTypeName('Computer', '_test_pc11');
        $computer5 = getItemByTypeName('Computer', '_test_pc12');
        $computer6 = getItemByTypeName('Computer', '_test_pc13');

        // Set compounds
        $compound01_id = $this->addDbCompound("_test_compound01", "#000011");
        $compound02_id = $this->addDbCompound("_test_compound02", "#110000");

        // Set impact items
        $this->addDbNode($computer1);
        $this->addDbNode($computer2, $compound01_id);
        $this->addDbNode($computer3, $compound01_id);
        $this->addDbNode($computer4, $compound02_id);
        $this->addDbNode($computer5, $compound02_id);
        $this->addDbNode($computer6, $compound02_id);

        // Set relations
        $this->addDbEdge($computer1, $computer2);
        $this->addDbEdge($computer2, $computer3);
        $this->addDbEdge($computer3, $computer4);
        $this->addDbEdge($computer4, $computer5);
        $this->addDbEdge($computer2, $computer6);
        $this->addDbEdge($computer6, $computer2);

        // Build graph from pc02
        $computer = getItemByTypeName('Computer', '_test_pc02');
        $graph = \Impact::buildGraph($computer);

        $this->assertArrayHasKey("nodes", $graph);
        $this->assertArrayHasKey("edges", $graph);

        // Nodes should contain 8 elements (6 nodes + 2 compounds)
        $this->assertCount(8, $graph["nodes"]);
        $nodes = array_filter($graph["nodes"], function ($elem) {
            return !isset($elem['color']);
        });
        $this->assertCount(6, $nodes);
        $compounds = array_filter($graph["nodes"], function ($elem) {
            return isset($elem['color']);
        });
        $this->assertCount(2, $compounds);

        // Edges should contain 6 elements (3 forward, 1 backward, 2 both)
        $this->assertCount(6, $graph["edges"]);
        $backward = array_filter($graph["edges"], function ($elem) {
            return $elem["flag"] == \Impact::DIRECTION_BACKWARD;
        });
        $this->assertCount(1, $backward);
        $forward = array_filter($graph["edges"], function ($elem) {
            return $elem["flag"] == \Impact::DIRECTION_FORWARD;
        });
        $this->assertCount(3, $forward);
        $both = array_filter($graph["edges"], function ($elem) {
            return $elem["flag"] == (\Impact::DIRECTION_FORWARD | \Impact::DIRECTION_BACKWARD);
        });
        $this->assertCount(2, $both);
    }

    public function testClean()
    {
        global $DB;

        $compound_em = new ImpactCompound();

        $computer1 = getItemByTypeName('Computer', '_test_pc01');
        $computer2 = getItemByTypeName('Computer', '_test_pc02');
        $computer3 = getItemByTypeName('Computer', '_test_pc03');
        $computer4 = getItemByTypeName('Computer', '_test_pc11');
        $computer5 = getItemByTypeName('Computer', '_test_pc12');
        $computer6 = getItemByTypeName('Computer', '_test_pc13');

        // Set compounds
        $compound01_id = $this->addDbCompound("_test_compound01", "#000011");
        $compound02_id = $this->addDbCompound("_test_compound02", "#110000");

        // Set impact items
        $this->addDbNode($computer1);
        $this->addDbNode($computer2, $compound01_id);
        $this->addDbNode($computer3, $compound01_id);
        $this->addDbNode($computer4, $compound02_id);
        $this->addDbNode($computer5, $compound02_id);
        $this->addDbNode($computer6, $compound02_id);

        // Set relations
        $this->addDbEdge($computer1, $computer2);
        $this->addDbEdge($computer2, $computer3);
        $this->addDbEdge($computer3, $computer4);
        $this->addDbEdge($computer4, $computer5);
        $this->addDbEdge($computer2, $computer6);
        $this->addDbEdge($computer6, $computer2);

        // Test queries to evaluate before and after clean
        $relations_to_computer2_query = [
            'FROM'   => ImpactRelation::getTable(),
            'WHERE' => [
                'OR' => [
                    [
                        'itemtype_source' => get_class($computer2),
                        'items_id_source' => $computer2->fields['id'],
                    ],
                    [
                        'itemtype_impacted' => get_class($computer2),
                        'items_id_impacted' => $computer2->fields['id'],
                    ],
                ],
            ],
        ];
        $impact_item_computer2_query = [
            'FROM'   => ImpactItem::getTable(),
            'WHERE'  => [
                'itemtype' => get_class($computer2),
                'items_id' => $computer2->fields['id'],
            ],
        ];
        $compound01_members_query = [
            'FROM' => ImpactItem::getTable(),
            'WHERE' => ["parent_id" => $compound01_id],
        ];

        // Before deletion
        $this->assertEquals(4, count($DB->request($relations_to_computer2_query)));
        $this->assertEquals(1, count($DB->request($impact_item_computer2_query)));
        $this->assertEquals(2, count($DB->request($compound01_members_query)));
        $this->assertTrue($compound_em->getFromDB($compound01_id));

        // Delete pc02
        $this->assertTrue(
            $computer2->delete($computer2->fields, true)
        );

        // After deletion
        $this->assertEquals(0, count($DB->request($relations_to_computer2_query)));
        $this->assertEquals(0, count($DB->request($impact_item_computer2_query)));
        $this->assertEquals(0, count($DB->request($compound01_members_query)));
        $this->assertFalse($compound_em->getFromDB($compound01_id));
    }

    private $nodes = [
        ['id' => "A"],
        ['id' => "B"],
        ['id' => "C"],
        ['id' => "D"],
        ['id' => "E"],
        ['id' => "F"],
        ['id' => "G"],
    ];

    private $forward = [
        ['A', 'B'],
        ['B', 'E'],
        ['E', 'G'],
    ];

    private $backward = [
        ['F', 'C'],
    ];

    private $both = [
        ['A', 'D'],
        ['D', 'C'],
        ['C', 'A'],
    ];

    private $graph = [
        'nodes' => [],
        'edges' => [],
    ];

    protected function bfsProvider()
    {
        return [
            [
                'a'         => ['id' => "A"],
                'b'         => ['id' => "B"],
                'direction' => \Impact::DIRECTION_FORWARD,
                'result'    => [
                    $this->graph['nodes']['A'],
                    $this->graph['nodes']['B'],
                ],
            ],
            [
                'a'         => ['id' => "A"],
                'b'         => ['id' => "E"],
                'direction' => \Impact::DIRECTION_FORWARD,
                'result'    => [
                    $this->graph['nodes']['A'],
                    $this->graph['nodes']['B'],
                    $this->graph['nodes']['E'],
                ],
            ],
            [
                'a'         => ['id' => "A"],
                'b'         => ['id' => "G"],
                'direction' => \Impact::DIRECTION_FORWARD,
                'result'    => [
                    $this->graph['nodes']['A'],
                    $this->graph['nodes']['B'],
                    $this->graph['nodes']['E'],
                    $this->graph['nodes']['G'],
                ],
            ],
            [
                'a'         => ['id' => "A"],
                'b'         => ['id' => "D"],
                'direction' => \Impact::DIRECTION_FORWARD,
                'result'    => [
                    $this->graph['nodes']['A'],
                    $this->graph['nodes']['D'],
                ],
            ],
            [
                'a'         => ['id' => "A"],
                'b'         => ['id' => "C"],
                'direction' => \Impact::DIRECTION_FORWARD,
                'result'    => [
                    $this->graph['nodes']['A'],
                    $this->graph['nodes']['D'],
                    $this->graph['nodes']['C'],
                ],
            ],
            [
                'a'         => ['id' => "A"],
                'b'         => ['id' => "D"],
                'direction' => \Impact::DIRECTION_BACKWARD,
                'result'    => [
                    $this->graph['nodes']['D'],
                    $this->graph['nodes']['C'],
                    $this->graph['nodes']['A'],
                ],
            ],
            [
                'a'         => ['id' => "A"],
                'b'         => ['id' => "C"],
                'direction' => \Impact::DIRECTION_BACKWARD,
                'result'    => [
                    $this->graph['nodes']['C'],
                    $this->graph['nodes']['A'],
                ],
            ],
            [
                'a'         => ['id' => "A"],
                'b'         => ['id' => "F"],
                'direction' => \Impact::DIRECTION_BACKWARD,
                'result'    => [
                    $this->graph['nodes']['F'],
                    $this->graph['nodes']['C'],
                    $this->graph['nodes']['A'],
                ],
            ],
        ];
    }

    public function testBfs()
    {
        $provider = $this->bfsProvider();
        foreach ($provider as $row) {
            $a = $row['a'];
            $b = $row['b'];
            $direction = $row['direction'];
            $result = $row['result'];

            $path = \Impact::bfs($this->graph, $a, $b, $direction);
            $this->assertIsArray($path);

            for ($i = 0; $i < count($path); $i++) {
                $this->assertEquals(
                    $result[$i]['id'],
                    $path[$i]['id']
                );
            }
        }
    }

    public function testFilterGraph()
    {
        $forward = \Impact::filterGraph($this->graph, \Impact::DIRECTION_FORWARD);
        $this->assertArrayHasKey('nodes', $forward);
        $this->assertArrayHasKey('edges', $forward);

        foreach ($forward['edges'] as $edge) {
            $this->assertEquals(
                \Impact::DIRECTION_FORWARD,
                \Impact::DIRECTION_FORWARD & $edge['flag']
            );
        }

        $backward = \Impact::filterGraph($this->graph, \Impact::DIRECTION_BACKWARD);
        $this->assertArrayHasKey('nodes', $backward);
        $this->assertArrayHasKey('edges', $backward);

        foreach ($backward['edges'] as $edge) {
            $this->assertEquals(
                \Impact::DIRECTION_BACKWARD,
                \Impact::DIRECTION_BACKWARD & $edge['flag']
            );
        }
    }

    public function testGetImpactIconFromConfig(): void
    {
        global $CFG_GLPI;

        foreach (['', '/glpi'] as $root_doc) {
            $CFG_GLPI['root_doc'] = $root_doc;

            foreach ($CFG_GLPI['impact_asset_types'] as $itemtype => $expected_icon) {
                $this->assertSame($root_doc . $expected_icon, \Impact::getImpactIcon($itemtype));
                // By default, targetting a particular ID does not change the result.
                $this->assertSame($root_doc . $expected_icon, \Impact::getImpactIcon($itemtype, 1));
            }

            $this->assertSame($root_doc . '/pics/impact/default.png', \Impact::getImpactIcon('NotAnAssetType'));
            // By default, targetting a particular ID does not change the result.
            $this->assertSame($root_doc . '/pics/impact/default.png', \Impact::getImpactIcon('NotAnAssetType', 1));
        }
    }

    public function testGetImpactIconFromPluginHook(): void
    {
        global $CFG_GLPI, $PLUGIN_HOOKS;

        $PLUGIN_HOOKS[Hooks::SET_ITEM_IMPACT_ICON]['tester'] = function (array $params) {
            if ($params['itemtype'] === 'PluginTesterMyAsset') {
                return $params['items_id'] > 0
                    ? sprintf('/plugins/tester/MyAsset/Picture/%d', $params['items_id'])
                    : '/plugins/tester/pics/myasset.png';
            }
            return null;
        };

        foreach (['', '/glpi'] as $root_doc) {
            $CFG_GLPI['root_doc'] = $root_doc;

            $this->assertSame($root_doc . '/plugins/tester/pics/myasset.png', \Impact::getImpactIcon('PluginTesterMyAsset'));
            $this->assertSame($root_doc . '/plugins/tester/MyAsset/Picture/7', \Impact::getImpactIcon('PluginTesterMyAsset', 7));

            $this->assertSame($root_doc . '/pics/impact/default.png', \Impact::getImpactIcon('PluginTesterAnotherAsset'));
        }
    }

    public function testSearchAssetNoRights(): void
    {
        $entity_id = getItemByTypeName('Entity', '_test_root_entity', true);
        $this->login();
        $_SESSION['glpiactiveprofile'][Computer::$rightname] = 0;

        $this->createItem(Computer::class, ['name' => 'impact-test-norights-1', 'entities_id' => $entity_id]);
        $this->createItem(Computer::class, ['name' => 'impact-test-norights-2', 'entities_id' => $entity_id]);

        $result = \Impact::searchAsset(Computer::class, [], 'impact-test-norights');
        $this->assertSame([], $result['items']);
        $this->assertSame(0, $result['total']);
    }

    public function testSearchAssetReadRight(): void
    {
        $entity_id = getItemByTypeName('Entity', '_test_root_entity', true);
        $this->login();
        $assigned_user_id = getItemByTypeName('User', 'normal', true);

        $c1 = $this->createItem(Computer::class, ['name' => 'impact-test-read-1', 'entities_id' => $entity_id]);
        $c2 = $this->createItem(Computer::class, ['name' => 'impact-test-read-2', 'entities_id' => $entity_id]);
        $c3 = $this->createItem(Computer::class, [
            'name' => 'impact-test-read-3',
            'entities_id' => $entity_id,
            'users_id_tech' => $assigned_user_id,
        ]);


        $_SESSION['glpiactiveprofile'][Computer::$rightname] = READ;

        $result = \Impact::searchAsset(Computer::class, [], 'impact-test-read');

        $this->assertSame(3, $result['total']);

        $ids = array_column($result['items'], 'id');
        $this->assertContains($c1->getID(), $ids);
        $this->assertContains($c2->getID(), $ids);
        $this->assertContains($c3->getID(), $ids);
    }

    public function testSearchAssetReadAssignedRight(): void
    {
        $entity_id = getItemByTypeName('Entity', '_test_root_entity', true);
        $this->login();
        $user_id = $_SESSION['glpiID'];

        // Direct user assignment
        $assigned = $this->createItem(Computer::class, [
            'name'          => 'impact-test-assigned-yes',
            'entities_id'   => $entity_id,
            'users_id_tech' => $user_id,
        ]);
        $not_assigned = $this->createItem(Computer::class, [
            'name'        => 'impact-test-assigned-no',
            'entities_id' => $entity_id,
        ]);

        $_SESSION['glpiactiveprofile'][Computer::$rightname] = READ_ASSIGNED;

        $result = \Impact::searchAsset(Computer::class, [], 'impact-test-assigned');
        $this->assertSame(1, $result['total']);
        $ids = array_column($result['items'], 'id');
        $this->assertContains($assigned->getID(), $ids);
        $this->assertNotContains($not_assigned->getID(), $ids);

        // Group-based tech assignment
        $group = $this->createItem(Group::class, [
            'name'        => 'impact-test-tech-group',
            'entities_id' => $entity_id,
        ]);

        // Add user to the group and reflect in session
        $this->createItem(Group_User::class, [
            'groups_id' => $group->getID(),
            'users_id'  => $user_id,
        ]);
        $_SESSION['glpigroups'][] = $group->getID();

        $group_assigned = $this->createItem(Computer::class, [
            'name'        => 'impact-test-group-assigned-yes',
            'entities_id' => $entity_id,
        ]);
        $group_not_assigned = $this->createItem(Computer::class, [
            'name'        => 'impact-test-group-assigned-no',
            'entities_id' => $entity_id,
        ]);

        // Link computer to the tech group
        $this->createItem(Group_Item::class, [
            'groups_id' => $group->getID(),
            'items_id'  => $group_assigned->getID(),
            'itemtype'  => Computer::class,
            'type'      => Group_Item::GROUP_TYPE_TECH,
        ]);

        $result = \Impact::searchAsset(Computer::class, [], 'impact-test-group-assigned');
        $this->assertSame(1, $result['total']);
        $ids = array_column($result['items'], 'id');
        $this->assertContains($group_assigned->getID(), $ids);
        $this->assertNotContains($group_not_assigned->getID(), $ids);
    }

    public function testSearchAssetReadOwnedRight(): void
    {
        $entity_id = getItemByTypeName('Entity', '_test_root_entity', true);
        $this->login();
        $user_id = $_SESSION['glpiID'];

        $owned = $this->createItem(Computer::class, [
            'name'        => 'impact-test-owned-yes',
            'entities_id' => $entity_id,
            'users_id'    => $user_id,
        ]);
        $not_owned = $this->createItem(Computer::class, [
            'name'        => 'impact-test-owned-no',
            'entities_id' => $entity_id,
        ]);

        $_SESSION['glpiactiveprofile'][Computer::$rightname] = READ_OWNED;

        $result = \Impact::searchAsset(Computer::class, [], 'impact-test-owned');
        $this->assertSame(1, $result['total']);
        $ids = array_column($result['items'], 'id');
        $this->assertContains($owned->getID(), $ids);
        $this->assertNotContains($not_owned->getID(), $ids);
    }

    public function testCsvExportChecksItemRights(): void
    {
        $this->login();
        $entity_1 = getItemByTypeName(Entity::class, '_test_child_1', true);
        $entity_2 = getItemByTypeName(Entity::class, '_test_child_2', true);

        $own_computer     = $this->createItem(Computer::class, ['name' => 'Desk PC entity 1', 'entities_id' => $entity_1]);
        $foreign_computer = $this->createItem(Computer::class, ['name' => 'Payroll server entity 2', 'entities_id' => $entity_2]);
        $foreign_ticket   = $this->createItem(Ticket::class, ['name' => 'Layoffs planning', 'content' => 'Content', 'entities_id' => $entity_2]);
        $own_peer         = $this->createItem(Computer::class, ['name' => 'Desk PC peer entity 1', 'entities_id' => $entity_1]);

        $this->addDbEdge($own_computer, $foreign_computer);
        $this->addDbEdge($own_peer, $own_computer);

        $context_id = $this->createItem(ImpactContext::class, [
            'positions' => json_encode([
                \Impact::getNodeID($own_computer)     => ['x' => 0, 'y' => 0],
                \Impact::getNodeID($own_peer)         => ['x' => 10, 'y' => 0],
                \Impact::getNodeID($foreign_computer) => ['x' => 20, 'y' => 0],
            ]),
        ])->getID();
        $own_impact_item = ImpactItem::findForItem($own_computer);
        $this->updateItem(ImpactItem::class, $own_impact_item->getID(), [
            'impactcontexts_id' => $context_id,
            'is_slave'          => 0,
        ]);

        $this->createItem(User::class, [
            'name'          => 'restricted_technician',
            'password'      => 'Restricted-Pass-123!',
            'password2'     => 'Restricted-Pass-123!',
            '_profiles_id'  => getItemByTypeName(Profile::class, 'Technician', true),
            '_entities_id'  => $entity_1,
            '_is_recursive' => 0,
        ], skip_fields: ['password', 'password2']);
        $this->login('restricted_technician', 'Restricted-Pass-123!');

        $export = function (string $itemtype, int $items_id): ?\Throwable {
            $_GET = ['itemtype' => $itemtype, 'items_id' => $items_id];
            $exception = null;
            ob_start();
            try {
                include GLPI_ROOT . '/front/impactcsv.php';
            } catch (\Throwable $e) {
                $exception = $e;
            } finally {
                ob_end_clean();
                $_GET = [];
            }
            return $exception;
        };

        $this->assertInstanceOf(AccessDeniedHttpException::class, $export(Computer::class, $foreign_computer->getID()));
        $this->assertInstanceOf(BadRequestHttpException::class, $export(Ticket::class, $foreign_ticket->getID()));
        $this->assertNull($export(Computer::class, $own_computer->getID()));

        $content = (new ImpactCsvExport($own_computer))->getFileContent();
        $ids     = array_map('intval', array_column($content, 2));
        $names   = array_column($content, 3);
        $this->assertContains($own_peer->getID(), $ids);
        $this->assertContains('Desk PC peer entity 1', $names);
        $this->assertNotContains($foreign_computer->getID(), $ids);
        $this->assertNotContains('Payroll server entity 2', $names);

        $params    = json_decode(\Impact::prepareParams($own_computer, \Impact::buildGraph($own_computer)), true);
        $positions = json_decode($params['positions'], true);
        $this->assertArrayHasKey(\Impact::getNodeID($own_peer), $positions);
        $this->assertArrayNotHasKey(\Impact::getNodeID($foreign_computer), $positions);

        $this->saveGraph($own_computer, [
            \Impact::getNodeID($own_computer) => ['x' => 5, 'y' => 5],
            \Impact::getNodeID($own_peer)     => ['x' => 15, 'y' => 5],
        ]);

        $context = new ImpactContext();
        $context->getFromDB($context_id);
        $saved_positions = json_decode($context->fields['positions'], true);
        $this->assertSame(['x' => 5, 'y' => 5], $saved_positions[\Impact::getNodeID($own_computer)]);
        $this->assertSame(['x' => 15, 'y' => 5], $saved_positions[\Impact::getNodeID($own_peer)]);
        $this->assertSame(['x' => 20, 'y' => 0], $saved_positions[\Impact::getNodeID($foreign_computer)]);
    }

    public function testSaveSlaveGraphKeepsHiddenPositions(): void
    {
        $this->login();
        $entity_1 = getItemByTypeName(Entity::class, '_test_child_1', true);
        $entity_2 = getItemByTypeName(Entity::class, '_test_child_2', true);

        $master           = $this->createItem(Computer::class, ['name' => 'Master PC entity 1', 'entities_id' => $entity_1]);
        $slave            = $this->createItem(Computer::class, ['name' => 'Slave PC entity 1', 'entities_id' => $entity_1]);
        $foreign_computer = $this->createItem(Computer::class, ['name' => 'Payroll server entity 2', 'entities_id' => $entity_2]);

        $this->addDbEdge($master, $slave);
        $this->addDbEdge($slave, $foreign_computer);

        $master_positions = json_encode([
            \Impact::getNodeID($master)           => ['x' => 0, 'y' => 0],
            \Impact::getNodeID($slave)            => ['x' => 10, 'y' => 0],
            \Impact::getNodeID($foreign_computer) => ['x' => 20, 'y' => 0],
        ]);
        $master_context_id = $this->createItem(ImpactContext::class, ['positions' => $master_positions])->getID();
        $this->updateItem(ImpactItem::class, ImpactItem::findForItem($master)->getID(), [
            'impactcontexts_id' => $master_context_id,
            'is_slave'          => 0,
        ]);
        $this->updateItem(ImpactItem::class, ImpactItem::findForItem($slave)->getID(), [
            'impactcontexts_id' => $master_context_id,
            'is_slave'          => 1,
        ]);

        $this->createItem(User::class, [
            'name'          => 'restricted_technician',
            'password'      => 'Restricted-Pass-123!',
            'password2'     => 'Restricted-Pass-123!',
            '_profiles_id'  => getItemByTypeName(Profile::class, 'Technician', true),
            '_entities_id'  => $entity_1,
            '_is_recursive' => 0,
        ], skip_fields: ['password', 'password2']);
        $this->login('restricted_technician', 'Restricted-Pass-123!');

        $this->saveGraph($slave, [
            \Impact::getNodeID($master) => ['x' => 5, 'y' => 5],
            \Impact::getNodeID($slave)  => ['x' => 15, 'y' => 5],
        ]);

        $slave_impact_item = ImpactItem::findForItem($slave);
        $new_context_id    = (int) $slave_impact_item->fields['impactcontexts_id'];
        $this->assertNotSame($master_context_id, $new_context_id);
        $this->assertSame(0, (int) $slave_impact_item->fields['is_slave']);

        $context = new ImpactContext();
        $this->assertTrue($context->getFromDB($new_context_id));
        $saved_positions = json_decode($context->fields['positions'], true);
        $this->assertSame(['x' => 5, 'y' => 5], $saved_positions[\Impact::getNodeID($master)]);
        $this->assertSame(['x' => 15, 'y' => 5], $saved_positions[\Impact::getNodeID($slave)]);
        $this->assertSame(['x' => 20, 'y' => 0], $saved_positions[\Impact::getNodeID($foreign_computer)]);

        $this->assertTrue($context->getFromDB($master_context_id));
        $this->assertSame($master_positions, $context->fields['positions']);
    }

    public function testHiddenIntermediateNodesStopTraversalInBothDirections(): void
    {
        $this->login();
        $entity_1 = getItemByTypeName(Entity::class, '_test_child_1', true);
        $entity_2 = getItemByTypeName(Entity::class, '_test_child_2', true);

        $root        = $this->createItem(Computer::class, ['name' => 'Root', 'entities_id' => $entity_1]);
        $hidden_out  = $this->createItem(Computer::class, ['name' => 'Hidden outbound', 'entities_id' => $entity_2]);
        $visible_out = $this->createItem(Computer::class, ['name' => 'Visible beyond outbound', 'entities_id' => $entity_1]);
        $hidden_in   = $this->createItem(Computer::class, ['name' => 'Hidden inbound', 'entities_id' => $entity_2]);
        $visible_in  = $this->createItem(Computer::class, ['name' => 'Visible beyond inbound', 'entities_id' => $entity_1]);

        $this->addDbEdge($root, $hidden_out);
        $this->addDbEdge($hidden_out, $visible_out);
        $this->addDbEdge($visible_in, $hidden_in);
        $this->addDbEdge($hidden_in, $root);
        $this->assertCount(5, \Impact::buildGraph($root)['nodes']);

        $this->createItem(User::class, [
            'name'          => 'restricted_technician',
            'password'      => 'Restricted-Pass-123!',
            'password2'     => 'Restricted-Pass-123!',
            '_profiles_id'  => getItemByTypeName(Profile::class, 'Technician', true),
            '_entities_id'  => $entity_1,
            '_is_recursive' => 0,
        ], skip_fields: ['password', 'password2']);
        $this->login('restricted_technician', 'Restricted-Pass-123!');

        $this->assertSame([\Impact::getNodeID($root)], array_keys(\Impact::buildGraph($root)['nodes']));

        $exported_ids = array_map('intval', array_column((new ImpactCsvExport($root))->getFileContent(), 2));
        foreach ([$hidden_out, $visible_out, $hidden_in, $visible_in] as $unreachable) {
            $this->assertNotContains($unreachable->getID(), $exported_ids);
        }
    }

    public function testRemoveItemFromCompoundWithHiddenMember(): void
    {
        $this->login();
        $entity_1 = getItemByTypeName(Entity::class, '_test_child_1', true);
        $entity_2 = getItemByTypeName(Entity::class, '_test_child_2', true);

        $removed = $this->createItem(Computer::class, ['name' => 'Removed member', 'entities_id' => $entity_1]);
        $kept    = $this->createItem(Computer::class, ['name' => 'Kept member', 'entities_id' => $entity_1]);
        $hidden  = $this->createItem(Computer::class, ['name' => 'Hidden member', 'entities_id' => $entity_2]);
        $this->addDbEdge($removed, $kept);
        $this->addDbEdge($removed, $hidden);

        $compound_id = $this->addDbCompound('Shared group', '#000011');
        $removed_id  = $this->addDbNode($removed, $compound_id);
        $kept_id     = $this->addDbNode($kept, $compound_id);
        $hidden_id   = $this->addDbNode($hidden, $compound_id);
        $this->assertFalse(\Impact::buildGraph($removed)['nodes'][$compound_id]['is_locked']);

        $this->createItem(User::class, [
            'name'          => 'restricted_technician',
            'password'      => 'Restricted-Pass-123!',
            'password2'     => 'Restricted-Pass-123!',
            '_profiles_id'  => getItemByTypeName(Profile::class, 'Technician', true),
            '_entities_id'  => $entity_1,
            '_is_recursive' => 0,
        ], skip_fields: ['password', 'password2']);
        $this->login('restricted_technician', 'Restricted-Pass-123!');

        $nodes = \Impact::buildGraph($removed)['nodes'];
        $this->assertArrayNotHasKey(\Impact::getNodeID($hidden), $nodes);
        $this->assertTrue($nodes[$compound_id]['is_locked']);

        $this->saveGraph($removed, [], [$removed_id => 0, $kept_id => $compound_id]);

        $this->assertSame(0, (int) ImpactItem::getById($removed_id)->fields['parent_id']);
        $this->assertSame($compound_id, (int) ImpactItem::getById($kept_id)->fields['parent_id']);
        $this->assertSame($compound_id, (int) ImpactItem::getById($hidden_id)->fields['parent_id']);
        $this->assertInstanceOf(ImpactCompound::class, ImpactCompound::getById($compound_id));
    }

    public function testMergeHiddenPositionsKeepsInvalidInput(): void
    {
        $computer = getItemByTypeName(Computer::class, '_test_pc01');

        $this->assertNull(\Impact::mergeHiddenPositions($computer, '{}', null));
        $this->assertSame('not json', \Impact::mergeHiddenPositions($computer, '{}', 'not json'));
        $this->assertSame('{"Computer::1":{"x":1,"y":1}}', \Impact::mergeHiddenPositions($computer, null, '{"Computer::1":{"x":1,"y":1}}'));
    }

    public function testMergeHiddenPositionsReturnsInputWhenNothingIsMissing(): void
    {
        $computer = getItemByTypeName(Computer::class, '_test_pc01');

        // The spacing would be lost if the positions went through the merge
        $new_positions = '{ "Computer::1": { "x": 5, "y": 5 }, "Computer::2": { "x": 6, "y": 6 } }';
        $this->assertSame(
            $new_positions,
            \Impact::mergeHiddenPositions($computer, '{"Computer::1":{"x":1,"y":1}}', $new_positions)
        );
    }

    public function testMergeHiddenPositionsDropsPurgedItems(): void
    {
        $this->login();
        $entity_id = getItemByTypeName(Entity::class, '_test_child_1', true);
        $root      = $this->createItem(Computer::class, ['name' => 'Root', 'entities_id' => $entity_id]);
        $purged    = $this->createItem(Computer::class, ['name' => 'Purged', 'entities_id' => $entity_id]);
        $purged_node_id = \Impact::getNodeID($purged);
        $this->deleteItem(Computer::class, $purged->getID(), true);

        $new_positions    = json_encode([\Impact::getNodeID($root) => ['x' => 5, 'y' => 5]]);
        $stored_positions = json_encode([
            \Impact::getNodeID($root) => ['x' => 0, 'y' => 0],
            $purged_node_id           => ['x' => 10, 'y' => 0],
        ]);

        $this->assertSame($new_positions, \Impact::mergeHiddenPositions($root, $stored_positions, $new_positions));
    }

    /**
     * Post a graph save through ajax/impact.php for the given root item
     *
     * @param array<string, array{x: int, y: int}> $positions
     * @param array<int, int>                      $parents   Compound id by impact item id
     */
    private function saveGraph(CommonDBTM $item, array $positions, array $parents = []): void
    {
        $prev_method = $_SERVER['REQUEST_METHOD'] ?? null;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'impacts' => json_encode([
                'context' => [
                    'node_id'   => \Impact::getNodeID($item),
                    'positions' => json_encode($positions),
                ],
                'edges'     => [],
                'compounds' => [],
                // The client always sends the root node, the endpoint attaches the new context through it
                'items'     => array_map(
                    static fn(int $parent_id): array => [
                        'action'    => \Impact::DELTA_ACTION_UPDATE,
                        'parent_id' => $parent_id,
                    ],
                    $parents + [ImpactItem::findForItem($item)->getID() => 0]
                ),
            ]),
        ];
        ob_start();
        try {
            include GLPI_ROOT . '/ajax/impact.php';
        } finally {
            ob_end_clean();
            $_POST = [];
            if ($prev_method === null) {
                unset($_SERVER['REQUEST_METHOD']);
            } else {
                $_SERVER['REQUEST_METHOD'] = $prev_method;
            }
        }
    }
}
