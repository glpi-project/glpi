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

namespace test\units;

use Dropdown;
use Entity;
use Entity_KnowbaseItem;
use Glpi\Controller\Knowbase\AddPermissionController;
use Glpi\Controller\Knowbase\PermissionDropdownController;
use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QuerySubQuery;
use Glpi\Debug\Profile as DebugProfile;
use Glpi\Knowbase\EditorAction;
use Glpi\Knowbase\EditorActionType;
use Glpi\Search\Provider\SQLProvider;
use Glpi\Tests\DbTestCase;
use Group;
use Group_KnowbaseItem;
use InvalidArgumentException;
use KnowbaseItem;
use KnowbaseItem_Comment;
use KnowbaseItem_KnowbaseItem;
use KnowbaseItem_Profile;
use KnowbaseItem_User;
use KnowbaseItemTranslation;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Profile;
use Profile_User;
use ProfileRight;
use Psr\Log\LogLevel;
use RuntimeException;
use Session;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use User;

use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\json_decode;
use function Safe\ob_end_clean;
use function Safe\ob_get_clean;
use function Safe\ob_start;

/* Test for inc/knowbaseitem.class.php */

class KnowbaseItemTest extends DbTestCase
{
    public function testGetTypeName()
    {
        $expected = 'Knowledge base';
        $this->assertSame($expected, KnowbaseItem::getTypeName(1));

        $expected = 'Knowledge base';
        $this->assertSame($expected, KnowbaseItem::getTypeName(0));
        $this->assertSame($expected, KnowbaseItem::getTypeName(2));
        $this->assertSame($expected, KnowbaseItem::getTypeName(10));
    }

    public function testCleanDBonPurge()
    {
        global $DB;

        $users_id = getItemByTypeName('User', TU_USER, true);

        $kb = new KnowbaseItem();
        $this->assertGreaterThan(
            0,
            (int) $kb->add([
                'name'     => 'Test to remove',
                'answer'   => 'An KB entry to remove',
                'is_faq'   => 0,
                'users_id' => $users_id,
                'date'     => '2017-10-06 12:27:48',
            ])
        );

        //add some comments
        $comment = new KnowbaseItem_Comment();
        $input = [
            'knowbaseitems_id' => $kb->getID(),
            'users_id'         => $users_id,
        ];

        $id = 0;
        for ($i = 0; $i < 4; ++$i) {
            $input['comment'] = "Comment $i";
            $this->assertGreaterThan(
                $id,
                (int) $comment->add($input)
            );
            $id = (int) $comment->getID();
        }

        //change KB entry
        $this->assertTrue(
            $kb->update([
                'id'     => $kb->getID(),
                'answer' => 'Answer has changed',
            ])
        );

        //add an user
        $kbu = new KnowbaseItem_User();
        $this->assertGreaterThan(
            0,
            (int) $kbu->add([
                'knowbaseitems_id'   => $kb->getID(),
                'users_id'           => $users_id,
            ])
        );

        //add an entity
        $kbe = new Entity_KnowbaseItem();
        $this->assertGreaterThan(
            0,
            (int) $kbe->add([
                'knowbaseitems_id'   => $kb->getID(),
                'entities_id'        => 0,
            ])
        );

        //add a group
        $group = new Group();
        $this->assertGreaterThan(
            0,
            (int) $group->add([
                'name'   => 'KB group',
            ])
        );
        $kbg = new Group_KnowbaseItem();
        $this->assertGreaterThan(
            0,
            (int) $kbg->add([
                'knowbaseitems_id'   => $kb->getID(),
                'groups_id'          => $group->getID(),
            ])
        );

        //add a profile
        $profiles_id = getItemByTypeName('Profile', 'Admin', true);
        $kbp = new KnowbaseItem_Profile();
        $this->assertGreaterThan(
            0,
            (int) $kbp->add([
                'knowbaseitems_id'   => $kb->getID(),
                'profiles_id'        => $profiles_id,
            ])
        );

        //add an item
        $kbi = new \KnowbaseItem_Item();
        $tickets_id = getItemByTypeName('Ticket', '_ticket01', true);
        $this->assertGreaterThan(
            0,
            (int) $kbi->add([
                'knowbaseitems_id'   => $kb->getID(),
                'itemtype'           => 'Ticket',
                'items_id'           => $tickets_id,
            ])
        );

        $relations = [
            $comment->getTable(),
            \KnowbaseItem_Revision::getTable(),
            KnowbaseItem_User::getTable(),
            Entity_KnowbaseItem::getTable(),
            Group_KnowbaseItem::getTable(),
            KnowbaseItem_Profile::getTable(),
            \KnowbaseItem_Item::getTable(),
        ];

        //check all relations have been created
        foreach ($relations as $relation) {
            $iterator = $DB->request([
                'FROM'   => $relation,
                'WHERE'  => ['knowbaseitems_id' => $kb->getID()],
            ]);
            $this->assertGreaterThan(0, count($iterator));
        }

        //remove KB entry
        $this->assertTrue(
            $kb->delete(['id' => $kb->getID()], true)
        );

        //check all relations has been removed
        foreach ($relations as $relation) {
            $iterator = $DB->request([
                'FROM'   => $relation,
                'WHERE'  => ['knowbaseitems_id' => $kb->getID()],
            ]);
            $this->assertSame(0, count($iterator));
        }
    }

    public function testScreenshotConvertedIntoDocument()
    {

        $this->login(); // must be logged as Document_Item uses Session::getLoginUserID()

        // Test uploads for item creation
        $fpath = FIXTURE_DIR . '/uploads/foo.png';
        $fcontents = file_get_contents($fpath);
        $this->assertNotSame(false, $fcontents, 'Cannot read ' . $fpath);
        $base64Image = base64_encode($fcontents);
        $filename = '5e5e92ffd9bd91.11111111image_paste22222222.png';
        $users_id = getItemByTypeName('User', TU_USER, true);
        $instance = new KnowbaseItem();
        $input = [
            'name'     => 'Test to remove',
            'answer'   => <<<HTML
<p>Test with a ' (add)</p>
<p><img id="3e29dffe-0237ea21-5e5e7034b1d1a1.00000000" src="data:image/png;base64,{$base64Image}" width="12" height="12"></p>
HTML,
            '_filename' => [
                $filename,
            ],
            '_tag_filename' => [
                '3e29dffe-0237ea21-5e5e7034b1d1a1.00000000',
            ],
            '_prefix_filename' => [
                '5e5e92ffd9bd91.11111111',
            ],
            'is_faq'   => 0,
            'users_id' => $users_id,
            'date'     => '2017-10-06 12:27:48',
        ];
        $fpath = FIXTURE_DIR . '/uploads/foo.png';
        $this->assertTrue(
            copy($fpath, GLPI_TMP_DIR . '/' . $filename),
            'Cannot copy ' . $fpath
        );
        $this->assertGreaterThan(0, $instance->add($input));
        $this->assertFalse($instance->isNewItem());
        $this->assertTrue($instance->getFromDB($instance->getId()));
        $expected = 'a href="/front/document.send.php?docid=';
        $this->assertStringContainsString($expected, $instance->fields['answer']);

        // Test uploads for item update
        $fpath = FIXTURE_DIR . '/uploads/bar.png';
        $fcontents = file_get_contents($fpath);
        $this->assertNotSame(false, $fcontents, 'Cannot read ' . $fpath);
        $base64Image = base64_encode($fcontents);
        $filename = '5e5e92ffd9bd91.44444444image_paste55555555.png';
        $tmpFilename = GLPI_TMP_DIR . '/' . $filename;
        file_put_contents($tmpFilename, base64_decode($base64Image));
        $success = $instance->update([
            'id'       => $instance->getID(),
            'answer'   => <<<HTML
<p>Test with a ' (update)</p>
<p><img id="3e29dffe-0237ea21-5e5e7034b1ffff.33333333" src="data:image/png;base64,{$base64Image}" width="12" height="12"></p>
HTML,
            '_filename' => [
                $filename,
            ],
            '_tag_filename' => [
                '3e29dffe-0237ea21-5e5e7034b1ffff.33333333',
            ],
            '_prefix_filename' => [
                '5e5e92ffd9bd91.44444444',
            ],
        ]);
        $this->assertTrue($success);
        $this->assertTrue($instance->getFromDB($instance->getId()));
        // Ensure there is an anchor to the uploaded document
        $expected = 'a href="/front/document.send.php?docid=';
        $this->assertStringContainsString($expected, $instance->fields['answer']);
    }

