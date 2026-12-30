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

use Glpi\Application\View\TemplateRenderer;
use Glpi\ContentTemplates\TemplateManager;
use Glpi\Features\TimelineItemAuthor;

/**
 * ITILSolution Class
 **/
class ITILSolution extends CommonDBChild
{
    use TimelineItemAuthor;

    /**
     * Author fields that cannot be set from user input.
     * @see TimelineItemAuthor
     */
    protected const AUTHOR_FIELDS = ['users_id', 'users_id_editor', 'date_creation', 'users_id_approval', 'date_approval'];

    // From CommonDBTM
    public $dohistory                   = true;
    private ?CommonITILObject $item = null;

    public static $itemtype = 'itemtype'; // Class name or field name (start with itemtype) for link to Parent
    public static $items_id = 'items_id'; // Field name

    public static function getNameField()
    {
        return 'id';
    }

    public static function getTypeName($nb = 0)
    {
        return _n('Solution', 'Solutions', $nb);
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if ($item->isNewItem()) {
            return '';
        }
        if (
            ($item instanceof CommonITILObject)
            && $item->maySolve()
        ) {
            $nb    = 0;
            $title = self::getTypeName(Session::getPluralNumber());
            if ($_SESSION['glpishow_count_on_tabs']) {
                $nb = self::countFor($item->getType(), $item->getID());
            }
            return self::createTabEntry($title, $nb, $item::getType());
        }
        return '';
    }

    public static function canView(): bool
    {
        global $CFG_GLPI;
        $itil_types = $CFG_GLPI['itil_types'];
        /** @var class-string<CommonITILObject> $type */
        foreach ($itil_types as $type) {
            if ($type::canView()) {
                return true;
            }
        }
        return false;
    }

    public static function canUpdate(): bool
    {
        //always true, will rely on ITILSolution::canUpdateItem
        return true;
    }

    public function canUpdateItem(): bool
    {
        return $this->item->maySolve();
    }

    public static function canCreate(): bool
    {
        //always true, will rely on ITILSolution::canCreateItem
        return true;
    }

    public function canCreateItem(): bool
    {
        if ($this->isParentAlreadyLoaded()) {
            return $this->item->canSolve();
        }

        $item = getItemForItemtype($this->fields['itemtype']);

        if (!($item instanceof CommonITILObject)) {
            return false;
        }

        $item->getFromDB($this->fields['items_id']);
        return $item->canSolve();
    }

    /**
     * Check if $this->item already contains the correct parent item, to avoid
     * reloading it for no reason.
     *
     * @phpstan-assert-if-true !null $this->item
     *
     * @return bool
     */
    private function isParentAlreadyLoaded(): bool
    {
        if (!isset($this->fields['itemtype'], $this->fields['items_id'])) {
            return false;
        }

        return $this->item !== null
            && $this->item->getType() === $this->fields['itemtype']
            && $this->item->getID() === $this->fields['items_id'];
    }

    public function canEdit($ID): bool
    {
        return $this->item->maySolve();
    }

    public function post_getFromDB()
    {
        // Bandaid to avoid loading parent item if not needed
        // TODO: replace by proper lazy loading
        if (!$this->isParentAlreadyLoaded()) {
            $item = getItemForItemtype($this->fields['itemtype']);
            if ($item instanceof CommonITILObject) {
                $this->item = $item;
                $this->item->getFromDB($this->fields['items_id']);
            }
        }
    }

    /**
     * Print the phone form
     *
     * @param $ID integer ID of the item
     * @param $options array
     *     - item: CommonITILObject instance
     *
     * @return bool item found
     **/
    public function showForm($ID, array $options = [])
    {
        if ($this->isNewItem()) {
            $this->getEmpty();
        }

        TemplateRenderer::getInstance()->display('components/itilobject/timeline/form_solution.html.twig', [
            'item'    => $options['parent'] ?? null,
            'subitem' => $this,
            'params'  => $options,
        ]);

        return true;
    }

    /**
     * Count solutions for specific item
     *
     * @param string  $itemtype Item type
     * @param int $items_id Item ID
     *
     * @return int
     */
    public static function countFor($itemtype, $items_id)
    {
        return countElementsInTable(
            self::getTable(),
            [
                'WHERE' => [
                    'itemtype'  => $itemtype,
                    'items_id'  => $items_id,
                ],
            ]
        );
    }

