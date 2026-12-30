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

use Budget;
use CartridgeItem;
use CommonDBTM;
use CommonDevice;
use CommonDropdown;
use CommonITILObject;
use Computer;
use ComputerModel;
use ConsumableItem;
use DocumentType;
use Dropdown;
use Entity;
use Generator;
use Glpi\Asset\Asset_PeripheralAsset;
use Glpi\Features\AssignableItem;
use Glpi\Features\Clonable;
use Glpi\Socket;
use Glpi\Tests\DbTestCase;
use Group;
use Group_User;
use Item_DeviceSimcard;
use Location;
use Monitor;
use NetworkEquipment;
use NetworkName;
use Peripheral;
use Phone;
use PHPUnit\Framework\Attributes\DataProvider;
use Printer;
use Profile;
use Profile_User;
use Project;
use ProjectTask;
use Session;
use Software;
use SolutionType;
use State;
use Supplier;
use Symfony\Component\DomCrawler\Crawler;
use TaskCategory;
use Ticket;
use Toolbox;
use User;
use UserTitle;

use function Safe\json_decode;
use function Safe\ob_get_clean;
use function Safe\ob_start;
use function Safe\preg_match;

/* Test for inc/dropdown.class.php */

class DropdownTest extends DbTestCase
{
    public function testShowLanguages()
    {

        $opt = [ 'display_emptychoice' => true, 'display' => false ];
        $out = Dropdown::showLanguages('dropfoo', $opt);
        $this->assertStringContainsString("name='dropfoo'", $out);
        $this->assertStringContainsString("value='' selected", $out);
        $this->assertStringNotContainsString("value='0'", $out);
        $this->assertStringContainsString("value='fr_FR'", $out);

        $opt = ['display' => false, 'value' => 'cs_CZ', 'rand' => '1234'];
        $out = Dropdown::showLanguages('language', $opt);
        $this->assertStringNotContainsString("value=''", $out);
        $this->assertStringNotContainsString("value='0'", $out);
        $this->assertStringContainsString("name='language' id='dropdown_language1234", $out);
        $this->assertStringContainsString("value='cs_CZ' selected", $out);
        $this->assertStringContainsString("value='fr_FR'", $out);
    }

    public static function dataTestImport()
    {
        return [
            // input,             name,  message
            [ [ ],                '',    'missing name'],
            [ [ 'name' => ''],    '',    'empty name'],
            [ [ 'name' => ' '],   '',    'space name'],
            [ [ 'name' => ' a '], 'a',   'simple name'],
            [ [ 'name' => 'foo'], 'foo', 'simple name'],
        ];
    }

    #[DataProvider('dataTestImport')]
    public function testImport($input, $result, $msg)
    {
        $id = Dropdown::import(UserTitle::class, $input);
        if ($result) {
            $this->assertGreaterThan(0, (int) $id);
            $ut = new UserTitle();
            $this->assertTrue($ut->getFromDB($id));
            $this->assertSame($result, $ut->getField('name'));
        } else {
            $this->assertLessThan(0, (int) $id);
        }
    }

    public static function dataTestTreeImport()
    {
        return [
            // input,                                  name,    completename, message
            [ [ ],                                     '',      '',           'missing name'],
            [ [ 'name' => ''],                          '',     '',           'empty name'],
            [ [ 'name' => ' '],                         '',     '',           'space name'],
            [ [ 'name' => ' a '],                       'a',    'a',          'simple name'],
            [ [ 'name' => 'foo'],                       'foo',  'foo',        'simple name'],
            [ [ 'completename' => 'foo > bar'],         'bar',  'foo > bar',  'two names'],
            [ [ 'completename' => ' '],                 '',     '',           'only space'],
            [ [ 'completename' => '>'],                 '',     '',           'only >'],
            [ [ 'completename' => ' > '],               '',     '',           'only > and spaces'],
            [ [ 'completename' => 'foo>bar'],           'bar',  'foo > bar',  'two names with no space'],
            [ [ 'completename' => '>foo>>bar>'],        'bar',  'foo > bar',  'two names with additional >'],
            [ [ 'completename' => ' foo >   > bar > '], 'bar',  'foo > bar',  'two names with garbage'],
        ];
    }

    #[DataProvider('dataTestTreeImport')]
    public function testTreeImport($input, $result, $complete, $msg)
    {
        $input['entities_id'] = getItemByTypeName(Entity::class, '_test_root_entity', true);
        $id = Dropdown::import(Location::class, $input);
        if ($result) {
            $this->assertGreaterThan(0, (int) $id, $msg);
            $ut = new Location();
            $this->assertTrue($ut->getFromDB($id));
            $this->assertSame($result, $ut->getField('name'));
            $this->assertSame($complete, $ut->getField('completename'));
        } else {
            $this->assertLessThanOrEqual(0, (int) $id);
        }
    }

    public function testImportFindsLegacyEncodedValue(): void
    {
        global $DB;

        // Simulate GLPI 10.0.x encoded data
        $manufacturer = $this->createItem(\Manufacturer::class, ['name' => __FUNCTION__ . ' AT&#38;T']);
        $DB->setMustUnsanitizeData(true);

        $count_before = countElementsInTable(\Manufacturer::getTable());

        $this->assertSame(
            $manufacturer->getID(),
            (int) Dropdown::import(\Manufacturer::class, ['name' => __FUNCTION__ . ' AT&T'])
        );
        $this->assertSame($count_before, countElementsInTable(\Manufacturer::getTable()));
    }

    public function testGetDropdownNameAndComment()
    {
        $ret = Dropdown::getDropdownName('not_a_known_table', 1);
        $this->assertSame('', $ret);

        $subcat_id = getItemByTypeName(TaskCategory::class, '_subcat_1', true);

        // basic test returns string only
        $expected_name = '_cat_1 > _subcat_1';
        $ret = Dropdown::getDropdownName('glpi_taskcategories', $subcat_id);
        $this->assertSame($expected_name, $ret);

        // test of return with comments
        $expected_comments = <<<HTML
<span class="b">Complete name: </span>_cat_1 &gt; _subcat_1<br />
                <span class="b">Comments: </span>
    
Comment for sub-category _subcat_1
HTML;
        $ret = @Dropdown::getDropdownName('glpi_taskcategories', $subcat_id, withcomment: true);
        $this->assertSame(['name' => $expected_name, 'comment' => $expected_comments], $ret);

        $ret = Dropdown::getDropdownComments('glpi_taskcategories', $subcat_id);
        $this->assertSame($expected_comments, $ret);

        // test of return without $tooltip
        $expected_comments = 'Comment for sub-category _subcat_1';
        $ret = @Dropdown::getDropdownName('glpi_taskcategories', $subcat_id, withcomment: true, tooltip: false);
        $this->assertSame(['name' => $expected_name, 'comment' => $expected_comments], $ret);

        $ret = Dropdown::getDropdownComments('glpi_taskcategories', $subcat_id, tooltip: false);
        $this->assertSame($expected_comments, $ret);

        // test of return with translations
        $_SESSION["glpilanguage"] = Session::loadLanguage('fr_FR');
        $_SESSION['glpi_dropdowntranslations'] = \DropdownTranslation::getAvailableTranslations($_SESSION["glpilanguage"]);
        $expected_name = 'FR - _cat_1 > FR - _subcat_1';
        $expected_comments = 'FR - Commentaire pour sous-catégorie _subcat_1';

        $ret = Dropdown::getDropdownName('glpi_taskcategories', $subcat_id);
        $this->assertSame($expected_name, $ret);

        $ret = @Dropdown::getDropdownName('glpi_taskcategories', $subcat_id, withcomment: true, tooltip: false);
        $this->assertSame(['name' => $expected_name, 'comment' => $expected_comments], $ret);

        $ret = Dropdown::getDropdownComments('glpi_taskcategories', $subcat_id, tooltip: false);
        $this->assertSame($expected_comments, $ret);

        // switch back to default language
        $_SESSION["glpilanguage"] = Session::loadLanguage('en_GB');

        ////////////////////////////////
        // test for other dropdown types
        ////////////////////////////////

        ///////////
        // Computer
        $computer_id = getItemByTypeName(Computer::class, '_test_pc01', true);

        $expected_name = '_test_pc01';
        $ret = Dropdown::getDropdownName('glpi_computers', $computer_id);
        $this->assertSame($expected_name, $ret);

        $expected_comments = 'Comment for computer _test_pc01';
        $ret = @Dropdown::getDropdownName('glpi_computers', $computer_id, withcomment: true);
        $this->assertSame(['name' => $expected_name, 'comment' => $expected_comments], $ret);

        $ret = Dropdown::getDropdownComments('glpi_computers', $computer_id);
        $this->assertSame($expected_comments, $ret);

        //////////
        // Contact
        $contact_id = getItemByTypeName('Contact', '_contact01_name', true);

        $expected_name = '_contact01_name _contact01_firstname';
        $ret = Dropdown::getDropdownName('glpi_contacts', $contact_id);
        $this->assertSame($expected_name, $ret);

        // test of return with comments
        $expected_comments = <<<HTML
<span class="b">Phone: </span>0123456789<br />
            <span class="b">Phone 2: </span>0123456788<br />
            <span class="b">Mobile phone: </span>0623456789<br />
            <span class="b">Fax: </span>0123456787<br />
            <span class="b">Email: </span>_contact01_firstname._contact01_name@glpi.com<br />
                <span class="b">Comments: </span>
    
Comment for contact _contact01_name
HTML;
        $ret = @Dropdown::getDropdownName('glpi_contacts', $contact_id, withcomment: true);
        $this->assertSame(['name' => $expected_name, 'comment' => $expected_comments], $ret);

        $ret = Dropdown::getDropdownComments('glpi_contacts', $contact_id);
        $this->assertSame($expected_comments, $ret);

        // test of return without $tooltip
        $expected_comments = 'Comment for contact _contact01_name';
        $ret = @Dropdown::getDropdownName('glpi_contacts', $contact_id, withcomment: true, tooltip: false);
        $this->assertSame(['name' => $expected_name, 'comment' => $expected_comments], $ret);

        $ret = Dropdown::getDropdownComments('glpi_contacts', $contact_id, tooltip: false);
        $this->assertSame($expected_comments, $ret);

        ///////////
        // Supplier
        $supplier_id = getItemByTypeName(Supplier::class, '_suplier01_name', true);

        $expected_name = '_suplier01_name';
        $ret = Dropdown::getDropdownName('glpi_suppliers', $supplier_id);
        $this->assertSame($expected_name, $ret);

        // test of return with comments
        $expected_comments = <<<HTML
<span class="b">Phone: </span>0123456789<br />
            <span class="b">Fax: </span>0123456787<br />
            <span class="b">Email: </span>info@_supplier01_name.com<br />
                <span class="b">Comments: </span>
    
Comment for supplier _suplier01_name
HTML;
        $ret = @Dropdown::getDropdownName('glpi_suppliers', $supplier_id, withcomment: true);
        $this->assertSame(['name' => $expected_name, 'comment' => $expected_comments], $ret);

        $ret = Dropdown::getDropdownComments('glpi_suppliers', $supplier_id);
        $this->assertSame($expected_comments, $ret);

        // test of return without $tooltip
        $expected_comments = 'Comment for supplier _suplier01_name';
        $ret = @Dropdown::getDropdownName('glpi_suppliers', $supplier_id, withcomment: true, tooltip: false);
        $this->assertSame(['name' => $expected_name, 'comment' => $expected_comments], $ret);

        $ret = Dropdown::getDropdownComments('glpi_suppliers', $supplier_id, tooltip: false);
        $this->assertSame($expected_comments, $ret);

        ///////////
        // Budget
        $budget_id = getItemByTypeName(Budget::class, '_budget01', true);

        $expected_name = '_budget01';
        $ret = Dropdown::getDropdownName('glpi_budgets', $budget_id);
        $this->assertSame($expected_name, $ret);

        // test of return with comments
        $expected_comments = <<<HTML
<span class="b">Location: </span>_location01<br />
            <span class="b">Type: </span>_budgettype01<br />
            <span class="b">Start date: </span>2016-10-18 <br />
            <span class="b">End date: </span>2016-12-31 <br />
                <span class="b">Comments: </span>
    
Comment for budget _budget01
HTML;
        $ret = @Dropdown::getDropdownName('glpi_budgets', $budget_id, withcomment: true);
        $this->assertSame(['name' => $expected_name, 'comment' => $expected_comments], $ret);

        $ret = Dropdown::getDropdownComments('glpi_budgets', $budget_id);
        $this->assertSame($expected_comments, $ret);

        // test of return without $tooltip
        $expected_comments = 'Comment for budget _budget01';
        $ret = @Dropdown::getDropdownName('glpi_budgets', $budget_id, withcomment: true, tooltip: false);
        $this->assertSame(['name' => $expected_name, 'comment' => $expected_comments], $ret);

        $ret = Dropdown::getDropdownComments('glpi_budgets', $budget_id, tooltip: false);
        $this->assertSame($expected_comments, $ret);

        ///////////
        // Location
        $location_id = getItemByTypeName(Location::class, '_location01', true);

        $expected_name = '_location01';
        $ret = Dropdown::getDropdownName('glpi_locations', $location_id);
        $this->assertSame($expected_name, $ret);

        // test of return with comments
        $expected_comments = <<<HTML
<span class="b">Complete name: </span>_location01<br />
                <span class="b">Comments: </span>
    
Comment for location _location01
HTML;
        $ret = @Dropdown::getDropdownName('glpi_locations', $location_id, withcomment: true);
        $this->assertSame(['name' => $expected_name, 'comment' => $expected_comments], $ret);

        $ret = Dropdown::getDropdownComments('glpi_locations', $location_id);
        $this->assertSame($expected_comments, $ret);

        // test of return without $tooltip
        $expected_comments = 'Comment for location _location01';
        $ret = @Dropdown::getDropdownName('glpi_locations', $location_id, withcomment: true, tooltip: false);
        $this->assertSame(['name' => $expected_name, 'comment' => $expected_comments], $ret);

        $ret = Dropdown::getDropdownComments('glpi_locations', $location_id, tooltip: false);
        $this->assertSame($expected_comments, $ret);

        //Location with code only:
        $location_id = getItemByTypeName(Location::class, '_location02 > _sublocation02', true);

        $expected_name = "_location02 > _sublocation02 - code_sublocation02";
        $ret = Dropdown::getDropdownName('glpi_locations', $location_id);
        $this->assertSame($expected_name, $ret);

        // test of return with comments
        $expected_comments = <<<HTML
<span class="b">Complete name: </span>_location02 &gt; _sublocation02<br />
            <span class="b">Code: </span>code_sublocation02<br />
                <span class="b">Comments: </span>
    
Comment for location _sublocation02
HTML;
        $ret = @Dropdown::getDropdownName('glpi_locations', $location_id, withcomment: true);
        $this->assertSame(['name' => $expected_name, 'comment' => $expected_comments], $ret);

        $ret = Dropdown::getDropdownComments('glpi_locations', $location_id);
        $this->assertSame($expected_comments, $ret);

        // test of return without $tooltip
        $expected_comments = 'Comment for location _sublocation02';
        $ret = @Dropdown::getDropdownName('glpi_locations', $location_id, withcomment: true, tooltip: false);
        $this->assertSame(['name' => $expected_name, 'comment' => $expected_comments], $ret);

        $ret = Dropdown::getDropdownComments('glpi_locations', $location_id, tooltip: false);
        $this->assertSame($expected_comments, $ret);

        //Location with alias only:
        $location_id = getItemByTypeName(Location::class, '_location02 > _sublocation03', true);

        $expected_name = "alias_sublocation03";
        $ret = Dropdown::getDropdownName('glpi_locations', $location_id);
        $this->assertSame($expected_name, $ret);

        // test of return with comments
        $expected_comments = <<<HTML
<span class="b">Complete name: </span>_location02 &gt; _sublocation03<br />
            <span class="b">Alias: </span>alias_sublocation03<br />
                <span class="b">Comments: </span>
    
Comment for location _sublocation03
HTML;
        $ret = @Dropdown::getDropdownName('glpi_locations', $location_id, withcomment: true);
        $this->assertSame(['name' => $expected_name, 'comment' => $expected_comments], $ret);

        $ret = Dropdown::getDropdownComments('glpi_locations', $location_id);
        $this->assertSame($expected_comments, $ret);

        // test of return without $tooltip
        $expected_comments = 'Comment for location _sublocation03';
        $ret = @Dropdown::getDropdownName('glpi_locations', $location_id, withcomment: true, tooltip: false);
        $this->assertSame(['name' => $expected_name, 'comment' => $expected_comments], $ret);

        $ret = Dropdown::getDropdownComments('glpi_locations', $location_id, tooltip: false);
        $this->assertSame($expected_comments, $ret);

        //Location with alias and code:
        $location_id = getItemByTypeName(Location::class, '_location02 > _sublocation04', true);

        $expected_name = "alias_sublocation04 - code_sublocation04";
        $ret = Dropdown::getDropdownName('glpi_locations', $location_id);
        $this->assertSame($expected_name, $ret);

        // test of return with comments
        $expected_comments = <<<HTML
<span class="b">Complete name: </span>_location02 &gt; _sublocation04<br />
            <span class="b">Alias: </span>alias_sublocation04<br />
            <span class="b">Code: </span>code_sublocation04<br />
                <span class="b">Comments: </span>
    
Comment for location _sublocation04
HTML;
        $ret = @Dropdown::getDropdownName('glpi_locations', $location_id, withcomment: true);
        $this->assertSame(['name' => $expected_name, 'comment' => $expected_comments], $ret);

        $ret = Dropdown::getDropdownComments('glpi_locations', $location_id);
        $this->assertSame($expected_comments, $ret);

        // test of return without $tooltip
        $expected_comments = 'Comment for location _sublocation04';
        $ret = @Dropdown::getDropdownName('glpi_locations', $location_id, withcomment: true, tooltip: false);
        $this->assertSame(['name' => $expected_name, 'comment' => $expected_comments], $ret);

        $ret = Dropdown::getDropdownComments('glpi_locations', $location_id, tooltip: false);
        $this->assertSame($expected_comments, $ret);
    }