    public function testUploadDocuments()
    {

        $this->login(); // must be logged as Document_Item uses Session::getLoginUserID()

        // Test uploads for item creation
        $filename = '5e5e92ffd9bd91.11111111' . 'foo.txt';
        $instance = new KnowbaseItem();
        $input = [
            'name'    => 'a kb item',
            'answer' => 'testUploadDocuments',
            '_filename' => [
                $filename,
            ],
            '_tag_filename' => [
                '3e29dffe-0237ea21-5e5e7034b1ffff.00000000',
            ],
            '_prefix_filename' => [
                '5e5e92ffd9bd91.11111111',
            ],
        ];
        $fpath = FIXTURE_DIR . '/uploads/foo.txt';
        $this->assertTrue(
            copy($fpath, GLPI_TMP_DIR . '/' . $filename),
            'Cannot copy ' . $fpath
        );
        $instance->add($input);
        $this->assertFalse($instance->isNewItem());
        $this->assertStringContainsString('testUploadDocuments', $instance->fields['answer']);
        $count = (new \DBUtils())->countElementsInTable(\Document_Item::getTable(), [
            'itemtype' => 'KnowbaseItem',
            'items_id' => $instance->getID(),
        ]);
        $this->assertEquals(1, $count);

        // Test uploads for item update (adds a 2nd document)
        $filename = '5e5e92ffd9bd91.44444444bar.txt';
        $fpath = FIXTURE_DIR . '/uploads/bar.txt';
        $this->assertTrue(
            copy($fpath, GLPI_TMP_DIR . '/' . $filename),
            'Cannot copy ' . $fpath
        );
        $success = $instance->update([
            'id' => $instance->getID(),
            'answer' => 'update testUploadDocuments',
            '_filename' => [
                $filename,
            ],
            '_tag_filename' => [
                '3e29dffe-0237ea21-5e5e7034b1d1a1.33333333',
            ],
            '_prefix_filename' => [
                '5e5e92ffd9bd91.44444444',
            ],
        ]);
        $this->assertTrue($success);
        $this->assertStringContainsString('update testUploadDocuments', $instance->fields['answer']);
        $count = (new \DBUtils())->countElementsInTable(\Document_Item::getTable(), [
            'itemtype' => 'KnowbaseItem',
            'items_id' => $instance->getID(),
        ]);
        $this->assertEquals(2, $count);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetChildrenArticlesFiltersUnviewableIds()
    {
        global $DB;
        $orig_db = clone $DB;

        // Prepare mocks
        $m_db = $this->getMockBuilder(\DB::class)
            ->onlyMethods(['request'])
            ->disableOriginalConstructor()
            ->getMock();

        $m_kbi = $this->getMockBuilder(KnowbaseItem::class)
            ->onlyMethods(['getFromDB', 'can'])
            ->getMock();

        // Mocked db request result
        $it = new \ArrayIterator([
            ['id' => '1'],
            ['id' => '2'],
            ['id' => '3'],
        ]);
        $m_db->method('request')->willReturn($it);

        // Ignore get fromDB
        $m_kbi->method('getFromDB')->willReturn(true);

        // True for call 1 & 3, false for call 2 and every following calls
        $m_kbi->method('can')->willReturn(true, false, true, false, false, false);

        // Expected : [1, 3]
        // Replace global DB with mocked DB
        $DB = $m_db;
        $result = KnowbaseItem::getChildrenArticles(1, $m_kbi);
        $DB = $orig_db;
        $this->assertCount(2, $result);
        $this->assertContains('1', $result);
        $this->assertContains('3', $result);

        // Expected : [-1]
        // Replace global DB with mocked DB
        $DB = $m_db;
        $result = KnowbaseItem::getChildrenArticles(1, $m_kbi);
        $DB = $orig_db;
        $this->assertCount(1, $result);
        $this->assertContains(-1, $result);
    }

    public function testGetChildrenArticlesReturnsMinusOneWhenNothingIsVisible(): void
    {
        // The method is used to build an `IN` clause, thus it must never return
        // an empty array.
        $glpi_user = getItemByTypeName('User', 'glpi', true);
        $this->login();

        $parent = $this->createItem(KnowbaseItem::class, [
            'name'     => 'Parent ' . __FUNCTION__,
            'answer'   => '',
            'users_id' => $glpi_user,
        ]);
        $this->createItem(KnowbaseItem::class, [
            'name'     => 'Hidden ' . __FUNCTION__,
            'answer'   => '',
            'users_id' => $glpi_user,
            '_parents' => [$parent->getID()],
        ]);

        $this->login('tech', 'tech');
        $this->assertEquals([-1], KnowbaseItem::getChildrenArticles($parent->getID()));
    }

    public function testGetChildrenArticles(): void
    {
        $this->login();
        $parent = new KnowbaseItem();
        $parent_id = (int) $parent->add(['name' => 'Section', 'answer' => '']);
        $child = new KnowbaseItem();
        $child_id = (int) $child->add(['name' => 'Leaf', 'answer' => '', '_parents' => [$parent_id]]);

        $children = KnowbaseItem::getChildrenArticles($parent_id);
        $this->assertEquals([$child_id], array_map('intval', $children));
    }

    public static function fullTextSearchProvider(): iterable
    {
        // Spaces around search terms are trimmed
        yield [
            'search'   => ' keyword',
            'expected' => 'keyword*', // * added when there is no boolean operators
        ];
        yield [
            'search'   => 'keyword ',
            'expected' => 'keyword*', // * added when there is no boolean operators
        ];
        yield [
            'search'   => "\t +smtp",
            'expected' => "+smtp",
        ];
        yield [
            'search'   => "+smtp\r\n",
            'expected' => "+smtp",
        ];
        yield [
            'search'   => " \t +Бесплатное -программное ",
            'expected' => "+Бесплатное -программное",
        ];

        // Non word/letter/_ chars are removed
        yield [
            'search'   => '[^.,%$=°^¨%§#@?^!&\'|/\\\\~\\[\\]{}+="-]*',
            'expected' => '*',
        ];
        yield [
            'search'   => '😃 😅 😂 🫠 +unicode',
            'expected' => '+unicode',
        ];
        yield [
            'search'   => 'unicode😃unicode',
            'expected' => '"unicode unicode"', // symbols inside a term are words separators, resulting words are searched as a phrase
        ];
        yield [
            'search'   => '+underscore -_',
            'expected' => '+underscore -_',
        ];
        yield [
            'search'   => 'Бесплатное программное обеспечение',
            'expected' => 'Бесплатное* программное* обеспечение*', // * added when there is no boolean operators
        ];

        // Ponderation chars are preserved only when they are located before a search term,
        // they are handled as words separators when located inside a search term (resulting words are searched as a phrase)
        yield [
            'search'   => '+(>IMAP <auth) -test ~unit',
            'expected' => '+(>IMAP <auth) -test ~unit',
        ];
        yield [
            'search'   => '+программное +(>Бесплатное <обеспечение)',
            'expected' => '+программное +(>Бесплатное <обеспечение)',
        ];
        yield [
            'search'   => 'search wi+th ope-rators in~side t<ext>s',
            'expected' => 'search "wi th" "ope rators" "in side" "t ext s"',
        ];
        yield [
            'search'   => '++search --with +~-surnumerous >><<+operators',
            'expected' => '+search -with +surnumerous >operators',
        ];
        yield [
            'search'   => '+collector IMAP+OAuth',
            'expected' => '+collector "IMAP OAuth"',
        ];
        yield [
            'search'   => '+прогр~аммное Беспл>атное обесп<ечение',
            'expected' => '+"прогр аммное" "Беспл атное" "обесп ечение"',
        ];
        yield [
            'search'   => "+search\t-with\n~whitespaces\u{00A0}>before\r\n<operators",
            'expected' => '+search -with ~whitespaces >before <operators',
        ];

        // Symbols located at the end of a search term are not handled as words separators
        yield [
            'search'   => 'test.**',
            'expected' => 'test*',
        ];
        yield [
            'search'   => '"test-"',
            'expected' => '"test"',
        ];
        yield [
            'search'   => '+base-de* -"foo-bar"',
            'expected' => '+"base de" -"foo bar"',
        ];

        // Parenthesis are removed when inside texts, when odd or when empty
        yield [
            'search'   => 'search <(+knowbase -item)',
            'expected' => 'search <(+knowbase -item)',
        ];
        yield [
            'search'   => '+search empty () parenthesis',
            'expected' => '+search empty parenthesis',
        ];
        yield [
            'search'   => '(search with) odd (count of parenthesis',
            'expected' => 'search* with* odd* count* of* parenthesis*', // * added when there is no boolean operators
        ];
        yield [
            'search'   => '+search -(with many) +(parenthesis in) ~(search terms) >(surrounded by) <(search operators) ("and around parenthesis")',
            'expected' => '+search -(with many) +(parenthesis in) ~(search terms) >(surrounded by) <(search operators) ("and around parenthesis")',
        ];
        yield [
            'search'   => '+tìm kiếm -(với nhiều) +(dấu ngoặc đơn trong) ~(cụm từ tìm kiếm) >(được bao quanh bởi) <(toán tử tìm kiếm) ("và xung quanh dấu ngoặc đơn")',
            'expected' => '+tìm kiếm -(với nhiều) +(dấu ngoặc đơn trong) ~(cụm từ tìm kiếm) >(được bao quanh bởi) <(toán tử tìm kiếm) ("và xung quanh dấu ngoặc đơn")',
        ];
        yield [
            'search'   => 'search with paren(thesis inside wor)ds "(or quotes)"',
            'expected' => 'search with parenthesis inside words "or quotes"', // * added when there is no boolean operators
        ];

        // Asterisks are removed when not at end of a text
        yield [
            'search'   => '+search* wildcard*',
            'expected' => '+search* wildcard*',
        ];
        yield [
            'search'   => '+search "with misplaced*" wild*card',
            'expected' => '+search "with misplaced" wildcard',
        ];
        yield [
            'search'   => 'misplaced wild*card',
            'expected' => 'misplaced* wildcard*', // * added when there is no boolean operators
        ];

        // Double quotes are removed when inside texts, when odd or when empty
        yield [
            'search'   => '+search "knowbase item"',
            'expected' => '+search "knowbase item"',
        ];
        yield [
            'search'   => '+search empty "" quotes',
            'expected' => '+search empty quotes',
        ];
        yield [
            'search'   => '"search with" odd "count of quotes',
            'expected' => 'search* with* odd* count* of* quotes*', // * added when there is no boolean operators
        ];
        yield [
            'search'   => '+search -"with many" +"quotes in" ~"search terms" >"surrounded by" <"search operators" ("and parenthesis")',
            'expected' => '+search -"with many" +"quotes in" ~"search terms" >"surrounded by" <"search operators" ("and parenthesis")',
        ];
        yield [
            'search'   => '+търсене -"с много" +"кавички в" ~"терми за търсене" >"заобиколен от" <"оператори за търсене" ("и скоби")',
            'expected' => '+търсене -"с много" +"кавички в" ~"терми за търсене" >"заобиколен от" <"оператори за търсене" ("и скоби")',
        ];
        yield [
            'search'   => 'search with qu"otes inside wor"ds',
            'expected' => 'search* with* quotes* inside* words*', // * added when there is no boolean operators
        ];

        // Search with only operators is considered as searching anything
        yield [
            'search'   => '+() ~() -() >() <()',
            'expected' => '*',
        ];

        // Extra spaces are merged
        yield [
            'search'   => '+search  -with  >many   <spaces',
            'expected' => '+search -with >many <spaces',
        ];
        yield [
            'search'   => 'որոնում   շատ   բացատներով',
            'expected' => 'որոնում* շատ* բացատներով*',  // * added when there is no boolean operators
        ];
    }

    #[DataProvider('fullTextSearchProvider')]
    public function testComputeBooleanFullTextSearch(string $search, string $expected): void
    {
        $search = $this->callPrivateMethod(new KnowbaseItem(), 'computeBooleanFullTextSearch', $search);
        $this->assertEquals($expected, $search);
    }

    public static function getListRequestProvider(): array
    {
        return [
            [
                'params' => [
                    'faq' => false,
                    'contains' => "+macintosh",
                    //Find rows that contain the word 'macintosh'
                ],
                'type' => 'search',
                'count' => 1,
                'sort' => ['_knowbaseitem02'],
            ],
            [
                'params' => [
                    'faq' => false,
                    'contains' => "+apple",
                    //Find rows that contain the word 'apple'
                ],
                'type' => 'search',
                'count' => 2,
                'sort' => ['_knowbaseitem01', '_knowbaseitem02'],
            ],
            [
                'params' => [
                    'faq' => false,
                    'contains' => "apple macintosh",
                    //Find rows that contain at least one of the two words.
                ],
                'type' => 'search',
                'count' => 2,
                'sort' => ['_knowbaseitem02', '_knowbaseitem01'],
            ],
            [
                'params' => [
                    'faq' => false,
                    'contains' => "base entry _knowbaseitem02",
                    //Find rows that contain at least one of the three words.
                ],
                'type' => 'search',
                'count' => 2,
                'sort' => ['_knowbaseitem02', '_knowbaseitem01'],
            ],
            [
                'params' => [
                    'faq' => false,
                    'contains' => "apple",
                    //Find rows that contain at least 'apple'
                ],
                'type' => 'search',
                'count' => 2,
                'sort' => ['_knowbaseitem01', '_knowbaseitem02'],
            ],
            [
                'params' => [
                    'faq' => false,
                    'contains' => "macintosh",
                    //Find rows that contain at least 'macintosh'
                ],
                'type' => 'search',
                'count' => 1,
                'sort' => ['_knowbaseitem02'],
            ],
            [
                'params' => [
                    'faq' => false,
                    'contains' => "Knowledge",
                    //Find rows that contain at least 'macintosh'
                ],
                'type' => 'search',
                'count' => 2,
                'sort' => ['_knowbaseitem01', '_knowbaseitem02'],
            ],
            [
                'params' => [
                    'faq' => false,
                    'contains' => "+juice +macintosh",
                    //Find rows that contain both words.
                ],
                'type' => 'search',
                'count' => 0,
                'sort' => null,
            ],
            [
                'params' => [
                    'faq' => false,
                    'contains' => "+apple -macintosh",
                    //Find rows that contain the word “apple” but not “macintosh”.
                ],
                'type' => 'search',
                'count' => 1,
                'sort' => ['_knowbaseitem01'],
            ],
            [
                'params' => [
                    'faq' => false,
                    'contains' => "+apple ~macintosh",
                    //Find rows that contain the word “apple”, but if the row also contains the word “macintosh”, rate it lower than if row does not.
                ],
                'type' => 'search',
                'count' => 2,
                'sort' => ['_knowbaseitem01', '_knowbaseitem02'],
            ],
            [
                'params' => [
                    'faq' => false,
                    'contains' => "+apple macintosh",
                    //Find rows that contain the word “apple”, but rank rows higher if they also contain “macintosh”.
                ],
                'type' => 'search',
                'count' => 2,
                'sort' => ['_knowbaseitem02', '_knowbaseitem01'],
            ],
            [
                'params' => [
                    'faq' => false,
                    'contains' => "+apple +(>macintosh <juice)",
                    //Find rows that contain the words “apple” and "juice", or “apple” and "macintosh" (in any order), but rank “apple macintosh" higher than “apple juice".
                ],
                'type' => 'search',
                'count' => 2,
                'sort' => ['_knowbaseitem02', '_knowbaseitem01'],
            ],
            [
                'params' => [
                    'faq' => false,
                    'contains' => "Know*",
                    //Find rows that contain "Know" such as "Knowledge"
                ],
                'type' => 'search',
                'count' => 2,
                'sort' => ['_knowbaseitem01', '_knowbaseitem02'],
            ],
            [
                'params' => [
                    'faq' => false,
                    'contains' => "turn*",
                    //Find rows that contain "turn" such as "turnover"
                ],
                'type' => 'search',
                'count' => 1,
                'sort' => ['_knowbaseitem01'],
            ],
            [
                'params' => [
                    'faq' => false,
                    'contains' => '"macintosh strudel"',
                    //Find rows that contain the exact phrase “macintosh strudel”
                ],
                'type' => 'search',
                'count' => 1,
                'sort' => ['_knowbaseitem02'],
            ],
            [
                'params' => [
                    'faq' => false,
                    'contains' => '"base entry _knowbaseitem02"',
                    //Find rows that contain the exact phrase “base entry _knowbaseitem02”
                ],
                'type' => 'search',
                'count' => 1,
                'sort' => ['_knowbaseitem02'],
            ],
            [
                'params' => [
                    'faq' => false,
                    'contains' => ' ',
                    // Make sure no errors are triggered when sending this specific request
                ],
                'type' => 'search',
                'count' => 2,
                'sort' => ['_knowbaseitem01', '_knowbaseitem02'],
            ],
            [
                'params' => [
                    'faq' => false,
                    'contains' => '      ',
                    // Make sure no errors are triggered when sending this specific request
                ],
                'type' => 'search',
                'count' => 2,
                'sort' => ['_knowbaseitem01', '_knowbaseitem02'],
            ],
            [
                'params' => [
                    'faq' => false,
                    'contains' => '*',
                    // Make sure no errors are triggered when sending this specific request
                ],
                'type' => 'search',
                'count' => 2,
                'sort' => ['_knowbaseitem01', '_knowbaseitem02'],
            ],
            [
                'params' => [
                    'faq' => false,
                    'contains' => '%',
                    // Make sure no errors are triggered when sending this specific request
                ],
                'type' => 'search',
                'count' => 2,
                'sort' => ['_knowbaseitem01', '_knowbaseitem02'],
            ],
            [
                'params' => [
                    'knowbaseitemcategories_id' => 0,
                    'faq' => false,
                    'contains' => 'apple-macintosh',
                    // Hyphen inside a term is handled as a words separator, resulting words are searched as a phrase
                ],
                'type' => 'search',
                'count' => 1,
                'sort' => ['_knowbaseitem02'],
            ],
            [
                'params' => [
                    'knowbaseitemcategories_id' => 0,
                    'faq' => false,
                    'contains' => 'macintosh.strudel',
                    // Symbols inside a term are handled as words separators, resulting words are searched as a phrase
                ],
                'type' => 'search',
                'count' => 1,
                'sort' => ['_knowbaseitem02'],
            ],
        ];
    }

    #[DataProvider('getListRequestProvider')]
    public function testGetListRequest(array $params, string $type, int $count, ?array $sort): void
    {
        global $DB;
        $this->login(); //to prevent KnowBaseItem entity restrict criteria for anonymous user

        // Build criteria array
        $criteria = KnowbaseItem::getListRequest($params, $type);
        $this->assertIsArray($criteria);

        // Check that the request is valid
        $iterator = $DB->request($criteria);

        // Exclude the root article, which is created by the installation process
        // and thus matches any parentless search.
        $rows = array_filter(
            iterator_to_array($iterator),
            static fn(array $row): bool => (int) $row['id'] !== KnowbaseItem::getRootId(),
        );

        //count KnowBaseItem found
        $this->assertCount($count, $rows);

        // check order if needed
        if ($sort != null) {
            $names = array_column($rows, 'name');
            $this->assertEquals($sort, $names);
        }
    }

    public function testGetListRequestHidesArticlesOutsideTheirValidityWindowOnWildcardSearch(): void
    {
        global $DB;

        // A search made only of operators result in `*`, which matches the whole
        // knowledge base. Make sure the publication window is still applied.
        $glpi_user = getItemByTypeName("User", "glpi", true);
        $this->login();
        $entity = $this->getTestRootEntity(only_id: true);

        $articles = [];
        // Relative dates: `begin_date` is a timestamp column, capped at 2038 on MySQL.
        foreach (
            [
                'valid'   => ['begin_date' => null, 'end_date' => null],
                'expired' => ['begin_date' => null, 'end_date' => date('Y-m-d H:i:s', strtotime('-1 year'))],
                'future'  => ['begin_date' => date('Y-m-d H:i:s', strtotime('+1 year')), 'end_date' => null],
            ] as $key => $dates
        ) {
            $articles[$key] = $this->createItem(KnowbaseItem::class, [
                'name'        => __FUNCTION__ . '_' . $key,
                'answer'      => __FUNCTION__ . '_' . $key,
                'is_faq'      => 1,
                'users_id'    => $glpi_user,
                'entities_id' => $entity,
                'begin_date'  => $dates['begin_date'],
                'end_date'    => $dates['end_date'],
            ]);
            $this->createItem(Entity_KnowbaseItem::class, [
                'knowbaseitems_id' => $articles[$key]->getID(),
                'entities_id'      => $entity,
                'is_recursive'     => 1,
            ]);
        }

        $this->login('post-only', 'postonly');

        $criteria = KnowbaseItem::getListRequest(['contains' => '*'], 'search');
        $names = array_column(iterator_to_array($DB->request($criteria)), 'name');

        $this->assertContains($articles['valid']->fields['name'], $names);
        $this->assertNotContains($articles['expired']->fields['name'], $names);
        $this->assertNotContains($articles['future']->fields['name'], $names);
    }

    public function testGetAnswerAnchors(): void
    {
        // Create test KB with multiple headers
        $kb_name = 'Test testGetAnswerAnchors' . mt_rand();
        $input = [
            'name' => $kb_name,
            'answer' => '<h1>title 1a</h1><h2>title2</h2><h1>title 1b</h1><h1>title 1c</h1>',
        ];
        $this->createItems('KnowbaseItem', [$input]);

        // Load KB
        /** @var KnowbaseItem */
        $kbi = getItemByTypeName("KnowbaseItem", $kb_name);
        $answer = $kbi->getAnswer();

        // Test anchors, there should be one per header
        $this->assertStringContainsString('<h1 id="title-1a">', $answer);
        $this->assertStringContainsString('<a href="#title-1a">', $answer);
        $this->assertStringContainsString('<h2 id="title2">', $answer);
        $this->assertStringContainsString('<a href="#title2">', $answer);
        $this->assertStringContainsString('<h1 id="title-1b">', $answer);
        $this->assertStringContainsString('<a href="#title-1b">', $answer);
        $this->assertStringContainsString('<h1 id="title-1c">', $answer);
        $this->assertStringContainsString('<a href="#title-1c">', $answer);
    }

    public function testCreateWithParents()
    {
        global $DB;

        $this->login();

        // Create 2 new parent articles
        $parent1 = $this->createItem(KnowbaseItem::class, [
            'name' => __FUNCTION__ . '_1',
            'answer' => __FUNCTION__ . '_1',
        ]);
        $parent2 = $this->createItem(KnowbaseItem::class, [
            'name' => __FUNCTION__ . '_2',
            'answer' => __FUNCTION__ . '_2',
        ]);

        $kbitem = new KnowbaseItem();
        // Create a new KB item with the first parent
        $kbitems_id1 = $kbitem->add([
            'name' => __FUNCTION__ . '_1',
            'answer' => __FUNCTION__ . '_1',
            '_parents' => [$parent1->getID()],
        ]);
        $this->assertGreaterThan(0, $kbitems_id1);

        // Expect the KB item to have the first parent
        $iterator = $DB->request([
            'FROM' => KnowbaseItem_KnowbaseItem::getTable(),
            'WHERE' => [
                'knowbaseitems_id' => $kbitems_id1,
            ],
        ]);
        $this->assertEquals(1, $iterator->count());
        $this->assertEquals($parent1->getID(), $iterator->current()['knowbaseitems_id_parent']);

        // Create a new KB item with both parents
        $kbitems_id2 = $kbitem->add([
            'name' => __FUNCTION__ . '_2',
            'answer' => __FUNCTION__ . '_2',
            '_parents' => [$parent1->getID(), $parent2->getID()],
        ]);
        $this->assertGreaterThan(0, $kbitems_id2);

        // Expect the KB item to have both parents
        $iterator = $DB->request([
            'FROM' => KnowbaseItem_KnowbaseItem::getTable(),
            'WHERE' => [
                'knowbaseitems_id' => $kbitems_id2,
            ],
        ]);
        $this->assertEquals(2, $iterator->count());
        $parent_ids = [];
        foreach ($iterator as $row) {
            $parent_ids[] = $row['knowbaseitems_id_parent'];
        }
        $this->assertEqualsCanonicalizing([$parent1->getID(), $parent2->getID()], $parent_ids);
    }

    public function testSearchByParent(): void
    {
        $this->login();
        $entity = $this->getTestRootEntity(only_id: true);

        $parent = $this->createItem(KnowbaseItem::class, [
            'name'        => __FUNCTION__ . '_parent',
            'answer'      => __FUNCTION__ . '_parent',
            'entities_id' => $entity,
        ]);

        $child = $this->createItem(KnowbaseItem::class, [
            'name'        => __FUNCTION__ . '_child',
            'answer'      => __FUNCTION__ . '_child',
            'entities_id' => $entity,
            '_parents'    => [$parent->getID()],
        ]);

        // Not a child of $parent, must never appear in the results below.
        $unrelated = $this->createItem(KnowbaseItem::class, [
            'name'        => __FUNCTION__ . '_unrelated',
            'answer'      => __FUNCTION__ . '_unrelated',
            'entities_id' => $entity,
        ]);

        $data = \Search::getDatas(KnowbaseItem::class, [
            'criteria' => [
                [
                    'field'      => 79,
                    'searchtype' => 'equals',
                    'value'      => $parent->getID(),
                ],
            ],
            // These test articles have no visibility grants (closed by
            // default). Ask the search to include unpublished articles too,
            // same as testGetVisibilityCriteria() does, so this test is only
            // exercising the option-79 filter itself.
            'unpublished' => 1,
        ]);

        $names = [];
        foreach ($data['data']['rows'] as $row) {
            // Some names may be force-grouped so the actual name is in the first part before the SHORTSEP
            $n = $row['raw']['ITEM_' . KnowbaseItem::class . '_1'];
            $names[] = explode('$#$', $n)[0];
        }

        $this->assertContains($child->fields['name'], $names);
        $this->assertNotContains($unrelated->fields['name'], $names);
        $this->assertNotContains($parent->fields['name'], $names);
    }

    public function testShowFullAddModeIgnoresUnknownParent(): void
    {
        $this->login();

        $item = new KnowbaseItem();
        $item->getEmpty();
        $html = (string) $item->showFull([
            'mode'                    => 'add',
            'display'                 => false,
            'knowbaseitems_id_parent' => 999999,
        ]);
        $this->assertStringNotContainsString('data-glpi-kb-prefilled-parent-id', $html);
    }

    public function testShowFullAddModeIgnoresNonNumericParent(): void
    {
        $this->login();

        $item = new KnowbaseItem();
        $item->getEmpty();
        $html = (string) $item->showFull([
            'mode'                    => 'add',
            'display'                 => false,
            'knowbaseitems_id_parent' => 'abc',
        ]);
        $this->assertStringNotContainsString('data-glpi-kb-prefilled-parent-id', $html);
    }

    public function testShowFullAddModeIgnoresParentWhenNotViewable(): void
    {
        // Parent article authored by another user, with no visibility grants:
        // not viewable by a non-admin session.
        $glpi_user = getItemByTypeName("User", "glpi", true);
        $this->login();
        $parent = $this->createItem(KnowbaseItem::class, [
            'name'     => __FUNCTION__,
            'answer'   => __FUNCTION__,
            'is_faq'   => 0,
            'users_id' => $glpi_user,
        ]);
        $parent_id = $parent->getID();

        // Log in as a user without KB admin rights and unrelated to the article
        $this->login('post-only', 'postonly');

        $item = new KnowbaseItem();
        $item->getEmpty();
        $html = (string) $item->showFull([
            'mode'                    => 'add',
            'display'                 => false,
            'knowbaseitems_id_parent' => $parent_id,
        ]);
        $this->assertStringNotContainsString('data-glpi-kb-prefilled-parent-id', $html);
    }

    public function testSubArticlesTabShowChildren(): void
    {
        $glpi_user = getItemByTypeName("User", "glpi", true);
        $this->login();
        $entity = $this->getTestRootEntity(only_id: true);

        $parent = $this->createItem(KnowbaseItem::class, [
            'name'        => __FUNCTION__ . '_parent',
            'answer'      => __FUNCTION__ . '_parent',
            'is_faq'      => 1,
            'users_id'    => $glpi_user,
            'entities_id' => $entity,
        ]);
        $child = $this->createItem(KnowbaseItem::class, [
            'name'        => __FUNCTION__ . '_child',
            'answer'      => __FUNCTION__ . '_child',
            'is_faq'      => 1,
            'users_id'    => $glpi_user,
            'entities_id' => $entity,
            '_parents'    => [$parent->getID()],
        ]);
        $this->createItem(Entity_KnowbaseItem::class, [
            'knowbaseitems_id' => $parent->getID(),
            'entities_id'      => $entity,
            'is_recursive'     => 1,
        ]);

        // A session without KB admin rights, unrelated to both articles.
        $this->login('post-only', 'postonly');

        $direct = new KnowbaseItem();
        $this->assertTrue($direct->can($parent->getID(), READ));
        $inherited = new KnowbaseItem();
        $this->assertTrue($inherited->can($child->getID(), READ));

        $item = new KnowbaseItem();
        $item->getFromDB($parent->getID());
        $html = (string) $item->showFull(['display' => false]);

        $this->assertStringContainsString($child->fields['name'], $html);
        $this->assertStringContainsString('id="kb-children-tab"', $html);
    }

    public function testSubArticlesTabHidesChildrenOutsideTheirValidityWindow(): void
    {
        // can() ignores begin_date/end_date, so the tab must apply the window itself,
        // otherwise it publishes scheduled or expired articles the rest of the KB hides.
        $glpi_user = getItemByTypeName("User", "glpi", true);
        $this->login();
        $entity = $this->getTestRootEntity(only_id: true);

        $parent = $this->createItem(KnowbaseItem::class, [
            'name'        => __FUNCTION__ . '_parent',
            'answer'      => __FUNCTION__ . '_parent',
            'is_faq'      => 1,
            'users_id'    => $glpi_user,
            'entities_id' => $entity,
        ]);
        $children = [];
        // Relative dates: `begin_date` is a timestamp column, capped at 2038 on MySQL.
        foreach (
            [
                'valid'   => ['begin_date' => null, 'end_date' => null],
                'expired' => ['begin_date' => null, 'end_date' => date('Y-m-d H:i:s', strtotime('-1 year'))],
                'future'  => ['begin_date' => date('Y-m-d H:i:s', strtotime('+1 year')), 'end_date' => null],
            ] as $key => $dates
        ) {
            $children[$key] = $this->createItem(KnowbaseItem::class, [
                'name'        => __FUNCTION__ . '_' . $key,
                'answer'      => __FUNCTION__ . '_' . $key,
                'is_faq'      => 1,
                'users_id'    => $glpi_user,
                'entities_id' => $entity,
                '_parents'    => [$parent->getID()],
                'begin_date'  => $dates['begin_date'],
                'end_date'    => $dates['end_date'],
            ]);
            $this->createItem(Entity_KnowbaseItem::class, [
                'knowbaseitems_id' => $children[$key]->getID(),
                'entities_id'      => $entity,
                'is_recursive'     => 1,
            ]);
        }
        $this->createItem(Entity_KnowbaseItem::class, [
            'knowbaseitems_id' => $parent->getID(),
            'entities_id'      => $entity,
            'is_recursive'     => 1,
        ]);

        $this->login('post-only', 'postonly');

        $item = new KnowbaseItem();
        $item->getFromDB($parent->getID());
        $html = (string) $item->showFull(['display' => false]);

        $this->assertStringContainsString($children['valid']->fields['name'], $html);
        $this->assertStringNotContainsString($children['expired']->fields['name'], $html);
        $this->assertStringNotContainsString($children['future']->fields['name'], $html);
    }

    public function testSubArticlesTabListsChildrenTheUserCanOpen(): void
    {
        // Same shape as the test above, but the child carries its own grant.
        $glpi_user = getItemByTypeName("User", "glpi", true);
        $this->login();
        $entity = $this->getTestRootEntity(only_id: true);

        $parent = $this->createItem(KnowbaseItem::class, [
            'name'        => __FUNCTION__ . '_parent',
            'answer'      => __FUNCTION__ . '_parent',
            'is_faq'      => 1,
            'users_id'    => $glpi_user,
            'entities_id' => $entity,
        ]);
        $child = $this->createItem(KnowbaseItem::class, [
            'name'        => __FUNCTION__ . '_child',
            'answer'      => __FUNCTION__ . '_child',
            'is_faq'      => 1,
            'users_id'    => $glpi_user,
            'entities_id' => $entity,
            '_parents'    => [$parent->getID()],
        ]);
        foreach ([$parent->getID(), $child->getID()] as $article_id) {
            $this->createItem(Entity_KnowbaseItem::class, [
                'knowbaseitems_id' => $article_id,
                'entities_id'      => $entity,
                'is_recursive'     => 1,
            ]);
        }

        $this->login('post-only', 'postonly');

        $item = new KnowbaseItem();
        $item->getFromDB($parent->getID());
        $html = (string) $item->showFull(['display' => false]);

        $this->assertStringContainsString('id="kb-children-tab"', $html);
        $this->assertStringContainsString($child->fields['name'], $html);

        // This session cannot update the article and it has no document, so the
        // Documents and Related items tabs must not be rendered at all.
        $this->assertStringNotContainsString('id="kb-documents-tab-btn"', $html);
        $this->assertStringNotContainsString('id="kb-items-tab-btn"', $html);
    }

    /**
     * Home -> mid (not in the FAQ) -> grandchild (in the FAQ): the walk skips mid.
     */
    public function testSubArticlesTabFindsFaqGrandchildPastANonFaqParent(): void
    {
        $glpi_user = getItemByTypeName('User', 'glpi', true);
        $this->login();
        $entity = $this->getTestRootEntity(only_id: true);
        $root_id = KnowbaseItem::getRootId();

        $mid = $this->createItem(KnowbaseItem::class, [
            'name'     => __FUNCTION__ . '_mid',
            'answer'   => __FUNCTION__ . '_mid',
            'is_faq'   => 0,
            'users_id' => $glpi_user,
            // No `_parents`: attaches to the root article automatically.
        ]);
        $grandchild = $this->createItem(KnowbaseItem::class, [
            'name'        => __FUNCTION__ . '_grandchild',
            'answer'      => __FUNCTION__ . '_grandchild',
            'is_faq'      => 1,
            'users_id'    => $glpi_user,
            'entities_id' => $entity,
            '_parents'    => [$mid->getID()],
        ]);
        $this->createItem(Entity_KnowbaseItem::class, [
            'knowbaseitems_id' => $grandchild->getID(),
            'entities_id'      => $entity,
            'is_recursive'     => 1,
        ]);

        $this->login('post-only', 'postonly');
        $this->assertNotContains($mid->getID(), $this->getBrowseListRequestIds(), 'mid must NOT be visible for this test');
        $this->assertContains($grandchild->getID(), $this->getBrowseListRequestIds(), 'grandchild must be visible for this test');

        $root = new KnowbaseItem();
        $this->assertTrue($root->getFromDB($root_id));
        $children = $this->callPrivateMethod($root, 'getChildArticlesInfo');

        $ids = array_column($children, 'id');
        $this->assertContains($grandchild->getID(), $ids);
        $this->assertNotContains($mid->getID(), $ids);
    }

    /**
     * Same shape, grandchild unreadable too: skipping must not widen visibility.
     */
    public function testSubArticlesTabDoesNotWidenVisibilityPastAnUnreadableParent(): void
    {
        $glpi_user = getItemByTypeName('User', 'glpi', true);
        $this->login();
        $root_id = KnowbaseItem::getRootId();

        $mid = $this->createItem(KnowbaseItem::class, [
            'name'     => __FUNCTION__ . '_mid',
            'answer'   => __FUNCTION__ . '_mid',
            'is_faq'   => 0,
            'users_id' => $glpi_user,
        ]);
        $grandchild = $this->createItem(KnowbaseItem::class, [
            'name'     => __FUNCTION__ . '_grandchild',
            'answer'   => __FUNCTION__ . '_grandchild',
            'is_faq'   => 0,
            'users_id' => $glpi_user,
            '_parents' => [$mid->getID()],
        ]);

        $this->login('post-only', 'postonly');
        $this->assertNotContains($mid->getID(), $this->getBrowseListRequestIds());
        $this->assertNotContains($grandchild->getID(), $this->getBrowseListRequestIds());

        $root = new KnowbaseItem();
        $this->assertTrue($root->getFromDB($root_id));
        $children = $this->callPrivateMethod($root, 'getChildArticlesInfo');

        $ids = array_column($children, 'id');
        $this->assertNotContains($mid->getID(), $ids);
        $this->assertNotContains($grandchild->getID(), $ids);
    }

    /**
     * A central session opens every direct child, so the walk stops there.
     */
    public function testSubArticlesTabListsOnlyTheDirectChildForACentralSession(): void
    {
        $this->login();
        $root_id = KnowbaseItem::getRootId();

        $mid = $this->createItem(KnowbaseItem::class, [
            'name'   => __FUNCTION__ . '_mid',
            'answer' => __FUNCTION__ . '_mid',
        ]);
        $grandchild = $this->createItem(KnowbaseItem::class, [
            'name'     => __FUNCTION__ . '_grandchild',
            'answer'   => __FUNCTION__ . '_grandchild',
            '_parents' => [$mid->getID()],
        ]);

        $root = new KnowbaseItem();
        $this->assertTrue($root->getFromDB($root_id));
        $children = $this->callPrivateMethod($root, 'getChildArticlesInfo');

        $ids = array_column($children, 'id');
        $this->assertContains($mid->getID(), $ids);
        $this->assertNotContains($grandchild->getID(), $ids);
    }

    /**
     * The aside already loads every visible article: the tab must only check its candidates.
     */
    public function testSubArticlesTabDoesNotLoadEveryVisibleArticle(): void
    {
        $this->login();

        $parent = $this->createItem(KnowbaseItem::class, [
            'name'   => __FUNCTION__ . '_parent',
            'answer' => __FUNCTION__ . '_parent',
        ]);
        $child = $this->createItem(KnowbaseItem::class, [
            'name'     => __FUNCTION__ . '_child',
            'answer'   => __FUNCTION__ . '_child',
            '_parents' => [$parent->getID()],
        ]);

        // SQL queries are only recorded in debug mode.
        $use_mode = $_SESSION['glpi_use_mode'];
        $_SESSION['glpi_use_mode'] = Session::DEBUG_MODE;
        try {
            $before   = count(DebugProfile::getCurrent()->getDebugInfo()['sql']['queries']);
            $children = $this->callPrivateMethod($parent, 'getChildArticlesInfo');
            $queries  = array_slice(DebugProfile::getCurrent()->getDebugInfo()['sql']['queries'], $before);
        } finally {
            $_SESSION['glpi_use_mode'] = $use_mode;
        }

        $this->assertSame([$child->getID()], array_column($children, 'id'));

        // The browse list request is the only one grouped by article.
        $list_queries = array_filter(
            array_column($queries, 'raw_query'),
            static fn(string $query): bool => str_contains($query, 'GROUP BY `glpi_knowbaseitems`.`id`')
        );
        $this->assertNotEmpty($list_queries);
        foreach ($list_queries as $query) {
            $this->assertMatchesRegularExpression('/`glpi_knowbaseitems`\.`id` IN \(\?/', $query);
        }
    }

    public static function helpdeskHiddenKnowbaseRightsProvider(): iterable
    {
        yield 'READ' => [READ];
        yield 'READ + KNOWBASEADMIN' => [READ | KnowbaseItem::KNOWBASEADMIN];
    }

    /**
     * A central profile moved to helpdesk keeps KB rights that the helpdesk
     * form does not show. Helpdesk must still show the FAQ only.
     */
    #[DataProvider('helpdeskHiddenKnowbaseRightsProvider')]
    public function testHelpdeskProfileWithHiddenKnowbaseRightsSeesFaqOnly(int $rights): void
    {
        $glpi_user = getItemByTypeName('User', 'glpi', true);
        $this->login();
        $root_id = KnowbaseItem::getRootId();

        $profile = $this->createItem(Profile::class, [
            'name'      => __FUNCTION__ . '_profile',
            'interface' => 'central',
        ]);
        ProfileRight::updateProfileRights($profile->getID(), ['knowbase' => $rights]);
        $this->updateItem(Profile::class, $profile->getID(), ['interface' => 'helpdesk']);

        $user = $this->createItem(User::class, ['name' => __FUNCTION__ . '_user']);
        $this->createItem(Profile_User::class, [
            'users_id'     => $user->getID(),
            'profiles_id'  => $profile->getID(),
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $shared = $this->createItem(KnowbaseItem::class, [
            'name'     => __FUNCTION__ . '_shared',
            'answer'   => __FUNCTION__ . '_shared',
            'is_faq'   => 0,
            'users_id' => $glpi_user,
        ]);
        $this->createItem(KnowbaseItem_User::class, [
            'knowbaseitems_id' => $shared->getID(),
            'users_id'         => $user->getID(),
        ]);
        $owned = $this->createItem(KnowbaseItem::class, [
            'name'     => __FUNCTION__ . '_owned',
            'answer'   => __FUNCTION__ . '_owned',
            'is_faq'   => 0,
            'users_id' => $user->getID(),
        ]);
        $faq = $this->createItem(KnowbaseItem::class, [
            'name'     => __FUNCTION__ . '_faq',
            'answer'   => __FUNCTION__ . '_faq',
            'is_faq'   => 1,
            'users_id' => $glpi_user,
        ]);
        $this->createItem(KnowbaseItem_User::class, [
            'knowbaseitems_id' => $faq->getID(),
            'users_id'         => $user->getID(),
        ]);

        $this->login(__FUNCTION__ . '_user');
        Session::changeProfile($profile->getID());
        $this->assertSame('helpdesk', Session::getCurrentInterface());
        $this->assertTrue(Session::haveRight(KnowbaseItem::$rightname, $rights), 'the hidden rights survive the switch');

        $list_ids = $this->getBrowseListRequestIds();
        $root = new KnowbaseItem();
        $this->assertTrue($root->getFromDB($root_id));
        $child_ids = array_column($this->callPrivateMethod($root, 'getChildArticlesInfo'), 'id');

        foreach ([$shared, $owned] as $article) {
            $this->assertFalse((new KnowbaseItem())->can($article->getID(), READ));
            $this->assertNotContains($article->getID(), $list_ids);
            $this->assertNotContains($article->getID(), $child_ids);
        }

        $this->assertTrue((new KnowbaseItem())->can($faq->getID(), READ));
        $this->assertContains($faq->getID(), $list_ids);
    }

    /**
     * The other side: widening for a READ holder must not reach a READFAQ reader.
     */
    public function testFaqOnlyReaderStillCannotSeeANonFaqArticle(): void
    {
        $glpi_user = getItemByTypeName('User', 'glpi', true);
        $this->login();

        $article = $this->createItem(KnowbaseItem::class, [
            'name'     => __FUNCTION__ . '_article',
            'answer'   => __FUNCTION__ . '_article',
            'is_faq'   => 0,
            'users_id' => $glpi_user,
        ]);

        $this->login('post-only', 'postonly');
        $this->assertFalse(Session::haveRight(KnowbaseItem::$rightname, READ));
        $this->createItem(KnowbaseItem_User::class, [
            'knowbaseitems_id' => $article->getID(),
            'users_id'         => Session::getLoginUserID(),
        ]);

        $item = new KnowbaseItem();
        $this->assertFalse($item->can($article->getID(), READ));
        $this->assertNotContains($article->getID(), $this->getBrowseListRequestIds());
    }

    /**
     * Children sort through the session collation, not byte-wise.
     */
    public function testSubArticlesTabSortsAccentedNamesUnderTheirLetter(): void
    {
        $this->login();

        $parent = $this->createItem(KnowbaseItem::class, [
            'name'   => __FUNCTION__ . '_parent',
            'answer' => __FUNCTION__ . '_parent',
        ]);
        foreach (['Zebre', 'Éditeur', 'Alpha'] as $name) {
            $this->createItem(KnowbaseItem::class, [
                'name'     => $name,
                'answer'   => $name,
                '_parents' => [$parent->getID()],
            ]);
        }

        $item = new KnowbaseItem();
        $this->assertTrue($item->getFromDB($parent->getID()));
        $names = array_column($this->callPrivateMethod($item, 'getChildArticlesInfo'), 'name');

        $this->assertSame(['Alpha', 'Éditeur', 'Zebre'], $names);
    }

    /**
     * The knowledge base is a DAG: an article appears under each of its parents.
     */
    public function testSubArticlesTabListsAnArticleUnderEachOfItsParents(): void
    {
        $this->login();

        $parent1 = $this->createItem(KnowbaseItem::class, [
            'name'   => __FUNCTION__ . '_parent1',
            'answer' => __FUNCTION__ . '_parent1',
        ]);
        $parent2 = $this->createItem(KnowbaseItem::class, [
            'name'   => __FUNCTION__ . '_parent2',
            'answer' => __FUNCTION__ . '_parent2',
        ]);
        $child = $this->createItem(KnowbaseItem::class, [
            'name'     => __FUNCTION__ . '_child',
            'answer'   => __FUNCTION__ . '_child',
            '_parents' => [$parent1->getID(), $parent2->getID()],
        ]);

        foreach ([$parent1, $parent2] as $parent) {
            $item = new KnowbaseItem();
            $this->assertTrue($item->getFromDB($parent->getID()));
            $children = $this->callPrivateMethod($item, 'getChildArticlesInfo');
            $this->assertContains($child->getID(), array_column($children, 'id'));
        }
    }

    /**
     * Root -> mid1 -> mid2 (both unreadable) -> leaf: the walk reaches the leaf.
     */
    public function testSubArticlesTabFindsReadableArticleTwoUnreadableLevelsDown(): void
    {
        $glpi_user = getItemByTypeName('User', 'glpi', true);
        $this->login();
        $entity = $this->getTestRootEntity(only_id: true);
        $root_id = KnowbaseItem::getRootId();

        $mid1 = $this->createItem(KnowbaseItem::class, [
            'name'     => __FUNCTION__ . '_mid1',
            'answer'   => __FUNCTION__ . '_mid1',
            'is_faq'   => 0,
            'users_id' => $glpi_user,
            // No `_parents`: attaches to the root article automatically.
        ]);
        $mid2 = $this->createItem(KnowbaseItem::class, [
            'name'     => __FUNCTION__ . '_mid2',
            'answer'   => __FUNCTION__ . '_mid2',
            'is_faq'   => 0,
            'users_id' => $glpi_user,
            '_parents' => [$mid1->getID()],
        ]);
        $leaf = $this->createItem(KnowbaseItem::class, [
            'name'        => __FUNCTION__ . '_leaf',
            'answer'      => __FUNCTION__ . '_leaf',
            'is_faq'      => 1,
            'users_id'    => $glpi_user,
            'entities_id' => $entity,
            '_parents'    => [$mid2->getID()],
        ]);
        $this->createItem(Entity_KnowbaseItem::class, [
            'knowbaseitems_id' => $leaf->getID(),
            'entities_id'      => $entity,
            'is_recursive'     => 1,
        ]);

        $this->login('post-only', 'postonly');
        $this->assertNotContains($mid1->getID(), $this->getBrowseListRequestIds(), 'mid1 must NOT be visible for this test');
        $this->assertNotContains($mid2->getID(), $this->getBrowseListRequestIds(), 'mid2 must NOT be visible for this test');
        $this->assertContains($leaf->getID(), $this->getBrowseListRequestIds(), 'leaf must be visible for this test');

        $root = new KnowbaseItem();
        $this->assertTrue($root->getFromDB($root_id));
        $children = $this->callPrivateMethod($root, 'getChildArticlesInfo');

        $ids = array_column($children, 'id');
        $this->assertContains($leaf->getID(), $ids);
        $this->assertNotContains($mid1->getID(), $ids);
        $this->assertNotContains($mid2->getID(), $ids);
    }

    /**
     * The knowledge base is a DAG: an article under two unreadable parents
     * surfaces once, not once per branch.
     */
    public function testSubArticlesTabListsADiamondArticleOnlyOnce(): void
    {
        $glpi_user = getItemByTypeName('User', 'glpi', true);
        $this->login();
        $entity = $this->getTestRootEntity(only_id: true);
        $root_id = KnowbaseItem::getRootId();

        $branch1 = $this->createItem(KnowbaseItem::class, [
            'name'     => __FUNCTION__ . '_branch1',
            'answer'   => __FUNCTION__ . '_branch1',
            'is_faq'   => 0,
            'users_id' => $glpi_user,
        ]);
        $branch2 = $this->createItem(KnowbaseItem::class, [
            'name'     => __FUNCTION__ . '_branch2',
            'answer'   => __FUNCTION__ . '_branch2',
            'is_faq'   => 0,
            'users_id' => $glpi_user,
        ]);
        $leaf = $this->createItem(KnowbaseItem::class, [
            'name'        => __FUNCTION__ . '_leaf',
            'answer'      => __FUNCTION__ . '_leaf',
            'is_faq'      => 1,
            'users_id'    => $glpi_user,
            'entities_id' => $entity,
            '_parents'    => [$branch1->getID(), $branch2->getID()],
        ]);
        $this->createItem(Entity_KnowbaseItem::class, [
            'knowbaseitems_id' => $leaf->getID(),
            'entities_id'      => $entity,
            'is_recursive'     => 1,
        ]);

        $this->login('post-only', 'postonly');
        $this->assertNotContains($branch1->getID(), $this->getBrowseListRequestIds());
        $this->assertNotContains($branch2->getID(), $this->getBrowseListRequestIds());
        $this->assertContains($leaf->getID(), $this->getBrowseListRequestIds());

        $root = new KnowbaseItem();
        $this->assertTrue($root->getFromDB($root_id));
        $children = $this->callPrivateMethod($root, 'getChildArticlesInfo');

        $ids = array_column($children, 'id');
        $this->assertSame(
            1,
            count(array_filter($ids, static fn(int $id): bool => $id === $leaf->getID())),
            'the diamond article must appear exactly once',
        );
    }

    /**
     * `can()` ignores the validity window, see
     * `testSubArticlesTabHidesChildrenOutsideTheirValidityWindow()`.
     */
    public function testSubArticlesTabHidesOutOfWindowIntermediateButFindsArticleBelowIt(): void
    {
        $glpi_user = getItemByTypeName('User', 'glpi', true);
        $this->login();
        $entity = $this->getTestRootEntity(only_id: true);
        $root_id = KnowbaseItem::getRootId();

        $mid = $this->createItem(KnowbaseItem::class, [
            'name'        => __FUNCTION__ . '_mid',
            'answer'      => __FUNCTION__ . '_mid',
            'is_faq'      => 1,
            'users_id'    => $glpi_user,
            'entities_id' => $entity,
            'end_date'    => date('Y-m-d H:i:s', strtotime('-1 year')),
        ]);
        $this->createItem(Entity_KnowbaseItem::class, [
            'knowbaseitems_id' => $mid->getID(),
            'entities_id'      => $entity,
            'is_recursive'     => 1,
        ]);
        $leaf = $this->createItem(KnowbaseItem::class, [
            'name'        => __FUNCTION__ . '_leaf',
            'answer'      => __FUNCTION__ . '_leaf',
            'is_faq'      => 1,
            'users_id'    => $glpi_user,
            'entities_id' => $entity,
            '_parents'    => [$mid->getID()],
        ]);
        $this->createItem(Entity_KnowbaseItem::class, [
            'knowbaseitems_id' => $leaf->getID(),
            'entities_id'      => $entity,
            'is_recursive'     => 1,
        ]);

        $this->login('post-only', 'postonly');
        $this->assertNotContains($mid->getID(), $this->getBrowseListRequestIds(), 'mid must be excluded by the validity window');
        $this->assertContains($leaf->getID(), $this->getBrowseListRequestIds());

        $root = new KnowbaseItem();
        $this->assertTrue($root->getFromDB($root_id));
        $children = $this->callPrivateMethod($root, 'getChildArticlesInfo');

        $ids = array_column($children, 'id');
        $this->assertNotContains($mid->getID(), $ids);
        $this->assertContains($leaf->getID(), $ids);
    }

    public function testShowFullAddModePrefillsParentFromOptions(): void
    {
        $this->login();

        $parent = $this->createItem(KnowbaseItem::class, [
            'name'   => __FUNCTION__,
            'answer' => __FUNCTION__,
        ]);
        $parent_id = $parent->getID();

        $item = new KnowbaseItem();
        $item->getEmpty();
        $html = (string) $item->showFull([
            'mode'                    => 'add',
            'display'                 => false,
            'knowbaseitems_id_parent' => $parent_id,
        ]);

        $this->assertStringContainsString(
            'data-glpi-kb-prefilled-parent-id="' . $parent_id . '"',
            $html
        );
    }

    public function testShowFullExposesCommentAnchors(): void
    {
        $this->login();
        $kb = $this->createItem(KnowbaseItem::class, [
            'name'   => 'Anchors in showFull ' . $this->getUniqueString(),
            'answer' => '<p>Some content to anchor on</p>',
        ]);

        $comment = new KnowbaseItem_Comment();
        $comment->add([
            'knowbaseitems_id'  => $kb->getID(),
            'comment'           => 'Anchored comment',
            'anchor_prefix'     => 'Some ',
            'anchor_exact'      => 'content',
            'anchor_suffix'     => ' to anchor',
            'anchor_occurrence' => 0,
        ]);

        $html = $kb->showFull(['display' => false]);
        $crawler = new Crawler($html);

        $raw = $crawler->filter('[data-glpi-comment-anchors]')->attr('data-glpi-comment-anchors');
        $anchors = json_decode($raw, true);

        $this->assertCount(1, $anchors);
        $this->assertSame('content', $anchors[0]['exact']);
    }

    protected function testGetVisibilityCriteriaProvider(): iterable
    {
        yield from $this->testGetVisibilityCriteriaProvider_FAQ_public();
        yield from $this->testGetVisibilityCriteriaProvider_KB();
        yield from $this->testGetVisibilityCriteriaProvider_FAQ_logged();
    }

    protected function testGetVisibilityCriteriaProvider_FAQ_public(): iterable
    {
        global $DB, $CFG_GLPI;

        // Removing existing data
        $DB->delete(KnowbaseItem::getTable(), [new QueryExpression('true')]);
        $this->assertEquals(0, countElementsInTable(KnowbaseItem::getTable()));

        // Create set of test subjects
        $glpi_user = getItemByTypeName("User", "glpi", true);
        $this->createItems("KnowbaseItem", [
            [
                'name'     => 'FAQ 1',
                'answer'   => 'FAQ 1',
                'is_faq'   => true,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
            ],
            [
                'name'     => 'FAQ 2',
                'answer'   => 'FAQ 2',
                'is_faq'   => true,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
            ],
            [
                'name'     => 'FAQ 3',
                'answer'   => 'FAQ 3',
                'is_faq'   => false, // Not really a FAQ article
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
            ],
        ]);

        // Set entity for FAQ 2
        $faq_2 = getItemByTypeName("KnowbaseItem", "FAQ 2", true);
        $this->createItem("Entity_KnowbaseItem", [
            'knowbaseitems_id' => $faq_2,
            'entities_id'      => 0,
            'is_recursive'     => 1,
        ]);

        // First FAQ test case: public FAQ disabled
        $CFG_GLPI['use_public_faq'] = false;
        yield ['articles' => []];

        // Second FAQ test case: public FAQ enabled + multi entities
        $CFG_GLPI['use_public_faq'] = true;
        yield ['articles' => ['FAQ 2']];

        // Third FAQ test case: public FAQ enabled + single entity
        // The anonymous mode is read from the DB, so remove the child entities for this case.
        $entities = iterator_to_array($DB->request([
            'FROM'  => Entity::getTable(),
            'WHERE' => ['id' => ['>', 0]],
        ]));
        $DB->delete(Entity::getTable(), ['id' => ['>', 0]]);
        yield ['articles' => ['FAQ 1', 'FAQ 2']];

        // Revert entities / config
        foreach ($entities as $entity) {
            $DB->insert(Entity::getTable(), $entity);
        }
        $CFG_GLPI['use_public_faq'] = false;
    }

    protected function testGetVisibilityCriteriaProvider_FAQ_logged(): iterable
    {
        global $DB;

        $this->login('glpi', 'glpi');

        // Removing existing data
        $DB->delete(KnowbaseItem::getTable(), [new QueryExpression('true')]);
        $this->assertEquals(0, countElementsInTable(KnowbaseItem::getTable()));

        // Create set of test subjects
        $glpi_user = getItemByTypeName("User", "glpi", true);
        $this->createItems("KnowbaseItem", [
            [
                'name'     => 'FAQ 1',
                'answer'   => 'FAQ 1',
                'is_faq'   => true,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
            ],
            [
                'name'     => 'FAQ 2',
                'answer'   => 'FAQ 2',
                'is_faq'   => true,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
            ],
            [
                'name'     => 'FAQ 3',
                'answer'   => 'FAQ 3',
                'is_faq'   => true,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
            ],
            [
                'name'     => 'FAQ 4',
                'answer'   => 'FAQ 4',
                'is_faq'   => true,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
            ],
            [
                'name'     => 'FAQ 5',
                'answer'   => 'FAQ 5',
                'is_faq'   => true,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
            ],
            [
                'name'     => 'FAQ 6',
                'answer'   => 'FAQ 6',
                'is_faq'   => true,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
            ],
            [
                'name'     => 'FAQ 7',
                'answer'   => 'FAQ 7',
                'is_faq'   => true,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
            ],
            [
                'name'     => 'FAQ 8',
                'answer'   => 'FAQ 8',
                'is_faq'   => true,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
            ],
            [
                'name'     => 'FAQ 9',
                'answer'   => 'FAQ 9',
                'is_faq'   => true,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
            ],
            [
                'name'     => 'FAQ 10',
                'answer'   => 'FAQ 10',
                'is_faq'   => true,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
            ],
            [
                'name'     => 'FAQ 11',
                'answer'   => 'FAQ 11',
                'is_faq'   => true,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
            ],
        ]);

        // Target user
        $this->createItems("KnowbaseItem_User", [
            [
                'knowbaseitems_id' => getItemByTypeName("KnowbaseItem", "FAQ 1", true),
                'users_id'         => getItemByTypeName("User", "post-only", true),
            ],
            [
                'knowbaseitems_id' => getItemByTypeName("KnowbaseItem", "FAQ 2", true),
                'users_id'         => getItemByTypeName("User", "tech", true),
            ],
        ]);

        // Target profile
        $this->createItems("KnowbaseItem_Profile", [
            [
                'knowbaseitems_id' => getItemByTypeName("KnowbaseItem", "FAQ 3", true),
                'profiles_id'      => getItemByTypeName("Profile", "Self-Service", true),
            ],
            [
                'knowbaseitems_id' => getItemByTypeName("KnowbaseItem", "FAQ 4", true),
                'profiles_id'      => getItemByTypeName("Profile", "Technician", true),
            ],
        ]);

        // Target group
        $group = new Group();
        $postonly_group = (int) $group->add([
            'name' => 'Post-only group',
            'entities_id' => getItemByTypeName("Entity", "_test_root_entity", true),
            'is_recursive' => 1,
        ]);
        $this->assertGreaterThan(0, $postonly_group);
        $group_user = new \Group_User();
        $this->assertGreaterThan(
            0,
            (int) $group_user->add([
                'groups_id'    => $postonly_group,
                'users_id'     => getItemByTypeName("User", "post-only", true),
            ])
        );
        $tech_group = (int) $group->add([
            'name' => 'Tech group',
            'entities_id' => getItemByTypeName("Entity", "_test_root_entity", true),
            'is_recursive' => 1,
        ]);
        $this->assertGreaterThan(0, $tech_group);
        $this->assertGreaterThan(
            0,
            (int) $group_user->add([
                'groups_id'    => $tech_group,
                'users_id'     => getItemByTypeName("User", "tech", true),
            ])
        );

        $this->createItems("Group_KnowbaseItem", [
            [
                'knowbaseitems_id' => getItemByTypeName("KnowbaseItem", "FAQ 5", true),
                'groups_id'        => $postonly_group,
                'entities_id'      => getItemByTypeName("Entity", "_test_root_entity", true),
                'is_recursive'     => 1,
            ],
            [
                'knowbaseitems_id' => getItemByTypeName("KnowbaseItem", "FAQ 6", true),
                'groups_id'        => $tech_group,
                'entities_id'      => getItemByTypeName("Entity", "_test_root_entity", true),
                'is_recursive'     => 1,
            ],
        ]);

        // Target entity
        $entity = new Entity();
        $faq_entity1 = (int) $entity->add([
            'name' => 'FAQ 1 entity',
            'entities_id' => getItemByTypeName("Entity", "_test_root_entity", true),
        ]);
        $this->assertGreaterThan(0, $faq_entity1);
        $faq_entity2 = (int) $entity->add([
            'name' => 'FAQ 2 entity',
            'entities_id' => getItemByTypeName("Entity", "_test_root_entity", true),
        ]);
        $this->assertGreaterThan(0, $faq_entity2);
        $faq_entity11 = (int) $entity->add([
            'name' => 'FAQ 1.1 entity',
            'entities_id' => $faq_entity1,
        ]);
        $this->assertGreaterThan(0, $faq_entity11);

        $this->createItems("Entity_KnowbaseItem", [
            [
                'knowbaseitems_id' => getItemByTypeName("KnowbaseItem", "FAQ 7", true),
                'entities_id'      => getItemByTypeName("Entity", "_test_root_entity", true),
                'is_recursive'     => 1,
            ],
            [
                'knowbaseitems_id' => getItemByTypeName("KnowbaseItem", "FAQ 8", true),
                'entities_id'      => $faq_entity1,
            ],
            [
                'knowbaseitems_id' => getItemByTypeName("KnowbaseItem", "FAQ 9", true),
                'entities_id'      => $faq_entity2,
            ],
            [
                'knowbaseitems_id' => getItemByTypeName("KnowbaseItem", "FAQ 10", true),
                'entities_id'      => $faq_entity11,
            ],
        ]);

        // admin should see all articles
        yield ['articles' => ['FAQ 1', 'FAQ 2', 'FAQ 3', 'FAQ 4', 'FAQ 5', 'FAQ 6', 'FAQ 7', 'FAQ 8', 'FAQ 9', 'FAQ 10', 'FAQ 11']];

        // Check articles visible for "post-only" user
        $this->login('post-only', 'postonly');
        yield ['articles' => ['FAQ 1', 'FAQ 3', 'FAQ 5', 'FAQ 7', 'FAQ 8', 'FAQ 9', 'FAQ 10']];
        $this->setEntity("FAQ 1 entity", true);
        yield ['articles' => ['FAQ 1', 'FAQ 5', 'FAQ 7', 'FAQ 8', 'FAQ 10']];
        $this->setEntity("FAQ 2 entity", true);
        yield ['articles' => ['FAQ 1', 'FAQ 5', 'FAQ 7', 'FAQ 9']];
        $this->setEntity("FAQ 1.1 entity", true);
        yield ['articles' => ['FAQ 1', 'FAQ 5', 'FAQ 7', 'FAQ 10']];

        // Check articles visible for "tech" user
        $this->login('tech', 'tech');
        yield ['articles' => ['FAQ 2', 'FAQ 4', 'FAQ 6', 'FAQ 7', 'FAQ 8', 'FAQ 9', 'FAQ 10']];
        $this->setEntity("FAQ 1 entity", true);
        yield ['articles' => ['FAQ 2', 'FAQ 6', 'FAQ 7', 'FAQ 8', 'FAQ 10']];
        $this->setEntity("FAQ 2 entity", true);
        yield ['articles' => ['FAQ 2', 'FAQ 6', 'FAQ 7', 'FAQ 9']];
        $this->setEntity("FAQ 1.1 entity", true);
        yield ['articles' => ['FAQ 2', 'FAQ 6', 'FAQ 7', 'FAQ 10']];
    }

    protected function testGetVisibilityCriteriaProvider_KB(): iterable
    {
        // Create set of test subjects
        $this->login();
        $glpi_user = getItemByTypeName("User", "glpi", true);
        $tech_user = getItemByTypeName("User", "tech", true);
        $this->createItems("KnowbaseItem", [
            [
                'name'     => 'KB 1',
                'answer'   => 'KB 1',
                'is_faq'   => false,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
            ],
            [
                'name'     => 'KB 2',
                'answer'   => 'KB 2',
                'is_faq'   => false,
                'users_id' => $tech_user, // Specific author (our test user)
                'entities_id' => 0,
                'is_recursive' => 1,
            ],
            [
                'name'     => 'KB 3',
                'answer'   => 'KB 3',
                'is_faq'   => false,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
            ],
            [
                'name'     => 'KB 4',
                'answer'   => 'KB 4',
                'is_faq'   => false,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
            ],
            [
                'name'     => 'KB 5',
                'answer'   => 'KB 5',
                'is_faq'   => false,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
            ],
            [
                'name'     => 'KB 6',
                'answer'   => 'KB 6',
                'is_faq'   => false,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
            ],
            [
                'name'     => 'KB 7',
                'answer'   => 'KB 7',
                'is_faq'   => false,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
            ],
            [
                'name'     => 'KB 8',
                'answer'   => 'KB 8',
                'is_faq'   => false,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
            ],
            [
                'name'     => 'KB 9',
                'answer'   => 'KB 9',
                'is_faq'   => false,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
            ],
            [
                'name'     => 'KB 10',
                'answer'   => 'KB 10',
                'is_faq'   => false,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
            ],
            [
                'name'     => 'KB 11',
                'answer'   => 'KB 11',
                'is_faq'   => false,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
            ],
            [
                'name'     => 'KB 12',
                'answer'   => 'KB 12',
                'is_faq'   => false,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
            ],
            [
                'name'     => 'KB 13',
                'answer'   => 'KB 13',
                'is_faq'   => false,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
            ],
        ]);

        // First three KB article will be visible only for a given user
        $kb_1 = getItemByTypeName("KnowbaseItem", "KB 1", true);
        $kb_2 = getItemByTypeName("KnowbaseItem", "KB 2", true);
        $kb_3 = getItemByTypeName("KnowbaseItem", "KB 3", true);
        $normal_user = getItemByTypeName("User", "normal", true);
        $this->createItems("KnowbaseItem_User", [
            [
                'knowbaseitems_id' => $kb_1,
                'users_id' => $normal_user,
            ],
            [
                'knowbaseitems_id' => $kb_2,
                'users_id' => $normal_user,
            ],
            [
                'knowbaseitems_id' => $kb_3,
                'users_id' => $tech_user, // Allowed for our test user
            ],
        ]);

        // Create KnowBase items with specific visibility for users
        $this->createItems(KnowbaseItem::class, [
            [
                'name'     => 'KB 14',
                'answer'   => 'KB 14',
                'is_faq'   => false,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
                '_visibility' => [
                    'entities_id' => -1,
                    'is_recursive' => 1,
                    '_type' => User::class,
                    'users_id' => $tech_user,
                ],
            ],
            [
                'name'     => 'KB 15',
                'answer'   => 'KB 15',
                'is_faq'   => false,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
                '_visibility' => [
                    'entities_id' => -1,
                    'is_recursive' => 1,
                    '_type' => User::class,
                    'users_id' => $normal_user,
                ],
            ],
        ]);

        // Add group restrictions for articles 4 to 7
        $kb_4 = getItemByTypeName("KnowbaseItem", "KB 4", true);
        $kb_5 = getItemByTypeName("KnowbaseItem", "KB 5", true);
        $kb_6 = getItemByTypeName("KnowbaseItem", "KB 6", true);
        $kb_7 = getItemByTypeName("KnowbaseItem", "KB 7", true);
        $group_a = $this->createItem("Group", [
            "name" => "Group KB A",
            'is_recursive' => 1,
        ])->fields['id'];
        $group_b = $this->createItem("Group", [
            "name" => "Group KB B",
            'is_recursive' => 1,
        ])->fields['id'];
        $this->createItem("Group_User", ['users_id' => $tech_user, 'groups_id' => $group_a]);
        $this->createItems("Group_KnowbaseItem", [
            [
                'knowbaseitems_id' => $kb_4,
                'groups_id' => $group_a, // Our test user is part of this group
                'entities_id' => 0,
                'is_recursive' => 1,
                'no_entity_restriction' => false,
            ],
            [
                'knowbaseitems_id' => $kb_5,
                'groups_id' => $group_b,
                'entities_id' => 0,
                'is_recursive' => 1,
                'no_entity_restriction' => false,
            ],
            [
                'knowbaseitems_id' => $kb_6,
                'groups_id' => $group_a, // Our test user is part of this group
                'entities_id' => 0,
                'is_recursive' => 0,
                'no_entity_restriction' => false,
            ],
            [
                'knowbaseitems_id' => $kb_7,
                'groups_id' => $group_a, // Our test user is part of this group
                'entities_id' => 0,
                'is_recursive' => 0,
                'no_entity_restriction' => true,
            ],
        ]);

        // Create KnowBase items with specific visibility for groups
        $this->createItems(KnowbaseItem::class, [
            [
                'name'     => 'KB 16',
                'answer'   => 'KB 16',
                'is_faq'   => false,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
                '_visibility' => [
                    'entities_id' => -1,
                    'is_recursive' => 1,
                    '_type' => Group::class,
                    'groups_id' => $group_a,
                ],
            ],
            [
                'name'     => 'KB 17',
                'answer'   => 'KB 17',
                'is_faq'   => false,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
                '_visibility' => [
                    'entities_id' => -1,
                    'is_recursive' => 1,
                    '_type' => Group::class,
                    'groups_id' => $group_b,
                ],
            ],
        ]);

        // Add profiles restrictions for article 8 to 11
        $kb_8 = getItemByTypeName("KnowbaseItem", "KB 8", true);
        $kb_9 = getItemByTypeName("KnowbaseItem", "KB 9", true);
        $kb_10 = getItemByTypeName("KnowbaseItem", "KB 10", true);
        $kb_11 = getItemByTypeName("KnowbaseItem", "KB 11", true);
        $this->createItems("KnowbaseItem_Profile", [
            [
                'knowbaseitems_id' => $kb_8,
                'profiles_id' => getItemByTypeName("Profile", "Technician", true), // our test user have this profile
                'entities_id' => 0,
                'is_recursive' => 1,
                'no_entity_restriction' => false,
            ],
            [
                'knowbaseitems_id' => $kb_9,
                'profiles_id' => getItemByTypeName("Profile", "Technician", true), // our test user have this profile
                'entities_id' => 0,
                'is_recursive' => 0,
                'no_entity_restriction' => false,
            ],
            [
                'knowbaseitems_id' => $kb_10,
                'profiles_id' => getItemByTypeName("Profile", "Technician", true), // our test user have this profile
                'entities_id' => 0,
                'is_recursive' => 0,
                'no_entity_restriction' => true,
            ],
            [
                'knowbaseitems_id' => $kb_11,
                'profiles_id' => getItemByTypeName("Profile", "Hotliner", true),
                'entities_id' => 0,
                'is_recursive' => 1,
                'no_entity_restriction' => false,
            ],
        ]);

        // Create KnowBase items with specific visibility for profiles
        $this->createItems(KnowbaseItem::class, [
            [
                'name'     => 'KB 18',
                'answer'   => 'KB 18',
                'is_faq'   => false,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
                '_visibility' => [
                    'entities_id' => -1,
                    'is_recursive' => 1,
                    '_type' => Profile::class,
                    'profiles_id' => getItemByTypeName("Profile", "Technician", true),
                ],
            ],
            [
                'name'     => 'KB 19',
                'answer'   => 'KB 19',
                'is_faq'   => false,
                'users_id' => $glpi_user,
                'entities_id' => 0,
                'is_recursive' => 1,
                '_visibility' => [
                    'entities_id' => -1,
                    'is_recursive' => 1,
                    '_type' => Profile::class,
                    'profiles_id' => getItemByTypeName("Profile", "Hotliner", true),
                ],
            ],
        ]);

        // Add entity restriction for articles 12 and 13
        $kb_12 = getItemByTypeName("KnowbaseItem", "KB 12", true);
        $kb_13 = getItemByTypeName("KnowbaseItem", "KB 13", true);
        $this->createItems("Entity_KnowbaseItem", [
            [
                'knowbaseitems_id' => $kb_12,
                'entities_id' => 0,
                'is_recursive' => 1,
            ],
            [
                'knowbaseitems_id' => $kb_13,
                'entities_id' => 0,
                'is_recursive' => 0,
            ],
        ]);

        // Check articles visible for "tech" user
        $this->login('tech', 'tech');
        yield [
            'articles' => [
                'FAQ 2', 'KB 2', 'KB 3', 'KB 4', 'KB 6', 'KB 7', 'KB 8', 'KB 9',
                'KB 10', 'KB 12', 'KB 13', 'KB 14', 'KB 16', 'KB 18',
            ],
        ];

        // Switch entities
        $this->setEntity("_test_child_1", true);
        yield [
            'articles' => [
                'FAQ 2', 'KB 2', 'KB 3', 'KB 4', 'KB 7', 'KB 8', 'KB 10', 'KB 12',
                'KB 14', 'KB 16', 'KB 18',
            ],
        ];

        // Last test, admin should see all articles
        $this->login('glpi', 'glpi');
        yield [
            'articles' => [
                'FAQ 1', 'FAQ 2', 'FAQ 3', 'KB 1', 'KB 2', 'KB 3', 'KB 4',
                'KB 5', 'KB 6', 'KB 7', 'KB 8', 'KB 9', 'KB 10', 'KB 11',
                'KB 12', 'KB 13', 'KB 14', 'KB 15', 'KB 16', 'KB 17',
                'KB 18', 'KB 19',
            ],
        ];
    }

    public function testGetVisibilityCriteria()
    {
        global $DB;

        $values = $this->testGetVisibilityCriteriaProvider();
        foreach ($values as $value) {
            $criteria = array_merge(KnowbaseItem::getVisibilityCriteria(false), [
                'SELECT' => 'name',
                'FROM' => KnowbaseItem::getTable(),
            ]);

            $data = $DB->request($criteria);
            $result = array_column(iterator_to_array($data), "name");

            // We need to sort data before comparing or the tests will fail on mariaDB
            sort($value['articles']);
            sort($result);

            $this->assertEquals($value['articles'], $result);

            // Check that every article can be opened
            $item = new KnowbaseItem();
            foreach ($value['articles'] as $name) {
                $kb_id = getItemByTypeName('KnowbaseItem', $name, true);
                $this->assertTrue($item->can($kb_id, READ));
            }

            // Compare with Search::showList result

            // Run search and capture results
            $params =  [
                'display_type' => \Search::NAMES_OUTPUT,
                'criteria'     => [],
                'item_type'    => 'KnowbaseItem',
                'is_deleted'   => 0,
                'as_map'       => 0,
                'browse'       => 0,
                'unpublished'  => 1,
                'export_all'   => 1,
            ];
            ob_start();
            \Search::showList('KnowbaseItem', $params);
            $names = ob_get_contents();
            ob_end_clean();

            // Convert results to array
            $names = trim($names);
            $names = empty($names) ? [] : explode("\n", $names);

            // Check results
            $this->assertCount(count($value['articles']), $names);
            $this->assertEqualsCanonicalizing($value['articles'], $names);
        }
    }

    public function testChildGroupInheritsParentGroupVisibility(): void
    {
        $this->login();

        $parent_group = $this->createItem("Group", ['name' => 'KB parent group']);
        $child_group = $this->createItem("Group", [
            'name' => 'KB child group',
            'groups_id' => $parent_group->getID(),
        ]);

        $tech_user = getItemByTypeName("User", "tech", true);
        $this->createItem("Group_User", ['users_id' => $tech_user, 'groups_id' => $child_group->getID()]);

        $kb = $this->createItem("KnowbaseItem", [
            'name'         => 'KB visible to parent group',
            'answer'       => 'KB visible to parent group',
            'is_faq'       => false,
            'entities_id'  => 0,
            'is_recursive' => 1,
            '_visibility'  => [
                'entities_id'  => -1,
                'is_recursive' => 1,
                '_type'        => Group::class,
                'groups_id'    => $parent_group->getID(),
            ],
        ]);

        $this->login('tech', 'tech');
        $this->assertTrue((new KnowbaseItem())->can($kb->getID(), READ));
    }

    public function testClone()
    {
        $this->login();
        $this->setEntity('_test_root_entity', true);

        $entity = new Entity();
        $entity->getFromDBByCrit(['name' => '_test_root_entity']);

        $date = date('Y-m-d H:i:s');
        $_SESSION['glpi_currenttime'] = $date;

        // Test item cloning
        $knowbaseitem = new KnowbaseItem();
        $this->assertGreaterThan(
            0,
            $id = $knowbaseitem->add([
                'name'   => 'Test clone knowbaseitem',
                'answer' => 'Test clone knowbaseitem',
                'is_faq' => false,
            ])
        );

        //add target
        $tentity = new Entity();
        $this->assertGreaterThan(
            0,
            $eid = $tentity->add([
                'name'  => 'Test kb clone',
            ])
        );
        $kbentity = new Entity_KnowbaseItem();
        $this->assertGreaterThan(
            0,
            $kbentity->add([
                'entities_id'  => $eid,
                'knowbaseitems_id'  => $id,
            ])
        );

        //add associated elements
        $computer = new \Computer();
        $this->assertGreaterThan(
            0,
            $cid = $computer->add([
                'name'  => 'Test kb clone Cpt',
                'entities_id'  => $entity->fields['id'],
            ])
        );
        $linked_item = new \KnowbaseItem_Item();
        $this->assertGreaterThan(
            0,
            $linked_item->add([
                'itemtype'  => 'Computer',
                'items_id'  => $cid,
                'knowbaseitems_id'  => $id,
            ])
        );

        //add document
        $document = new \Document();
        $docid = (int) $document->add(['name' => 'Test link document']);
        $this->assertGreaterThan(0, $docid);

        $docitem = new \Document_Item();
        $this->assertGreaterThan(
            0,
            $docitem->add([
                'documents_id' => $docid,
                'itemtype'     => 'KnowbaseItem',
                'items_id'     => $id,
            ])
        );

        //clone!
        $kbitem = new KnowbaseItem();
        $this->assertTrue($kbitem->getFromDB($id));
        $added = $kbitem->clone();
        $this->assertGreaterThan(0, (int) $added);
        $this->assertNotEquals($kbitem->fields['id'], $added);

        $clonedKbitem = new KnowbaseItem();
        $this->assertTrue($clonedKbitem->getFromDB($added));

        $fields = $kbitem->fields;

        // Check the knowbaseitem values. Id and dates must be different, everything else must be equal
        foreach ($fields as $k => $v) {
            switch ($k) {
                case 'id':
                    $this->assertNotEquals($kbitem->getField($k), $clonedKbitem->getField($k));
                    break;
                case 'date_mod':
                case 'date_creation':
                    $dateClone = new \DateTime($clonedKbitem->getField($k));
                    $expectedDate = new \DateTime($date);
                    $this->assertEquals($expectedDate, $dateClone);
                    break;
                case 'name':
                    $this->assertEquals("{$kbitem->getField($k)} (copy)", $clonedKbitem->getField($k));
                    break;
                default:
                    $this->assertEquals($kbitem->getField($k), $clonedKbitem->getField($k));
            }
        }

        //check relations
        $relations = [
            Entity_KnowbaseItem::class => 1,
            \KnowbaseItem_Item::class => 1,
        ];

        foreach ($relations as $relation => $expected) {
            $this->assertSame(
                $expected,
                countElementsInTable(
                    $relation::getTable(),
                    [
                        'knowbaseitems_id'  => $clonedKbitem->fields['id'],
                    ]
                )
            );
        }

        //check document
        $this->assertSame(
            1,
            countElementsInTable(
                \Document_Item::getTable(),
                [
                    'itemtype'      => 'KnowbaseItem',
                    'items_id'      => $clonedKbitem->fields['id'],
                ]
            )
        );
    }

    /**
     * @return void
     * @see https://github.com/glpi-project/glpi/issues/21873
     */
    public function testUnsetCateogry(): void
    {
        $this->login();
        $kbi = getItemByTypeName('KnowbaseItem', '_knowbaseitem01', false);

        $parent = $this->createItem(KnowbaseItem::class, [
            'name'   => __FUNCTION__,
            'answer' => __FUNCTION__,
        ]);

        $kbi->update([
            'id' => $kbi->getID(),
            '_parents' => [$parent->getID()],
            '__parents_defined' => 1,
        ]);
        $this->assertEquals(
            1,
            countElementsInTable(
                KnowbaseItem_KnowbaseItem::getTable(),
                ['knowbaseitems_id' => $kbi->getID()]
            )
        );
        $kbi->update([
            'id' => $kbi->getID(),
            '_parents' => '',
            '__parents_defined' => 1,
        ]);
        // The chosen parent is gone. The article joins the root article rather
        // than being left outside the tree, see
        // `testArticleUpdatedWithoutAnyParentIsAttachedToTheRoot()`.
        $this->assertSame(
            [KnowbaseItem::getRootId()],
            $this->getParentIds($kbi->getID())
        );
    }

    public function testVisibilityRestrictionsInSearch()
    {
        $this->login();

        $fn_can_tech_see_kb = static function () {
            $criteria = [
                'itemtype' => KnowbaseItem::class,
                'criteria' => [
                    [
                        'field' => 1,
                        'searchtype' => 'contains',
                        'value' => 'KB visible to tech',
                    ],
                ],
            ];
            ob_start();
            \Search::showList(KnowbaseItem::class, $criteria, [7]);
            $output = ob_get_clean();
            return str_contains($output, "KB anwser");
        };

        $tech_user = getItemByTypeName("User", "tech", true);
        $kb_item = $this->createItem(KnowbaseItem::class, [
            'name'     => 'KB visible to tech',
            'answer'   => 'KB anwser',
            'is_faq'   => false,
            'users_id' => $_SESSION['glpiID'],
        ]);

        $this->login('tech', 'tech');

        $this->assertFalse($fn_can_tech_see_kb());

        $this->createItem(KnowbaseItem_User::class, [
            'knowbaseitems_id' => $kb_item->getID(),
            'users_id'         => $tech_user,
        ]);
        $this->assertTrue($fn_can_tech_see_kb());
    }

    public function testArticleAdminRendering_Subject(): void
    {
        $this->login();

        // Arrange: create an article
        $article = $this->createItem(KnowbaseItem::class, [
            'name' => "My article",
        ]);

        // Act: render article and get its title
        $html = $this->renderArticleAdmin($article->getID());
        $subject = $html->filter('[data-glpi-kb-subject]')->text();

        // Assert: title should be as configured
        $this->assertEquals("My article", $subject);
    }

    public function testArticleAdminRendering_LastUpdate(): void
    {
        $this->login();

        // Arrange: create an article, then move the time forward by 2 days
        $this->setCurrentTime("2025-01-01 10:00:00");
        $article = $this->createItem(KnowbaseItem::class, [
            'name' => "My article",
        ]);
        $this->setCurrentTime("2025-01-03 10:00:00");

        // Act: render article and get its last update info
        $html = $this->renderArticleAdmin($article->getID());
        $last_update = $html->filter('[data-testid=last-update]')->text();
        $author_link = $html->filter('[data-testid=author_link]');

        // Assert: last update should be contain relative date + the author name
        $this->assertEquals("Updated: 2 days ago by _test_user", $last_update);
        $this->assertCount(1, $author_link);
    }

    public function testArticleAdminRendering_LastUpdateDeletedUser(): void
    {
        $this->login();

        // Arrange: create an article, then move the time forward by 2 days
        $this->setCurrentTime("2025-01-01 10:00:00");
        $article = $this->createItem(KnowbaseItem::class, [
            'name' => "My article",
            'users_id' => 99999999, // Unknown
        ]);
        $this->setCurrentTime("2025-01-03 10:00:00");

        // Act: render article and get its last update info
        $html = $this->renderArticleAdmin($article->getID());
        $last_update = $html->filter('[data-testid=last-update]')->text();
        $author_link = $html->filter('[data-testid=author_link]');

        // Assert: last update should be contain relative date + the author name
        $this->assertEquals("Updated: 2 days ago by Deleted user", $last_update);
        $this->assertCount(0, $author_link);
    }

    public static function articleAdminRendering_ViewsProvider(): iterable
    {
        yield 'no views'           => [0, "No views"];
        yield 'one view'           => [1, "1 view"];
        yield 'more than one view' => [9, "9 views"];
        yield 'more than 1k'       => [1234, "1 234 views"];
    }

    #[DataProvider('articleAdminRendering_ViewsProvider')]
    public function testArticleAdminRendering_Views(
        int $views,
        string $expected,
    ): void {
        $this->login();

        // Arrange: create an article
        $article = $this->createItem(KnowbaseItem::class, [
            'name' => "My article",
            'view' => $views,
        ]);

        // Act: render article and get the views
        $html = $this->renderArticleAdmin($article->getID());
        $views = $html->filter('[data-testid=views]')->text();

        // Assert: views should be as configured
        $this->assertEquals($expected, $views);
    }

    private function renderArticleAdmin(int $id): Crawler
    {
        $kb = new KnowbaseItem();
        if (!$kb->getFromDB($id)) {
            throw new InvalidArgumentException("Failed to load article");
        }

        ob_start();
        KnowbaseItem::displayTabContentForItem($kb, 1);
        $html = ob_get_clean();

        return new Crawler($html);
    }

    public static function visibilityDatesInSearchProvider(): iterable
    {
        // Technician and Self-Service do not have KNOWBASEADMIN: dates are enforced, except on their own articles
        yield 'tech' => ['tech', 'tech', ['KB dates control', 'KB dates expired by tech']];
        yield 'post-only' => ['post-only', 'postonly', ['KB dates control']];
        // KB admins see every article, whatever its dates
        yield 'glpi' => ['glpi', 'glpi', ['KB dates control', 'KB dates expired', 'KB dates expired by tech', 'KB dates scheduled']];
    }

    #[DataProvider('visibilityDatesInSearchProvider')]
    public function testVisibilityDatesInSearch(string $login, string $password, array $expected): void
    {
        $this->login();

        $past = date('Y-m-d H:i:s', strtotime('-1 day'));
        $tech_id = getItemByTypeName(User::class, 'tech', true);
        $articles = [
            'KB dates expired'         => ['begin_date' => null, 'end_date' => $past, 'users_id' => $_SESSION['glpiID']],
            'KB dates expired by tech' => ['begin_date' => null, 'end_date' => $past, 'users_id' => $tech_id],
            'KB dates scheduled'       => ['begin_date' => date('Y-m-d H:i:s', strtotime('+1 day')), 'end_date' => null, 'users_id' => $_SESSION['glpiID']],
            'KB dates control'         => ['begin_date' => null, 'end_date' => null, 'users_id' => $_SESSION['glpiID']],
        ];
        foreach ($articles as $name => $fields) {
            $kb_item = $this->createItem(KnowbaseItem::class, [
                'name'     => $name,
                'answer'   => $name,
                'is_faq'   => true,
            ] + $fields, ['begin_date', 'end_date']);
            $this->createItem(Entity_KnowbaseItem::class, [
                'knowbaseitems_id' => $kb_item->getID(),
                'entities_id'      => 0,
                'is_recursive'     => 1,
            ]);
        }

        $this->login($login, $password);

        $params = \Search::manageParams(KnowbaseItem::class, [
            'criteria' => [['field' => 1, 'searchtype' => 'contains', 'value' => 'KB dates']],
        ], false);
        $data = \Search::getDatas(KnowbaseItem::class, $params);
        $names = array_map(static fn($row) => $row['raw']['ITEM_KnowbaseItem_1'], $data['data']['rows']);
        sort($names);

        $this->assertSame($expected, $names);
    }

    public function testVisibilityDatesInPublicFaqSearch(): void
    {
        global $CFG_GLPI, $DB;

        $this->login();

        // users_id = 0 is what remains on articles once their author has been purged
        $past = date('Y-m-d H:i:s', strtotime('-1 day'));
        $articles = [
            'Public FAQ expired orphan' => ['end_date' => $past, 'users_id' => 0],
            'Public FAQ expired'        => ['end_date' => $past, 'users_id' => $_SESSION['glpiID']],
            'Public FAQ control'        => ['end_date' => null, 'users_id' => $_SESSION['glpiID']],
        ];
        foreach ($articles as $name => $fields) {
            $kb_item = $this->createItem(KnowbaseItem::class, [
                'name'   => $name,
                'answer' => $name,
                'is_faq' => true,
            ] + $fields, ['end_date']);
            $this->createItem(Entity_KnowbaseItem::class, [
                'knowbaseitems_id' => $kb_item->getID(),
                'entities_id'      => 0,
                'is_recursive'     => 1,
            ]);
        }

        $this->logOut();
        $CFG_GLPI['use_public_faq'] = true;

        // Default search engine restrictions, as applied to the public FAQ "Browse" tab
        $already_linked = [];
        $criteria = SQLProvider::getDefaultJoinCriteria(KnowbaseItem::class, KnowbaseItem::getTable(), $already_linked);
        $criteria['SELECT'] = ['glpi_knowbaseitems.name'];
        $criteria['DISTINCT'] = true;
        $criteria['FROM'] = KnowbaseItem::getTable();
        $criteria['WHERE'] = [
            SQLProvider::getDefaultWhereCriteria(KnowbaseItem::class),
            'glpi_knowbaseitems.name' => ['LIKE', 'Public FAQ%'],
        ];
        $names = array_column(iterator_to_array($DB->request($criteria)), 'name');

        $this->assertSame(['Public FAQ control'], $names);
    }

    public function testRelinkEmbeddedDocumentsFromTicketSolution(): void
    {
        $this->login();

        $ticket = $this->createItem(\Ticket::class, [
            'name'    => __FUNCTION__,
            'content' => __FUNCTION__,
        ]);

        $document = $this->createDocumentWithFilename([
            'name'     => __FUNCTION__,
            'filename' => 'test.txt',
        ]);

        $this->createItem(\Document_Item::class, [
            'documents_id' => $document->getID(),
            'itemtype'     => \Ticket::class,
            'items_id'     => $ticket->getID(),
        ]);

        $doc_url = '/front/document.send.php?docid=' . $document->getID()
            . '&amp;itemtype=Ticket&amp;items_id=' . $ticket->getID();

        $kb = $this->createItem(KnowbaseItem::class, [
            'name'       => __FUNCTION__,
            'answer'     => '<p><a href="' . $doc_url . '">doc</a></p>',
            'is_faq'     => 0,
            'users_id'   => Session::getLoginUserID(),
            '_itemtype'  => \Ticket::class,
            '_items_id'  => $ticket->getID(),
            '_do_item_link' => false,
        ], ['answer']);

        $this->assertTrue($kb->getFromDB($kb->getID()));

        $this->assertStringContainsString('itemtype=KnowbaseItem', $kb->fields['answer']);
        $this->assertStringContainsString('items_id=' . $kb->getID(), $kb->fields['answer']);
        $this->assertStringNotContainsString('itemtype=Ticket', $kb->fields['answer']);

        $this->assertEquals(
            1,
            countElementsInTable(\Document_Item::getTable(), [
                'documents_id' => $document->getID(),
                'itemtype'     => KnowbaseItem::class,
                'items_id'     => $kb->getID(),
            ])
        );
    }

    public function testRelinkEmbeddedDocumentsBlockedWithoutSourceAccess(): void
    {
        $this->login();
        $this->setEntity('Root entity', true);

        $ticket = $this->createItem(\Ticket::class, [
            'name'    => __FUNCTION__,
            'content' => __FUNCTION__,
        ]);

        $document = $this->createDocumentWithFilename([
            'name'     => __FUNCTION__,
            'filename' => 'test.txt',
        ]);

        $this->createItem(\Document_Item::class, [
            'documents_id' => $document->getID(),
            'itemtype'     => \Ticket::class,
            'items_id'     => $ticket->getID(),
        ]);

        $profile = $this->createItem(Profile::class, [
            'name'      => __FUNCTION__,
            'interface' => 'central',
            'knowbase'  => KnowbaseItem::PUBLISHFAQ | CREATE,
            'ticket'    => 0,
        ]);

        $user = $this->createItem(User::class, [
            'name'         => __FUNCTION__,
            'password'     => 'testpassword',
            'password2'    => 'testpassword',
            '_profiles_id' => $profile->getID(),
            '_entities_id' => 0,
        ], ['password', 'password2']);

        $this->login($user->fields['name'], 'testpassword');

        $doc_url = '/front/document.send.php?docid=' . $document->getID()
            . '&amp;itemtype=Ticket&amp;items_id=' . $ticket->getID();

        $kb = $this->createItem(KnowbaseItem::class, [
            'name'          => __FUNCTION__,
            'answer'        => '<p><a href="' . $doc_url . '">doc</a></p>',
            'is_faq'        => 1,
            'users_id'      => $user->getID(),
            '_itemtype'     => \Ticket::class,
            '_items_id'     => $ticket->getID(),
            '_do_item_link' => false,
        ], ['answer']);

        $this->assertTrue($kb->getFromDB($kb->getID()));

        $this->assertStringNotContainsString('itemtype=KnowbaseItem', $kb->fields['answer']);
        $this->assertStringContainsString('itemtype=Ticket', $kb->fields['answer']);

        $this->assertEquals(
            0,
            countElementsInTable(\Document_Item::getTable(), [
                'documents_id' => $document->getID(),
                'itemtype'     => KnowbaseItem::class,
                'items_id'     => $kb->getID(),
            ])
        );
    }

    public function testGetReadablePrefilledParentIdRejectsZeroOrUnreadableIds(): void
    {
        $this->login();
        $parent = $this->createItem(KnowbaseItem::class, [
            'name'   => 'Public static test parent',
            'answer' => 'Public static test parent',
        ]);

        $this->assertSame(
            $parent->getID(),
            KnowbaseItem::getReadablePrefilledParentId($parent->getID())
        );
        $this->assertNull(KnowbaseItem::getReadablePrefilledParentId(0));
        $this->assertNull(KnowbaseItem::getReadablePrefilledParentId(999999));
    }

    public function testGetFormOptionsFromUrlWhitelistsParentOnly(): void
    {
        $item = new KnowbaseItem();
        $this->assertSame(
            ['knowbaseitems_id_parent' => 5],
            $item->getFormOptionsFromUrl(['knowbaseitems_id_parent' => 5, 'unrelated' => 'x'])
        );
        $this->assertSame([], $item->getFormOptionsFromUrl(['unrelated' => 'x']));
    }

    public function testGetServiceCatalogItemDescriptionWithDescriptionSet(): void
    {
        $this->login();

        $kb = $this->createItem(KnowbaseItem::class, [
            'name'        => __FUNCTION__,
            'answer'      => '<h1>Full procedure</h1><p>' . str_repeat('Lorem ipsum dolor sit amet. ', 30) . '</p>',
            'description' => 'A short description for the tile',
            'is_faq'      => 1,
        ]);

        $this->assertEquals(
            'A short description for the tile',
            $kb->getServiceCatalogItemDescription()
        );
    }

    public function testGetServiceCatalogItemDescriptionFallsBackToAnswerExcerpt(): void
    {
        $this->login();

        $kb = $this->createItem(KnowbaseItem::class, [
            'name'   => __FUNCTION__,
            'answer' => '<h1>PROCESS</h1><p>Screenshot on an Android smartphone</p>'
                . '<img src="https://example.org/screenshot.png">'
                . '<p>' . str_repeat('Lorem ipsum dolor sit amet. ', 30) . '</p>',
            'is_faq' => 1,
        ]);

        $description = $kb->getServiceCatalogItemDescription();

        // No raw HTML leaking into the tile.
        $this->assertStringNotContainsString('<h1>', $description);
        $this->assertStringNotContainsString('<img', $description);
        $this->assertStringNotContainsString('<p>', $description);

        // Truncated to a fixed length.
        $this->assertLessThanOrEqual(200 + mb_strlen('&nbsp;(...)'), mb_strlen($description));
        $this->assertStringEndsWith('&nbsp;(...)', $description);
    }

    public function testGetServiceCatalogItemDescriptionFallsBackToShortAnswer(): void
    {
        $this->login();

        $kb = $this->createItem(KnowbaseItem::class, [
            'name'   => __FUNCTION__,
            'answer' => '<p>Short answer</p>',
            'is_faq' => 1,
        ]);

        $this->assertEquals('Short answer', $kb->getServiceCatalogItemDescription());
    }

    public function testVisibilityInheritsFromAncestor(): void
    {
        // Non-admin central user
        $this->login('normal', 'normal');
        $entity = (int) $_SESSION['glpiactiveentities'][0];

        // Author the articles as *another* user (glpi): otherwise the author
        // bypass (`users_id => current user`) would make them directly visible
        // to `normal` and inheritance would never be exercised.
        // Only an admin can choose the author, so create them as one.
        $this->login();
        $glpi_user = getItemByTypeName("User", "glpi", true);

        $parent = new KnowbaseItem();
        $parent_id = (int) $parent->add(['name' => 'Section', 'answer' => '', 'users_id' => $glpi_user]);
        // grant the parent to the user's active entity
        (new Entity_KnowbaseItem())->add([
            'knowbaseitems_id' => $parent_id, 'entities_id' => $entity, 'is_recursive' => 1,
        ]);

        // child has NO direct visibility, linked under the parent
        $child = new KnowbaseItem();
        $child_id = (int) $child->add(['name' => 'Nested', 'answer' => '', 'users_id' => $glpi_user, '_parents' => [$parent_id]]);

        $this->login('normal', 'normal');

        // browse list applies visibility criteria
        $visible_ids = $this->listBrowseIds();
        $this->assertContains($child_id, $visible_ids, 'child visible via ancestor');

        // remove the parent grant -> child no longer visible
        $ekb = new Entity_KnowbaseItem();
        $ekb->getFromDBByCrit(['knowbaseitems_id' => $parent_id]);
        $ekb->delete(['id' => $ekb->getID()], true);

        $visible_ids = $this->listBrowseIds();
        $this->assertNotContains($child_id, $visible_ids, 'child hidden once ancestor grant removed');
    }

    public function testChildArticleIsViewableThroughItsVisibleParent(): void
    {
        // Arrange: create three articles (parent, child and grandchild) and give
        // visiblity to the "tech" user of the parent article.
        // The articles are authored by "glpi": the author bypass would
        // otherwise make them visible to "tech" without any visibility rule.
        $glpi_user = getItemByTypeName('User', 'glpi', true);
        $tech_user = getItemByTypeName('User', 'tech', true);
        $this->login();

        $parent = $this->createItem(KnowbaseItem::class, [
            'name'     => 'Parent ' . __FUNCTION__,
            'answer'   => '',
            'users_id' => $glpi_user,
        ]);
        $child = $this->createItem(KnowbaseItem::class, [
            'name'     => 'Child ' . __FUNCTION__,
            'answer'   => '',
            'users_id' => $glpi_user,
            '_parents' => [$parent->getID()],
        ]);
        $grandchild = $this->createItem(KnowbaseItem::class, [
            'name'     => 'Grandchild ' . __FUNCTION__,
            'answer'   => '',
            'users_id' => $glpi_user,
            '_parents' => [$child->getID()],
        ]);
        $this->createItem(KnowbaseItem_User::class, [
            'knowbaseitems_id' => $parent->getID(),
            'users_id'         => $tech_user,
        ]);

        // Act and assert: the parent, child and grandchild articles should be
        // visible for "tech"
        $this->login('tech', 'tech');

        // Make sure "tech" does not have administrator rights as it would make
        // the test meaningless (he would be able to access any articles).
        $_SESSION['glpiactiveprofile']['knowbase'] = READ;
        $this->assertFalse(
            Session::haveRight(KnowbaseItem::$rightname, KnowbaseItem::KNOWBASEADMIN)
        );

        $parent_obj = new KnowbaseItem();
        $this->assertTrue($parent_obj->getFromDB($parent->getID()));
        $this->assertTrue($parent_obj->canViewItem());
        $this->assertFalse($parent_obj->canUpdateItem());

        $child_obj = new KnowbaseItem();
        $this->assertTrue($child_obj->getFromDB($child->getID()));
        $this->assertTrue($child_obj->canViewItem());
        $this->assertFalse($child_obj->canUpdateItem());

        $grandchild_obj = new KnowbaseItem();
        $this->assertTrue($grandchild_obj->getFromDB($grandchild->getID()));
        $this->assertTrue($grandchild_obj->canViewItem());
        $this->assertFalse($grandchild_obj->canUpdateItem());
    }

    public function testChildArticleIsEditableThroughItsEditableParent(): void
    {
        // Arrange: create three articles (parent, child and grandchild) and give
        // visiblity to the "tech" user of the parent article.
        // The articles are authored by "glpi": the author bypass would
        // otherwise make them visible to "tech" without any visibility rule.
        $glpi_user = getItemByTypeName('User', 'glpi', true);
        $tech_user = getItemByTypeName('User', 'tech', true);
        $this->login();

        $parent = $this->createItem(KnowbaseItem::class, [
            'name'     => 'Parent ' . __FUNCTION__,
            'answer'   => '',
            'users_id' => $glpi_user,
        ]);
        $child = $this->createItem(KnowbaseItem::class, [
            'name'     => 'Child ' . __FUNCTION__,
            'answer'   => '',
            'users_id' => $glpi_user,
            '_parents' => [$parent->getID()],
        ]);
        $grandchild = $this->createItem(KnowbaseItem::class, [
            'name'     => 'Grandchild ' . __FUNCTION__,
            'answer'   => '',
            'users_id' => $glpi_user,
            '_parents' => [$child->getID()],
        ]);
        $this->createItem(KnowbaseItem_User::class, [
            'knowbaseitems_id' => $parent->getID(),
            'users_id'         => $tech_user,
        ]);

        // Act and assert: the parent, child and grandchild articles should be
        // visible and editable for "tech"
        $this->login('tech', 'tech');

        // Make sure "tech" does not have administrator rights as it would make
        // the test meaningless (he would be able to access any articles).
        $_SESSION['glpiactiveprofile']['knowbase'] = READ | UPDATE;
        $this->assertFalse(
            Session::haveRight(KnowbaseItem::$rightname, KnowbaseItem::KNOWBASEADMIN)
        );

        $parent_obj = new KnowbaseItem();
        $this->assertTrue($parent_obj->getFromDB($parent->getID()));
        $this->assertTrue($parent_obj->canViewItem());
        $this->assertTrue($parent_obj->canUpdateItem());

        $child_obj = new KnowbaseItem();
        $this->assertTrue($child_obj->getFromDB($child->getID()));
        $this->assertTrue($child_obj->canViewItem());
        $this->assertTrue($child_obj->canUpdateItem());

        $grandchild_obj = new KnowbaseItem();
        $this->assertTrue($grandchild_obj->getFromDB($grandchild->getID()));
        $this->assertTrue($grandchild_obj->canViewItem());
        $this->assertTrue($grandchild_obj->canUpdateItem());
    }

    public function testChildArticleIsViewableThroughOneOfItsParents(): void
    {
        // Arrange: create a child with two parents, and give visibility to the
        // "tech" user of the second parent only.
        // The hidden parent is created and linked first, thus it is checked
        // first: the check must continue with the next parent.
        // The articles are authored by "glpi": the author bypass would
        // otherwise make them visible to "tech" without any visibility rule.
        $glpi_user = getItemByTypeName('User', 'glpi', true);
        $tech_user = getItemByTypeName('User', 'tech', true);
        $this->login();

        $hidden_parent = $this->createItem(KnowbaseItem::class, [
            'name'     => 'Hidden parent ' . __FUNCTION__,
            'answer'   => '',
            'users_id' => $glpi_user,
        ]);
        $visible_parent = $this->createItem(KnowbaseItem::class, [
            'name'     => 'Visible parent ' . __FUNCTION__,
            'answer'   => '',
            'users_id' => $glpi_user,
        ]);
        $child = $this->createItem(KnowbaseItem::class, [
            'name'     => 'Child ' . __FUNCTION__,
            'answer'   => '',
            'users_id' => $glpi_user,
            '_parents' => [$hidden_parent->getID(), $visible_parent->getID()],
        ]);
        $this->createItem(KnowbaseItem_User::class, [
            'knowbaseitems_id' => $visible_parent->getID(),
            'users_id'         => $tech_user,
        ]);

        // Act and assert: the child is visible for "tech" through its visible
        // parent, the other parent stays hidden.
        $this->login('tech', 'tech');
        $this->assertFalse(
            Session::haveRight(KnowbaseItem::$rightname, KnowbaseItem::KNOWBASEADMIN)
        );

        $child_obj = new KnowbaseItem();
        $this->assertTrue($child_obj->getFromDB($child->getID()));
        $this->assertSame(
            [$hidden_parent->getID(), $visible_parent->getID()],
            array_map('intval', $child_obj->fields['_parents'])
        );
        $this->assertTrue($child_obj->canViewItem());

        $hidden_parent_obj = new KnowbaseItem();
        $this->assertTrue($hidden_parent_obj->getFromDB($hidden_parent->getID()));
        $this->assertFalse($hidden_parent_obj->canViewItem());
    }

    public function testVisibilityCheckStopsOnACycleInTheParentLinks(): void
    {
        global $DB;

        // Arrange: create two articles without any visibility rule, each one
        // being the parent of the other.
        // The articles are authored by "glpi": the author bypass would
        // otherwise make them visible to "tech" without any visibility rule.
        $glpi_user = getItemByTypeName('User', 'glpi', true);
        $this->login();

        $first = $this->createItem(KnowbaseItem::class, [
            'name'     => 'First ' . __FUNCTION__,
            'answer'   => '',
            'users_id' => $glpi_user,
        ]);
        $second = $this->createItem(KnowbaseItem::class, [
            'name'     => 'Second ' . __FUNCTION__,
            'answer'   => '',
            'users_id' => $glpi_user,
            '_parents' => [$first->getID()],
        ]);

        // The cycle is refused by `KnowbaseItem_KnowbaseItem`, thus the link is
        // inserted directly, like corrupted data would be.
        $DB->insert(KnowbaseItem_KnowbaseItem::getTable(), [
            'knowbaseitems_id'        => $first->getID(),
            'knowbaseitems_id_parent' => $second->getID(),
        ]);

        // Act and assert: the check ends (no infinite loop), and none of the
        // articles is visible.
        $this->login('tech', 'tech');
        $this->assertFalse(
            Session::haveRight(KnowbaseItem::$rightname, KnowbaseItem::KNOWBASEADMIN)
        );

        foreach ([$first, $second] as $article) {
            $article_obj = new KnowbaseItem();
            $this->assertTrue($article_obj->getFromDB($article->getID()));
            $this->assertFalse($article_obj->canViewItem());
        }
    }

    /** @return int[] ids returned by a visibility-filtered browse list */
    private function listBrowseIds(): array
    {
        global $DB;
        $ids = [];
        foreach ($DB->request(KnowbaseItem::getListRequest([], 'browse')) as $row) {
            $ids[] = (int) $row['id'];
        }
        return $ids;
    }

    /**
     * Once a translation exists, the browse list is sorted on the title the
     * reader sees: the translation in their language, else the original name.
     */
    public function testBrowseListIsSortedOnTheTranslatedTitle(): void
    {
        $this->login();

        $charlie = $this->createItem(KnowbaseItem::class, [
            'name'   => __FUNCTION__ . ' Charlie',
            'answer' => 'Charlie',
        ]);
        $bravo = $this->createItem(KnowbaseItem::class, [
            'name'   => __FUNCTION__ . ' Bravo',
            'answer' => 'Bravo',
        ]);
        $this->createItem(KnowbaseItemTranslation::class, [
            'knowbaseitems_id' => $charlie->getID(),
            'language'         => $_SESSION['glpilanguage'],
            'name'             => __FUNCTION__ . ' Alpha',
            'answer'           => 'Alpha',
        ]);

        $ids = array_values(array_intersect(
            $this->listBrowseIds(),
            [$charlie->getID(), $bravo->getID()]
        ));

        $this->assertSame([$charlie->getID(), $bravo->getID()], $ids);
    }

    /**
     * The visibility criteria must keep working when the caller renames
     * `glpi_knowbaseitems` to an alias, as the High Level API does (it maps the
     * main table to `_`). Callers can only rewrite criteria *keys*, so no
     * table-qualified column may be buried inside a raw `QueryExpression`.
     *
     * A KB admin sees every article through a short-circuit that skips the
     * inherited-visibility term entirely, so this must run as a plain user.
     */
    public function testVisibilityCriteriaSupportMainTableAlias(): void
    {
        global $DB;

        $this->login('normal', 'normal');

        $criteria = KnowbaseItem::getVisibilityCriteria(true);

        // Sanity check: the term that used to hardcode the table name is present.
        $iterator = new \DBmysqlIterator($DB);
        $iterator->buildQuery([
            'SELECT'    => [KnowbaseItem::getTableField('id')],
            'FROM'      => KnowbaseItem::getTable(),
            'LEFT JOIN' => $criteria['LEFT JOIN'],
            'WHERE'     => $criteria['WHERE'],
        ]);
        $this->assertStringContainsString('WITH RECURSIVE', $iterator->getSql());

        // Rewrite the main table to `_` the same way `Glpi\Api\HL\Search` does,
        // then make sure the resulting query is still valid SQL.
        $rewrite = static function (array $crit) use (&$rewrite): array {
            $out = [];
            foreach ($crit as $key => $value) {
                if ($key === KnowbaseItem::getTable() || str_starts_with((string) $key, KnowbaseItem::getTable() . '.')) {
                    $key = str_replace(KnowbaseItem::getTable(), '_', (string) $key);
                }
                $out[$key] = is_array($value) ? $rewrite($value) : $value;
            }
            return $out;
        };

        $aliased = $DB->request([
            'SELECT'    => ['_.id'],
            'FROM'      => KnowbaseItem::getTable() . ' AS _',
            'LEFT JOIN' => $rewrite($criteria['LEFT JOIN']),
            'WHERE'     => $rewrite($criteria['WHERE']),
        ]);
        $this->assertGreaterThanOrEqual(0, $aliased->count());
    }

    public function testShowListDoesNotLeakUnviewableParent(): void
    {
        // Parent + child authored by glpi, with no visibility grants.
        $glpi_user = getItemByTypeName("User", "glpi", true);
        $this->login();

        $parent = $this->createItem(KnowbaseItem::class, [
            'name'     => 'Secret parent ' . __FUNCTION__,
            'answer'   => '',
            'is_faq'   => 0,
            'users_id' => $glpi_user,
        ]);
        $parent_id = $parent->getID();

        $child = $this->createItem(KnowbaseItem::class, [
            'name'     => 'Leaf child ' . __FUNCTION__,
            'answer'   => '',
            'is_faq'   => 0,
            'users_id' => $glpi_user,
            '_parents' => [$parent_id],
        ]);
        $child_id = $child->getID();

        // Non-admin central user, unrelated to the articles.
        $this->login('normal', 'normal');

        // Grant the child directly to this user (so the child shows in the list),
        // while the parent remains non-viewable.
        (new KnowbaseItem_User())->add([
            'knowbaseitems_id' => $child_id,
            'users_id'         => Session::getLoginUserID(),
        ]);

        $child_obj = new KnowbaseItem();
        $this->assertTrue($child_obj->getFromDB($child_id));
        $this->assertTrue($child_obj->canViewItem(), 'child must be viewable for this test');
        $parent_obj = new KnowbaseItem();
        $this->assertTrue($parent_obj->getFromDB($parent_id));
        $this->assertFalse($parent_obj->canViewItem(), 'parent must NOT be viewable for this test');

        $reporting_level = \error_reporting(E_ALL); // be sure to report deprecations
        \ob_start();
        KnowbaseItem::showList(['start' => 0], 'browse');
        $output = (string) \ob_get_clean();
        \error_reporting($reporting_level);
        $this->hasPhpLogRecordThatContains('Called method is deprecated', LogLevel::INFO);

        // The child (visible) is listed, but the unviewable parent must not leak.
        $this->assertStringContainsString('Leaf child ' . __FUNCTION__, $output);
        $this->assertStringNotContainsString('Secret parent ' . __FUNCTION__, $output);
        $this->assertStringNotContainsString("data-parent-id='" . $parent_id . "'", $output);
    }

    /**
     * A viewable parent is rendered as a link to the parent article itself.
     *
     * It must NOT point at the search list with a `knowbaseitems_id_parent`
     * parameter: that parameter was only ever read by the tree-browse view,
     * which `KnowbaseItem` no longer implements, so such a link would land on
     * the unfiltered article list.
     */
    public function testShowListLinksParentToItsOwnForm(): void
    {
        $this->login();

        $parent = $this->createItem(KnowbaseItem::class, [
            'name'   => 'Visible parent ' . __FUNCTION__,
            'answer' => '',
        ]);
        $this->createItem(KnowbaseItem::class, [
            'name'     => 'Visible child ' . __FUNCTION__,
            'answer'   => '',
            '_parents' => [$parent->getID()],
        ]);

        $reporting_level = \error_reporting(E_ALL); // be sure to report deprecations
        \ob_start();
        KnowbaseItem::showList(['start' => 0], 'browse');
        $output = (string) \ob_get_clean();
        \error_reporting($reporting_level);
        $this->hasPhpLogRecordThatContains('Called method is deprecated', LogLevel::INFO);

        $this->assertStringContainsString('Visible child ' . __FUNCTION__, $output);
        $this->assertStringContainsString(
            "href='" . htmlescape(KnowbaseItem::getFormURLWithID($parent->getID())) . "'",
            $output
        );
        $this->assertStringNotContainsString('knowbaseitems_id_parent=', $output);
        $this->assertStringNotContainsString('forcetab=Knowbase', $output);
        // Guard against the assertions above passing on an empty parent cell.
        $this->assertStringContainsString(
            "data-parent-id='" . $parent->getID() . "'",
            $output
        );
    }

    public function testRootArticleExists(): void
    {
        // The root article is created by the installation process, thus the
        // configured id must always point to an existing article.
        $root_id = KnowbaseItem::getRootId();
        $this->assertGreaterThan(0, $root_id);

        $root = KnowbaseItem::getById($root_id);
        $this->assertInstanceOf(KnowbaseItem::class, $root);

        // It must be readable from any entity.
        $this->assertEquals(0, $root->fields['entities_id']);
        $this->assertEquals(1, $root->fields['is_recursive']);
    }

    public function testAllArticlesMenuLinkSkipsTheRootArticleRedirect(): void
    {
        // A bare `front/knowbaseitem.php` redirects to the root article, so the
        // link to the article list has to carry a parameter.
        $link = KnowbaseItem::getAdditionalMenuLinks()['all_articles'];

        $this->assertStringStartsWith(KnowbaseItem::getSearchURL(false) . '?', $link);
        $this->assertNotEmpty(parse_url($link, PHP_URL_QUERY));
    }

    public function testRootArticleIsAuthoredByTheSystemUser(): void
    {
        global $CFG_GLPI;

        $this->login();

        $root = new KnowbaseItem();
        $this->assertTrue($root->getFromDB(KnowbaseItem::getRootId()));

        // Created in the background: credited to the system user, else the
        // history and the last update info would report a deleted user.
        $this->assertSame((int) $CFG_GLPI['system_user'], (int) $root->fields['users_id']);
        $this->assertInstanceOf(User::class, User::getById((int) $root->fields['users_id']));
        $this->assertNotEquals(__('Deleted user'), $root->getLastUpdateInfo()->getAuthorName());
    }

    public function testRootArticleCannotBeDeleted(): void
    {
        // The root article belongs to the root entity: work from there, else the
        // entity check of `canDeleteItem()`/`canPurgeItem()` would be the one
        // refusing the action.
        $this->login();
        $this->setEntity(0, true);

        $root = new KnowbaseItem();
        $this->assertTrue($root->getFromDB(KnowbaseItem::getRootId()));
        $this->assertTrue($root->checkEntity());

        // Sanity check: the current user is allowed to delete a regular article
        // of the same entity.
        $other = $this->createItem(KnowbaseItem::class, [
            'name'         => 'Article ' . __FUNCTION__,
            'answer'       => '',
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);
        $this->assertTrue($other->can($other->getID(), DELETE));
        $this->assertTrue($other->can($other->getID(), PURGE));

        // Rights checks, on which every UI and API deletion path relies, refuse
        // the action for the root article.
        $this->assertFalse($root->canDeleteItem());
        $this->assertFalse($root->canPurgeItem());
        $this->assertFalse($root->can($root->getID(), DELETE));
        $this->assertFalse($root->can($root->getID(), PURGE));

        // The deletion itself is refused too, even when rights are not checked.
        $this->assertFalse($root->delete(['id' => $root->getID()]));
        $this->hasSessionMessages(ERROR, ['The root article of the knowledge base cannot be deleted.']);
        $this->assertFalse($root->delete(['id' => $root->getID()], true));
        $this->hasSessionMessages(ERROR, ['The root article of the knowledge base cannot be deleted.']);

        $this->assertTrue($root->getFromDB(KnowbaseItem::getRootId()));
    }

    public function testRootArticleDeleteActionIsNotOffered(): void
    {
        $this->login();
        $this->setEntity(0, true);

        $root = new KnowbaseItem();
        $this->assertTrue($root->getFromDB(KnowbaseItem::getRootId()));
        $this->assertNotContains(
            EditorActionType::DELETE_ARTICLE,
            $this->getAsideActionTypes($root),
        );

        // Sanity check: the action is offered for a regular article.
        $other = $this->createItem(KnowbaseItem::class, [
            'name'         => 'Article ' . __FUNCTION__,
            'answer'       => '',
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);
        $this->assertContains(
            EditorActionType::DELETE_ARTICLE,
            $this->getAsideActionTypes($other),
        );
    }

    /**
     * @return EditorActionType[]
     */
    private function getAsideActionTypes(KnowbaseItem $article): array
    {
        return array_map(
            static fn(EditorAction $action): EditorActionType => $action->type,
            array_filter(
                $article->getAsideActions(),
                static fn(object $action): bool => $action instanceof EditorAction,
            ),
        );
    }

    public function testRootArticleIsReadableWithoutVisibilityRules(): void
    {
        // A profile that can read the knowledge base but is not a KB admin, as
        // admins bypass every visibility check.
        $this->login('tech', 'tech');
        $this->assertFalse(Session::haveRight('knowbase', KnowbaseItem::KNOWBASEADMIN));

        $root_id = KnowbaseItem::getRootId();
        $root = new KnowbaseItem();
        $this->assertTrue($root->getFromDB($root_id));

        // Premise: the root article has no visibility rule whatsoever.
        $visibility_tables = [
            'glpi_entities_knowbaseitems',
            'glpi_groups_knowbaseitems',
            'glpi_knowbaseitems_profiles',
            'glpi_knowbaseitems_users',
        ];
        foreach ($visibility_tables as $table) {
            $this->assertEquals(0, countElementsInTable($table, ['knowbaseitems_id' => $root_id]));
        }

        // It is readable anyway, and listed among the visible articles.
        $this->assertTrue($root->canViewItem());
        $this->assertTrue($root->can($root_id, READ));
        $this->assertContains($root_id, $this->getVisibleArticleIds());
    }

    public function testRootArticleIsReadableByKnowledgeBaseAdmins(): void
    {
        $this->login();

        $other = $this->createItem(KnowbaseItem::class, [
            'name'     => 'Article ' . __FUNCTION__,
            'answer'   => '',
            // Authored by someone else, else the author shortcut would answer
            // instead of the rights check.
            'users_id' => getItemByTypeName('User', 'tech', true),
        ]);
        $root = new KnowbaseItem();
        $this->assertTrue($root->getFromDB(KnowbaseItem::getRootId()));

        // Knowledge base administrators bypass every visibility rule. The root
        // article has none, so it must not be the single article they are
        // refused, as `canUpdateItem()` already lets them edit it.
        $_SESSION['glpiactiveprofile']['knowbase'] = KnowbaseItem::KNOWBASEADMIN;
        $this->assertFalse(Session::haveRight('knowbase', READ));

        $this->assertTrue($other->canViewItem());
        $this->assertTrue($root->canViewItem());
    }

    public function testRootArticleIsNotPublishable(): void
    {
        $this->login();

        $root_id = KnowbaseItem::getRootId();
        $root = new KnowbaseItem();
        $this->assertTrue($root->getFromDB($root_id));
        $this->assertEquals(0, $root->fields['is_faq']);
        $this->assertEquals(0, $root->fields['show_in_service_catalog']);

        // Admitted to the FAQ by its id, never as a listed FAQ or catalog entry.
        $this->assertTrue($root->update([
            'id'                      => $root_id,
            'is_faq'                  => 1,
            'show_in_service_catalog' => 1,
        ]));
        $this->assertTrue($root->getFromDB($root_id));
        $this->assertEquals(0, $root->fields['is_faq']);
        $this->assertEquals(0, $root->fields['show_in_service_catalog']);

        // The action that would set the FAQ flag is not offered either, see
        // `testRootArticleHasNoVisibilityRelatedActions()` for the service
        // catalog one.
        $this->assertNotContains('Add to FAQ', $this->getAsideActionLabels($root));

        // Sanity check: a regular article can be published.
        $other = $this->createItem(KnowbaseItem::class, [
            'name'   => 'Article ' . __FUNCTION__,
            'answer' => '',
        ]);
        $this->assertContains('Add to FAQ', $this->getAsideActionLabels($other));
        $this->assertTrue($other->update([
            'id'                      => $other->getID(),
            'is_faq'                  => 1,
            'show_in_service_catalog' => 1,
        ]));
        $this->assertTrue($other->getFromDB($other->getID()));
        $this->assertEquals(1, $other->fields['is_faq']);
        $this->assertEquals(1, $other->fields['show_in_service_catalog']);
    }

    public function testFaqPublicationNeedsThePublishFaqRight(): void
    {
        // The article is authored by another user: the author bypass would otherwise let the tested user edit it without any visibility rule.
        $this->login();
        $article = $this->createItem(KnowbaseItem::class, [
            'name'     => 'Article ' . __FUNCTION__,
            'answer'   => '',
            'users_id' => getItemByTypeName(User::class, 'glpi', true),
        ]);
        $this->createItem(KnowbaseItem_User::class, [
            'knowbaseitems_id' => $article->getID(),
            'users_id'         => getItemByTypeName(User::class, 'tech', true),
        ]);

        $this->login('tech', 'tech');
        $this->assertTrue($article->getFromDB($article->getID()));

        // `UPDATE` alone does not publish in the FAQ.
        $_SESSION['glpiactiveprofile']['knowbase'] = READ | UPDATE;
        $this->assertTrue($article->canUpdateItem());
        $this->assertNotContains('Add to FAQ', $this->getAsideActionLabels($article));
        $this->assertTrue($article->update(['id' => $article->getID(), 'is_faq' => 1]));
        $this->assertTrue($article->getFromDB($article->getID()));
        $this->assertEquals(0, $article->fields['is_faq']);

        // `PUBLISHFAQ` does.
        $_SESSION['glpiactiveprofile']['knowbase'] = READ | UPDATE | KnowbaseItem::PUBLISHFAQ;
        $this->assertContains('Add to FAQ', $this->getAsideActionLabels($article));
        $this->assertTrue($article->update(['id' => $article->getID(), 'is_faq' => 1]));
        $this->assertTrue($article->getFromDB($article->getID()));
        $this->assertEquals(1, $article->fields['is_faq']);
    }

    /**
     * @return string[]
     */
    private function getAsideActionLabels(KnowbaseItem $article): array
    {
        return array_map(
            static fn(EditorAction $action): string => $action->label,
            array_filter(
                $article->getAsideActions(),
                static fn(object $action): bool => $action instanceof EditorAction,
            ),
        );
    }

    public function testRootArticleIsNotOfferedTheMoveAction(): void
    {
        $this->login();

        $root = new KnowbaseItem();
        $this->assertTrue($root->getFromDB(KnowbaseItem::getRootId()));
        $this->assertNotContains('Move', $this->getMovableAsideActionLabels($root));

        // Sanity check: the action is offered for a regular article.
        $other = $this->createItem(KnowbaseItem::class, [
            'name'   => 'Article ' . __FUNCTION__,
            'answer' => '',
        ]);
        $this->assertContains('Move', $this->getMovableAsideActionLabels($other));
    }

    /**
     * Unlike `getAsideActionLabels()`, asks for the occurrence-aware actions: "Move"
     * needs the aside row context and is never offered without it.
     *
     * @return string[]
     */
    private function getMovableAsideActionLabels(KnowbaseItem $article): array
    {
        return array_map(
            static fn(EditorAction $action): string => $action->label,
            array_filter(
                $article->getAsideActions(with_move: true),
                static fn(object $action): bool => $action instanceof EditorAction,
            ),
        );
    }

    public function testArticleCreatedWithoutParentIsAttachedToTheRoot(): void
    {
        $this->login();
        $root_id = KnowbaseItem::getRootId();

        // No parent given: the article joins the tree under the root article,
        // so it does not become a second root.
        $orphan = $this->createItem(KnowbaseItem::class, [
            'name'   => 'Orphan ' . __FUNCTION__,
            'answer' => '',
        ]);
        $this->assertSame([$root_id], $this->getParentIds($orphan->getID()));

        // An explicit parent is left alone.
        $child = $this->createItem(KnowbaseItem::class, [
            'name'     => 'Child ' . __FUNCTION__,
            'answer'   => '',
            '_parents' => [$orphan->getID()],
        ]);
        $this->assertSame([$orphan->getID()], $this->getParentIds($child->getID()));

        // The root article is the only one left without a parent.
        $parentless = (new KnowbaseItem())->find([
            'NOT' => [
                'id' => new QuerySubQuery([
                    'SELECT' => 'knowbaseitems_id',
                    'FROM'   => KnowbaseItem_KnowbaseItem::getTable(),
                ]),
            ],
        ]);
        $this->assertSame([$root_id], array_map('intval', array_column($parentless, 'id')));
    }

    public function testArticleUpdatedWithoutAnyParentIsAttachedToTheRoot(): void
    {
        $this->login();
        $root_id = KnowbaseItem::getRootId();

        $parent = $this->createItem(KnowbaseItem::class, [
            'name'   => 'Parent ' . __FUNCTION__,
            'answer' => '',
        ]);
        $child = $this->createItem(KnowbaseItem::class, [
            'name'     => 'Child ' . __FUNCTION__,
            'answer'   => '',
            '_parents' => [$parent->getID()],
        ]);
        $this->assertSame([$parent->getID()], $this->getParentIds($child->getID()));

        // An update that does not target the parents leaves them alone.
        $this->updateItem(KnowbaseItem::class, $child->getID(), [
            'name' => 'Renamed ' . __FUNCTION__,
        ]);
        $this->assertSame([$parent->getID()], $this->getParentIds($child->getID()));

        // Removing every parent would turn the article into a second root: it
        // is attached back to the root article instead.
        $this->updateItem(KnowbaseItem::class, $child->getID(), [
            '__parents_defined' => 1,
        ]);
        $this->assertSame([$root_id], $this->getParentIds($child->getID()));
    }

    public function testDeletingAnArticleIsRefusedWhenItWouldDetachAChild(): void
    {
        $this->login();
        $this->setEntity(0, true);

        $parent = $this->createItem(KnowbaseItem::class, [
            'name'         => 'Parent ' . __FUNCTION__,
            'answer'       => '',
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);
        $child = $this->createItem(KnowbaseItem::class, [
            'name'         => 'Only child ' . __FUNCTION__,
            'answer'       => '',
            'entities_id'  => 0,
            'is_recursive' => 1,
            '_parents'     => [$parent->getID()],
        ]);

        // Deletion rights are untouched: the refusal is about the tree, not
        // about what the user is allowed to do.
        $this->assertTrue($parent->canDeleteItem());
        $this->assertTrue($parent->canPurgeItem());

        // The action is still offered: the refusal is decided when it is used,
        // so that it never rests on what the page was rendered with.
        $this->assertContains(
            EditorActionType::DELETE_ARTICLE,
            $this->getAsideActionTypes($parent),
        );

        // Every deletion path goes through the model, which refuses.
        $expected_message = 'This article cannot be deleted because it contains sub-articles. They must be moved or deleted first.';
        $this->assertFalse($parent->delete(['id' => $parent->getID()]));
        $this->hasSessionMessages(ERROR, [$expected_message]);
        $this->assertFalse($parent->delete(['id' => $parent->getID()], true));
        $this->hasSessionMessages(ERROR, [$expected_message]);

        // Nothing moved: the child is still attached to its parent, and both
        // articles are still there.
        $this->assertTrue($parent->getFromDB($parent->getID()));
        $this->assertTrue($child->getFromDB($child->getID()));
        $this->assertSame([$parent->getID()], $this->getParentIds($child->getID()));
    }

    public function testDeletingAnArticleIsAllowedWhenItsChildrenHaveAnotherParent(): void
    {
        $this->login();
        $this->setEntity(0, true);

        $parent = $this->createItem(KnowbaseItem::class, [
            'name'         => 'Parent ' . __FUNCTION__,
            'answer'       => '',
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);
        $other_parent = $this->createItem(KnowbaseItem::class, [
            'name'         => 'Other parent ' . __FUNCTION__,
            'answer'       => '',
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);
        $shared_child = $this->createItem(KnowbaseItem::class, [
            'name'         => 'Shared child ' . __FUNCTION__,
            'answer'       => '',
            'entities_id'  => 0,
            'is_recursive' => 1,
            '_parents'     => [$parent->getID(), $other_parent->getID()],
        ]);

        // The child would not leave the tree, so nothing stands in the way.
        $this->assertTrue($parent->delete(['id' => $parent->getID()], true));

        // The child is left alone, under its remaining parent.
        $this->assertSame([$other_parent->getID()], $this->getParentIds($shared_child->getID()));
    }

    public function testDeletingChildlessArticleIsAllowed(): void
    {
        $this->login();
        $this->setEntity(0, true);

        $article = $this->createItem(KnowbaseItem::class, [
            'name'         => 'Article ' . __FUNCTION__,
            'answer'       => '',
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $this->assertTrue($article->delete(['id' => $article->getID()], true));
    }

    public function testAnArticleBecomesDeletableAsSoonAsItsLastChildIsGone(): void
    {
        $this->login();
        $this->setEntity(0, true);

        $parent = $this->createItem(KnowbaseItem::class, [
            'name'         => 'Parent ' . __FUNCTION__,
            'answer'       => '',
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);
        $child = $this->createItem(KnowbaseItem::class, [
            'name'         => 'Only child ' . __FUNCTION__,
            'answer'       => '',
            'entities_id'  => 0,
            'is_recursive' => 1,
            '_parents'     => [$parent->getID()],
        ]);

        $this->assertTrue($parent->hasChildrenWithoutOtherParent());
        $this->assertTrue($child->delete(['id' => $child->getID()], true));

        // No reload stands between the two deletions: the parent is a leaf now.
        $this->assertFalse($parent->hasChildrenWithoutOtherParent());
        $this->assertTrue($parent->delete(['id' => $parent->getID()], true));
    }

    /**
     * @return int[]
     */
    private function getParentIds(int $article_id): array
    {
        $links = (new KnowbaseItem_KnowbaseItem())->find([
            'knowbaseitems_id' => $article_id,
        ]);

        return array_map('intval', array_column($links, 'knowbaseitems_id_parent'));
    }

    public function testRootArticleIsEditableWithoutVisibilityRules(): void
    {
        // A profile that can update the knowledge base but is not a KB admin.
        $this->login('tech', 'tech');
        $this->assertFalse(Session::haveRight('knowbase', KnowbaseItem::KNOWBASEADMIN));
        $this->assertTrue(Session::haveRight('knowbase', UPDATE));

        $root_id = KnowbaseItem::getRootId();
        $root = new KnowbaseItem();
        $this->assertTrue($root->getFromDB($root_id));

        $this->assertTrue($root->canUpdateItem());
        $this->assertTrue($root->can($root_id, UPDATE));
    }

    public function testRootArticleHasNoVisibilityRelatedActions(): void
    {
        $this->login();

        $root = new KnowbaseItem();
        $this->assertTrue($root->getFromDB(KnowbaseItem::getRootId()));
        $labels = $this->getEditorActionLabels($root);

        // Visibility rules have no effect on the root article, and scheduling it
        // out of sight would leave the article tree headless. Publishing it to
        // the service catalog would expose the entry point of the knowledge base
        // as a piece of content, see `testRootArticleIsNotPublishable()`.
        $this->assertNotContains('Permissions', $labels);
        $this->assertNotContains('Schedule visibility', $labels);
        $this->assertNotContains('Service catalog', $labels);

        // The other actions of the same block are untouched.
        $this->assertContains('History', $labels);

        // Sanity check: a regular article offers all three.
        $other = $this->createItem(KnowbaseItem::class, [
            'name'   => 'Article ' . __FUNCTION__,
            'answer' => '',
        ]);
        $labels = $this->getEditorActionLabels($other);
        $this->assertContains('Permissions', $labels);
        $this->assertContains('Schedule visibility', $labels);
        $this->assertContains('Service catalog', $labels);
    }

    /**
     * Labels of the actions offered by the article editor's dots menu.
     *
     * @return string[]
     */
    private function getEditorActionLabels(KnowbaseItem $article): array
    {
        return array_map(
            static fn(EditorAction $action): string => $action->label,
            array_filter(
                $this->callPrivateMethod($article, 'getEditorActions'),
                static fn(object $action): bool => $action instanceof EditorAction,
            ),
        );
    }

    public function testRootArticleIsVisibleInTheFaqButIsNotAFaqArticle(): void
    {
        // A self-service user, allowed to read the FAQ but not the knowledge base.
        $this->login('post-only', 'postonly');
        $this->assertFalse(Session::haveRight('knowbase', READ));

        $root = new KnowbaseItem();
        $this->assertTrue($root->getFromDB(KnowbaseItem::getRootId()));

        // The root is the FAQ home page: `is_faq` stays 0.
        $this->assertEquals(0, $root->fields['is_faq']);
        $this->assertEquals(0, $root->fields['show_in_service_catalog']);

        // Admitted by id all the same, in the rights check and in the query.
        $this->assertTrue($root->canViewItem());
        $this->assertContains(KnowbaseItem::getRootId(), $this->getVisibleArticleIds());
    }

    public function testRootArticleDoesNotMakeItsChildrenVisible(): void
    {
        $glpi_user = getItemByTypeName('User', 'glpi', true);
        $this->login();
        $root_id = KnowbaseItem::getRootId();

        // Three articles authored by someone else and without any visibility rule
        // of their own: only inheritance can make them visible.
        $child_of_root = $this->createItem(KnowbaseItem::class, [
            'name'     => 'Child of root ' . __FUNCTION__,
            'answer'   => '',
            'users_id' => $glpi_user,
            '_parents' => [$root_id],
        ]);
        $visible_parent = $this->createItem(KnowbaseItem::class, [
            'name'     => 'Visible parent ' . __FUNCTION__,
            'answer'   => '',
            'users_id' => $glpi_user,
            '_parents' => [$root_id],
        ]);
        $child_of_visible = $this->createItem(KnowbaseItem::class, [
            'name'     => 'Child of visible parent ' . __FUNCTION__,
            'answer'   => '',
            'users_id' => $glpi_user,
            '_parents' => [$visible_parent->getID()],
        ]);

        $this->login('tech', 'tech');
        (new KnowbaseItem_User())->add([
            'knowbaseitems_id' => $visible_parent->getID(),
            'users_id'         => Session::getLoginUserID(),
        ]);

        $visible = $this->getVisibleArticleIds();
        $this->assertContains($root_id, $visible);

        // Inheriting from a regular ancestor still works...
        $this->assertContains($child_of_visible->getID(), $visible);

        // ... but the root article, being the ancestor of everything, never
        // grants access to its descendants.
        $this->assertNotContains($child_of_root->getID(), $visible);
        $this->assertFalse((new KnowbaseItem())->can($child_of_root->getID(), READ));
    }

    public function testVisibilityRulesSetOnTheRootArticleDoNotCascade(): void
    {
        $glpi_user = getItemByTypeName('User', 'glpi', true);
        $this->login();
        $root_id = KnowbaseItem::getRootId();

        $child_of_root = $this->createItem(KnowbaseItem::class, [
            'name'     => 'Child of root ' . __FUNCTION__,
            'answer'   => '',
            'users_id' => $glpi_user,
            '_parents' => [$root_id],
        ]);

        // An administrator may add visibility rules to the root article like to
        // any other one. Doing so must not open the whole knowledge base.
        $this->login('tech', 'tech');
        (new KnowbaseItem_User())->add([
            'knowbaseitems_id' => $root_id,
            'users_id'         => Session::getLoginUserID(),
        ]);

        $visible = $this->getVisibleArticleIds();
        $this->assertContains($root_id, $visible);
        $this->assertNotContains($child_of_root->getID(), $visible);
    }

    public function testVisibilityRulesSetOnTheRootArticleDoNotCascadeToDeeperArticles(): void
    {
        // Arrange: create an article below the root article, and a child below
        // it, and give visibility to the "tech" user of the root article.
        // The articles are authored by "glpi": the author bypass would
        // otherwise make them visible to "tech" without any visibility rule.
        $glpi_user = getItemByTypeName('User', 'glpi', true);
        $tech_user = getItemByTypeName('User', 'tech', true);
        $this->login();
        $root_id = KnowbaseItem::getRootId();

        $article = $this->createItem(KnowbaseItem::class, [
            'name'     => 'Article ' . __FUNCTION__,
            'answer'   => '',
            'users_id' => $glpi_user,
            '_parents' => [$root_id],
        ]);
        $child = $this->createItem(KnowbaseItem::class, [
            'name'     => 'Child ' . __FUNCTION__,
            'answer'   => '',
            'users_id' => $glpi_user,
            '_parents' => [$article->getID()],
        ]);
        $this->createItem(KnowbaseItem_User::class, [
            'knowbaseitems_id' => $root_id,
            'users_id'         => $tech_user,
        ]);

        // Act and assert: "tech" can view the root article, but not the articles
        // below it.
        $this->login('tech', 'tech');
        $this->assertFalse(
            Session::haveRight(KnowbaseItem::$rightname, KnowbaseItem::KNOWBASEADMIN)
        );

        $root = new KnowbaseItem();
        $this->assertTrue($root->getFromDB($root_id));
        $this->assertTrue($root->canViewItem());

        foreach ([$article, $child] as $hidden) {
            $hidden_obj = new KnowbaseItem();
            $this->assertTrue($hidden_obj->getFromDB($hidden->getID()));
            $this->assertFalse($hidden_obj->canViewItem());
        }
    }

    public function testListsAndRightsChecksAgreeOnInheritedVisibility(): void
    {
        // Arrange: create a tree with all the inheritance cases, and give
        // visibility to the "tech" user of the root article and of the "Shared"
        // article:
        //
        //   root
        //   ├── Shared
        //   │   └── Child of shared
        //   │       └── Grandchild of shared
        //   ├── Hidden
        //   │   ├── Child of hidden and shared (also below "Shared")
        //   │   └── Child of hidden
        //   └── Child of root
        //
        // The articles are authored by "glpi": the author bypass would
        // otherwise make them visible to "tech" without any visibility rule.
        $glpi_user = getItemByTypeName('User', 'glpi', true);
        $tech_user = getItemByTypeName('User', 'tech', true);
        $this->login();
        $root_id = KnowbaseItem::getRootId();

        $suffix = __FUNCTION__;
        $create = fn(string $name, array $parents): int => $this->createItem(KnowbaseItem::class, [
            'name'     => $name . ' ' . $suffix,
            'answer'   => '',
            'users_id' => $glpi_user,
            '_parents' => $parents,
        ])->getID();

        $shared              = $create('Shared', [$root_id]);
        $child_of_shared     = $create('Child of shared', [$shared]);
        $grandchild          = $create('Grandchild of shared', [$child_of_shared]);
        $hidden              = $create('Hidden', [$root_id]);
        $child_of_both       = $create('Child of hidden and shared', [$hidden, $shared]);
        $child_of_hidden     = $create('Child of hidden', [$hidden]);
        $child_of_root       = $create('Child of root', [$root_id]);

        foreach ([$root_id, $shared] as $article_id) {
            $this->createItem(KnowbaseItem_User::class, [
                'knowbaseitems_id' => $article_id,
                'users_id'         => $tech_user,
            ]);
        }

        // Act: get the articles visible for "tech" in the lists (SQL) and through
        // the rights checks (PHP).
        $this->login('tech', 'tech');
        $this->assertFalse(
            Session::haveRight(KnowbaseItem::$rightname, KnowbaseItem::KNOWBASEADMIN)
        );

        $articles = [
            $root_id,
            $shared,
            $child_of_shared,
            $grandchild,
            $hidden,
            $child_of_both,
            $child_of_hidden,
            $child_of_root,
        ];
        $visible_in_lists = array_values(
            array_intersect($articles, $this->getVisibleArticleIds())
        );
        $visible_in_rights_checks = array_values(array_filter(
            $articles,
            static fn(int $id): bool => (new KnowbaseItem())->can($id, READ)
        ));

        // Assert: both give the same articles, the expected ones.
        $expected = [$root_id, $shared, $child_of_shared, $grandchild, $child_of_both];
        $this->assertSame($expected, $visible_in_lists);
        $this->assertSame($expected, $visible_in_rights_checks);
    }

    /**
     * Ids of the articles the current user is allowed to see.
     *
     * @return int[]
     */
    private function getVisibleArticleIds(): array
    {
        global $DB;

        $criteria = array_merge(KnowbaseItem::getVisibilityCriteria(false), [
            'SELECT' => KnowbaseItem::getTableField('id'),
            'FROM'   => KnowbaseItem::getTable(),
        ]);

        return array_map(
            'intval',
            array_column(iterator_to_array($DB->request($criteria)), 'id'),
        );
    }

    public function testHasRoot(): void
    {
        global $CFG_GLPI;

        $this->assertTrue(KnowbaseItem::hasRoot());

        // Only a corrupted installation has no root article. The pages that can
        // do without one must be able to tell without catching an exception.
        $CFG_GLPI['root_knowbaseitems_id'] = 0;
        $this->assertFalse(KnowbaseItem::hasRoot());
    }

    /**
     * The helpdesk FAQ renders the same aside as the central knowledge base, so
     * a reader can jump between articles instead of going back to the list. It
     * lists only what is shared with them, and offers no way to author the tree.
     */
    public function testFaqAsideListsSharedArticlesOnlyAndCannotAuthorTheTree(): void
    {
        $glpi_user = getItemByTypeName("User", "glpi", true);
        $entity = $this->getTestRootEntity(only_id: true);

        $this->login();
        $shared = $this->createItem(KnowbaseItem::class, [
            'name'        => __FUNCTION__ . '_shared',
            'answer'      => '<p>Shared</p>',
            'is_faq'      => 1,
            'users_id'    => $glpi_user,
            'entities_id' => $entity,
        ]);
        $this->createItem(Entity_KnowbaseItem::class, [
            'knowbaseitems_id' => $shared->getID(),
            'entities_id'      => $entity,
            'is_recursive'     => 1,
        ]);
        // Not in the FAQ and shared with nobody: out of the helpdesk reader's reach.
        $private = $this->createItem(KnowbaseItem::class, [
            'name'        => __FUNCTION__ . '_private',
            'answer'      => '<p>Private</p>',
            'is_faq'      => 0,
            'users_id'    => $glpi_user,
            'entities_id' => $entity,
        ]);

        $this->login('post-only', 'postonly');

        $item = new KnowbaseItem();
        $this->assertTrue($item->getFromDB($shared->getID()));
        $html = (string) $item->getAsideContent();

        // The shared article is listed, and the aside knows it is the one being read.
        $this->assertStringContainsString(
            'data-glpi-kb-article-id="' . $shared->getID() . '"',
            $html,
        );
        $this->assertStringContainsString($shared->fields['name'], $html);
        $this->assertStringContainsString('data-glpi-kb-article-current', $html);

        // Navigation targets the FAQ page, not the central article form.
        $this->assertStringContainsString('/front/helpdesk.faq.php?id=' . $shared->getID(), $html);

        $this->assertStringNotContainsString(
            'data-glpi-kb-article-id="' . $private->getID() . '"',
            $html,
        );
        $this->assertStringNotContainsString($private->fields['name'], $html);

        // Search and favorites are part of the FAQ aside.
        $this->assertStringContainsString('data-glpi-kb-aside-search-input', $html);
        $this->assertStringContainsString('data-glpi-kb-aside-favorites', $html);

        // But nothing that restructures the knowledge base.
        $this->assertStringNotContainsString('data-glpi-kb-aside-category-add', $html);
        $this->assertStringNotContainsString('AsideDragController', $html);
    }

    public function testAsideTreeIsAuthoredFromTheCentralInterfaceOnly(): void
    {
        $this->login();
        $this->assertTrue(KnowbaseItem::canAuthorAsideTree());

        $this->login('post-only', 'postonly');
        $this->assertFalse(KnowbaseItem::canAuthorAsideTree());
    }

    /**
     * Anonymous readers lose the visibility `WHERE`, so the FAQ filter is all
     * that keeps a non-FAQ article out of their reach.
     */
    public function testAnonymousListRequestKeepsNonFaqArticlesOut(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $glpi_user = getItemByTypeName("User", "glpi", true);

        $this->login();
        $faq = $this->createItem(KnowbaseItem::class, [
            'name'     => __FUNCTION__ . '_faq',
            'answer'   => '<p>Public</p>',
            'is_faq'   => 1,
            'users_id' => $glpi_user,
        ]);
        $not_faq = $this->createItem(KnowbaseItem::class, [
            'name'     => __FUNCTION__ . '_not_faq',
            'answer'   => '<p>Internal runbook</p>',
            'is_faq'   => 0,
            'users_id' => $glpi_user,
        ]);
        // All the anonymous branch checks on its own.
        foreach ([$faq, $not_faq] as $item) {
            $this->createItem(Entity_KnowbaseItem::class, [
                'knowbaseitems_id' => $item->getID(),
                'entities_id'      => 0,
                'is_recursive'     => 1,
            ]);
        }

        $this->logOut();

        // `faq` is forced, not defaulted: a crafted `?faq=0` must not lift the filter.
        foreach ([[], ['faq' => 0], ['faq' => false]] as $params) {
            $ids = [];
            foreach ($DB->request(KnowbaseItem::getListRequest($params, 'browse')) as $row) {
                $ids[] = (int) $row['id'];
            }

            $this->assertContains($faq->getID(), $ids);
            $this->assertNotContains($not_faq->getID(), $ids);
        }
    }

    public function testDirectAccessHonoursThePublicationWindow(): void
    {
        global $CFG_GLPI;

        $this->login();
        $articles = [];
        foreach (
            [
                'expired' => [null, '-1 day'],
                'future'  => ['+1 day', null],
                'current' => ['-1 day', '+1 day'],
            ] as $key => [$begin, $end]
        ) {
            $articles[$key] = $this->createItem(KnowbaseItem::class, [
                'name'       => __FUNCTION__ . '_' . $key,
                'answer'     => '<p>Text</p>',
                'is_faq'     => 1,
                'users_id'   => getItemByTypeName(User::class, 'glpi', true),
                'begin_date' => $begin === null ? null : date('Y-m-d H:i:s', strtotime($begin)),
                'end_date'   => $end === null ? null : date('Y-m-d H:i:s', strtotime($end)),
            ]);
            $this->createItem(Entity_KnowbaseItem::class, [
                'knowbaseitems_id' => $articles[$key]->getID(),
                'entities_id'      => 0,
                'is_recursive'     => 1,
            ]);
        }

        // Fresh objects: `can()` does not reload the entity links added after `createItem()`.
        // KB admin keeps access to manage scheduled and expired articles.
        foreach ($articles as $article) {
            $this->assertTrue((new KnowbaseItem())->can($article->getID(), READ));
        }

        $expected = ['expired' => false, 'future' => false, 'current' => true];

        // A reader who is neither admin nor author gets the dates.
        $this->login('tech', 'tech');
        $_SESSION['glpiactiveprofile']['knowbase'] = READ;
        foreach ($expected as $key => $can_read) {
            $this->assertSame($can_read, (new KnowbaseItem())->can($articles[$key]->getID(), READ));
        }

        // An editor of the FAQ keeps access.
        $_SESSION['glpiactiveprofile']['knowbase'] = READ | KnowbaseItem::PUBLISHFAQ;
        foreach ($articles as $article) {
            $this->assertTrue((new KnowbaseItem())->can($article->getID(), READ));
        }

        $this->login('post-only', 'postonly');
        foreach ($expected as $key => $can_read) {
            $this->assertSame($can_read, (new KnowbaseItem())->can($articles[$key]->getID(), READ));
        }

        $this->logOut();
        $CFG_GLPI['use_public_faq'] = 1;
        foreach ($expected as $key => $can_read) {
            $this->assertSame($can_read, (new KnowbaseItem())->can($articles[$key]->getID(), READ));
        }
    }

    /**
     * Those endpoints all 403 outside the central interface, right or no right.
     */
    public function testAsideActionsOfferNoAuthoringOutsideTheCentralInterface(): void
    {
        $glpi_user = getItemByTypeName("User", "glpi", true);
        $entity = $this->getTestRootEntity(only_id: true);

        $this->login();
        $article = $this->createItem(KnowbaseItem::class, [
            'name'        => __FUNCTION__,
            'answer'      => '<p>Shared</p>',
            'is_faq'      => 1,
            'users_id'    => $glpi_user,
            'entities_id' => $entity,
        ]);
        $this->createItem(Entity_KnowbaseItem::class, [
            'knowbaseitems_id' => $article->getID(),
            'entities_id'      => $entity,
            'is_recursive'     => 1,
        ]);

        // A profile flipped to simplified keeps its rights value.
        $this->addRightToProfile(
            'Self-Service',
            'knowbase',
            KnowbaseItem::PUBLISHFAQ | KnowbaseItem::KNOWBASEADMIN | UPDATE | PURGE,
        );
        $this->login('post-only', 'postonly');

        $item = new KnowbaseItem();
        $this->assertTrue($item->getFromDB($article->getID()));

        $types = array_map(
            fn($action) => $action instanceof EditorAction ? $action->type : null,
            $item->getAsideActions(with_move: true),
        );

        $this->assertNotContains(EditorActionType::TOGGLE_VALUE, $types);
        $this->assertNotContains(EditorActionType::OPEN_MODAL, $types);
        $this->assertNotContains(EditorActionType::DELETE_ARTICLE, $types);

        $this->assertTrue($item->can($article->getID(), READ));
        $this->assertContains(EditorActionType::TOGGLE_FAVORITE, $types);
    }

    public function testGetRootIdFailIfNotConfigured(): void
    {
        global $CFG_GLPI;

        $CFG_GLPI['root_knowbaseitems_id'] = 0;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The knowledge base root article is not defined.');
        KnowbaseItem::getRootId();
    }

    /**
     * A FAQ reader opens the root, and so does an anonymous reader when the
     * public FAQ is enabled.
     */
    public function testRootArticleIsReadableByFaqReaders(): void
    {
        global $CFG_GLPI;

        $root_id = KnowbaseItem::getRootId();
        $root    = new KnowbaseItem();
        $this->assertTrue($root->getFromDB($root_id));

        // A helpdesk reader that holds READFAQ only.
        $this->login('post-only', 'postonly');
        $this->assertTrue($root->can($root_id, READ));

        $this->logOut();

        // An anonymous reader, public FAQ enabled.
        $CFG_GLPI['use_public_faq'] = true;
        try {
            $this->assertTrue($root->can($root_id, READ));
        } finally {
            $CFG_GLPI['use_public_faq'] = false;
        }

        // An anonymous reader, public FAQ disabled.
        $this->assertFalse($root->can($root_id, READ));
    }

    /**
     * Ids a browse list request returns for the current session.
     *
     * @return list<int>
     */
    private function getBrowseListRequestIds(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $ids = [];
        foreach ($DB->request(KnowbaseItem::getListRequest([], 'browse')) as $row) {
            $ids[] = (int) $row['id'];
        }

        return $ids;
    }

    /**
     * A child must not inherit the root's visibility: admission by id does
     * not cascade.
     */
    public function testRootVisibilityDoesNotCascadeToItsChildren(): void
    {
        global $CFG_GLPI;

        $glpi_user = getItemByTypeName(User::class, 'glpi', true);

        $this->login();
        $not_faq = $this->createItem(KnowbaseItem::class, [
            'name'     => __FUNCTION__ . '_not_faq',
            'answer'   => '<p>Internal runbook</p>',
            'is_faq'   => 0,
            'users_id' => $glpi_user,
        ]);
        $this->createItem(Entity_KnowbaseItem::class, [
            'knowbaseitems_id' => $not_faq->getID(),
            'entities_id'      => 0,
            'is_recursive'     => 1,
        ]);

        // `$not_faq` has no `_parents`, so it attaches to the root by default.
        $parents = array_map('intval', array_column(
            getAllDataFromTable(
                KnowbaseItem_KnowbaseItem::getTable(),
                ['knowbaseitems_id' => $not_faq->getID()]
            ),
            'knowbaseitems_id_parent'
        ));
        $this->assertSame([KnowbaseItem::getRootId()], $parents);

        // A logged-in FAQ reader must not get the non-FAQ child.
        $this->login('post-only', 'postonly');
        $this->assertNotContains($not_faq->getID(), $this->getBrowseListRequestIds());

        // An anonymous reader on a public FAQ must not get it either.
        $this->logOut();
        $CFG_GLPI['use_public_faq'] = true;
        try {
            $this->assertNotContains($not_faq->getID(), $this->getBrowseListRequestIds());
        } finally {
            $CFG_GLPI['use_public_faq'] = false;
        }
    }

    /**
     * A logged-in FAQ reader gets the root in a browse list request.
     */
    public function testRootArticleIsListedForLoggedInFaqReaders(): void
    {
        $this->login('post-only', 'postonly');

        $this->assertContains(KnowbaseItem::getRootId(), $this->getBrowseListRequestIds());
    }

    /**
     * An anonymous reader on a public FAQ gets the root, single and multi entity.
     */
    public function testRootArticleIsListedForAnonymousFaqReaders(): void
    {
        global $CFG_GLPI, $DB;

        $root_id = KnowbaseItem::getRootId();

        $this->logOut();
        $CFG_GLPI['use_public_faq'] = true;

        try {
            $this->assertContains($root_id, $this->getBrowseListRequestIds());

            $DB->delete(Entity::getTable(), ['id' => ['>', 0]]);
            $this->assertContains($root_id, $this->getBrowseListRequestIds());
        } finally {
            $CFG_GLPI['use_public_faq'] = false;
        }
    }

    public function testOnlyAdminsCanChooseTheAuthor(): void
    {
        $glpi_user = getItemByTypeName(User::class, 'glpi', true);
        $tech_user = getItemByTypeName(User::class, 'tech', true);
        $article = $this->createItem(KnowbaseItem::class, [
            'name'     => 'Article',
            'answer'   => 'Answer',
            'users_id' => $glpi_user,
        ]);

        $this->login('tech', 'tech');
        $_SESSION['glpiactiveprofile']['knowbase'] = READ | CREATE | UPDATE;

        // Update: the author is not changed.
        $kb = new KnowbaseItem();
        $this->assertTrue($kb->update(['id' => $article->getID(), 'users_id' => $tech_user]));
        $this->assertTrue($kb->getFromDB($article->getID()));
        $this->assertSame($glpi_user, $kb->fields['users_id']);

        // Add: the current user is the author.
        $kb = new KnowbaseItem();
        $id = $kb->add(['name' => 'Other', 'answer' => 'Answer', 'users_id' => $glpi_user]);
        $this->assertTrue($kb->getFromDB($id));
        $this->assertSame($tech_user, $kb->fields['users_id']);

        // A knowledge base admin can change the author.
        $_SESSION['glpiactiveprofile']['knowbase'] = READ | UPDATE | KnowbaseItem::KNOWBASEADMIN;
        $this->assertTrue($kb->update(['id' => $id, 'users_id' => $glpi_user]));
        $this->assertTrue($kb->getFromDB($id));
        $this->assertSame($glpi_user, $kb->fields['users_id']);
    }

    public function testCreateRightDoesNotPublishToFaq(): void
    {
        $this->login('tech', 'tech');
        $_SESSION['glpiactiveprofile']['knowbase'] = READ | CREATE;

        $kb = new KnowbaseItem();
        $id = $kb->add(['name' => 'Article', 'answer' => 'Answer', 'is_faq' => 1]);
        $this->assertTrue($kb->getFromDB($id));
        $this->assertSame(0, $kb->fields['is_faq']);
    }

    public function testCreateUnderUneditableParentIsDenied(): void
    {
        $this->login();
        $parent = $this->createItem(KnowbaseItem::class, [
            'name'        => 'Readable, not editable',
            'answer'      => '',
            'entities_id' => Session::getActiveEntity(),
        ]);
        $input = [
            'name'        => 'Child',
            'entities_id' => Session::getActiveEntity(),
            '_parents'    => [$parent->getID()],
        ];
        $this->assertTrue((new KnowbaseItem())->can(-1, CREATE, $input));

        // can() with the input is what the legacy API calls.
        $_SESSION['glpiactiveprofile']['knowbase'] = READ | CREATE;
        $this->assertFalse((new KnowbaseItem())->can(-1, CREATE, $input));

        $input['_parents'] = [KnowbaseItem::getRootId()];
        $this->assertTrue((new KnowbaseItem())->can(-1, CREATE, $input));
    }

    public function testCloneUnderUneditableParentIsDenied(): void
    {
        $this->login();
        // A FAQ article by someone else: not editable without PUBLISHFAQ.
        $parent = $this->createItem(KnowbaseItem::class, [
            'name'        => 'FAQ parent',
            'answer'      => '',
            'is_faq'      => 1,
            'users_id'    => getItemByTypeName(User::class, 'tech', true),
            'entities_id' => Session::getActiveEntity(),
        ]);
        $source = $this->createItem(KnowbaseItem::class, [
            'name'        => 'Source',
            'answer'      => '',
            'entities_id' => Session::getActiveEntity(),
            '_parents'    => [$parent->getID()],
        ]);

        $_SESSION['glpiactiveprofile']['knowbase'] = READ | CREATE | UPDATE;
        $this->assertFalse((new KnowbaseItem())->can($parent->getID(), UPDATE));

        $this->assertTrue($source->getFromDB($source->getID()));
        $this->assertFalse($source->clone());
        $this->hasSessionMessages(ERROR, ["You don&#039;t have permission to perform this action."]);
        $this->assertSame(1, countElementsInTable(KnowbaseItem_KnowbaseItem::getTable(), [
            'knowbaseitems_id_parent' => $parent->getID(),
        ]));
    }

    /**
     * A FAQ article with an illustration, readable by anonymous visitors when
     * the public FAQ is enabled.
     */
    private function createPublicFaqArticle(string $name): int
    {
        $this->login();
        $article = $this->createItem(KnowbaseItem::class, [
            'name'         => $name,
            'answer'       => '<p>Public</p>',
            'is_faq'       => 1,
            'users_id'     => getItemByTypeName(User::class, 'glpi', true),
            'entities_id'  => $this->getTestRootEntity(only_id: true),
            'illustration' => 'antivirus',
        ]);
        $this->createItem(Entity_KnowbaseItem::class, [
            'knowbaseitems_id' => $article->getID(),
            'entities_id'      => 0,
            'is_recursive'     => 1,
        ]);

        return $article->getID();
    }

    private function renderArticle(int $id): string
    {
        $item = new KnowbaseItem();
        $this->assertTrue($item->getFromDB($id));
        $html = $item->showFull(['display' => false]);
        $this->assertIsString($html);

        return $html;
    }

    public function testShowFullSendsNoEditorMarkupToReaders(): void
    {
        global $CFG_GLPI;

        $id = $this->createPublicFaqArticle(__FUNCTION__);

        $this->login();
        $html = $this->renderArticle($id);
        $this->assertStringContainsString('data-glpi-kb-translation-alert', $html);
        $this->assertStringContainsString('data-testid="illustration-picker-modal"', $html);
        $this->assertStringContainsString('documenttypelist_', $html);

        $this->login('post-only', 'postonly');
        $readers = ['post-only' => $this->renderArticle($id)];

        $this->resetSession();
        $CFG_GLPI['use_public_faq'] = true;
        try {
            $readers['anonymous'] = $this->renderArticle($id);
        } finally {
            $CFG_GLPI['use_public_faq'] = false;
        }

        foreach ($readers as $reader => $html) {
            $this->assertStringNotContainsString('data-glpi-kb-translation-alert', $html, $reader);
            $this->assertStringNotContainsString('data-glpi-illustration-picker', $html, $reader);
            $this->assertStringNotContainsString('documenttypelist_', $html, $reader);
            // The illustration itself is still shown.
            $this->assertStringContainsString('#antivirus"', $html, $reader);
        }
    }

    public function testAnonymousViewIsCountedOncePerSession(): void
    {
        global $CFG_GLPI;

        $id = $this->createPublicFaqArticle(__FUNCTION__);
        $views = function () use ($id): int {
            $item = new KnowbaseItem();
            $this->assertTrue($item->getFromDB($id));
            return (int) $item->fields['view'];
        };
        $initial = $views();

        $this->resetSession();
        $CFG_GLPI['use_public_faq'] = true;
        try {
            $this->renderArticle($id);
            $this->renderArticle($id);
        } finally {
            $CFG_GLPI['use_public_faq'] = false;
        }
        $this->assertSame($initial + 1, $views());

        // Logged-in readers still count on every view.
        $this->login('post-only', 'postonly');
        $this->renderArticle($id);
        $this->renderArticle($id);
        $this->assertSame($initial + 3, $views());
    }

    public function testAddWithEntityVisibilityEmptyChoice(): void
    {
        $this->login();

        $kb_empty = $this->createItem(KnowbaseItem::class, [
            'name'        => 'KB entity empty choice ' . $this->getUniqueString(),
            'answer'      => 'Content',
            '_visibility' => [
                '_type'        => 'Entity',
                'entities_id'  => -1,
                'is_recursive' => 0,
            ],
        ]);
        $this->assertSame([], Entity_KnowbaseItem::getEntities($kb_empty->getID()));

        $kb_root = $this->createItem(KnowbaseItem::class, [
            'name'        => 'KB root entity ' . $this->getUniqueString(),
            'answer'      => 'Content',
            '_visibility' => [
                '_type'        => 'Entity',
                'entities_id'  => 0,
                'is_recursive' => 0,
            ],
        ]);
        $entities = Entity_KnowbaseItem::getEntities($kb_root->getID());
        $this->assertArrayHasKey(0, $entities);
        $this->assertCount(1, $entities[0]);
    }

    public function testEntityDropdownEmptyChoiceAndRootEntityExclusion(): void
    {
        $this->login();
        $this->setEntity(0, true);

        // When Root entity (0) is not in 'used', both -1 ('-----') and 0 are selectable.
        $unused_result = Dropdown::getDropdownValue([
            'itemtype'            => Entity::class,
            'display_emptychoice' => false,
            'toadd'               => [-1 => Dropdown::EMPTY_VALUE],
            'used'                => [],
            'page'                => 1,
            'page_limit'          => 50,
            '_idor_token'         => Session::getNewIDORToken(Entity::class),
        ], false);

        $this->assertIsArray($unused_result);
        $unused_selectable_ids = array_column(
            array_filter(
                $unused_result['results'],
                static fn(array $entry): bool => !($entry['disabled'] ?? false)
            ),
            'id'
        );
        $this->assertContains(-1, $unused_selectable_ids);
        $this->assertContains(0, $unused_selectable_ids);

        // When Root entity (0) is in 'used', it may still appear as a disabled tree
        // header for child entities, but must not be selectable, while -1 remains selectable.
        $result = Dropdown::getDropdownValue([
            'itemtype'            => Entity::class,
            'display_emptychoice' => false,
            'toadd'               => [-1 => Dropdown::EMPTY_VALUE],
            'used'                => [0],
            'page'                => 1,
            'page_limit'          => 50,
            '_idor_token'         => Session::getNewIDORToken(Entity::class),
        ], false);

        $this->assertIsArray($result);
        $selectable_ids = array_column(
            array_filter(
                $result['results'],
                static fn(array $entry): bool => !($entry['disabled'] ?? false)
            ),
            'id'
        );
        $this->assertContains(-1, $selectable_ids);
        $this->assertNotContains(0, $selectable_ids);
    }

    public function testPermissionDropdownAndAddEntityValidation(): void
    {
        $this->login();
        $this->setEntity(0, true);

        $kb = $this->createItem(KnowbaseItem::class, [
            'name'         => 'KB permission controller ' . $this->getUniqueString(),
            'answer'       => 'Content',
            'entities_id'  => 0,
            'is_recursive' => 0,
        ]);

        // Add Root entity (0) via AddPermissionController
        $add_request = Request::create('/Knowbase/AddPermission', 'POST', [
            'knowbaseitems_id' => $kb->getID(),
            '_type'            => Entity::class,
            'entities_id'      => 0,
            'is_recursive'     => 0,
        ]);
        $add_response = (new AddPermissionController())->__invoke($add_request);
        $this->assertSame(200, $add_response->getStatusCode());
        $this->assertArrayHasKey(0, Entity_KnowbaseItem::getEntities($kb->getID()));

        // PermissionDropdownController should fall back to -1 empty choice (not '' -> 0)
        // when the active entity (0) is already in 'used'
        $dropdown_request = Request::create('/Knowbase/PermissionDropdown', 'POST', [
            'type'             => Entity::class,
            'right'            => 'knowbase',
            'knowbaseitems_id' => $kb->getID(),
        ]);
        $dropdown_html = (new PermissionDropdownController())->__invoke($dropdown_request)->getContent();
        $this->assertIsString($dropdown_html);
        $this->assertStringContainsString(Dropdown::EMPTY_VALUE, $dropdown_html);
        $this->assertStringContainsString('"-1":"' . Dropdown::EMPTY_VALUE . '"', $dropdown_html);
        $this->assertStringContainsString('"used":[0]', $dropdown_html);

        // Submitting empty dropdown values ("-----") must return 422 with an informative message
        $empty_cases = [
            ['_type' => Entity::class, 'entities_id' => -1, 'is_recursive' => 0],
            ['_type' => User::class, 'users_id' => 0],
            ['_type' => Group::class, 'groups_id' => 0, 'entities_id' => 0, 'is_recursive' => 0],
            ['_type' => Profile::class, 'profiles_id' => 0, 'entities_id' => 0, 'is_recursive' => 0],
        ];
        foreach ($empty_cases as $params) {
            $invalid_request = Request::create('/Knowbase/AddPermission', 'POST', [
                'knowbaseitems_id' => $kb->getID(),
                ...$params,
            ]);
            $invalid_response = (new AddPermissionController())->__invoke($invalid_request);
            $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $invalid_response->getStatusCode());
            $this->assertSame(
                ['message' => 'Please select an item to add'],
                json_decode((string) $invalid_response->getContent(), true)
            );
            $this->assertEmpty($_SESSION['MESSAGE_AFTER_REDIRECT'][ERROR] ?? []);
        }

        // Duplicate Group and Profile permissions (both entity-scoped and "No restriction")
        // must return 422 without leaking session error messages across requests.
        $group_id = $this->createItem(Group::class, ['name' => 'KB perm group ' . $this->getUniqueString()])->getID();
        $profile_id = getItemByTypeName(Profile::class, 'Admin', true);

        foreach (
            [
                [
                    '_type'        => Group::class,
                    'groups_id'    => $group_id,
                    'entities_id'  => 0,
                    'is_recursive' => 0,
                ],
                [
                    '_type'        => Group::class,
                    'groups_id'    => $group_id,
                    'entities_id'  => -1,
                    'is_recursive' => 0,
                ],
                [
                    '_type'        => Profile::class,
                    'profiles_id'  => $profile_id,
                    'entities_id'  => 0,
                    'is_recursive' => 0,
                ],
                [
                    '_type'        => Profile::class,
                    'profiles_id'  => $profile_id,
                    'entities_id'  => -1,
                    'is_recursive' => 0,
                ],
            ] as $payload
        ) {
            $first_request = Request::create('/Knowbase/AddPermission', 'POST', [
                'knowbaseitems_id' => $kb->getID(),
                ...$payload,
            ]);
            $this->assertSame(200, (new AddPermissionController())->__invoke($first_request)->getStatusCode());

            $dup_request = Request::create('/Knowbase/AddPermission', 'POST', [
                'knowbaseitems_id' => $kb->getID(),
                ...$payload,
            ]);
            $dup_response = (new AddPermissionController())->__invoke($dup_request);
            $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $dup_response->getStatusCode());
            $this->assertSame(
                ['message' => 'This target already exists for this article.'],
                json_decode((string) $dup_response->getContent(), true)
            );
            $this->assertEmpty($_SESSION['MESSAGE_AFTER_REDIRECT'][ERROR] ?? []);
        }
    }

    public function testLegacyUnrestrictedPermissionAndRootScope(): void
    {
        $this->login();
        $this->setEntity(0, true);

        $kb = $this->createItem(KnowbaseItem::class, [
            'name'        => 'KB permission scope ' . $this->getUniqueString(),
            'answer'      => 'Content',
            'entities_id' => 0,
        ]);
        $group = $this->createItem(Group::class, ['name' => 'KB perm group ' . $this->getUniqueString()]);

        foreach (
            [
                [Group::class, Group_KnowbaseItem::class, 'groups_id', $group->getID()],
                [Profile::class, KnowbaseItem_Profile::class, 'profiles_id', getItemByTypeName(Profile::class, 'Admin', true)],
            ] as [$type, $relation_type, $target_field, $target_id]
        ) {
            $this->createItem($relation_type, [
                'knowbaseitems_id'      => $kb->getID(),
                $target_field           => $target_id,
                'entities_id'           => 0,
                'no_entity_restriction' => 1,
            ]);

            $payload = [
                'knowbaseitems_id' => $kb->getID(),
                '_type'            => $type,
                $target_field      => $target_id,
            ];

            $controller = new AddPermissionController();
            $duplicate = $controller(Request::create('/Knowbase/AddPermission', 'POST', $payload + ['entities_id' => -1]));
            $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $duplicate->getStatusCode());
            $this->assertSame(
                ['message' => 'This target already exists for this article.'],
                json_decode((string) $duplicate->getContent(), true)
            );

            $root = $controller(Request::create('/Knowbase/AddPermission', 'POST', $payload + ['entities_id' => 0]));
            $this->assertSame(Response::HTTP_OK, $root->getStatusCode());
        }
    }
}