    public function prepareInputForAdd($input)
    {
        $input = $this->removeUntrustedAuthorFields($input);

        if (!isset($input['users_id']) && !(Session::isCron() || str_contains($_SERVER['REQUEST_URI'] ?? '', 'crontask.form.php'))) {
            $input['users_id'] = Session::getLoginUserID();
        }

        $parent_item = isset($input['itemtype']) ? getItemForItemtype($input['itemtype']) : null;
        if (
            !($parent_item instanceof CommonITILObject)
            || !array_key_exists('items_id', $input)
            || $parent_item->getFromDB((int) $input['items_id']) === false
        ) {
            return false;
        }

        $this->item = $parent_item;

        if (!$this->item->checkRequiredFieldsFilled()) {
            Session::addMessageAfterRedirect(
                __s('Mandatory fields are not filled.'),
                false,
                ERROR
            );
            return false;
        }

        // Handle template
        if (isset($input['_solutiontemplates_id'])) {
            $template = new SolutionTemplate();
            if (!$template->getFromDB($input['_solutiontemplates_id'])) {
                return false;
            }
            $input = array_replace(
                [
                    'content'           => $template->getRenderedContent($parent_item),
                    'solutiontypes_id'  => $template->fields['solutiontypes_id'],
                    'status'            => CommonITILValidation::WAITING,
                ],
                $input
            );
        }

        if (isset($input['_templates_id'])) {
            $template = new SolutionTemplate();
            $result = $template->getFromDB($input['_templates_id']);
            if (!$result) {
                return false;
            }
            $template_fields = $template->fields;
            unset($template_fields['id'], $template_fields['date_creation'], $template_fields['date_mod']);
            if (isset($template_fields['content'])) {
                $parent_item->getFromDB($input['items_id']);
                $template_fields['content'] = $template->getRenderedContent($parent_item);
            }
            $input = array_replace($template_fields, $input);
        }

        if (!$this->item->isStatusComputationBlocked($input)) {
            // check itil object is not already solved
            if (in_array($this->item->fields["status"], $this->item->getSolvedStatusArray())) {
                Session::addMessageAfterRedirect(
                    __s("The item is already solved, did anyone pushed a solution before you?"),
                    false,
                    ERROR
                );
                return false;
            }

            //default status for global solutions
            $status = CommonITILValidation::ACCEPTED;

            //handle autoclose, for tickets only
            if ($input['itemtype'] == Ticket::getType()) {
                $autoclosedelay =  Entity::getUsedConfig(
                    'autoclose_delay',
                    $this->item->getEntityID(),
                    '',
                    Entity::CONFIG_NEVER
                );

                // 0  or ticket status CLOSED = immediately
                if ($autoclosedelay != 0 && $this->item->fields["status"] != $this->item::CLOSED) {
                    $status = CommonITILValidation::WAITING;
                }
            }

            //Accepted; store user and date
            if ($status == CommonITILValidation::ACCEPTED) {
                $input['users_id_approval'] = Session::getLoginUserID();
                $input['date_approval'] = $_SESSION["glpi_currenttime"];
            }

            $input['status'] = $status;
        }

        // Render twig content, needed for massives action where we the content
        // can't be rendered directly in the form
        if (($input['_render_twig'] ?? false) && isset($input['content'])) {
            $html = TemplateManager::renderContentForCommonITIL(
                $this->item,
                $input['content']
            );

            // Invalid template
            if ($html === null) {
                return false;
            }

            $input['content'] = $html;
        }

        return $input;
    }

    public function post_addItem()
    {

        $item = getItemForItemtype($this->fields['itemtype']);
        if (!$item instanceof CommonITILObject) {
            return;
        }

        $item->getFromDB($this->fields['items_id']);
        $this->item = $item;

        // Handle rich-text images and uploaded documents
        $this->input["_job"] = $this->item;
        $this->input = $this->addFiles($this->input, ['force_update' => true]);

        // Add solution to duplicates
        if ($this->item instanceof Ticket && !isset($this->input['_linked_ticket'])) {
            CommonITILObject_CommonITILObject::manageLinksOnChange(Ticket::class, $this->item->getID(), [
                '_solution' => $this,
            ]);
        }

        if (!isset($this->input['_linked_ticket'])) {
            $status = $item::SOLVED;

            //handle autoclose, for tickets only
            if ($item->getType() == Ticket::getType()) {
                $autoclosedelay =  Entity::getUsedConfig(
                    'autoclose_delay',
                    $this->item->getEntityID(),
                    '',
                    Entity::CONFIG_NEVER
                );

                // 0 = immediately or ticket status CLOSED force status
                if ($autoclosedelay == 0 || $this->item->fields["status"] == $this->item::CLOSED) {
                    $status = $item::CLOSED;
                }
            }

            $this->item->update([
                'id'         => $this->item->getID(),
                'status'     => $status,
                '_trigger'   => $this,
            ]);
        }

        if (
            $this->input["itemtype"] == Ticket::class
            && $_SESSION['glpiset_solution_tech']
            && ($this->input['_disable_auto_assign'] ?? false) === false
        ) {
            Ticket::assignToMe($this->input["items_id"], $this->input["users_id"]);
        }

        parent::post_addItem();
    }