    public static function locationAddressCommentProvider(): iterable
    {
        $full = ['address' => '1 rue X', 'postcode' => '75001', 'town' => 'Paris', 'country' => 'France'];

        yield 'full address' => [$full, "1 rue X<br />\n75001 - Paris - France"];
        yield 'postcode only' => [['postcode' => '75001'], '75001'];
        yield 'address and postcode' => [['address' => '1 rue X', 'postcode' => '75001'], "1 rue X<br />\n75001"];
        yield 'postcode and town' => [['postcode' => '75001', 'town' => 'Paris'], '75001 - Paris'];
        yield 'without postcode' => [['address' => '1 rue X', 'town' => 'Paris', 'country' => 'France'], "1 rue X<br />\nParis - France"];
        yield 'postcode and country' => [['postcode' => '75001', 'country' => 'France'], '75001 - France'];
    }

    #[DataProvider('locationAddressCommentProvider')]
    public function testLocationAddressComment(array $fields, string $expected_address): void
    {
        $location = $this->createItem(Location::class, [
            'name'        => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
        ] + $fields);

        $ret = Dropdown::getDropdownComments('glpi_locations', $location->getID());
        $this->assertStringContainsString(
            '<span class="b">Address: </span>' . $expected_address . '<br />',
            $ret
        );
    }

    public function testEmptyDropdownComments(): void
    {
        $item = $this->createItem(
            Computer::class,
            [
                'name'        => __METHOD__,
                'comment'     => '',
                'entities_id' => $this->getTestRootEntity(true),
            ],
        );
        $this->assertSame('', Dropdown::getDropdownComments('glpi_computers', $item->getID()));
    }

    public static function dataGetValueWithUnit()
    {
        return [
            [1,      'auto',        null, '1024 KiB'],
            [1,      'auto',        null, '1024 KiB'],
            [1025,   'auto',        null, '1 GiB'],
            [1,      'year',        null, '1 year'],
            [2,      'year',        null, '2 years'],
            [3,      '%',           null, '3%'],
            ['foo',  'bar',         null, 'foo bar'],
            [1,      'month',       null, '1 month'],
            [2,      'month',       null, '2 months'],
            ['any',  '',            null, 'any'],
            [1,      'day',         null, '1 day'],
            [2,      'day',         null, '2 days'],
            [1,      'hour',        null, '1 hour'],
            [2,      'hour',        null, '2 hours'],
            [1,      'minute',      null, '1 minute'],
            [2,      'minute',      null, '2 minutes'],
            [1,      'second',      null, '1 second'],
            [2,      'second',      null, '2 seconds'],
            [1,      'millisecond', null, '1 millisecond'],
            [2,      'millisecond', null, '2 milliseconds'],
            [10,     'bar',         null, '10 bar'],

            [3.3597, '%',           0,    '3%'],
            [3.3597, '%',           2,    '3.36%'],
            [3.3597, '%',           6,    '3.359700%'],
            [3579,   'day',         0,    '3 579 days'],
        ];
    }

    #[DataProvider('dataGetValueWithUnit')]
    public function testGetValueWithUnit($input, $unit, $decimals, $expected)
    {
        $value = $decimals !== null
         ? Dropdown::getValueWithUnit($input, $unit, $decimals)
         : Dropdown::getValueWithUnit($input, $unit);
        $this->assertSame($expected, $value);
    }

