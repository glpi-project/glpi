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

use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\BadRequestHttpException;

use function Safe\json_decode;
use function Safe\json_encode;

global $CFG_GLPI;

// Send UTF8 Headers
header("Content-Type: application/json; charset=UTF-8");
Html::header_nocache();

switch ($_SERVER['REQUEST_METHOD']) {
    // GET request: build the impact graph for a given asset
    case 'GET':
        $action = $_GET["action"]  ?? "";

        $itemtype = $_GET["itemtype"] ?? "";
        // Check required params
        if (empty($itemtype)) {
            throw new BadRequestHttpException("Missing itemtype");
        }

        $item = getItemForItemtype($itemtype);
        if (!$item->canView()) {
            throw new AccessDeniedHttpException();
        }

        switch ($action) {
            case "search":
                $used     = $_GET["used"]     ?? "[]";
                $filter   = $_GET["filter"]   ?? "";
                $page     = $_GET["page"]     ?? 0;


                // Execute search
                $assets = Impact::searchAsset($itemtype, json_decode($used), $filter, $page);
                foreach ($assets['items'] as $index => $item) {
                    $item['image'] = Impact::getImpactIcon($itemtype, $item['id']);

                    $assets['items'][$index] = $item;
                }
                header('Content-Type: application/json');
                echo json_encode($assets);
                break;

            case 'load':
                $items_id = $_GET["items_id"]  ?? "";
                $view     = $_GET["view"]      ?? "graph";

                // Check required params
                if (empty($items_id)) {
                    throw new BadRequestHttpException("Missing itemtype or items_id");
                }

                if (!$item->can($items_id, READ)) {
                    throw new AccessDeniedHttpException();
                }

                // Check that the target asset exists
                if (!Impact::assetExist($itemtype, $items_id)) {
                    throw new BadRequestHttpException("Object[class=$itemtype, id=$items_id] doesn't exist");
                }

                // Prepare graph
                $item->getFromDB($items_id);
                $graph = Impact::buildGraph($item);
                $params = Impact::prepareParams($item, $graph);
                $readonly = $item->can($items_id, UPDATE);

                if ($view == "graph") {
                    // Output graph as json
                    header('Content-Type: application/json');
                    echo json_encode([
                        'graph'  => Impact::makeDataForCytoscape($graph),
                        'params' => $params,
                        'readonly' => $readonly,
                    ]);
                } elseif ($view == "list") {
                    // Output list as HTML
                    header('Content-Type: text/html');
                    Impact::displayListView($item, $graph);
                }
                break;

            default:
                throw new BadRequestHttpException("Missing or invalid 'action' parameter");
        }
        break;

        // Post request: update the store impact dependencies, compounds or items
    case 'POST':
        // Check required params
        if (!isset($_POST['impacts'])) {
            throw new BadRequestHttpException("Missing 'impacts' payload");
        }

        // Decode data (should be json)
        $data = Toolbox::jsonDecode($_POST['impacts'], true);
        if (!is_array($data)) {
            throw new BadRequestHttpException("Payload should be an array");
        }

        $readonly = true;

        // Handle context for the starting node
        $context_em = new ImpactContext();
        $context_data = $data['context'];

        // Get id and type from node_id (e.g. Computer::4 -> [Computer, 4])
        $start_node_details = explode(Impact::NODE_ID_DELIMITER, $context_data['node_id']);

        // Get impact_item for this node
        $item = getItemForItemtype($start_node_details[0]);
        $item->getFromDB($start_node_details[1]);
        $impact_item = ImpactItem::findForItem($item);
        $start_node_impact_item_id = (int) $impact_item->fields['id'];
        $readonly = !$item->can($item->fields['id'], UPDATE);

        // Stop here if readonly graph
        if ($readonly) {
            throw new AccessDeniedHttpException("Missing rights");
        }

        $context_id = 0;
        $start_node_context_input = [];
        $merge_hidden_positions = static function () use ($item, &$context_data, $context_em): void {
            if (!$item instanceof CommonDBTM) {
                return;
            }
            // Positions of nodes hidden from the current user are not sent by
            // the client, keep the stored ones so the layout is not lost for others
            $stored_positions = $context_em->fields['positions'] ?? null;
            $new_positions    = $context_data['positions'] ?? null;
            if (
                is_string($stored_positions) && Toolbox::isJSON($stored_positions)
                && is_string($new_positions) && Toolbox::isJSON($new_positions)
            ) {
                $stored_positions = json_decode($stored_positions, true);
                $new_positions    = json_decode($new_positions, true);
                if (is_array($stored_positions) && is_array($new_positions)) {
                    $visible_nodes = Impact::buildGraph($item)['nodes'];
                    $context_data['positions'] = json_encode(
                        (object) ($new_positions + array_diff_key($stored_positions, $visible_nodes))
                    );
                }
            }
        };

        $existing_context_id = $impact_item instanceof ImpactItem ? (int) $impact_item->fields["impactcontexts_id"] : 0;
        if (
            $impact_item->fields["impactcontexts_id"] == 0
            || $impact_item->fields["is_slave"] == 1
        ) {
            if ($existing_context_id > 0 && $context_em->getFromDB($existing_context_id)) {
                $merge_hidden_positions();
            }

            // There is no context OR we are slave to another context -> let's
            // create a new one
            $context_id = $context_em->add($context_data);

            // Set the context_id to be updated
            $start_node_context_input = [
                'impactcontexts_id' => $context_id,
                'is_slave'          => 0,
            ];
        } else {
            // Update existing context
            $context_id = $impact_item->fields["impactcontexts_id"];
            $context_em->getFromDB($context_id);
            $context_data['id'] = $context_id;
            $merge_hidden_positions();
            $context_em->update($context_data);
        }

        // Save impact relation delta
        $em = new ImpactRelation();
        foreach ($data['edges'] as $impact) {
            // Extract action
            $action = $impact['action'];
            unset($impact['action']);

            // Normalize ids so the checked relation is the one written
            $impact['items_id_source']   = (int) ($impact['items_id_source'] ?? 0);
            $impact['items_id_impacted'] = (int) ($impact['items_id_impacted'] ?? 0);

            // Both assets must be visible and at least one must be updatable
            $relation = new ImpactRelation();
            $relation->fields = $impact;
            if (!$relation->canPurgeItem()) {
                continue;
            }

            switch ($action) {
                case Impact::DELTA_ACTION_ADD:
                    $em->add($impact);
                    break;

                case Impact::DELTA_ACTION_UPDATE:
                    $edge['id']   = ImpactRelation::getIDFromInput($impact);
                    $edge['name'] = $impact['name'];
                    $em->update($edge);
                    break;

                case Impact::DELTA_ACTION_DELETE:
                    $impact['id'] = ImpactRelation::getIDFromInput($impact);
                    $em->delete($impact);
                    break;

                default:
                    break;
            }
        }

        // Save impact compound delta
        $compounds_mapping = [];
        $locked_compounds = [];
        $editable_compounds = [];
        $em = new ImpactCompound();
        foreach ($data['compounds'] as $id => $compound) {
            // Extract action
            $action = $compound['action'];
            $fields = [
                'name'  => $compound['name'] ?? '',
                'color' => $compound['color'] ?? '',
            ];

            // Existing compounds can only be edited if all their members can be
            if ($action != Impact::DELTA_ACTION_ADD) {
                // Use the same integer id for the check and the write
                $id = (int) $id;
                if (!ImpactCompound::canEditCompound($id)) {
                    // Keep its members attached to it
                    $locked_compounds[] = $id;
                    continue;
                }
            }

            switch ($action) {
                case Impact::DELTA_ACTION_ADD:
                    $newCompoundID = $em->add($fields);

                    // Map temporary frontend IDs to their database IDs.
                    $compounds_mapping[$id] = $newCompoundID;

                    // Update id reference in impactitem
                    // This is needed because some nodes might have this compound
                    // temporary id as their parent id
                    foreach ($data['items'] as $nodeID => $node) {
                        if ($node['parent_id'] === $id) {
                            $data['items'][$nodeID]['parent_id'] = $newCompoundID;
                        }
                    }
                    break;

                case Impact::DELTA_ACTION_UPDATE:
                    $em->update(['id' => $id] + $fields);
                    break;

                case Impact::DELTA_ACTION_DELETE:
                    $em->delete(['id' => $id]);
                    break;

                default:
                    break;
            }
        }

        // Save impact item delta
        $em = new ImpactItem();
        foreach ($data['items'] as $id => $impactItem) {
            $id = (int) $id;
            // Extract action
            $action = $impactItem['action'];

            switch ($action) {
                case Impact::DELTA_ACTION_UPDATE:
                    // The linked asset must be updatable
                    if (!$em->getFromDB($id) || !$em->canUpdateAsset()) {
                        break;
                    }

                    // Only the parent (compound) can be changed by the client
                    $input = ['id' => $id];
                    $parent_id = (int) ($impactItem['parent_id'] ?? $em->fields['parent_id']);
                    if (
                        $parent_id != $em->fields['parent_id']
                        && !in_array((int) $em->fields['parent_id'], $locked_compounds)
                        // Items entering a compound are authorized, so its check can be cached
                        && ($parent_id == 0 || ($editable_compounds[$parent_id] ??= ImpactCompound::canEditCompound($parent_id)))
                    ) {
                        $input['parent_id'] = $parent_id;
                    }

                    if ($id == $start_node_impact_item_id) {
                        $input += $start_node_context_input;
                    } elseif ($em->fields['impactcontexts_id'] == 0) {
                        // If this node has no context -> make it a slave
                        $input['impactcontexts_id'] = $context_id;
                        $input['is_slave'] = 1;
                    }

                    // Skip nodes with nothing to update
                    if (count($input) > 1) {
                        $em->update($input);
                    }
                    break;
            }
        }

        header('Content-Type: application/json');
        echo json_encode(['compounds_mapping' => $compounds_mapping]);
        break;
}