    public function prepareInputForUpdate($input)
    {

        if (!isset($this->fields['itemtype']) || !is_a($this->fields['itemtype'], CommonDBTM::class, true)) {
            return false;
        }
        $input["_job"] = new $this->fields['itemtype']();
        if (!$input["_job"]->getFromDB($this->fields["items_id"])) {
            return false;
        }

        $input = $this->removeUntrustedAuthorFields($input);

        if (isset($input['_update']) && ($uid = Session::getLoginUserID())) {
            $input["users_id_editor"] = $uid;
        }

        $status = (int) ($input['status'] ?? $this->fields['status']);
        if ($status !== (int) $this->fields['status']) {
            if (in_array($status, [CommonITILValidation::ACCEPTED, CommonITILValidation::REFUSED], true)) {
                // Values that are still in the input come from a trusted caller, see `TimelineItemAuthor`
                $input['users_id_approval'] ??= (int) Session::getLoginUserID();
                $input['date_approval']     ??= $_SESSION['glpi_currenttime'];
            } elseif ($status === CommonITILValidation::WAITING) {
                $input['users_id_approval'] = 0;
                $input['date_approval']     = 'NULL';
            }
        }

        return $input;
    }

    public function post_updateItem($history = true)
    {
        // Handle rich-text images and uploaded documents
        $this->input = $this->addFiles($this->input, ['force_update' => true]);

        parent::post_updateItem($history);
    }


    /**
     * {@inheritDoc}
     * @see CommonDBTM::getSpecificValueToDisplay()
     */
    public static function getSpecificValueToDisplay($field, $values, array $options = [])
    {

        if (!is_array($values)) {
            $values = [$field => $values];
        }

        switch ($field) {
            case 'status':
                $value = $values[$field];
                $statuses = self::getStatuses();

                return htmlescape($statuses[$value] ?? $value);
            case 'itemtype':
                if (in_array($values['itemtype'], [Ticket::class, Change::class, Problem::class])) {
                    return htmlescape($values['itemtype']::getTypeName(1));
                }
                return htmlescape($values['itemtype']);
        }

        return parent::getSpecificValueToDisplay($field, $values, $options);
    }

    /**
     * {@inheritDoc}
     * @see CommonDBTM::getSpecificValueToSelect()
     */
    public static function getSpecificValueToSelect($field, $name = '', $values = '', array $options = [])
    {

        if (!is_array($values)) {
            $values = [$field => $values];
        }

        switch ($field) {
            case 'status':
                $options['display'] = false;
                $options['value'] = $values[$field];
                return Dropdown::showFromArray($name, self::getStatuses(), $options);
            case 'itemtype':
                return Dropdown::showFromArray($field, [
                    Ticket::class => Ticket::getTypeName(1),
                    Change::class => Change::getTypeName(1),
                    Problem::class => Problem::getTypeName(1),
                ], $options);
        }

        return parent::getSpecificValueToSelect($field, $name, $values, $options);
    }

    /**
     * Return list of statuses.
     * Key as status values, values as labels.
     *
     * @return string[]
     */
    public static function getStatuses()
    {
        return [
            CommonITILValidation::WAITING  => __('Waiting for approval'),
            CommonITILValidation::REFUSED  => _x('solution', 'Refused'),
            CommonITILValidation::ACCEPTED => __('Accepted'),
        ];
    }

    public static function getIcon()
    {
        return 'ti ti-check';
    }

    public function rawSearchOptions()
    {

        $tab = [];

        $tab[] = [
            'id'                 => 'common',
            'name'               => __('Characteristics'),
        ];

        $tab[] = [
            'id'                 => 1,
            'table'              => self::getTable(),
            'field'              => 'content',
            'name'               => __('Description'),
            'datatype'           => 'text',
            'htmltext'           => true,
        ];

        $tab[] = [
            'id'                 => 2,
            'table'              => self::getTable(),
            'field'              => 'id',
            'name'               => __('ID'),
            'datatype'           => 'number',
            'massiveaction'      => false,
        ];

        $tab[] = [
            'id'                 => 3,
            'table'              => 'glpi_users',
            'field'              => 'name',
            'name'               => User::getTypeName(1),
            'datatype'           => 'dropdown',
            'right'              => 'all',
        ];

        $tab[] = [
            'id'                 => 4,
            'table'              => self::getTable(),
            'field'              => 'itemtype',
            'name'               => __('Itemtype'),
            'datatype'           => 'specific',
            'searchtype'         => 'equals',
            'massiveaction'      => false,
        ];

        $tab[] = [
            'id'                => 5,
            'table'             => SolutionType::getTable(),
            'field'             => 'name',
            'name'              => SolutionType::getTypeName(1),
            'datatype'          => 'dropdown',
            'searchtype'        => 'equals',
        ];

        return $tab;
    }

    /**
     * Allow to set the parent item
     * Some subclasses will load their parent item in their `post_getFromDB` function
     * If the parent is already loaded, it might be useful to set it with this method
     * before loading the item, thus avoiding one useless DB query (or many more queries
     * when looping on children items)
     *
     * TODO move method and `item` property into parent class
     *
     * @param CommonITILObject $parent Parent item
     *
     * @return void
     */
    final public function setParentItem(CommonITILObject $parent): void
    {
        if (static::$itemtype !== 'itemtype' && !is_a($parent, static::$itemtype)) {
            throw new LogicException("Invalid parent type");
        }

        $this->item = $parent;
    }
}