    public static function getDropdownValueProvider()
    {
        return [
            [
                'params' => [
                    'display_emptychoice'   => 0,
                    'itemtype'              => TaskCategory::class,
                ],
                'expected'  => [
                    'results' => [
                        0 => [
                            'text'      => 'Root entity',
                            'children'  => [
                                0 => [
                                    'id'             => getItemByTypeName(TaskCategory::class, '_cat_1', true),
                                    'text'           => '_cat_1',
                                    'level'          => 1,
                                    'title'          => '_cat_1 - Comment for category _cat_1',
                                    'selection_text' => '_cat_1',
                                ],
                                1 => [
                                    'id'             => getItemByTypeName(TaskCategory::class, '_subcat_1', true),
                                    'text'           => '_subcat_1',
                                    'level'          => 2,
                                    'title'          => '_cat_1 > _subcat_1 - Comment for sub-category _subcat_1',
                                    'selection_text' => '_cat_1 > _subcat_1',
                                ],
                                2 => [
                                    'id'             => getItemByTypeName(TaskCategory::class, 'R&D', true),
                                    'text'           => 'R&D',
                                    'level'          => 2,
                                    'title'          => '_cat_1 > R&D - Comment for sub-category _subcat_2',
                                    'selection_text' => '_cat_1 > R&D',
                                ],
                            ],
                            'itemtype' => Entity::class,
                        ],
                    ],
                    'count' => 3,
                ],
            ], [
                'params' => [
                    'display_emptychoice'   => 0,
                    'itemtype'              => TaskCategory::class,
                    'searchText'            => 'subcat',
                ],
                'expected'  => [
                    'results' => [
                        0 => [
                            'text'      => 'Root entity',
                            'children'  => [
                                0 => [
                                    'id'     => getItemByTypeName(TaskCategory::class, '_cat_1', true),
                                    'text'   => '_cat_1',
                                    'level'  => 1,
                                    'disabled' => true,
                                ],
                                1 => [
                                    'id'             => getItemByTypeName(TaskCategory::class, '_subcat_1', true),
                                    'text'           => '_subcat_1',
                                    'level'          => 2,
                                    'title'          => '_cat_1 > _subcat_1 - Comment for sub-category _subcat_1',
                                    'selection_text' => '_cat_1 > _subcat_1',
                                ],
                            ],
                            'itemtype' => Entity::class,
                        ],
                    ],
                    'count' => 1,
                ],
            ], [
                'params' => [
                    'display_emptychoice'   => 0,
                    'itemtype'              => TaskCategory::class,
                    'searchText'            => '_cat_1 > _subcat',
                ],
                'expected'  => [
                    'results' => [
                        0 => [
                            'text'      => 'Root entity',
                            'children'  => [
                                0 => [
                                    'id'     => getItemByTypeName(TaskCategory::class, '_cat_1', true),
                                    'text'   => '_cat_1',
                                    'level'  => 1,
                                    'disabled' => true,
                                ],
                                1 => [
                                    'id'             => getItemByTypeName(TaskCategory::class, '_subcat_1', true),
                                    'text'           => '_subcat_1',
                                    'level'          => 2,
                                    'title'          => '_cat_1 > _subcat_1 - Comment for sub-category _subcat_1',
                                    'selection_text' => '_cat_1 > _subcat_1',
                                ],
                            ],
                            'itemtype' => Entity::class,
                        ],
                    ],
                    'count' => 1,
                ],
            ], [
                'params' => [
                    'display_emptychoice'   => 0,
                    'itemtype'              => TaskCategory::class,
                    'searchText'            => 'R&D',
                ],
                'expected'  => [
                    'results' => [
                        0 => [
                            'text'      => 'Root entity',
                            'children'  => [
                                0 => [
                                    'id'     => getItemByTypeName(TaskCategory::class, '_cat_1', true),
                                    'text'   => '_cat_1',
                                    'level'  => 1,
                                    'disabled' => true,
                                ],
                                1 => [
                                    'id'             => getItemByTypeName(TaskCategory::class, 'R&D', true),
                                    'text'           => 'R&D',
                                    'level'          => 2,
                                    'title'          => '_cat_1 > R&D - Comment for sub-category _subcat_2',
                                    'selection_text' => '_cat_1 > R&D',
                                ],
                            ],
                            'itemtype' => Entity::class,
                        ],
                    ],
                    'count' => 1,
                ],
            ], [
                'params' => [
                    'display_emptychoice'   => 1,
                    'emptylabel'            => 'EEEEEE',
                    'itemtype'              => TaskCategory::class,
                ],
                'expected'  => [
                    'results' => [
                        0 => [
                            'id'        => 0,
                            'text'      => 'EEEEEE',
                        ],
                        1 => [
                            'text'      => 'Root entity',
                            'children'  => [
                                0 => [
                                    'id'             => getItemByTypeName(TaskCategory::class, '_cat_1', true),
                                    'text'           => '_cat_1',
                                    'level'          => 1,
                                    'title'          => '_cat_1 - Comment for category _cat_1',
                                    'selection_text' => '_cat_1',
                                ],
                                1 => [
                                    'id'             => getItemByTypeName(TaskCategory::class, '_subcat_1', true),
                                    'text'           => '_subcat_1',
                                    'level'          => 2,
                                    'title'          => '_cat_1 > _subcat_1 - Comment for sub-category _subcat_1',
                                    'selection_text' => '_cat_1 > _subcat_1',
                                ],
                                2 => [
                                    'id'             => getItemByTypeName(TaskCategory::class, 'R&D', true),
                                    'text'           => 'R&D',
                                    'level'          => 2,
                                    'title'          => '_cat_1 > R&D - Comment for sub-category _subcat_2',
                                    'selection_text' => '_cat_1 > R&D',
                                ],
                            ],
                            'itemtype' => Entity::class,
                        ],
                    ],
                    'count' => 3,
                ],
            ], [
                'params' => [
                    'display_emptychoice'   => 0,
                    'itemtype'              => TaskCategory::class,
                    'used'                  => [getItemByTypeName(TaskCategory::class, '_cat_1', true)],
                ],
                'expected'  => [
                    'results' => [
                        0 => [
                            'text'      => 'Root entity',
                            'children'  => [
                                0 => [
                                    'id'     => getItemByTypeName(TaskCategory::class, '_cat_1', true),
                                    'text'   => '_cat_1',
                                    'level'  => 1,
                                    'disabled' => true,
                                ],
                                1 => [
                                    'id'             => getItemByTypeName(TaskCategory::class, '_subcat_1', true),
                                    'text'           => '_subcat_1',
                                    'level'          => 2,
                                    'title'          => '_cat_1 > _subcat_1 - Comment for sub-category _subcat_1',
                                    'selection_text' => '_cat_1 > _subcat_1',
                                ],
                                2 => [
                                    'id'             => getItemByTypeName(TaskCategory::class, 'R&D', true),
                                    'text'           => 'R&D',
                                    'level'          => 2,
                                    'title'          => '_cat_1 > R&D - Comment for sub-category _subcat_2',
                                    'selection_text' => '_cat_1 > R&D',
                                ],
                            ],
                            'itemtype' => Entity::class,
                        ],
                    ],
                    'count' => 2,
                ],
            ], [
                'params' => [
                    'display_emptychoice'   => 0,
                    'itemtype'              => Computer::class,
                    'entity_restrict'       => getItemByTypeName(Entity::class, '_test_child_2', true),
                ],
                'expected'  => [
                    'results'   => [
                        0 => [
                            'text'      => 'Root entity > _test_root_entity > _test_child_2',
                            'children'  => [
                                0 => [
                                    'id'     => getItemByTypeName(Computer::class, '_test_pc21', true),
                                    'text'   => '_test_pc21',
                                    'title'  => '_test_pc21',
                                ],
                                1 => [
                                    'id'     => getItemByTypeName(Computer::class, '_test_pc22', true),
                                    'text'   => '_test_pc22',
                                    'title'  => '_test_pc22',
                                ],
                            ],
                            'itemtype' => Entity::class,
                        ],
                    ],
                    'count'     => 2,
                ],
            ], [
                'params' => [
                    'display_emptychoice'   => 0,
                    'itemtype'              => Computer::class,
                    'entity_restrict'       => '[' . getItemByTypeName(Entity::class, '_test_child_2', true) . ']',
                ],
                'expected'  => [
                    'results'   => [
                        0 => [
                            'text'      => 'Root entity > _test_root_entity > _test_child_2',
                            'children'  => [
                                0 => [
                                    'id'     => getItemByTypeName(Computer::class, '_test_pc21', true),
                                    'text'   => '_test_pc21',
                                    'title'  => '_test_pc21',
                                ],
                                1 => [
                                    'id'     => getItemByTypeName(Computer::class, '_test_pc22', true),
                                    'text'   => '_test_pc22',
                                    'title'  => '_test_pc22',
                                ],
                            ],
                            'itemtype' => Entity::class,
                        ],
                    ],
                    'count'     => 2,
                ],
            ], [
                'params' => [
                    'display_emptychoice'   => 0,
                    'itemtype'              => Computer::class,
                    'entity_restrict'       => getItemByTypeName(Entity::class, '_test_child_2', true),
                    'searchText'            => '22',
                ],
                'expected'  => [
                    'results'   => [
                        0 => [
                            'text'      => 'Root entity > _test_root_entity > _test_child_2',
                            'children'  => [
                                0 => [
                                    'id'     => getItemByTypeName(Computer::class, '_test_pc22', true),
                                    'text'   => '_test_pc22',
                                    'title'  => '_test_pc22',
                                ],
                            ],
                            'itemtype' => Entity::class,
                        ],
                    ],
                    'count'     => 1,
                ],
            ], [
                'params' => [
                    'display_emptychoice'   => 0,
                    'itemtype'              => TaskCategory::class,
                    'searchText'            => 'subcat',
                    'toadd'                 => [
                        'key'  => 'subcat value',
                        'key2' => "subcat value with unescaped \t and escaped \\t",
                        'key3' => 'not matching the search',
                    ],
                ],
                'expected'  => [
                    'results' => [
                        [
                            'id'     => 'key',
                            'text'   => 'subcat value',
                        ],
                        [
                            'id'     => 'key2',
                            'text'   => "subcat value with unescaped \t and escaped \\t",
                        ],
                        [
                            'text'      => 'Root entity',
                            'children'  => [
                                0 => [
                                    'id'     => getItemByTypeName(TaskCategory::class, '_cat_1', true),
                                    'text'   => '_cat_1',
                                    'level'  => 1,
                                    'disabled' => true,
                                ],
                                1 => [
                                    'id'             => getItemByTypeName(TaskCategory::class, '_subcat_1', true),
                                    'text'           => '_subcat_1',
                                    'level'          => 2,
                                    'title'          => '_cat_1 > _subcat_1 - Comment for sub-category _subcat_1',
                                    'selection_text' => '_cat_1 > _subcat_1',
                                ],
                            ],
                            'itemtype' => Entity::class,
                        ],
                    ],
                    'count' => 1,
                ],
            ], [
                'params' => [
                    'display_emptychoice'   => 0,
                    'itemtype'              => TaskCategory::class,
                    'searchText'            => 'subcat',
                ],
                'expected'  => [
                    'results' => [
                        0 => [
                            'text'      => 'Root entity',
                            'children'  => [
                                0 => [
                                    'id'             => getItemByTypeName(TaskCategory::class, '_subcat_1', true),
                                    'text'           => '_cat_1 > _subcat_1',
                                    'level'          => 0,
                                    'title'          => '_cat_1 > _subcat_1 - Comment for sub-category _subcat_1',
                                    'selection_text' => '_cat_1 > _subcat_1',
                                ],
                            ],
                            'itemtype' => Entity::class,
                        ],
                    ],
                    'count' => 1,
                ],
                'session_params' => [
                    'glpiuse_flat_dropdowntree' => true,
                ],
            ], [
                'params' => [
                    'display_emptychoice'   => 0,
                    'itemtype'              => TaskCategory::class,
                ],
                'expected'  => [
                    'results' => [
                        0 => [
                            'text'      => 'Root entity',
                            'children'  => [
                                0 => [
                                    'id'             => getItemByTypeName(TaskCategory::class, '_cat_1', true),
                                    'text'           => '_cat_1',
                                    'level'          => 0,
                                    'title'          => '_cat_1 - Comment for category _cat_1',
                                    'selection_text' => '_cat_1',
                                ],
                                1 => [
                                    'id'             => getItemByTypeName(TaskCategory::class, '_subcat_1', true),
                                    'text'           => '_cat_1 > _subcat_1',
                                    'level'          => 0,
                                    'title'          => '_cat_1 > _subcat_1 - Comment for sub-category _subcat_1',
                                    'selection_text' => '_cat_1 > _subcat_1',
                                ],
                                2 => [
                                    'id'             => getItemByTypeName(TaskCategory::class, 'R&D', true),
                                    'text'           => '_cat_1 > R&D',
                                    'level'          => 0,
                                    'title'          => '_cat_1 > R&D - Comment for sub-category _subcat_2',
                                    'selection_text' => '_cat_1 > R&D',
                                ],
                            ],
                            'itemtype' => Entity::class,
                        ],
                    ],
                    'count' => 3,
                ],
                'session_params' => [
                    'glpiuse_flat_dropdowntree' => true,
                ],
            ], [
                'params' => [
                    'display_emptychoice'   => 0,
                    'itemtype'              => TaskCategory::class,
                    'searchText'            => 'subcat',
                    'permit_select_parent'  => true,
                ],
                'expected'  => [
                    'results' => [
                        0 => [
                            'text'      => 'Root entity',
                            'children'  => [
                                0 => [
                                    'id'             => getItemByTypeName(TaskCategory::class, '_cat_1', true),
                                    'text'           => '_cat_1',
                                    'level'          => 1,
                                    'title'          => '_cat_1 - Comment for category _cat_1',
                                    'selection_text' => '_cat_1',
                                ],
                                1 => [
                                    'id'             => getItemByTypeName(TaskCategory::class, '_subcat_1', true),
                                    'text'           => '_subcat_1',
                                    'level'          => 2,
                                    'title'          => '_cat_1 > _subcat_1 - Comment for sub-category _subcat_1',
                                    'selection_text' => '_cat_1 > _subcat_1',
                                ],
                            ],
                            'itemtype' => Entity::class,
                        ],
                    ],
                    'count' => 1,
                ],
            ], [
                // search using id on CommonTreeDropdown but without "glpiis_ids_visible" set to true -> no results
                'params' => [
                    'display_emptychoice'   => 0,
                    'itemtype'              => TaskCategory::class,
                    'searchText'            => getItemByTypeName(TaskCategory::class, '_subcat_1', true),
                ],
                'expected'  => [
                    'results' => [
                    ],
                    'count' => 0,
                ],
                'session_params' => [
                    'glpiis_ids_visible' => false,
                ],
            ], [
                // search using id on CommonTreeDropdown with "glpiis_ids_visible" set to true -> results
                'params' => [
                    'display_emptychoice'   => 0,
                    'itemtype'              => TaskCategory::class,
                    'searchText'            => getItemByTypeName(TaskCategory::class, '_subcat_1', true),
                ],
                'expected'  => [
                    'results' => [
                        0 => [
                            'text'      => 'Root entity',
                            'children'  => [
                                0 => [
                                    'id'             => getItemByTypeName(TaskCategory::class, '_cat_1', true),
                                    'text'           => '_cat_1',
                                    'level'          => 1,
                                    'disabled'       => true,
                                ],
                                1 => [
                                    'id'             => getItemByTypeName(TaskCategory::class, '_subcat_1', true),
                                    'text'           => '_subcat_1 (' . getItemByTypeName(TaskCategory::class, '_subcat_1', true) . ')',
                                    'level'          => 2,
                                    'title'          => '_cat_1 > _subcat_1 - Comment for sub-category _subcat_1',
                                    'selection_text' => '_cat_1 > _subcat_1',
                                ],
                            ],
                            'itemtype' => Entity::class,
                        ],
                    ],
                    'count' => 1,
                ],
                'session_params' => [
                    'glpiis_ids_visible' => true,
                ],
            ], [
                // search using id on "not a CommonTreeDropdown" but without "glpiis_ids_visible" set to true -> no results
                'params' => [
                    'display_emptychoice'   => 0,
                    'itemtype'              => DocumentType::class,
                    'searchText'            => getItemByTypeName(DocumentType::class, 'markdown', true),
                ],
                'expected'  => [
                    'results' => [
                    ],
                    'count' => 0,
                ],
                'session_params' => [
                    'glpiis_ids_visible' => false,
                ],
            ], [
                // search using id on "not a CommonTreeDropdown" with "glpiis_ids_visible" set to true -> results
                'params' => [
                    'display_emptychoice'   => 0,
                    'itemtype'              => DocumentType::class,
                    'searchText'            => getItemByTypeName(DocumentType::class, 'markdown', true),
                ],
                'expected'  => [
                    'results' => [
                        0 => [
                            'id'             => getItemByTypeName(DocumentType::class, 'markdown', true),
                            'text'           => 'markdown (' . getItemByTypeName(DocumentType::class, 'markdown', true) . ')',
                            'title'          => 'markdown',
                        ],
                    ],
                    'count' => 1,
                ],
                'session_params' => [
                    'glpiis_ids_visible' => true,
                ],
            ], [
                'params' => [
                    'display_emptychoice' => 0,
                    'itemtype'            => ComputerModel::class,
                ],
                'expected'  => [
                    'results'   => [
                        [
                            'id'     => getItemByTypeName(ComputerModel::class, '_test_computermodel_1', true),
                            'text'   => '_test_computermodel_1 - CMP_ADEAF5E1',
                            'title'  => '_test_computermodel_1 - CMP_ADEAF5E1',
                        ],
                        [
                            'id'     => getItemByTypeName(ComputerModel::class, '_test_computermodel_2', true),
                            'text'   => '_test_computermodel_2 - CMP_567AEC68',
                            'title'  => '_test_computermodel_2 - CMP_567AEC68',
                        ],
                    ],
                    'count'     => 2,
                ],
            ], [
                'params' => [
                    'display_emptychoice' => 0,
                    'itemtype'            => ComputerModel::class,
                    'searchText'          => 'CMP_56',
                ],
                'expected'  => [
                    'results'   => [
                        [
                            'id'     => getItemByTypeName(ComputerModel::class, '_test_computermodel_2', true),
                            'text'   => '_test_computermodel_2 - CMP_567AEC68',
                            'title'  => '_test_computermodel_2 - CMP_567AEC68',
                        ],
                    ],
                    'count'     => 1,
                ],
            ], [
                'params' => [
                    'display_emptychoice' => 0,
                    'itemtype'            => Socket::class,
                    'searchText'          => '_socket01',
                ],
                'expected'  => [
                    'results'   => [
                        [
                            'id'     => getItemByTypeName(Socket::class, '_socket01', true),
                            'text'   => '_socket01',
                            'title'  => '_socket01 - Comment for socket _socket01',
                        ],
                    ],
                    'count'     => 1,
                ],
            ],
            // This test verifies the behavior of searches by ID when $_SESSION['glpiis_ids_visible'] is true.
            // Specifically, it checks that a WHERE clause is applied on the index name ("id")
            // when 'searchText' contains only numeric characters (one or more), with no other characters.
            // This condition is evaluated in two contexts: when the related object is either a CommonDropdown or a CommonTreeDropdown.
            // Therefore, we cover both cases by testing with TaskCategory (CommonTreeDropdown) and ComputerModel (CommonDropdown).
            // Additionally, we use both string and integer values for 'searchText' to ensure proper handling and to validate the regex used in preg_match.
            [
                'params' => [
                    'display_emptychoice' => 0,
                    'itemtype'            => TaskCategory::class,
                    'searchText'          => (int) getItemByTypeName(TaskCategory::class, '_cat_1', true), // search commonTreeDropdown by id as int
                ],
                'expected'  => [
                    'results'   => [
                        [
                            'text'   => 'Root entity',
                            'children' => [
                                0 => [
                                    'id'             => getItemByTypeName(TaskCategory::class, '_cat_1', true),
                                    'text'           => '_cat_1',
                                    'level'          => 1,
                                    'title'          => '_cat_1 - Comment for category _cat_1',
                                    'selection_text' => '_cat_1',
                                ],
                                1 => [
                                    'id'             => getItemByTypeName(TaskCategory::class, '_subcat_1', true),
                                    'text'           => '_subcat_1',
                                    'level'          => 2,
                                    'title'          => '_cat_1 > _subcat_1 - Comment for sub-category _subcat_1',
                                    'selection_text' => '_cat_1 > _subcat_1',
                                ],
                                2 => [
                                    'id'             => getItemByTypeName(TaskCategory::class, 'R&D', true),
                                    'text'           => 'R&D',
                                    'level'          => 2,
                                    'title'          => '_cat_1 > R&D - Comment for sub-category _subcat_2',
                                    'selection_text' => '_cat_1 > R&D',
                                ],
                            ],
                            'itemtype' => Entity::class,
                        ],
                    ],
                    'count'     => 3,
                ],
            ],
            [
                'params' => [
                    'display_emptychoice' => 0,
                    'itemtype'            => TaskCategory::class,
                    'searchText'          => (string) getItemByTypeName(TaskCategory::class, '_cat_1', true), // search commonTreeDropdown by id as string
                ],
                'expected'  => [
                    'results'   => [
                        [
                            'text'   => 'Root entity',
                            'children' => [
                                0 => [
                                    'id'             => getItemByTypeName(TaskCategory::class, '_cat_1', true),
                                    'text'           => '_cat_1',
                                    'level'          => 1,
                                    'title'          => '_cat_1 - Comment for category _cat_1',
                                    'selection_text' => '_cat_1',
                                ],
                                1 => [
                                    'id'             => getItemByTypeName(TaskCategory::class, '_subcat_1', true),
                                    'text'           => '_subcat_1',
                                    'level'          => 2,
                                    'title'          => '_cat_1 > _subcat_1 - Comment for sub-category _subcat_1',
                                    'selection_text' => '_cat_1 > _subcat_1',
                                ],
                                2 => [
                                    'id'             => getItemByTypeName(TaskCategory::class, 'R&D', true),
                                    'text'           => 'R&D',
                                    'level'          => 2,
                                    'title'          => '_cat_1 > R&D - Comment for sub-category _subcat_2',
                                    'selection_text' => '_cat_1 > R&D',
                                ],
                            ],
                            'itemtype' => Entity::class,
                        ],
                    ],
                    'count'     => 3,
                ],
            ],
            [
                'params' => [
                    'display_emptychoice' => 0,
                    'itemtype'            => ComputerModel::class,
                    'searchText'          => (int) getItemByTypeName(ComputerModel::class, '_test_computermodel_1', true), // search CommonDropdown by id as int
                ],
                'expected'  => [
                    'results'   => [
                        [
                            'id'     => getItemByTypeName(ComputerModel::class, '_test_computermodel_1', true),
                            'text'   => '_test_computermodel_1 - CMP_ADEAF5E1',
                            'title'  => '_test_computermodel_1 - CMP_ADEAF5E1',
                        ],
                    ],
                    'count'     => 1,
                ],
            ],
            [
                'params' => [
                    'display_emptychoice' => 0,
                    'itemtype'            => ComputerModel::class,
                    'searchText'          => (string) getItemByTypeName(ComputerModel::class, '_test_computermodel_1', true), // search CommonDropdown by id as string
                ],
                'expected'  => [
                    'results'   => [
                        [
                            'id'     => getItemByTypeName(ComputerModel::class, '_test_computermodel_1', true),
                            'text'   => '_test_computermodel_1 - CMP_ADEAF5E1',
                            'title'  => '_test_computermodel_1 - CMP_ADEAF5E1',
                        ],
                    ],
                    'count'     => 1,
                ],
            ],
        ];
    }

    #[DataProvider('getDropdownValueProvider')]
    public function testGetDropdownValue($params, $expected, $session_params = [])
    {
        $this->login();

        $bkp_params = [];
        //set session params if any
        if (count($session_params)) {
            foreach ($session_params as $param => $value) {
                if (isset($_SESSION[$param])) {
                    $bkp_params[$param] = $_SESSION[$param];
                }
                $_SESSION[$param] = $value;
            }
        }

        $params['_idor_token'] = $this->generateIdor($params);

        $result = Dropdown::getDropdownValue($params, false);

        //reset session params before executing test
        if (count($session_params)) {
            foreach ($session_params as $param => $value) {
                if (isset($bkp_params[$param])) {
                    $_SESSION[$param] = $bkp_params[$param];
                } else {
                    unset($_SESSION[$param]);
                }
            }
        }

        $this->assertSame($expected, $result);
    }

    public static function getDropdownValueToAddWithSearchTextProvider(): iterable
    {
        $toadd = [
            -1 => Dropdown::EMPTY_VALUE,
            -2 => 'Inheritance of the parent entity',
            -3 => 'Special VALUE',
        ];

        foreach ([Entity::class, Location::class, Computer::class] as $itemtype) {
            yield "$itemtype - no search" => [$itemtype, $toadd, '', [-1, -2, -3]];
            yield "$itemtype - search matching no added value" => [$itemtype, $toadd, '_test', []];
            yield "$itemtype - search is case insensitive" => [$itemtype, $toadd, 'special value', [-3]];
            yield "$itemtype - search contains" => [$itemtype, $toadd, 'parent', [-2]];
            yield "$itemtype - search starts with" => [$itemtype, $toadd, '^inheritance', [-2]];
            yield "$itemtype - search starts with, not matching" => [$itemtype, $toadd, '^parent', []];
            yield "$itemtype - search ends with" => [$itemtype, $toadd, 'value$', [-3]];
            yield "$itemtype - search with regex chars" => [$itemtype, $toadd, '-----', [-1]];
            yield "$itemtype - search is accent insensitive" => [$itemtype, [-4 => 'Toutes les catégories'], 'categorie', [-4]];
            $percent_toadd = [-5 => '100% done', -6 => '100 done'];
            yield "$itemtype - search with escaped percent is literal" => [$itemtype, $percent_toadd, '100\%', [-5]];
            yield "$itemtype - search with percent is a wildcard" => [$itemtype, $percent_toadd, '1%done', [-5, -6]];
            yield "$itemtype - search with percent matches newlines" => [$itemtype, [-7 => "first\nsecond"], 'first%second', [-7]];
            yield "$itemtype - search with many percents does not backtrack" => [$itemtype, [-8 => str_repeat('a', 80) . 'ab'], 'a%a%a%a%a%a%ba', []];
            yield "$itemtype - search with percents and anchors" => [$itemtype, [-9 => 'abcabc', -10 => 'abcab'], '^a%bc$', [-9]];
            yield "$itemtype - search folds final sigma" => [$itemtype, [-11 => 'ος'], '^οσ$', [-11]];
        }
    }

    #[DataProvider('getDropdownValueToAddWithSearchTextProvider')]
    public function testGetDropdownValueFiltersToAddWithSearchText(
        string $itemtype,
        array $toadd,
        string $search_text,
        array $expected_toadd_ids
    ): void {
        $this->login();

        $params = [
            'itemtype'            => $itemtype,
            'display_emptychoice' => 0,
            'searchText'          => $search_text,
            'toadd'               => $toadd,
        ];
        $params['_idor_token'] = $this->generateIdor($params);

        $result = Dropdown::getDropdownValue($params, false);

        // Added values are listed at the top level, before the items
        $toadd_ids = array_values(array_filter(
            array_column($result['results'], 'id'),
            static fn($id) => array_key_exists($id, $toadd)
        ));
        $this->assertSame($expected_toadd_ids, $toadd_ids);
        if ($expected_toadd_ids !== []) {
            $this->assertSame($expected_toadd_ids[0], $result['results'][0]['id']);
        }
    }

    public static function getDropdownConnectProvider()
    {
        return [
            [
                'params'    => [
                    'fromtype'  => Computer::class,
                    'itemtype'  => Printer::class,
                ],
                'expected'  => [
                    'results' => [
                        0 => [
                            'id' => 0,
                            'text' => '-----',
                        ],
                        1 => [
                            'text' => "Root entity > _test_root_entity",
                            'children' => [
                                0 => [
                                    'id'     => getItemByTypeName(Printer::class, '_test_printer_all', true),
                                    'text'   => '_test_printer_all',
                                ],
                                1 => [
                                    'id'     => getItemByTypeName(Printer::class, '_test_printer_ent0', true),
                                    'text'   => '_test_printer_ent0',
                                ],
                            ],
                        ],
                        2 => [
                            'text' => "Root entity > _test_root_entity > _test_child_1",
                            'children' => [
                                0 => [
                                    'id'     => getItemByTypeName(Printer::class, '_test_printer_ent1', true),
                                    'text'   => '_test_printer_ent1',
                                ],
                            ],
                        ],
                        3 => [
                            'text' => "Root entity > _test_root_entity > _test_child_2",
                            'children' => [
                                0 => [
                                    'id'     => getItemByTypeName(Printer::class, '_test_printer_ent2', true),
                                    'text'   => '_test_printer_ent2',
                                ],
                            ],
                        ],
                    ],
                ],
            ], [
                'params'    => [
                    'fromtype'  => Computer::class,
                    'itemtype'  => Printer::class,
                    'used'      => [
                        Printer::class => [
                            getItemByTypeName(Printer::class, '_test_printer_ent0', true),
                            getItemByTypeName(Printer::class, '_test_printer_ent2', true),
                        ],
                    ],
                ],
                'expected'  => [
                    'results' => [
                        0 => [
                            'id' => 0,
                            'text' => '-----',
                        ],
                        1 => [
                            'text' => "Root entity > _test_root_entity",
                            'children' => [
                                0 => [
                                    'id'     => getItemByTypeName(Printer::class, '_test_printer_all', true),
                                    'text'   => '_test_printer_all',
                                ],
                            ],
                        ],
                        2 => [
                            'text' => "Root entity > _test_root_entity > _test_child_1",
                            'children' => [
                                0 => [
                                    'id'     => getItemByTypeName(Printer::class, '_test_printer_ent1', true),
                                    'text'   => '_test_printer_ent1',
                                ],
                            ],
                        ],
                    ],
                ],
            ], [
                'params'    => [
                    'fromtype'     => Computer::class,
                    'itemtype'     => Printer::class,
                    'searchText'   => 'ent0',
                ],
                'expected'  => [
                    'results' => [
                        0 => [
                            'text' => "Root entity > _test_root_entity",
                            'children' => [
                                0 => [
                                    'id'     => getItemByTypeName(Printer::class, '_test_printer_ent0', true),
                                    'text'   => '_test_printer_ent0',
                                ],
                            ],
                        ],
                    ],
                ],
            ], [
                'params'    => [
                    'fromtype'     => Computer::class,
                    'itemtype'     => Printer::class,
                    'searchText'   => 'ent0',
                ],
                'expected'  => [
                    'results' => [
                        0 => [
                            'text' => "Root entity > _test_root_entity",
                            'children' => [
                                0 => [
                                    'id'     => getItemByTypeName(Printer::class, '_test_printer_ent0', true),
                                    'text'   => '_test_printer_ent0 (' . getItemByTypeName(Printer::class, '_test_printer_ent0', true) . ')',
                                ],
                            ],
                        ],
                    ],
                ],
                'session_params' => [
                    'glpiis_ids_visible' => true,
                ],
            ],
        ];
    }

    #[DataProvider('getDropdownConnectProvider')]
    public function testGetDropdownConnect($params, $expected, $session_params = [])
    {
        $this->login();

        $bkp_params = [];
        //set session params if any
        if (count($session_params)) {
            foreach ($session_params as $param => $value) {
                if (isset($_SESSION[$param])) {
                    $bkp_params[$param] = $_SESSION[$param];
                }
                $_SESSION[$param] = $value;
            }
        }

        $params['_idor_token'] = $this->generateIdor($params);

        $result = Dropdown::getDropdownConnect($params, false);

        //reset session params before executing test
        if (count($session_params)) {
            foreach ($session_params as $param => $value) {
                if (isset($bkp_params[$param])) {
                    $_SESSION[$param] = $bkp_params[$param];
                } else {
                    unset($_SESSION[$param]);
                }
            }
        }

        $this->assertSame($expected, $result);
    }

    public static function getDropdownNumberProvider()
    {
        return [
            [
                'params'    => [],
                'expected'  => [
                    'results'   => [
                        0 => [
                            'id'     => 1,
                            'text'   => '1',
                        ],
                        1 => [
                            'id'     => 2,
                            'text'   => '2',
                        ],
                        2 => [
                            'id'     => 3,
                            'text'   => '3',
                        ],
                        3 => [
                            'id'     => 4,
                            'text'   => '4',
                        ],
                        4 => [
                            'id'     => 5,
                            'text'   => '5',
                        ],
                        5 => [
                            'id'     => 6,
                            'text'   => '6',
                        ],
                        6 => [
                            'id'     => 7,
                            'text'   => '7',
                        ],
                        7 => [
                            'id'     => 8,
                            'text'   => '8',
                        ],
                        8 => [
                            'id'     => 9,
                            'text'   => '9',
                        ],
                        9 => [
                            'id'     => 10,
                            'text'   => '10',
                        ],
                    ],
                    'count'     => 10,
                ],
            ], [
                'params'    => [
                    'min'    => 10,
                    'max'    => 30,
                    'step'   => 10,
                ],
                'expected'  => [
                    'results'   => [
                        0 => [
                            'id'     => 10,
                            'text'   => '10',
                        ],
                        1 => [
                            'id'     => 20,
                            'text'   => '20',
                        ],
                        2 => [
                            'id'     => 30,
                            'text'   => '30',
                        ],
                    ],
                    'count'     => 3,
                ],
            ], [
                'params'    => [
                    'min'    => 10,
                    'max'    => 30,
                    'step'   => 10,
                    'used'   => [20],
                ],
                'expected'  => [
                    'results'   => [
                        0 => [
                            'id'     => 10,
                            'text'   => '10',
                        ],
                        1 => [
                            'id'     => 30,
                            'text'   => '30',
                        ],
                    ],
                    'count'     => 2,
                ],
            ], [
                'params'    => [
                    'min'    => 10,
                    'max'    => 30,
                    'step'   => 10,
                    'used'   => [20],
                    'toadd'  => [
                        5 => 'five',
                        6 => "value with unescaped \t and escaped \\t",
                    ],
                ],
                'expected'  => [
                    'results'   => [
                        [
                            'id'     => 5,
                            'text'   => 'five',
                        ],
                        [
                            'id'     => 6,
                            'text'   => "value with unescaped \t and escaped \\t",
                        ],
                        [
                            'id'     => 10,
                            'text'   => '10',
                        ],
                        [
                            'id'     => 30,
                            'text'   => '30',
                        ],
                    ],
                    'count'     => 2,
                ],
            ], [
                'params'    => [
                    'min'    => 10,
                    'max'    => 30,
                    'step'   => 10,
                    'used'   => [20],
                    'unit'   => 'second',
                ],
                'expected'  => [
                    'results'   => [
                        0 => [
                            'id'     => 10,
                            'text'   => '10 seconds',
                        ],
                        1 => [
                            'id'     => 30,
                            'text'   => '30 seconds',
                        ],
                    ],
                    'count'     => 2,
                ],
            ],
        ];
    }

    #[DataProvider('getDropdownNumberProvider')]
    public function testGetDropdownNumber($params, $expected)
    {
        global $CFG_GLPI;
        $orig_max = $CFG_GLPI['dropdown_max'];
        $CFG_GLPI['dropdown_max'] = 10;
        $result = Dropdown::getDropdownNumber($params, false);
        $CFG_GLPI['dropdown_max'] = $orig_max;
        $this->assertSame($expected, $result);
    }

    public static function getDropdownUsersProvider()
    {
        return [
            [
                'params'    => [],
                'expected'  => [
                    'results' => [
                        0 => [
                            'id'     => 0,
                            'text'   => '-----',
                        ],
                        1 => [
                            'id'     => (int) getItemByTypeName(User::class, '_test_user', true),
                            'text'   => '_test_user',
                            'title'  => '_test_user - _test_user',
                        ],
                        2 => [
                            'id'     => (int) getItemByTypeName(User::class, 'glpi', true),
                            'text'   => 'glpi',
                            'title'  => 'glpi - glpi',
                        ],
                        3 => [
                            'id'     => (int) getItemByTypeName(User::class, 'normal', true),
                            'text'   => 'normal',
                            'title'  => 'normal - normal',
                        ],
                        4 => [
                            'id'     => (int) getItemByTypeName(User::class, 'post-only', true),
                            'text'   => 'post-only',
                            'title'  => 'post-only - post-only',
                        ],
                        5 => [
                            'id'     => (int) getItemByTypeName(User::class, 'tech', true),
                            'text'   => 'tech',
                            'title'  => 'tech - tech',
                        ],
                        6 => [
                            'id'     => (int) getItemByTypeName(User::class, 'jsmith123', true),
                            'text'   => 'Smith John',
                            'title'  => 'Smith John - jsmith123',
                        ],
                    ],
                    'count' => 6,
                ],
            ], [
                'params'    => [
                    'used'   => [
                        getItemByTypeName(User::class, 'glpi', true),
                        getItemByTypeName(User::class, 'tech', true),
                    ],
                ],
                'expected'  => [
                    'results' => [
                        0 => [
                            'id'     => 0,
                            'text'   => '-----',
                        ],
                        1 => [
                            'id'     => (int) getItemByTypeName(User::class, '_test_user', true),
                            'text'   => '_test_user',
                            'title'  => '_test_user - _test_user',
                        ],
                        2 => [
                            'id'     => (int) getItemByTypeName(User::class, 'normal', true),
                            'text'   => 'normal',
                            'title'  => 'normal - normal',
                        ],
                        3 => [
                            'id'     => (int) getItemByTypeName(User::class, 'post-only', true),
                            'text'   => 'post-only',
                            'title'  => 'post-only - post-only',
                        ],
                        4 => [
                            'id'     => (int) getItemByTypeName(User::class, 'jsmith123', true),
                            'text'   => 'Smith John',
                            'title'  => 'Smith John - jsmith123',
                        ],
                    ],
                    'count' => 4,
                ],
            ], [
                'params'    => [
                    'all'    => true,
                    'used'   => [
                        getItemByTypeName(User::class, 'glpi', true),
                        getItemByTypeName(User::class, 'tech', true),
                        getItemByTypeName(User::class, 'normal', true),
                        getItemByTypeName(User::class, 'post-only', true),
                    ],
                ],
                'expected'  => [
                    'results' => [
                        0 => [
                            'id'     => 0,
                            'text'   => 'All',
                        ],
                        1 => [
                            'id'     => (int) getItemByTypeName(User::class, '_test_user', true),
                            'text'   => '_test_user',
                            'title'  => '_test_user - _test_user',
                        ],
                        2 => [
                            'id'     => (int) getItemByTypeName(User::class, 'jsmith123', true),
                            'text'   => 'Smith John',
                            'title'  => 'Smith John - jsmith123',
                        ],
                    ],
                    'count' => 2,
                ],
            ],
        ];
    }

    #[DataProvider('getDropdownUsersProvider')]
    public function testGetDropdownUsers($params, $expected)
    {
        $this->login();

        $params['_idor_token'] = Session::getNewIDORToken(User::class);
        $result = Dropdown::getDropdownUsers($params, false);
        $this->assertSame($expected, $result);
    }

    /**
     * Test getDropdownValue with paginated results on
     * an CommonTreeDropdown
     *
     * @return void
     */
    public function testGetDropdownValuePaginate()
    {
        //let's add some content in Locations
        $location = new Location();
        for ($i = 0; $i <= 20; ++$i) {
            $this->assertGreaterThan(
                0,
                (int) $location->add([
                    'name'   => "Test location $i",
                ])
            );
        }

        $post = [
            'itemtype'              => $location::getType(),
            'display_emptychoice'   => true,
            'entity_restrict'       => 0,
            'page'                  => 1,
            'page_limit'            => 10,
            '_idor_token'           => Session::getNewIDORToken($location::getType(), ['entity_restrict' => 0]),
        ];
        $values = Dropdown::getDropdownValue($post);
        $values = (array) json_decode($values);

        $this->assertSame(10, $values['count']);
        $this->assertCount(2, $values['results']);

        $results = (array) $values['results'];
        $this->assertSame(
            [
                'id'     => 0,
                'text'   => '-----',
            ],
            (array) $results[0]
        );

        $list_results = (array) $results[1];
        $this->assertCount(3, $list_results);
        $this->assertSame('Root entity', $list_results['text']);
        $this->assertSame(Entity::class, $list_results['itemtype']);

        $children = (array) $list_results['children'];
        $this->assertCount(10, $children);
        $this->assertSame(
            [
                'id',
                'text',
                'level',
                'title',
                'selection_text',
            ],
            array_keys((array) $children[0])
        );

        $post['page'] = 2;
        $values = Dropdown::getDropdownValue($post);
        $values = (array) json_decode($values);

        $this->assertEquals(10, $values['count']);

        $this->assertCount(1, $values['results']);
        $list_results = (array) $values['results'][0];
        $this->assertSame('', $list_results['text']);
        $this->assertSame(Entity::class, $list_results['itemtype']);

        $children = (array) $list_results['children'];
        $this->assertCount(10, $children);
        $this->assertSame(
            [
                'id',
                'text',
                'level',
                'title',
                'selection_text',
            ],
            array_keys((array) $children[0])
        );

        //use a string condition
        // Put condition in session and post its key
        $condition = ['name' => ['LIKE', "%3%"]];
        $condition_key = sha1(serialize($condition));
        $_SESSION['glpicondition'][$condition_key] = $condition;

        $post = [
            'itemtype'              => $location::getType(),
            'condition'             => $condition_key,
            'display_emptychoice'   => true,
            'entity_restrict'       => 0,
            'page'                  => 1,
            'page_limit'            => 10,
            '_idor_token'           => Session::getNewIDORToken($location::getType(), ['entity_restrict' => 0, 'condition' => $condition_key]),
        ];

        $values = Dropdown::getDropdownValue($post);
        $values = (array) json_decode($values);

        $this->assertEquals(3, $values['count']);
        $this->assertCount(2, $values['results']);

        //use a condition that does not exist in session
        $condition_key = 'not_in_session';
        $post = [
            'itemtype'              => $location::getType(),
            'condition'             => $condition_key,
            'display_emptychoice'   => true,
            'entity_restrict'       => 0,
            'page'                  => 1,
            'page_limit'            => 10,
            '_idor_token'           => Session::getNewIDORToken($location::getType(), ['entity_restrict' => 0, 'condition' => $condition_key]),
        ];
        $values = Dropdown::getDropdownValue($post);
        $values = (array) json_decode($values);

        $this->assertEquals(10, $values['count']);
        $this->assertCount(2, $values['results']);
    }

    /**
     * On paging mode, the entity name of the previous page must not be displayed again,
     * even when the entity changes in the middle of the next page.
     */
    public function testGetDropdownValuePaginateDoesNotRepeatEntityName(): void
    {
        $this->login();

        $entity_a = getItemByTypeName(Entity::class, '_test_child_1', true);
        $entity_b = getItemByTypeName(Entity::class, '_test_child_2', true);
        $this->createItems(Location::class, array_merge(
            array_map(fn(int $i) => ['name' => "Location A$i", 'entities_id' => $entity_a], range(1, 7)),
            array_map(fn(int $i) => ['name' => "Location B$i", 'entities_id' => $entity_b], range(1, 5)),
        ));

        $restrict = [$entity_a, $entity_b];
        $post = [
            'itemtype'            => Location::class,
            'display_emptychoice' => false,
            'entity_restrict'     => $restrict,
            'page_limit'          => 5,
            '_idor_token'         => Session::getNewIDORToken(Location::class, ['entity_restrict' => $restrict]),
        ];

        // Page 1: entity A
        $this->assertSame(
            [['Root entity > _test_root_entity > _test_child_1' => ['Location A1', 'Location A2', 'Location A3', 'Location A4', 'Location A5']]],
            $this->getDropdownValueGroups($post, 1)
        );
        // Page 2: end of entity A (name not displayed again), then entity B in the middle of the page
        $this->assertSame(
            [
                ['' => ['Location A6', 'Location A7']],
                ['Root entity > _test_root_entity > _test_child_2' => ['Location B1', 'Location B2', 'Location B3']],
            ],
            $this->getDropdownValueGroups($post, 2)
        );
        // Page 3: end of entity B (name not displayed again)
        $this->assertSame(
            [['' => ['Location B4', 'Location B5']]],
            $this->getDropdownValueGroups($post, 3)
        );
    }

    /**
     * Returns, for each entity group of the given dropdown page, its displayed name and the names of its items.
     */
    private function getDropdownValueGroups(array $post, int $page): array
    {
        $values = json_decode(Dropdown::getDropdownValue($post + ['page' => $page]), true);
        return array_map(
            fn(array $group) => [$group['text'] => array_column($group['children'], 'text')],
            $values['results']
        );
    }

    private function generateIdor(array $params = [])
    {
        $idor_add_params = [];
        if (isset($params['entity_restrict'])) {
            $idor_add_params['entity_restrict'] = $params['entity_restrict'];
        }
        return Session::getNewIDORToken(($params['itemtype'] ?? ''), $idor_add_params);
    }

    public function testDropdownParent()
    {
        // Create tree
        $state = new State();
        $state_1_id = $state->add(
            [
                'name'      => 'State 1',
                'states_id' => 0,
            ]
        );
        $this->assertGreaterThan(0, $state_1_id);

        $state = new State();
        $state_1_1_id = $state->add(
            [
                'name'      => 'State 1.1',
                'states_id' => $state_1_id,
            ]
        );
        $this->assertGreaterThan(0, $state_1_1_id);

        $state = new State();
        $state_1_1_1_id = $state->add(
            [
                'name'      => 'State 1.1.1',
                'states_id' => $state_1_1_id,
            ]
        );
        $this->assertGreaterThan(0, $state_1_1_1_id);

        $state = new State();
        $state_1_2_id = $state->add(
            [
                'name'      => 'State 1.2',
                'states_id' => $state_1_id,
            ]
        );
        $this->assertGreaterThan(0, $state_1_2_id);

        $state_2_id = $state->add(
            [
                'name'      => 'State 2',
                'states_id' => 0,
            ]
        );
        $this->assertGreaterThan(0, $state_2_id);

        $state_2_1_id = $state->add(
            [
                'name'      => 'State 2.1',
                'states_id' => $state_2_id,
            ]
        );
        $this->assertGreaterThan(0, $state_2_1_id);

        // Check filtering on "State 1"
        $tree_1 = Dropdown::getDropdownValue(
            [
                'itemtype'            => $state->getType(),
                'parent_id'           => $state_1_id,
                'display_emptychoice' => false,
                'entity_restrict'     => 0,
                '_idor_token'         => Session::getNewIDORToken($state->getType()),
            ],
            false
        );

        $this->assertEquals(
            [
                'results' => [
                    [
                        'text' => 'Root entity',
                        'children' => [
                            [
                                'id'             => $state_1_id,
                                'text'           => 'State 1',
                                'level'          => 1,
                                'disabled'       => true,
                            ],
                            [
                                'id'             => $state_1_1_id,
                                'text'           => 'State 1.1',
                                'level'          => 2,
                                'title'          => 'State 1 > State 1.1',
                                'selection_text' => 'State 1 > State 1.1',
                            ],
                            [
                                'id'             => $state_1_1_1_id,
                                'text'           => 'State 1.1.1',
                                'level'          => 3,
                                'title'          => 'State 1 > State 1.1 > State 1.1.1',
                                'selection_text' => 'State 1 > State 1.1 > State 1.1.1',
                            ],
                            [
                                'id'             => $state_1_2_id,
                                'text'           => 'State 1.2',
                                'level'          => 2,
                                'title'          => 'State 1 > State 1.2',
                                'selection_text' => 'State 1 > State 1.2',
                            ],
                        ],
                        'itemtype' => Entity::class,
                    ],
                ],
                'count' => 3,
            ],
            $tree_1
        );

        // Check filtering on "State 1.1"
        $tree_1 = Dropdown::getDropdownValue(
            [
                'itemtype'            => $state->getType(),
                'parent_id'           => $state_1_1_id,
                'display_emptychoice' => false,
                'entity_restrict'     => 0,
                '_idor_token'         => Session::getNewIDORToken($state->getType()),
            ],
            false
        );

        $this->assertEquals(
            [
                'results' => [
                    [
                        'text' => 'Root entity',
                        'children' => [
                            [
                                'id'             => $state_1_id,
                                'text'           => 'State 1',
                                'level'          => 1,
                                'disabled'       => true,
                            ],
                            [
                                'id'             => $state_1_1_id,
                                'text'           => 'State 1.1',
                                'level'          => 2,
                                'disabled'       => true,
                            ],
                            [
                                'id'             => $state_1_1_1_id,
                                'text'           => 'State 1.1.1',
                                'level'          => 3,
                                'title'          => 'State 1 > State 1.1 > State 1.1.1',
                                'selection_text' => 'State 1 > State 1.1 > State 1.1.1',
                            ],
                        ],
                        'itemtype' => Entity::class,
                    ],
                ],
                'count' => 1,
            ],
            $tree_1
        );

        // Check filtering on "State 2"
        $tree_1 = Dropdown::getDropdownValue(
            [
                'itemtype'            => $state->getType(),
                'parent_id'           => $state_2_id,
                'display_emptychoice' => false,
                'entity_restrict'     => 0,
                '_idor_token'         => Session::getNewIDORToken($state->getType()),
            ],
            false
        );

        $this->assertEquals(
            [
                'results' => [
                    [
                        'text' => 'Root entity',
                        'children' => [
                            [
                                'id'             => $state_2_id,
                                'text'           => 'State 2',
                                'level'          => 1,
                                'disabled'       => true,
                            ],
                            [
                                'id'             => $state_2_1_id,
                                'text'           => 'State 2.1',
                                'level'          => 2,
                                'title'          => 'State 2 > State 2.1',
                                'selection_text' => 'State 2 > State 2.1',
                            ],
                        ],
                        'itemtype' => Entity::class,
                    ],
                ],
                'count' => 1,
            ],
            $tree_1
        );
    }

    public function testDropdownAncestors()
    {
        // Create tree
        $state = new State();
        $state_1_id = $state->add(
            [
                'name'      => 'State 1',
                'states_id' => 0,
            ]
        );
        $this->assertEmpty($state->getAncestors());

        $state = new State();
        $state_1_1_id = $state->add(
            [
                'name'      => 'State 1.1',
                'states_id' => $state_1_id,
            ]
        );
        $ancestors = iterator_to_array($state->getAncestors());
        $this->assertCount(1, $ancestors);
        $this->assertEquals('State 1', $ancestors[0]->fields['name']);

        $state = new State();
        $state->add(
            [
                'name'      => 'State 1.1.1',
                'states_id' => $state_1_1_id,
            ]
        );
        $ancestors = iterator_to_array($state->getAncestors());
        $this->assertCount(2, $ancestors);
        $this->assertEquals('State 1', $ancestors[0]->fields['name']);
        $this->assertEquals('State 1.1', $ancestors[1]->fields['name']);

        $state = new State();
        $state->add(
            [
                'name'      => 'State 1.2',
                'states_id' => $state_1_id,
            ]
        );
        $ancestors = iterator_to_array($state->getAncestors());
        $this->assertCount(1, $ancestors);
        $this->assertEquals('State 1', $ancestors[0]->fields['name']);


        $state_2_id = $state->add(
            [
                'name'      => 'State 2',
                'states_id' => 0,
            ]
        );
        $this->assertEmpty($state->getAncestors());

        $state->add(
            [
                'name'      => 'State 2.1',
                'states_id' => $state_2_id,
            ]
        );
        $ancestors = iterator_to_array($state->getAncestors());
        $this->assertCount(1, $ancestors);
        $this->assertEquals('State 2', $ancestors[0]->fields['name']);
    }

    /**
     * Data provider for testDropdownNumber
     *
     * @return Generator
     */
    public static function dropdownNumberProvider(): Generator
    {
        yield [
            'params' => [
                'min'  => 1,
                'max'  => 4,
                'step' => 1,
                'unit' => "",
            ],
            'expected' => [1, 2, 3, 4],
        ];
        yield [
            'params' => [
                'min' => 1,
                'max' => 4,
                'step' => 0.5,
                'unit' => "",
            ],
            'expected' => [
                1,
                1.5,
                2,
                2.5,
                3,
                3.5,
                4,
            ],
        ];

        yield [
            'params' => [
                'min' => 1,
                'max' => 4,
                'step' => 2,
                'unit' => "",
            ],
            'expected' => [
                1,
                3,
            ],
        ];

        yield [
            'params' => [
                'min' => 1,
                'max' => 4,
                'step' => 2.5,
                'unit' => "",
            ],
            'expected' => [
                1,
                3.5,
            ],
        ];

        yield [
            'params' => [
                'min' => 1,
                'max' => 4,
                'step' => 5.5,
                'unit' => "",
            ],
            'expected' => [
                1,
            ],
        ];
    }

    /**
     * Tests for Dropdown::DropdownNumber()
     *
     * @param array $params
     * @param array $expected
     *
     * @return void
     */
    #[DataProvider('dropdownNumberProvider')]
    public function testDropdownNumber(array $params, array $expected): void
    {
        $params['display'] = false;

        $data = Dropdown::getDropdownNumber($params, false);
        $this->assertArrayHasKey('results', $data);
        $this->assertCount(count($expected), $data['results']);
        $this->assertSame(count($expected), $data['count']);

        foreach ($data['results'] as $key => $dropdown_entry) {
            $this->assertArrayHasKey("id", $dropdown_entry);
            $this->assertArrayHasKey("text", $dropdown_entry);

            $numeric_text_value = floatval($dropdown_entry['text']);
            $this->assertEquals($numeric_text_value, $dropdown_entry['id']);

            $this->assertEquals($expected[$key], $dropdown_entry['id']);
        }
    }

    public function testDeviceTypesAndModelsAreRegisteredAsStandardDropdowns(): void
    {
        $this->login();

        $groups = Dropdown::getStandardDropdownItemTypes(false);

        $type_key = _n('Type', 'Types', Session::getPluralNumber());
        $model_key = _n('Model', 'Models', Session::getPluralNumber());

        $this->assertArrayHasKey($type_key, $groups);
        $this->assertArrayHasKey($model_key, $groups);

        $type_group = $groups[$type_key];
        $model_group = $groups[$model_key];

        $device_itemtypes = array_merge(...array_values(Dropdown::getDeviceItemTypes(false)));

        $this->assertNotEmpty($device_itemtypes);

        foreach (array_keys($device_itemtypes) as $device_class) {
            $type_class = $device_class . 'Type';
            if (class_exists($type_class)) {
                $this->assertArrayHasKey($type_class, $type_group, "$type_class should be a registered standard dropdown");
            }

            $model_class = $device_class . 'Model';
            if (class_exists($model_class)) {
                $this->assertArrayHasKey($model_class, $model_group, "$model_class should be a registered standard dropdown");
            }
        }
    }

    public function testClone()
    {
        $this->login();

        $dropdowns = Dropdown::getStandardDropdownItemTypes();
        foreach ($dropdowns as $items) {
            foreach ($items as $itemclass => $n) {
                if (is_subclass_of($itemclass, CommonDropdown::class) && Toolbox::hasTrait($itemclass, Clonable::class)) {
                    /** @var CommonDropdown&Clonable $item */
                    $item = new $itemclass();

                    $extra_fields = $item->getAdditionalFields();
                    $input = [
                        'name' => __FUNCTION__,
                    ];
                    $parent_id = null;
                    foreach ($extra_fields as $field) {
                        if (!isset($field['type'])) {
                            continue;
                        }
                        if ($field['type'] === 'parent' && $parent_id === null) {
                            $this->assertGreaterThan(
                                0,
                                $parent_id = $item->add([
                                    'name' => __FUNCTION__ . '_parent',
                                ])
                            );
                        }
                        $value = match ($field['type']) {
                            'text' => $field['name'],
                            'bool' => 1,
                            'tinymce' => '<p>' . $field['name'] . '</p>',
                            'parent' => $parent_id,
                            default => null
                        };
                        if ($value !== null && isset($field['name']) && is_string($field['name'])) {
                            $input[$field['name']] = $value;
                        }
                    }
                    if ($itemclass === NetworkName::class) {
                        $input['itemtype'] = Computer::class;
                        $input['items_id'] = 1;
                    }
                    $this->assertGreaterThan(0, $original_items_id = $item->add($input));
                    $original_fields = $item->fields;
                    $this->assertNotEquals($original_items_id, $item->clone());
                    foreach ($original_fields as $field => $value) {
                        $this->assertEquals($value, $item->fields[$field]);
                    }
                }
            }
        }
    }

    public static function assignableAssetsProvider()
    {
        return [
            [CartridgeItem::class], [Computer::class], [ConsumableItem::class], [Monitor::class], [NetworkEquipment::class],
            [Peripheral::class], [Phone::class], [Printer::class], [Software::class],
        ];
    }

    #[DataProvider('assignableAssetsProvider')]
    public function testGetDropdownValueAssignableItems($itemtype)
    {
        $this->login();

        $this->assertTrue(Toolbox::hasTrait($itemtype, AssignableItem::class));

        // Create group for the user
        $group = new Group();
        $this->assertGreaterThan(
            0,
            $groups_id = $group->add([
                'name' => __FUNCTION__,
                'entities_id' => $this->getTestRootEntity(true),
                'is_recursive' => 1,
            ])
        );
        // Add user to group
        $group_user = new Group_User();
        $this->assertGreaterThan(
            0,
            $group_user->add(['groups_id' => $groups_id, 'users_id' => $_SESSION['glpiID']])
        );

        Session::loadGroups();

        // Create three items. One with the user assigned, one without, and one with a group assigned.
        $item = new $itemtype();
        $this->assertGreaterThan(
            0,
            $item->add([
                'name' => __FUNCTION__ . '1',
                'entities_id' => $this->getTestRootEntity(true),
            ])
        );
        $this->assertGreaterThan(
            0,
            $item->add([
                'name' => __FUNCTION__ . '2',
                'entities_id' => $this->getTestRootEntity(true),
                'users_id_tech' => $_SESSION['glpiID'],
            ])
        );
        $this->assertGreaterThan(
            0,
            $item->add([
                'name' => __FUNCTION__ . '3',
                'entities_id' => $this->getTestRootEntity(true),
                'groups_id_tech' => $groups_id,
            ])
        );

        $results = Dropdown::getDropdownValue([
            'itemtype' => $itemtype,
            'display_emptychoice' => 0,
            '_idor_token' => Session::getNewIDORToken($itemtype),
        ], false)['results'];
        // get optgroup id (key in the results array) for the test root entity "_test_root_entity"
        $optgroup_id = array_search("Root _test_root_entity", array_column($results, 'text'));

        $this->assertContains(__FUNCTION__ . '1', array_column($results[$optgroup_id]['children'], 'text'));
        $this->assertContains(__FUNCTION__ . '2', array_column($results[$optgroup_id]['children'], 'text'));
        $this->assertContains(__FUNCTION__ . '3', array_column($results[$optgroup_id]['children'], 'text'));

        // Remove permission to read all items
        $_SESSION['glpiactiveprofile'][$itemtype::$rightname] = READ_ASSIGNED;
        $results = Dropdown::getDropdownValue([
            'itemtype' => $itemtype,
            'display_emptychoice' => 0,
            '_idor_token' => Session::getNewIDORToken($itemtype),
        ], false)['results'];
        $this->assertNotContains(__FUNCTION__ . '1', array_column($results[$optgroup_id]['children'], 'text'));
        $this->assertContains(__FUNCTION__ . '2', array_column($results[$optgroup_id]['children'], 'text'));
        $this->assertContains(__FUNCTION__ . '3', array_column($results[$optgroup_id]['children'], 'text'));

        // Remove permission to read assigned items
        $_SESSION['glpiactiveprofile'][$itemtype::$rightname] = 0;
        $results = Dropdown::getDropdownValue([
            'itemtype' => $itemtype,
            'display_emptychoice' => 0,
            '_idor_token' => Session::getNewIDORToken($itemtype),
        ], false)['results'];
        $children = $results[$optgroup_id]['children'] ?? null;
        if ($children === null) {
            $children = [];
        }
        $this->assertNotContains(__FUNCTION__ . '1', $children);
        $this->assertNotContains(__FUNCTION__ . '2', $children);
        $this->assertNotContains(__FUNCTION__ . '3', $children);
    }

    #[DataProvider('assignableAssetsProvider')]
    public function testGetDropdownFindNumAssignableItems($itemtype)
    {
        $this->login();

        $this->assertTrue(Toolbox::hasTrait($itemtype, AssignableItem::class));

        // Create group for the user
        $group = new Group();
        $this->assertGreaterThan(
            0,
            $groups_id = $group->add([
                'name' => __FUNCTION__,
                'entities_id' => $this->getTestRootEntity(true),
                'is_recursive' => 1,
            ])
        );
        // Add user to group
        $group_user = new Group_User();
        $this->assertGreaterThan(
            0,
            $group_user->add(['groups_id' => $groups_id, 'users_id' => $_SESSION['glpiID']])
        );

        Session::loadGroups();

        // Create three items. One with the user assigned, one without, and one with a group assigned.
        $item = new $itemtype();
        $this->assertGreaterThan(
            0,
            $item->add([
                'name' => __FUNCTION__ . '1',
                'entities_id' => $this->getTestRootEntity(true),
            ])
        );
        $this->assertGreaterThan(
            0,
            $item->add([
                'name' => __FUNCTION__ . '2',
                'entities_id' => $this->getTestRootEntity(true),
                'users_id_tech' => $_SESSION['glpiID'],
            ])
        );
        $this->assertGreaterThan(
            0,
            $item->add([
                'name' => __FUNCTION__ . '3',
                'entities_id' => $this->getTestRootEntity(true),
                'groups_id_tech' => $groups_id,
            ])
        );
        // Create two items. One with the user as the owner, and one with a group as the owner.
        $this->assertGreaterThan(
            0,
            $item->add([
                'name' => __FUNCTION__ . '4',
                'entities_id' => $this->getTestRootEntity(true),
                'users_id' => $_SESSION['glpiID'],
            ])
        );
        $this->assertGreaterThan(
            0,
            $item->add([
                'name' => __FUNCTION__ . '5',
                'entities_id' => $this->getTestRootEntity(true),
                'groups_id' => $groups_id,
            ])
        );

        $results = Dropdown::getDropdownFindNum([
            'itemtype' => $itemtype,
            '_idor_token' => Session::getNewIDORToken($itemtype, [
                'itemtype' => $itemtype,
            ]),
        ], false)['results'];

        $this->assertContains(__FUNCTION__ . '1', array_column($results, 'text'));
        $this->assertContains(__FUNCTION__ . '2', array_column($results, 'text'));
        $this->assertContains(__FUNCTION__ . '3', array_column($results, 'text'));
        $this->assertContains(__FUNCTION__ . '4', array_column($results, 'text'));
        $this->assertContains(__FUNCTION__ . '5', array_column($results, 'text'));

        // Remove permission to read all items
        $_SESSION['glpiactiveprofile'][$itemtype::$rightname] = READ_ASSIGNED;
        $results = Dropdown::getDropdownFindNum([
            'itemtype' => $itemtype,
            '_idor_token' => Session::getNewIDORToken($itemtype, [
                'itemtype' => $itemtype,
            ]),
        ], false)['results'];

        $this->assertNotContains(__FUNCTION__ . '1', array_column($results, 'text'));
        $this->assertContains(__FUNCTION__ . '2', array_column($results, 'text'));
        $this->assertContains(__FUNCTION__ . '3', array_column($results, 'text'));
        $this->assertNotContains(__FUNCTION__ . '4', array_column($results, 'text'));
        $this->assertNotContains(__FUNCTION__ . '5', array_column($results, 'text'));

        $_SESSION['glpiactiveprofile'][$itemtype::$rightname] = READ_OWNED;
        $results = Dropdown::getDropdownFindNum([
            'itemtype' => $itemtype,
            '_idor_token' => Session::getNewIDORToken($itemtype, [
                'itemtype' => $itemtype,
            ]),
        ], false)['results'];

        $this->assertNotContains(__FUNCTION__ . '1', array_column($results, 'text'));
        $this->assertNotContains(__FUNCTION__ . '2', array_column($results, 'text'));
        $this->assertNotContains(__FUNCTION__ . '3', array_column($results, 'text'));
        $this->assertContains(__FUNCTION__ . '4', array_column($results, 'text'));
        $this->assertContains(__FUNCTION__ . '5', array_column($results, 'text'));

        // Remove permission to read assigned items
        $_SESSION['glpiactiveprofile'][$itemtype::$rightname] = 0;
        $results = Dropdown::getDropdownFindNum([
            'itemtype' => $itemtype,
            '_idor_token' => Session::getNewIDORToken($itemtype, [
                'itemtype' => $itemtype,
            ]),
        ], false)['results'];
        $this->assertNotContains(__FUNCTION__ . '1', array_column($results, 'text'));
        $this->assertNotContains(__FUNCTION__ . '2', array_column($results, 'text'));
        $this->assertNotContains(__FUNCTION__ . '3', array_column($results, 'text'));
        $this->assertNotContains(__FUNCTION__ . '4', array_column($results, 'text'));
        $this->assertNotContains(__FUNCTION__ . '5', array_column($results, 'text'));
    }

    public static function displayWithProvider(): iterable
    {
        yield [
            'item'        => new Computer(),
            'displaywith' => [],
            'filtered'    => [],
        ];

        yield [
            'item'        => new Computer(),
            'displaywith' => ['id', 'notavalidfield', 'serial'],
            'filtered'    => ['id', 'serial'],
        ];
    }

    #[DataProvider('displayWithProvider')]
    public function testFilterDisplayWith(CommonDBTM $item, array $displaywith, array $filtered): void
    {
        $instance = new Dropdown();
        $this->assertEquals(
            $filtered,
            $this->callPrivateMethod($instance, 'filterDisplayWith', $item, $displaywith)
        );
    }

    public function testFilterDisplayWithLoggedIn(): void
    {
        $this->login('post-only', 'postonly');
        $dd = new Dropdown();
        $this->assertEquals(
            ['serial'], // pin and puk disallowed by profile
            $this->callPrivateMethod(
                $dd,
                'filterDisplayWith',
                new Item_DeviceSimcard(),
                ['serial', 'pin', 'puk']
            )
        );

        $this->login();
        $dd = new Dropdown();
        $this->assertEquals(
            ['serial', 'pin', 'puk'], // pin and puk allowed by profile
            $this->callPrivateMethod(
                $dd,
                'filterDisplayWith',
                new Item_DeviceSimcard(),
                ['serial', 'pin', 'puk']
            )
        );

        $this->logOut();
        $dd = new Dropdown();
        $this->assertEquals(
            ['serial'], // pin and puk disallowed when not connected
            $this->callPrivateMethod(
                $dd,
                'filterDisplayWith',
                new Item_DeviceSimcard(),
                ['serial', 'pin', 'puk']
            )
        );

        $this->login('post-only', 'postonly');
        $dd = new Dropdown();
        $this->assertEquals(
            ['id', 'firstname'], // all sensitive fields removed, and password_forget_token disallowed by profile
            $this->callPrivateMethod(
                $dd,
                'filterDisplayWith',
                new User(),
                ['id', 'firstname', 'password', 'personal_token', 'api_token', 'cookie_token', 'password_forget_token']
            )
        );

        $this->login();
        $dd = new Dropdown();
        $this->assertEquals(
            ['id', 'firstname', 'password_forget_token'], // password_forget_token allowed by profile
            $this->callPrivateMethod(
                $dd,
                'filterDisplayWith',
                new User(),
                ['id', 'firstname', 'password', 'personal_token', 'api_token', 'cookie_token', 'password_forget_token']
            )
        );

        $this->logOut();
        $dd = new Dropdown();
        $this->assertEquals(
            ['id', 'firstname'], // all sensitive fields removed, and password_forget_token disallowed when not connected
            $this->callPrivateMethod(
                $dd,
                'filterDisplayWith',
                new User(),
                ['id', 'firstname', 'password', 'personal_token', 'api_token', 'cookie_token', 'password_forget_token']
            )
        );
    }

    /**
     * Test that `getDropdownActors` for suppliers only returns active suppliers by default.
     * @return void
     */
    public function testSupplierActorDropdownOnlyActive()
    {
        $this->login();
        $this->createItem(Supplier::class, [
            'name' => __FUNCTION__ . '_active',
            'is_active' => 1,
            'entities_id' => $this->getTestRootEntity(true),
            'is_recursive' => 1,
        ]);
        $inactive_supplier = $this->createItem(Supplier::class, [
            'name' => __FUNCTION__ . '_inactive',
            'is_active' => 0,
            'entities_id' => $this->getTestRootEntity(true),
            'is_recursive' => 1,
        ]);
        $params = [
            'itemtype' => Ticket::class,
            'actortype' => 'assign',
            'returned_itemtypes' => [Supplier::class],
            'searchText' => '',
        ];
        $results = Dropdown::getDropdownActors($params + ['_idor_token' => Session::getNewIDORToken(Ticket::class, $params)], false);
        $this->assertNotEmpty($results['results'][0]['children']);
        $this->assertCount(0, array_filter($results['results'][0]['children'], function ($result) use ($inactive_supplier) {
            return $result['id'] === Supplier::class . '_' . $inactive_supplier->getID();
        }));

        // If asking for inactive_deleted, it should return the inactive supplier
        $params['inactive_deleted'] = 1;
        $results = Dropdown::getDropdownActors($params + ['_idor_token' => Session::getNewIDORToken(Ticket::class, $params)], false);
        $this->assertNotEmpty($results['results'][0]['children']);
        $this->assertCount(1, array_filter($results['results'][0]['children'], function ($result) use ($inactive_supplier) {
            return $result['id'] === Supplier::class . '_' . $inactive_supplier->getID();
        }));
    }

    /**
     * Test that `getDropdownActors` uses the `is_notif_enable_default` config of the item's entity,
     * not the one of the session's active entity.
     *
     * @return void
     */
    public function testGetDropdownActorsUsesItemEntityNotifDefault()
    {
        $this->login();
        $_SESSION['glpiactive_entity'] = 0; // root entity: different from the item's entities below

        $root_id = getItemByTypeName('Entity', 'Root entity', true);

        $notif_entity = $this->createItem(Entity::class, [
            'name'                   => __FUNCTION__ . '_notif',
            'entities_id'            => $root_id,
            'is_notif_enable_default' => 1,
        ]);
        $no_notif_entity = $this->createItem(Entity::class, [
            'name'                   => __FUNCTION__ . '_no_notif',
            'entities_id'            => $root_id,
            'is_notif_enable_default' => 0,
        ]);

        // A user with a default email, visible in the dropdown
        $user = $this->createItem(User::class, [
            'name'        => __FUNCTION__,
            '_useremails' => [
                -1 => 'user-default-email@example.com',
            ],
            '_default_email' => -1,
        ]);
        $this->createItem(Profile_User::class, [
            'users_id'     => $user->getID(),
            'profiles_id'  => getItemByTypeName(Profile::class, 'Technician', true),
            'entities_id'  => $root_id,
            'is_recursive' => 1,
        ]);

        // A supplier with an email, visible in the assignee dropdown
        $supplier = $this->createItem(Supplier::class, [
            'name'        => __FUNCTION__ . '_supplier',
            'email'       => 'supplier-default-email@example.com',
            'is_active'   => 1,
            'entities_id' => $root_id,
            'is_recursive' => 1,
        ]);

        $base_post = [
            'itemtype'           => Ticket::class,
            'actortype'          => 'requester',
            'returned_itemtypes' => [User::class],
            'searchText'         => '',
        ];

        $results = Dropdown::getDropdownActors($base_post + [
            'item'        => ['entities_id' => $notif_entity->getID()],
            '_idor_token' => Session::getNewIDORToken(Ticket::class, $base_post),
        ], false);
        $this->assertNotEmpty($results['results']);
        $user_result = array_filter($results['results'], static fn($r) => $r['id'] === 'User_' . $user->getID());
        $this->assertNotEmpty($user_result);
        $this->assertSame(1, (int) reset($user_result)['use_notification']);

        $results = Dropdown::getDropdownActors($base_post + [
            'item'        => ['entities_id' => $no_notif_entity->getID()],
            '_idor_token' => Session::getNewIDORToken(Ticket::class, $base_post),
        ], false);
        $this->assertNotEmpty($results['results']);
        $user_result = array_filter($results['results'], static fn($r) => $r['id'] === 'User_' . $user->getID());
        $this->assertNotEmpty($user_result);
        $this->assertSame(0, (int) reset($user_result)['use_notification']);

        // Same behavior for suppliers (assignee dropdown): use_notification follows the item's entity
        $assign_post = [
            'itemtype'           => Ticket::class,
            'actortype'          => 'assign',
            'returned_itemtypes' => [Supplier::class],
            'searchText'         => '',
        ];

        $results = Dropdown::getDropdownActors($assign_post + [
            'item'        => ['entities_id' => $notif_entity->getID()],
            '_idor_token' => Session::getNewIDORToken(Ticket::class, $assign_post),
        ], false);
        $supplier_result = array_filter($results['results'][0]['children'] ?? [], static fn($r) => $r['id'] === 'Supplier_' . $supplier->getID());
        $this->assertNotEmpty($supplier_result);
        $this->assertSame(1, (int) reset($supplier_result)['use_notification']);

        $results = Dropdown::getDropdownActors($assign_post + [
            'item'        => ['entities_id' => $no_notif_entity->getID()],
            '_idor_token' => Session::getNewIDORToken(Ticket::class, $assign_post),
        ], false);
        $supplier_result = array_filter($results['results'][0]['children'] ?? [], static fn($r) => $r['id'] === 'Supplier_' . $supplier->getID());
        $this->assertNotEmpty($supplier_result);
        $this->assertSame(0, (int) reset($supplier_result)['use_notification']);
    }

    public function testGetDeviceItemTypes()
    {
        $this->login();
        Dropdown::resetItemtypesStaticCache();
        $types = Dropdown::getDeviceItemTypes();
        // Not grouped by default (BC reasons)
        $this->assertCount(1, $types);
        $types = reset($types);
        $this->assertGreaterThanOrEqual(2, $types);
        foreach ($types as $type => $label) {
            $this->assertTrue(is_subclass_of($type, CommonDevice::class));
            $this->assertIsString($label);
        }

        Dropdown::resetItemtypesStaticCache();
        $types = Dropdown::getDeviceItemTypes(true);
        $this->assertGreaterThanOrEqual(3, $types);
        foreach ($types as $category => $types_list) {
            $this->assertIsString($category);
            $this->assertIsArray($types_list);
            $this->assertGreaterThanOrEqual(1, $types_list);
            foreach ($types_list as $type => $label) {
                $this->assertTrue(is_subclass_of($type, CommonDevice::class));
                $this->assertIsString($label);
            }
        }
    }

    public function testShowTimeStamp()
    {
        global $CFG_GLPI;
        $CFG_GLPI["time_step"] = 30;
        $out = Dropdown::showTimeStamp('timestamp', [
            'display' => false,
            'min' => 30,
            'max' => 2 * DAY_TIMESTAMP,
        ]);
        $crawler = new Crawler($out);
        $options = $crawler->filter('option');
        $this->assertCount(97, $options); // 48 hours * 2 (30 min steps) + empty choice
        // Check the minutes are padded correctly if they are present
        foreach ($options as $option) {
            $text = $option->textContent;
            if (preg_match('/\d+h\d+/', $text)) {
                $this->assertMatchesRegularExpression('/h\d{2}$/', $text);
            }
        }
    }

    public static function getDurationDropdownProvider(): iterable
    {
        yield 'step 5' => [5, [10, 15, 20, 25, 30, 595], [11]];
        yield 'step 15' => [15, [15, 30, 45, 60, 585], [10, 20]];
        yield 'step 30' => [30, [30, 60, 90, 570], [10, 15, 20, 45]];
        yield 'step 60' => [60, [60, 120, 540], [10, 30, 90]];
    }

    #[DataProvider('getDurationDropdownProvider')]
    public function testGetDurationDropdownUsesTimeStep(int $step, array $expected, array $unexpected): void
    {
        global $CFG_GLPI;
        $CFG_GLPI['time_step'] = $step;

        $values = Dropdown::getDurationDropdown();

        // 1 to 9 minutes are always available, whatever the step
        for ($i = 1; $i <= 9; $i++) {
            $this->assertArrayHasKey($i * MINUTE_TIMESTAMP, $values);
        }
        foreach ($expected as $minutes) {
            $this->assertArrayHasKey($minutes * MINUTE_TIMESTAMP, $values);
        }
        foreach ($unexpected as $minutes) {
            $this->assertArrayNotHasKey($minutes * MINUTE_TIMESTAMP, $values);
        }
        $this->assertSame('0h09', $values[9 * MINUTE_TIMESTAMP]);
        $this->assertSame('10h00', $values[10 * HOUR_TIMESTAMP]);
        $this->assertSame('5 days', $values[5 * DAY_TIMESTAMP]);
    }

    public function testGetDurationDropdownKeepsCurrentValue(): void
    {
        global $CFG_GLPI;
        $CFG_GLPI['time_step'] = 30;

        // Duration saved with a previous step must remain selectable
        $values = Dropdown::getDurationDropdown(45 * MINUTE_TIMESTAMP);
        $this->assertSame('0h45', $values[45 * MINUTE_TIMESTAMP]);
        $keys = array_keys($values);
        $this->assertSame($keys, array_values(array_unique($keys)));
        $sorted = $keys;
        sort($sorted);
        $this->assertSame($sorted, $keys);

        // Value matching an existing entry is not duplicated nor relabelled
        $this->assertSame(Dropdown::getDurationDropdown(), Dropdown::getDurationDropdown(HOUR_TIMESTAMP));
    }

    public function testGetDurationDropdownAcceptsFieldValues(): void
    {
        global $CFG_GLPI;
        $CFG_GLPI['time_step'] = 30;

        // Values are passed as raw DB fields from the task form
        $default = Dropdown::getDurationDropdown();
        $this->assertSame($default, Dropdown::getDurationDropdown(''));
        $this->assertSame($default, Dropdown::getDurationDropdown(null));
        $this->assertSame($default, Dropdown::getDurationDropdown('0'));
        $this->assertSame('0h45', Dropdown::getDurationDropdown('2700')[45 * MINUTE_TIMESTAMP]);
    }

    public function testGetLanguages()
    {
        global $CFG_GLPI;

        $this->assertCount(count($CFG_GLPI['languages']), Dropdown::getLanguages());
    }

    public function testGetDropdownMyDevices()
    {
        $this->login();

        $user_id   = \getItemByTypeName(User::class, 'glpi', true);
        $group_id  = \getItemByTypeName(Group::class, '_test_group_1', true);
        $entity_id = $this->getTestRootEntity(true);

        // Add `glpi` user inside the test group
        $this->createItem(
            Group_User::class,
            [
                'groups_id' => $group_id,
                'users_id'  => $user_id,
            ]
        );

        // Create test equipment owned by user/group using GLPI's createItem helper
        $computer_1 = $this->createItem(Computer::class, [
            'name' => 'Test Laptop',
            'users_id' => $user_id,
            'entities_id' => $entity_id,
            'serial' => 'LAP123',
            'otherserial' => 'INV456',
        ]);
        $computer_2 = $this->createItem(Computer::class, [
            'name' => 'Test group Laptop',
            'groups_id' => [$group_id],
            'entities_id' => $entity_id,
            'serial' => 'LAP456',
            'otherserial' => 'INV789',
        ]);
        // Assigned directly to user and group, should be visible only once
        $computer_3 = $this->createItem(Computer::class, [
            'name' => 'Test user and group Laptop',
            'users_id' => $user_id,
            'groups_id' => [$group_id],
            'entities_id' => $entity_id,
            'serial' => 'LAP789',
            'otherserial' => 'INV999',
        ]);

        $monitor_1 = $this->createItem(Monitor::class, [
            'name' => 'Test Monitor 24"',
            'users_id' => $user_id,
            'entities_id' => $entity_id,
            'serial' => 'MON789',
        ]);
        $monitor_2 = $this->createItem(Monitor::class, [
            'name' => 'Test group Monitor 24"',
            'groups_id' => [$group_id],
            'entities_id' => $entity_id,
            'serial' => 'MON999',
        ]);

        $printer_1 = $this->createItem(Printer::class, [
            'name' => 'Test Printer HP',
            'users_id' => $user_id,
            'entities_id' => $entity_id,
            'serial' => 'PRT321',
        ]);
        $printer_2 = $this->createItem(Printer::class, [
            'name' => 'Test group Printer HP',
            'users_id' => \getItemByTypeName(User::class, 'post-only', true), // not visible for glpi user
            'groups_id' => [\getItemByTypeName(Group::class, '_test_group_1', true)], // not visible for _test_group_1
            'entities_id' => $entity_id,
            'serial' => 'PRT975',
        ]);

        // Connect monitor to computer to test connected devices
        $this->createItem(Asset_PeripheralAsset::class, [
            'itemtype_asset'      => Computer::class,
            'items_id_asset'      => $computer_1->getID(),
            'itemtype_peripheral' => Monitor::class,
            'items_id_peripheral' => $monitor_1->getID(),
        ]);
        $this->createItem(Asset_PeripheralAsset::class, [
            'itemtype_asset'      => Computer::class,
            'items_id_asset'      => $computer_2->getID(),
            'itemtype_peripheral' => Monitor::class,
            'items_id_peripheral' => $monitor_2->getID(),
        ]);

        // Check with user that can see only its own hardware
        $_SESSION["glpiactiveprofile"]["show_group_hardware"] = 0; // cannot see group hardware
        $_SESSION["glpiactiveprofile"]["helpdesk_hardware"] = pow(2, Ticket::HELPDESK_MY_HARDWARE);
        $_SESSION["glpiactiveprofile"]["helpdesk_item_type"] = [Computer::class, Monitor::class, Printer::class];

        $post = [
            'userID' => $user_id,
            'entity_restrict' => $entity_id,
            'page' => 1,
            'page_limit' => 20, // Increase limit to see all items
        ];

        $result = Dropdown::getDropdownMyDevices($post, false);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('count', $result);
        $this->assertArrayHasKey('results', $result);
        $this->assertIsArray($result['results']);
        $this->assertEquals(
            [
                [
                    'id' => '',
                    'text' => '-----',
                ],
                [
                    'text' => 'My Computers',
                    'children' => [
                        [
                            'id'       => Computer::class . '_' . $computer_1->getID(),
                            'text'     => 'Test Laptop - LAP123 - INV456',
                            'itemtype' => Computer::class,
                            'items_id' => $computer_1->getID(),
                        ],
                        [
                            'id'       => Computer::class . '_' . $computer_3->getID(),
                            'text'     => 'Test user and group Laptop - LAP789 - INV999',
                            'itemtype' => Computer::class,
                            'items_id' => $computer_3->getID(),
                        ],
                    ],
                ],
                [
                    'text' => 'My Monitors',
                    'children' => [
                        [
                            'id'       => Monitor::class . '_' . $monitor_1->getID(),
                            'text'     => 'Test Monitor 24" - MON789',
                            'itemtype' => Monitor::class,
                            'items_id' => $monitor_1->getID(),
                        ],
                        [
                            'id'       => Monitor::class . '_' . $monitor_1->getID(),
                            'text'     => 'Test Monitor 24" - MON789',
                            'itemtype' => Monitor::class,
                            'items_id' => $monitor_1->getID(),
                        ],
                    ],
                ],
                [
                    'text' => 'My Printers',
                    'children' => [
                        [
                            'id'       => Printer::class . '_' . $printer_1->getID(),
                            'text'     => 'Test Printer HP - PRT321',
                            'itemtype' => Printer::class,
                            'items_id' => $printer_1->getID(),
                        ],
                    ],
                ],
            ],
            $result['results']
        );

        // Check with user that can see its own hardware + its groups hardware
        $_SESSION["glpiactiveprofile"]["show_group_hardware"] = READ; // can see group hardware

        $result = Dropdown::getDropdownMyDevices($post, false);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('count', $result);
        $this->assertArrayHasKey('results', $result);
        $this->assertIsArray($result['results']);
        $_SESSION["glpiactiveprofile"]["show_group_hardware"] = 0;

        $this->assertEquals(
            [
                [
                    'id' => '',
                    'text' => '-----',
                ],
                [
                    'text' => 'My Computers',
                    'children' => [
                        [
                            'id'       => Computer::class . '_' . $computer_1->getID(),
                            'text'     => 'Test Laptop - LAP123 - INV456',
                            'itemtype' => Computer::class,
                            'items_id' => $computer_1->getID(),
                        ],
                        [
                            'id'       => Computer::class . '_' . $computer_3->getID(),
                            'text'     => 'Test user and group Laptop - LAP789 - INV999',
                            'itemtype' => Computer::class,
                            'items_id' => $computer_3->getID(),
                        ],
                        [
                            'id'       => Computer::class . '_' . $computer_2->getID(),
                            'text'     => 'Test group Laptop - LAP456 - INV789',
                            'itemtype' => Computer::class,
                            'items_id' => $computer_2->getID(),
                        ],
                    ],
                ],
                [
                    'text' => 'My Monitors',
                    'children' => [
                        [
                            'id'       => Monitor::class . '_' . $monitor_1->getID(),
                            'text'     => 'Test Monitor 24" - MON789',
                            'itemtype' => Monitor::class,
                            'items_id' => $monitor_1->getID(),
                        ],
                        [
                            'id'       => Monitor::class . '_' . $monitor_2->getID(),
                            'text'     => 'Test group Monitor 24" - MON999',
                            'itemtype' => Monitor::class,
                            'items_id' => $monitor_2->getID(),
                        ],
                        [
                            'id'       => Monitor::class . '_' . $monitor_1->getID(),
                            'text'     => 'Test Monitor 24" - MON789',
                            'itemtype' => Monitor::class,
                            'items_id' => $monitor_1->getID(),
                        ],
                    ],
                ],
                [
                    'text' => 'My Printers',
                    'children' => [
                        [
                            'id'       => Printer::class . '_' . $printer_1->getID(),
                            'text'     => 'Test Printer HP - PRT321',
                            'itemtype' => Printer::class,
                            'items_id' => $printer_1->getID(),
                        ],
                        [
                            'id'       => Printer::class . '_' . $printer_2->getID(),
                            'text'     => 'Test group Printer HP - PRT975',
                            'itemtype' => Printer::class,
                            'items_id' => $printer_2->getID(),
                        ],
                    ],
                ],
            ],
            $result['results']
        );
    }

    public static function assetsDropdownForHelpdeskProvider(): iterable
    {
        yield 'no rights' => [
            'can_view'  => 0,
            'itemtypes' => [Computer::class],
            'expected'  => [],
        ];
        yield 'see his own computers' => [
            'can_view'  => 2 ** CommonITILObject::HELPDESK_MY_HARDWARE,
            'itemtypes' => [Computer::class],
            'expected'  => ['My computer'],
        ];
        yield 'see all computers' => [
            'can_view'  => 2 ** CommonITILObject::HELPDESK_ALL_HARDWARE,
            'itemtypes' => [Computer::class],
            'expected'  => ['My computer', 'Not my computer'],
        ];
        yield 'see all monitors' => [
            'can_view'  => 2 ** CommonITILObject::HELPDESK_ALL_HARDWARE,
            'itemtypes' => [Monitor::class],
            'expected'  => [],
        ];
    }

    #[DataProvider('assetsDropdownForHelpdeskProvider')]
    public function testAssetsDropdownForHelpdesk(
        int $can_view,
        array $itemtypes,
        array $expected,
    ): void {
        // Arrange: assign a computer to a self-service user and set up the
        // profile with the given rights.
        // Wrap items in an entity for better test isolation
        $this->login(); // Need to be logged in to create an entity
        $entity = $this->createItem(Entity::class, [
            'name' => 'My entity',
            'entities_id' => $this->getTestRootEntity(only_id: true),
        ]);
        $this->logOut();
        $this->createItem(Computer::class, [
            'name'        => 'My computer',
            'entities_id' => $entity->getID(),
            'users_id'    => getItemByTypeName(User::class, "post-only", true),
        ]);
        $this->createItem(Computer::class, [
            'name' => 'Not my computer',
            'entities_id' => $entity->getID(),
        ]);
        $this->updateItem(
            Profile::class,
            getItemByTypeName(Profile::class, 'Self-Service', onlyid: true),
            [
                'helpdesk_hardware'  => $can_view,
                'helpdesk_item_type' => $itemtypes,
            ],
            ['helpdesk_item_type'],
        );

        // Act: get dropdown values for this user
        $this->login('post-only');
        $this->setEntity("My entity", false);
        $params = [
            'itemtype' => Computer::class,
        ];
        $params['_idor_token'] = Session::getNewIDORToken(Computer::class, $params);
        $results = Dropdown::getDropdownValue($params, false);

        // Assert: only one computer should be count
        $this->assertEquals(count($expected), $results["count"]);
        if (!empty($expected)) {
            $found_items = array_map(
                fn($data) => $data['text'],
                $results["results"][1]["children"],
            );
            $this->assertEquals($expected, $found_items);
        }
    }

    public function testGetDropdownValueConditionNotOverridesUsed(): void
    {
        $this->login();

        $project = $this->createItem(Project::class, [
            'name' => 'Test Project',
            'entities_id' => 0,
        ]);

        $task_used = $this->createItem(ProjectTask::class, [
            'name' => 'Task in used',
            'projects_id' => $project->getID(),
        ]);

        $task_available = $this->createItem(ProjectTask::class, [
            'name' => 'Task available',
            'projects_id' => $project->getID(),
        ]);

        $task_excluded = $this->createItem(ProjectTask::class, [
            'name' => 'Task excluded by condition',
            'projects_id' => $project->getID(),
        ]);

        $condition = ['NOT' => ['glpi_projecttasks.name' => ['Task excluded by condition']]];
        $condition_key = sha1(serialize($condition));
        $_SESSION['glpicondition'][$condition_key] = $condition;

        $params = [
            'itemtype' => ProjectTask::class,
            'display_emptychoice' => false,
            'entity_restrict' => 0,
            'used' => [$task_used->getID() => $task_used->getID()],
            'condition' => $condition_key,
        ];
        $params['_idor_token'] = Session::getNewIDORToken(ProjectTask::class, $params);

        $result = Dropdown::getDropdownValue($params, false);

        $ids = [];
        foreach ($result['results'] as $group) {
            foreach ($group['children'] ?? [$group] as $item) {
                $ids[] = $item['id'];
            }
        }

        $this->assertNotContains($task_used->getID(), $ids);
        $this->assertContains($task_available->getID(), $ids);
        $this->assertNotContains($task_excluded->getID(), $ids);
    }

    public function testGetDropdownValueDefaultConditionCanBeOverriden(): void
    {
        $root_entity_id = $this->getTestRootEntity(true);

        $this->login();

        $project = $this->createItem(Project::class, [
            'name' => 'Test Project',
            'entities_id' => $root_entity_id,
            'is_deleted' => 1,
        ]);

        // Ensure deleted project is not present by default
        $params = [
            'itemtype'            => Project::class,
            'display_emptychoice' => false,
            'entity_restrict'     => $root_entity_id,
        ];
        $params['_idor_token'] = Session::getNewIDORToken(Project::class, $params);

        $result = Dropdown::getDropdownValue($params, false);

        $ids = [];
        foreach ($result['results'] as $group) {
            foreach ($group['children'] ?? [$group] as $item) {
                $ids[] = $item['id'];
            }
        }

        $this->assertNotContains($project->getID(), $ids);

        // Ensure deleted project is present if the condition is overriden
        $condition = ['is_deleted' => 1];
        $condition_key = sha1(serialize($condition));
        $_SESSION['glpicondition'][$condition_key] = $condition;

        $params = [
            'itemtype'            => Project::class,
            'display_emptychoice' => false,
            'entity_restrict'     => $root_entity_id,
            'condition' => $condition_key,
        ];
        $params['_idor_token'] = Session::getNewIDORToken(Project::class, $params);

        $result = Dropdown::getDropdownValue($params, false);

        $ids = [];
        foreach ($result['results'] as $group) {
            foreach ($group['children'] ?? [$group] as $item) {
                $ids[] = $item['id'];
            }
        }

        $this->assertContains($project->getID(), $ids);
    }

    public function testDropdownAllItemsEntityRestrictIsStringInJsConfig(): void
    {
        $this->login();

        // A JS array causes jQuery to expand entity_restrict into N POST params, exhausting
        // max_input_vars and silently truncating _idor_token.
        $_POST['idtable']             = 'Ticket';
        $_POST['name']                = 'items_id_2';
        $_POST['display_emptychoice'] = 1;
        $_POST['entity_restrict']     = [0, 1, 2];

        ob_start();
        include GLPI_ROOT . '/ajax/dropdownAllItems.php';
        $output = ob_get_clean();

        unset($_POST['idtable'], $_POST['name'], $_POST['display_emptychoice'], $_POST['entity_restrict']);

        $this->assertMatchesRegularExpression(
            '/"entity_restrict"\s*:\s*"[^"]*"/',
            $output,
            'entity_restrict must be a JSON string in the Select2 config, not a JS array'
        );
        $this->assertDoesNotMatchRegularExpression(
            '/"entity_restrict"\s*:\s*\[/',
            $output,
            'entity_restrict must not be a JS array (would cause N POST params per entity)'
        );
    }

    public function testDropdownAllItemsEntityRestrictIsStringInShowItemSpecificity(): void
    {
        $this->login();

        // Same array-expansion risk as testDropdownAllItemsEntityRestrictIsStringInJsConfig,
        // but on the showItemSpecificity ajax call params.
        $_POST['idtable']             = 'Ticket';
        $_POST['name']                = 'items_id_2';
        $_POST['display_emptychoice'] = 1;
        $_POST['entity_restrict']     = [0, 1, 2];
        $_POST['showItemSpecificity'] = 'ajax/dummy.php';

        ob_start();
        include GLPI_ROOT . '/ajax/dropdownAllItems.php';
        $output = ob_get_clean();

        unset(
            $_POST['idtable'],
            $_POST['name'],
            $_POST['display_emptychoice'],
            $_POST['entity_restrict'],
            $_POST['showItemSpecificity']
        );

        $this->assertMatchesRegularExpression(
            '/entity_restrict:"[^"]*"/',
            $output,
            'entity_restrict must be a JSON string in the showItemSpecificity call, not a JS array'
        );
        $this->assertDoesNotMatchRegularExpression(
            '/entity_restrict:\[/',
            $output,
            'entity_restrict must not be a JS array (would cause N POST params per entity)'
        );
    }

    public function testSearchByContactField(): void
    {
        $this->login();

        $computer = new Computer();
        $computer_with_contact_id = $computer->add([
            'name'        => 'PC-ContactSearch-Found',
            'contact'     => 'Jean Dupont',
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $this->assertGreaterThan(0, $computer_with_contact_id);

        $other_computer_id = $computer->add([
            'name'        => 'PC-ContactSearch-Other',
            'contact'     => 'Marie Martin',
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $this->assertGreaterThan(0, $other_computer_id);

        $displaywith = Dropdown::getDisplayWith(Computer::class);
        $this->assertContains('contact', $displaywith);

        $params = [
            'itemtype'            => Computer::class,
            'display_emptychoice' => false,
            'entity_restrict'     => $this->getTestRootEntity(true),
            'searchText'          => 'Jean',
            'displaywith'         => $displaywith,
        ];
        $params['_idor_token'] = Session::getNewIDORToken(Computer::class, $params);

        $result = Dropdown::getDropdownValue($params, false);

        $ids = [];
        foreach ($result['results'] as $group) {
            foreach ($group['children'] ?? [$group] as $item) {
                $ids[] = $item['id'];
            }
        }

        $this->assertContains($computer_with_contact_id, $ids);
        $this->assertNotContains($other_computer_id, $ids);
    }

    public function testGetDropdownMyDevicesCustomAsset(): void
    {
        $this->login();

        $custom_asset = getItemByTypeName('Glpi\\CustomAsset\\Test01Asset', 'TestA');
        $custom_asset = $this->updateItem(
            'Glpi\\CustomAsset\\Test01Asset',
            $custom_asset->getID(),
            [
                'users_id' => Session::getLoginUserID(),
            ]
        );

        // Ensure user has permission to see the asset and has permission to link that type of custom asset to tickets
        $_SESSION["glpiactiveprofile"]["asset_test01"] = 3871;
        $_SESSION["glpiactiveprofile"]["helpdesk_item_type"][] = 'Glpi\\CustomAsset\\Test01Asset';

        // Check dropdown results
        $results = Dropdown::getDropdownMyDevices([
            'entity_restrict' => $_SESSION["glpiactiveentities"],
        ], false)['results'];
        $has_match = false;
        foreach ($results as $result) {
            if ($result['text'] === 'My Test01') {
                foreach ($result['children'] as $child_result) {
                    if ($child_result['text'] === 'TestA') {
                        $has_match = true;
                    }
                }
            }
        }
        $this->assertTrue($has_match);
    }

    public static function getDropdownMyDevicesRequestedUserProvider(): iterable
    {
        yield 'self-service user cannot list devices of another user' => [
            'login'          => 'post-only',
            'password'       => 'postonly',
            'requested_user' => 'normal',
            'expected'       => false,
        ];
        yield 'self-service user can list its own devices' => [
            'login'          => 'post-only',
            'password'       => 'postonly',
            'requested_user' => 'post-only',
            'expected'       => true,
        ];
        yield 'technician can list devices of the requester' => [
            'login'          => 'tech',
            'password'       => 'tech',
            'requested_user' => 'normal',
            'expected'       => true,
        ];
    }

    #[DataProvider('getDropdownMyDevicesRequestedUserProvider')]
    public function testGetDropdownMyDevicesChecksRequestedUser(
        string $login,
        string $password,
        string $requested_user,
        bool $expected
    ): void {
        $this->login();
        $entities_id = getItemByTypeName(Entity::class, '_test_child_1', true);
        $users_id    = getItemByTypeName(User::class, $requested_user, true);

        $computer = $this->createItem(Computer::class, [
            'name'        => 'Requested user laptop',
            'users_id'    => $users_id,
            'entities_id' => $entities_id,
        ]);

        $this->login($login, $password);
        $this->setEntity($this->getTestRootEntity(true), true);

        $result = Dropdown::getDropdownMyDevices([
            'userID'          => $users_id,
            'entity_restrict' => $entities_id,
        ], false);

        $ids = array_column(array_merge(...array_column($result['results'], 'children')), 'id');

        $this->assertSame($expected, in_array('Computer_' . $computer->getID(), $ids, true));
    }

    public function testGetDropdownMyDevicesChecksDelegationOnEachEntity(): void
    {
        $this->login();
        $root_entity = $this->getTestRootEntity(true);
        $child_1     = getItemByTypeName(Entity::class, '_test_child_1', true);
        $child_2     = getItemByTypeName(Entity::class, '_test_child_2', true);
        $users_id    = getItemByTypeName(User::class, 'normal', true);

        $computers = [];
        foreach ([$child_1, $child_2] as $entities_id) {
            $computers[$entities_id] = $this->createItem(Computer::class, [
                'name'        => 'Requested user laptop',
                'users_id'    => $users_id,
                'entities_id' => $entities_id,
            ])->getID();
        }

        $group = $this->createItem(Group::class, [
            'name'         => 'Delegation group',
            'entities_id'  => $child_1,
            'is_recursive' => 0,
        ]);
        $this->createItem(Group_User::class, [
            'groups_id'       => $group->getID(),
            'users_id'        => getItemByTypeName(User::class, 'post-only', true),
            'is_userdelegate' => 1,
        ]);
        $this->createItem(Group_User::class, [
            'groups_id' => $group->getID(),
            'users_id'  => $users_id,
        ]);

        $single_entity = [$child_1, [$child_1]];
        $all_entities  = [[$child_1, $child_2], -1, null]; // `-1` and `null` mean all active entities

        // Delegation is only valid in the entity of the group, whatever the active entity is
        $this->checkMyDevicesOfDelegatingUser($users_id, $root_entity, $single_entity, [$computers[$child_1]]);
        $this->checkMyDevicesOfDelegatingUser($users_id, $root_entity, $all_entities, [$computers[$child_1]]);
        $this->checkMyDevicesOfDelegatingUser($users_id, $child_1, $all_entities, [$computers[$child_1]]);

        // Delegation in the parent entity is not valid in its children if the group is not recursive,
        // even if there is a recursive delegation for other users in the same entity
        $this->login();
        $this->updateItem(Group::class, $group->getID(), ['entities_id' => $root_entity]);
        $other_group = $this->createItem(Group::class, [
            'name'         => 'Delegation group without the requested user',
            'entities_id'  => $root_entity,
            'is_recursive' => 1,
        ]);
        $this->createItem(Group_User::class, [
            'groups_id'       => $other_group->getID(),
            'users_id'        => getItemByTypeName(User::class, 'post-only', true),
            'is_userdelegate' => 1,
        ]);
        $this->checkMyDevicesOfDelegatingUser($users_id, $root_entity, $all_entities, []);

        // Delegation in the parent entity is valid in its children if the group is recursive
        $this->login();
        $this->updateItem(Group::class, $group->getID(), ['is_recursive' => 1]);
        $this->checkMyDevicesOfDelegatingUser($users_id, $root_entity, $all_entities, array_values($computers));
    }

    /**
     * Check the devices of the given user that are listed for the `post-only` user.
     *
     * @param array $entity_restricts Values of `entity_restrict` to check
     * @param int[] $expected         Expected computers IDs
     */
    private function checkMyDevicesOfDelegatingUser(
        int $users_id,
        int $active_entity,
        array $entity_restricts,
        array $expected
    ): void {
        $this->login('post-only', 'postonly');
        $this->setEntity($active_entity, true);

        foreach ($entity_restricts as $entity_restrict) {
            $result = Dropdown::getDropdownMyDevices([
                'userID'          => $users_id,
                'entity_restrict' => $entity_restrict,
            ], false);

            $this->assertEqualsCanonicalizing(
                $expected,
                array_column(array_merge(...array_column($result['results'], 'children')), 'items_id')
            );
        }
    }

    public function testGetDropdownConnectRespectsAssignedRight(): void
    {
        $this->login();
        $entities_id = $this->getTestRootEntity(true);
        $this->createItem(Monitor::class, [
            'name'          => 'Connect monitor assigned to me',
            'entities_id'   => $entities_id,
            'users_id_tech' => Session::getLoginUserID(),
        ]);
        $this->createItem(Monitor::class, [
            'name'          => 'Connect monitor of someone else',
            'entities_id'   => $entities_id,
            'users_id_tech' => getItemByTypeName(User::class, 'tech', true),
        ]);

        // The user can only see the monitors assigned to him
        $_SESSION['glpiactiveprofile'][Monitor::$rightname] = READ_ASSIGNED;

        $post = [
            'fromtype'        => Computer::class,
            'itemtype'        => Monitor::class,
            'entity_restrict' => $entities_id,
            'searchText'      => 'Connect monitor',
            '_idor_token'     => Session::getNewIDORToken(Monitor::class, ['entity_restrict' => $entities_id]),
        ];
        $result = Dropdown::getDropdownConnect($post, false);

        $names = [];
        foreach ($result['results'] as $entry) {
            foreach ($entry['children'] ?? [$entry] as $child) {
                $names[] = $child['text'];
            }
        }
        $this->assertContains('Connect monitor assigned to me', $names);
        $this->assertNotContains('Connect monitor of someone else', $names);
    }

    public static function showWithInactiveEntityProvider(): iterable
    {
        yield 'active entity' => ['_test_child_1', ['Type of root entity', 'Type of ancestor', 'Type of ancestor, not for changes', 'Type of active entity']];
        yield 'ancestor of the active entity' => ['_test_root_entity', ['Type of root entity', 'Type of ancestor', 'Type of ancestor, not for changes']];
        yield 'sibling of the active entity' => ['_test_child_2', []];
        yield 'non numeric entity' => ['', []];
        yield 'ancestor with a WHERE condition' => ['_test_root_entity', ['Type of root entity', 'Type of ancestor'], ['WHERE' => ['is_change' => 1]]];
        yield 'ancestor with a condition on the same field' => ['_test_root_entity', [], ['glpi_solutiontypes.is_recursive' => 0]];
        yield 'ancestor, active entity changed after display' => ['_test_root_entity', ['Type of root entity'], [], 'Root entity'];
    }

    #[DataProvider('showWithInactiveEntityProvider')]
    public function testShowWithInactiveEntity(
        string $entity_name,
        array $expected,
        array $condition = [],
        ?string $entity_after_display = null
    ): void {
        $this->login();
        $this->createItems(SolutionType::class, [
            [
                'name'         => 'Type of root entity',
                'entities_id'  => 0,
                'is_recursive' => 1,
            ],
            [
                'name'         => 'Type of ancestor',
                'entities_id'  => getItemByTypeName(Entity::class, '_test_root_entity', true),
                'is_recursive' => 1,
            ],
            [
                'name'         => 'Type of ancestor, not for changes',
                'entities_id'  => getItemByTypeName(Entity::class, '_test_root_entity', true),
                'is_recursive' => 1,
                'is_change'    => 0,
            ],
            [
                'name'         => 'Type of ancestor, not recursive',
                'entities_id'  => getItemByTypeName(Entity::class, '_test_root_entity', true),
                'is_recursive' => 0,
            ],
            [
                'name'         => 'Type of active entity',
                'entities_id'  => getItemByTypeName(Entity::class, '_test_child_1', true),
                'is_recursive' => 0,
            ],
            [
                'name'         => 'Type of sibling',
                'entities_id'  => getItemByTypeName(Entity::class, '_test_child_2', true),
                'is_recursive' => 1,
            ],
        ]);
        $this->setEntity('_test_child_1', false);

        // Same call as the solution form of an ITIL object belonging to the given entity
        $out = Dropdown::show(SolutionType::class, [
            'entity'              => $entity_name === '' ? '' : getItemByTypeName(Entity::class, $entity_name, true),
            'condition'           => $condition,
            'display_emptychoice' => false,
            'display'             => false,
        ]);
        $this->assertSame(1, preg_match('/params: (\{.*\})/', $out, $matches));
        if ($entity_after_display !== null) {
            $this->setEntity($entity_after_display, false);
        }
        $result = Dropdown::getDropdownValue(json_decode($matches[1], true), false);

        $names = [];
        foreach ($result['results'] as $entry) {
            foreach ($entry['children'] ?? [$entry] as $child) {
                if (str_starts_with($child['text'], 'Type of')) {
                    $names[] = $child['text'];
                }
            }
        }
        $this->assertSame($expected, $names);
    }
}
