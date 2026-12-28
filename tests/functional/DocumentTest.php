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

use DocumentCategory;
use Glpi\Form\AccessControl\ControlType\AllowList;
use Glpi\Form\AccessControl\ControlType\AllowListConfig;
use Glpi\Form\Destination\CommonITILField\EntityField;
use Glpi\Form\Destination\CommonITILField\EntityFieldConfig;
use Glpi\Form\Destination\CommonITILField\EntityFieldStrategy;
use Glpi\Form\Destination\CommonITILField\ITILActorFieldStrategy;
use Glpi\Form\Destination\CommonITILField\RequesterField;
use Glpi\Form\Destination\CommonITILField\RequesterFieldConfig;
use Glpi\Form\Form;
use Glpi\Form\Question;
use Glpi\Form\QuestionType\QuestionTypeFile;
use Glpi\Form\QuestionType\QuestionTypeItem;
use Glpi\Form\QuestionType\QuestionTypeLongText;
use Glpi\Form\QuestionType\QuestionTypeRequester;
use Glpi\Tests\DbTestCase;
use Glpi\Tests\FormBuilder;
use Glpi\Tests\FormTesterTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Profile;
use User;

use function Safe\json_encode;

/* Test for inc/document.class.php */

class DocumentTest extends DbTestCase
{
    use FormTesterTrait;

    public static function canApplyOnProvider()
    {
        return [
            [
                'item'   => new \DeviceBattery(),
                'can'    => true,
            ], [
                'item'   => 'DeviceBattery',
                'can'    => true,
            ], [
                'item'   => 'Item_DeviceBattery',
                'can'    => true,
            ], [
                'item'   => 'Computer',
                'can'    => true,
            ], [
                'item'   => new \Ticket(),
                'can'    => true,
            ], [
                'item'   => 'Config',
                'can'    => false,
            ], [
                'item'   => 'Item_Plug',
                'can'    => false,
            ],
        ];
    }

    #[DataProvider('canApplyOnProvider')]
    public function testCanApplyOn($item, $can)
    {
        $doc = new \Document();
        $this->assertSame(
            $can,
            $doc->canApplyOn($item)
        );
    }

    public function testGetItemtypesThatCanHave()
    {
        global $CFG_GLPI;

        $doc = new \Document();
        $itemtypes_doc = $doc->getItemtypesThatCanHave();

        $item_device_types = [];
        foreach ($CFG_GLPI['device_types'] as $device_type) {
            $item_device_types[] = $device_type::getItem_DeviceType();
        }
        $itemtypes = array_merge(
            $CFG_GLPI['document_types'],
            $CFG_GLPI['device_types'],
            $item_device_types,
        );

        $this->assertEquals(count($itemtypes_doc), count($itemtypes));
        foreach ($itemtypes as $itemtype) {
            $this->assertContains($itemtype, $itemtypes_doc);
        }
    }

    public function testDefineTabs()
    {
        $expected = [
            'Document$main'   => "Document",
            'Document_Item$1' => "Associated items",
            'Document_Item$2' => "Documents",
        ];
        $doc = new \Document();
        $tabs = array_map('strip_tags', $doc->defineTabs());
        $this->assertSame($expected, $tabs);
    }

    public function testPrepareInputForAdd()
    {
        // filename/mime are set by GLPI from the uploaded file, never kept from client input.
        $input = [
            'name'       => 'A_name.pdf',
            'filename'   => 'A_name.pdf',
            'mime'       => 'text/html',
        ];

        $doc = new \Document();
        $prepare = $doc->prepareInputForAdd($input);
        $this->assertArrayHasKey('tag', $prepare);
        $this->assertArrayNotHasKey('filename', $prepare);
        $this->assertArrayNotHasKey('mime', $prepare);
        $this->assertArrayHasKey('name', $prepare);
        $this->assertSame('A_name.pdf', $prepare['name']);
        $this->assertCount(2, $prepare);

        $this->login();
        $uid = getItemByTypeName('User', TU_USER, true);
        $prepare = $doc->prepareInputForAdd($input);
        $this->assertArrayHasKey('users_id', $prepare);
        $this->assertArrayHasKey('tag', $prepare);
        $this->assertArrayNotHasKey('filename', $prepare);
        $this->assertArrayNotHasKey('mime', $prepare);
        $this->assertArrayHasKey('name', $prepare);
        $this->assertSame($uid, $prepare['users_id']);
        $this->assertCount(3, $prepare);

        $item = new \Computer();
        $cid = $item->add([
            'name'         => 'Documented Computer',
            'entities_id'  => 0,
        ]);
        $this->assertGreaterThan(0, $cid);

        $input['itemtype'] = $item->getType();
        $input['items_id'] = $cid;

        //will fail because document has not been uploaded
        $this->assertFalse($doc->prepareInputForAdd($input));

        $mdoc = $this->getMockBuilder(\Document::class)
            ->onlyMethods(['moveUploadedDocument'])
            ->getMock();
        $mdoc->method('moveUploadedDocument')->willReturn(true);
        $input['upload_file'] = 'filename.ext';

        $prepare = $mdoc->prepareInputForAdd($input);
        $this->assertArrayHasKey('users_id', $prepare);
        $this->assertArrayHasKey('tag', $prepare);
        $this->assertArrayHasKey('itemtype', $prepare);
        $this->assertArrayHasKey('items_id', $prepare);
        // The mock does not move a real file, so filename stays unset (the client value is dropped).
        $this->assertArrayNotHasKey('filename', $prepare);
        $this->assertArrayHasKey('name', $prepare);
        $this->assertSame($uid, $prepare['users_id']);
        $this->assertSame('Computer', $prepare['itemtype']);
        $this->assertSame($cid, $prepare['items_id']);
        $this->assertSame('A_name.pdf', $prepare['name']);
        $this->assertCount(5, $prepare);
    }

    public function testPrepareInputForAddIgnoreBlacklistedFields(): void
    {
        $_ignored = 'should_be_ignored';
        $input = [
            'name'              => 'legit name',
            'filename'          => "evil\r\n.html",
            'mime'              => 'text/html',
            'filepath'          => $_ignored,
            'sha1sum'           => $_ignored,
            'current_filename'  => $_ignored,
            'current_filepath'  => $_ignored,
        ];
        $prepare = (new \Document())->prepareInputForAdd($input);

        $this->assertArrayNotHasKey('filename', $prepare);
        $this->assertArrayNotHasKey('mime', $prepare);
        $this->assertArrayNotHasKey('filepath', $prepare);
        $this->assertArrayNotHasKey('sha1sum', $prepare);
        $this->assertArrayNotHasKey('current_filename', $prepare);
        $this->assertArrayNotHasKey('current_filepath', $prepare);
    }

    /**
     * Ensure filepath and sha1sum are not updated by prepareInputForUpdate, even if they are present in the input.
     */
    public function testPrepareInputForUpdateIgnoreBlacklistedFields(): void
    {
        $_ignored = 'should_be_ignored';
        $input = ['name' => 'legit name', 'filepath' => $_ignored, 'sha1sum' =>  $_ignored];

        $doc_id = (new \Document())->add(['name' => 'le document']);
        $prepare = (new \Document())->prepareInputForUpdate($input + ['id' => $doc_id]);

        $this->assertArrayNotHasKey('filepath', $prepare);
        $this->assertArrayNotHasKey('sha1sum', $prepare);
    }

    public function testPrepareInputForUpdateIgnoreBlacklistedFieldsWithUpload(): void
    {
        $this->login();

        // Create a document with a mocked file upload
        $mdoc = $this->getMockBuilder(\Document::class)
            ->onlyMethods(['moveUploadedDocument'])
            ->getMock();
        $mdoc->method('moveUploadedDocument')->willReturn(true);

        $doc_id = $mdoc->add([
            'name'        => 'test document with upload',
            'upload_file' => 'filename.txt',
        ]);
        $this->assertGreaterThan(0, $doc_id);

        // Read back the stored values right after the upload-add
        $doc = new \Document();
        $this->assertTrue($doc->getFromDB($doc_id));
        $original_filepath = $doc->fields['filepath'];
        $original_sha1sum  = $doc->fields['sha1sum'];

        // Attempt to update the document with blacklisted fields
        $_fake = 'should_be_ignored';
        $doc->update([
            'id'       => $doc_id,
            'name'     => 'updated name',
            'filepath' => $_fake,
            'sha1sum'  => $_fake,
        ]);

        // Re-read from DB and verify blacklisted fields were NOT overwritten
        $doc_after = new \Document();
        $this->assertTrue($doc_after->getFromDB($doc_id));

        $this->assertNotSame($_fake, $doc_after->fields['filepath']);
        $this->assertNotSame($_fake, $doc_after->fields['sha1sum']);

        // Values must be identical to what they were right after the upload
        $this->assertSame($original_filepath, $doc_after->fields['filepath']);
        $this->assertSame($original_sha1sum, $doc_after->fields['sha1sum']);

        // Non-blacklisted field must have been updated correctly
        $this->assertSame('updated name', $doc_after->fields['name']);
    }

    /** Cannot work without a real document uploaded.
     *  Mock would be a solution but GLPI will try to use
     *  a table based on mocked class name, this is wrong.
     * public function testPost_addItem() {
     * $this->login();
     * $item = new \Computer();
     * $cid = (int)$item->add([
     * 'name'         => 'Documented Computer',
     * 'entities_id'  => 0
     * ]);
     * $this->assertGreaterThan(0, $cid);
     *
     * $mdoc = new \mock\Document();
     * $this->calling($mdoc)->moveUploadedDocument = true;
     * $input['upload_file'] = 'filename.ext';
     * $input['itemtype'] = $item->getType();
     * $input['items_id'] = $cid;
     *
     * $docid = (int)$mdoc->add($input);
     * $this->assertGreaterThan(0, $docid);
     *
     * $doc_item = new \Document_Item();
     * $this->assertTrue($doc_item->getFromDBByCrit(['documents_id' => $docid]));
     *
     * $this->assertSame(Computer::class, $doc_item->fields['itemtype']);
     * $this->assertEquals($cid, $doc_item->fields['items_id']);
     * }*/


    /**
     * Test case for the testPost_addItem method.
     *
     * This method tests the functionality of adding a document to a ticket and the subsequent status changes.
     * Specifically, it verifies the following scenarios:
     *
     * 1. When a document is added to a ticket in WAITING status without any assigned user,
     *    the status of the ticket changes to INCOMING.
     *
     * 2. When a document is added to a ticket in WAITING status with an assigned user,
     *    the status of the ticket changes to ASSIGNED.
     *
     * Note: The ticket status does not change to ASSIGNED in the first scenario
     * because there is no user assigned to the ticket.
     */
    public function testPost_addItem()
    {
        // Login with the user.
        $this->login();

        // Create a new ticket.
        $item = new \Ticket();
        $cid = (int) $item->add([
            'name'         => 'Documented Ticket',
            'entities_id'  => 0,
            'content'      => 'Ticket content',
            'status'       => \Ticket::WAITING,
        ]);

        // Verify that the ticket is successfully added to the database.
        $this->assertGreaterThan(0, $cid);


        // Add a user as requester of the ticket.
        $ticket_user = new \Ticket_User();
        $this->assertGreaterThan(
            0,
            $ticket_user->add([
                'tickets_id' => $cid,
                'users_id'   => getItemByTypeName('User', TU_USER, true),
                'type'       => \CommonITILActor::REQUESTER,
            ])
        );


        // Create a second test user.
        $user = new User();
        $uid = $user->add([
            'name'         => 'test_user2',
            'realname'     => 'Test User',
            'firstname'    => 'Test',
            'password'     => 'test',
            'is_active'    => 1,
            'is_deleted'   => 0,
            'authtype'     => 1,
            'profiles_id'  => 0,
            'entities_id'  => 0,
            'usercategories_id' => 1,
        ]);
        $this->assertGreaterThan(0, $uid);

        // Create a document stub.
        $mdoc = $this->getMockBuilder(\Document::class)
            ->onlyMethods(['moveUploadedDocument'])
            ->getMock();
        $mdoc->method('moveUploadedDocument')->willReturn(true);

        $input['upload_file'] = 'filename.ext';
        $input['itemtype'] = $item->getType();
        $input['items_id'] = $cid;
        $input['documentcategories_id'] = 1;

        $docid = $mdoc->add($input);
        $this->assertGreaterThan(0, $docid);

        // Refresh the ticket.
        $this->assertTrue($item->getFromDB($cid));

        $doc_item = new \Document_Item();
        $this->assertTrue($doc_item->getFromDBByCrit(['documents_id' => $docid]));

        // Verify that the ticket and document item are linked.
        $this->assertSame(\Ticket::getType(), $doc_item->fields['itemtype']);
        $this->assertEquals($doc_item->fields['items_id'], $cid);

        /**
         * Verify that when a document is added to a ticket in WAITING status
         * without any assigned user, the status of the ticket changes to INCOMING.
         */
        $this->assertEquals(\Ticket::INCOMING, $item->fields['status']);

        // Assign the second user to the ticket.
        $ticket_user = new \Ticket_User();
        $this->assertGreaterThan(
            0,
            $ticket_user->add([
                'tickets_id' => $cid,
                'users_id'   => $uid,
                'type'       => \CommonITILActor::ASSIGN,
            ])
        );

        // Update the ticket status to WAITING.
        $item->update([
            'id'     => $cid,
            'status' => \Ticket::WAITING,
        ]);
        $this->assertEquals(\Ticket::WAITING, $item->fields['status']);

        // Add another document to the ticket.
        $docid = $mdoc->add($input);
        $this->assertGreaterThan(0, $docid);

        // Refresh the ticket.
        $this->assertTrue($item->getFromDB($cid));

        /**
         * Verify that when a document is added to a ticket in WAITING status
         * with an assigned user, the status of the ticket changes to ASSIGNED.
         */
        $this->assertEquals(\Ticket::ASSIGNED, $item->fields['status']);
    }

    public static function validDocProvider()
    {
        return [
            [
                'filename'  => 'myfile.png',
                'expected'  => 'PNG',
            ], [
                'filename'  => 'myfile.dOcX',
                'expected'  => 'DOCX',
            ], [
                'filename'  => 'myfile.notknown',
                'expected'  => '',
            ],
        ];
    }

    #[DataProvider('validDocProvider')]
    public function testIsValidDoc($filename, $expected)
    {
        $this->assertSame($expected, \Document::isValidDoc($filename));
    }

    public function testIsValidDocRegexp()
    {
        $doctype = new \DocumentType();
        $this->assertGreaterThan(
            0,
            $doctype->add([
                'name'   => 'Type test',
                'ext'    => '/[0-9]{4}/',
            ])
        );

        $this->assertSame('1234', \Document::isValidDoc('myfile.1234'));
        $this->assertSame('', \Document::isValidDoc('myfile.123'));
        $this->assertSame('9645', \Document::isValidDoc('myfile.9645'));
        $this->assertSame('', \Document::isValidDoc('myfile.abcde'));
    }

    public function testGetImageTag()
    {
        $this->assertSame('#datag#', \Document::getImageTag('datag'));
    }

    public static function isImageProvider()
    {
        return [
            [__FILE__, false],
            [__DIR__ . '/../../tests/fixtures/images/blank.bmp', true],
            [__DIR__ . '/../../tests/fixtures/images/blank.jpg', true],
            [__DIR__ . '/../../tests/fixtures/images/blank.JPEG', true],
            [__DIR__ . '/../../tests/fixtures/images/blank.webp', true],
            [__DIR__ . '/../../tests/fixtures/images/empty.gif', true],
            [__DIR__ . '/../../tests/fixtures/images/empty.png', true],
            [__DIR__ . "/../../tests/fixtures/images/fake_gif.php", false],
            [__DIR__ . "/../../tests/fixtures/images/notanimage.php", false],
            [__DIR__ . '/../../tests/fixtures/images/readme.txt', false],
            [__DIR__ . '/../../tests/fixtures/images/this/file/does/no/exists.png', false],
        ];
    }

    #[DataProvider('isImageProvider')]
    public function testIsImage($file, $expected)
    {
        $this->assertSame($expected, \Document::isImage($file));
    }

    public function testMenuAddLinkRequiresDocumentCreateRight(): void
    {
        // --- arrange ---
        $this->login();
        $_SESSION['glpiactiveprofile'][\Document::$rightname] = READ | UPDATE;
        $_SESSION['glpiactiveprofile'][\ITILFollowup::$rightname] = \ITILFollowup::ADDMY;

        // --- act + assert ---
        $this->assertArrayNotHasKey('add', \Document::getMenuContent()['links']);

        $_SESSION['glpiactiveprofile'][\Document::$rightname] = READ | UPDATE | CREATE;
        $this->assertArrayHasKey('add', \Document::getMenuContent()['links']);
    }

    public function testCanCreateStandaloneDocumentRequiresDocumentRight(): void
    {
        $entity_id = $this->getTestRootEntity(true);
        $post_only_id = getItemByTypeName('User', 'post-only', true);

        $this->login();
        $closed_ticket = $this->createItem(\Ticket::class, [
            'name'                => __FUNCTION__ . ' closed',
            'content'             => __FUNCTION__,
            'entities_id'         => $entity_id,
            'status'              => \CommonITILObject::CLOSED,
            '_users_id_requester' => $post_only_id,
        ]);

        // post-only has the followup right but no document right
        $this->login('post-only', 'postonly');
        $this->assertFalse((bool) \Session::haveRight('document', CREATE));
        $this->assertTrue((bool) \Session::haveRight('followup', \ITILFollowup::ADDMY));

        $ticket = $this->createItem(\Ticket::class, [
            'name'                => __FUNCTION__,
            'content'             => __FUNCTION__,
            'entities_id'         => $entity_id,
            '_users_id_requester' => $post_only_id,
        ]);

        // A document attached to nothing is refused
        $doc = new \Document();
        $input = ['name' => 'standalone', 'entities_id' => $entity_id];
        $this->assertFalse($doc->can(-1, CREATE, $input));

        // The legacy `tickets_id` field links the document to nothing: refused as well
        $doc = new \Document();
        $input = ['name' => 'standalone', 'tickets_id' => $ticket->getID(), 'entities_id' => $entity_id];
        $this->assertFalse($doc->can(-1, CREATE, $input));

        // Attaching a document to its own ticket is still allowed (ticket "Documents" tab request)
        $doc = new \Document();
        $input = [
            'name'        => 'attached',
            'itemtype'    => \Ticket::class,
            'items_id'    => $ticket->getID(),
            'tickets_id'  => $ticket->getID(),
            'entities_id' => $entity_id,
        ];
        $this->assertTrue($doc->can(-1, CREATE, $input));

        // ... but not to its own closed ticket
        $doc = new \Document();
        $input = [
            'name'        => 'attached',
            'itemtype'    => \Ticket::class,
            'items_id'    => $closed_ticket->getID(),
            'entities_id' => $entity_id,
        ];
        $this->assertFalse($doc->can(-1, CREATE, $input));
        $doc = new \Document();
        $input = ['name' => 'standalone', 'tickets_id' => $closed_ticket->getID(), 'entities_id' => $entity_id];
        $this->assertFalse($doc->can(-1, CREATE, $input));

        // A profile with the document right can still create a standalone document
        $this->login('tech', 'tech');
        $this->assertTrue((bool) \Session::haveRight('document', CREATE));
        $doc = new \Document();
        $input = ['name' => 'standalone', 'entities_id' => $entity_id];
        $this->assertTrue($doc->can(-1, CREATE, $input));
    }

    /**
     * Check visibility of documents files that are not attached to anything.
     */
    public function testCanViewDocumentFile()
    {

        $document = new \Document();
        $this->assertGreaterThan(
            0,
            $document->add([
                'name'     => 'basic document',
                'filename' => 'doc.xls',
                'users_id' => '2', // user "glpi"
            ])
        );

        // glpi can see all documents
        $this->login('glpi', 'glpi');
        $this->assertTrue($document->canViewFile());

        // tech can see all documents
        $this->login('tech', 'tech');
        $this->assertTrue($document->canViewFile());

        // normal can see all documents
        $this->login('normal', 'normal');
        $this->assertTrue($document->canViewFile());

        // post-only cannot see all documents
        $this->login('post-only', 'postonly');
        $this->assertFalse($document->canViewFile());

        // post-only can see its own documents
        $this->login('post-only', 'postonly');
        $this->assertFalse($document->canViewFile([
            'itemtype' => 'not_a_class',
            'items_id' => 'not an id',
        ]));
        $this->assertTrue(
            $document->update(
                [
                    'id'       => $document->getID(),
                    'users_id' => \Session::getLoginUserID(),
                ]
            )
        );
        $this->assertTrue($document->canViewFile());
    }

    /**
     * Check visibility of document attached to reminders.
     */
    public function testCanViewReminderFile()
    {

        $basicDocument = new \Document();
        $this->assertGreaterThan(
            0,
            $basicDocument->add([
                'name'     => 'basic document',
                'filename' => 'doc.xls',
                'users_id' => '2', // user "glpi"
            ])
        );

        $inlinedDocument = new \Document();
        $this->assertGreaterThan(
            0,
            $inlinedDocument->add([
                'name'     => 'inlined document',
                'filename' => 'inlined.png',
                'users_id' => '2', // user "glpi"
            ])
        );

        $this->login('post-only', 'postonly');

        // post-only cannot see documents only linked to someone else reminders
        $glpiReminder = new \Reminder();
        $this->assertGreaterThan(
            0,
            $glpiReminder->add([
                'name'     => 'Glpi reminder',
                'text'     => '<img src="/front/document.send.php?docid=' . $inlinedDocument->getID() . '" />',
                'users_id' => '2', // user "glpi"
            ])
        );

        $document_item = new \Document_Item();
        $this->assertGreaterThan(
            0,
            $document_item->add([
                'documents_id' => $basicDocument->getID(),
                'items_id'     => $glpiReminder->getID(),
                'itemtype'     => \Reminder::class,
            ])
        );

        $this->assertGreaterThan(
            0,
            $document_item->add([
                'documents_id' => $inlinedDocument->getID(),
                'items_id'     => $glpiReminder->getID(),
                'itemtype'     => \Reminder::class,
            ])
        );

        $this->assertFalse($basicDocument->canViewFile());
        $this->assertFalse($inlinedDocument->canViewFile());

        // post-only can see documents linked to its own reminders
        $myReminder = new \Reminder();
        $this->assertGreaterThan(
            0,
            $myReminder->add([
                'name'     => 'My reminder',
                'text'     => '<img src="/front/document.send.php?docid=' . $inlinedDocument->getID() . '" />',
                'users_id' => \Session::getLoginUserID(),
            ])
        );

        $document_item = new \Document_Item();
        $this->assertGreaterThan(
            0,
            $document_item->add([
                'documents_id' => $basicDocument->getID(),
                'items_id'     => $myReminder->getID(),
                'itemtype'     => \Reminder::class,
            ])
        );

        $this->assertGreaterThan(
            0,
            $document_item->add([
                'documents_id' => $inlinedDocument->getID(),
                'items_id'     => $myReminder->getID(),
                'itemtype'     => \Reminder::class,
            ])
        );

        $this->assertTrue($basicDocument->canViewFile());
        $this->assertTrue($inlinedDocument->canViewFile());
    }

    /**
     * Check visibility of document attached to KB items.
     */
    public function testCanViewKnowbaseItemFile()
    {
        global $CFG_GLPI;

        $basicDocument = new \Document();
        $this->assertGreaterThan(
            0,
            $basicDocument->add([
                'name'     => 'basic document',
                'filename' => 'doc.xls',
                'users_id' => '2', // user "glpi"
            ])
        );

        $inlinedDocument = new \Document();
        $this->assertGreaterThan(
            0,
            $inlinedDocument->add([
                'name'     => 'inlined document',
                'filename' => 'inlined.png',
                'users_id' => '2', // user "glpi"
            ])
        );

        $unrelatedDocument = new \Document();
        $this->assertGreaterThan(
            0,
            $unrelatedDocument->add([
                'name'     => 'unrelated document',
                'filename' => 'unrelated.png',
                'users_id' => '2', // user "glpi"
            ])
        );

        $kbItem = new \KnowbaseItem();
        $this->assertGreaterThan(
            0,
            $kbItem->add([
                'name'     => 'Generic KB item',
                'answer'   => '<img src="/front/document.send.php?docid=' . $inlinedDocument->getID() . '" />',
                'users_id' => '2', // user "glpi"
            ])
        );

        $document_item = new \Document_Item();
        $this->assertGreaterThan(
            0,
            $document_item->add([
                'documents_id' => $basicDocument->getID(),
                'items_id'     => $kbItem->getID(),
                'itemtype'     => \KnowbaseItem::class,
                'users_id'     => getItemByTypeName('User', 'normal', true),
            ])
        );

        $this->assertGreaterThan(
            0,
            $document_item->add([
                'documents_id' => $inlinedDocument->getID(),
                'items_id'     => $kbItem->getID(),
                'itemtype'     => \KnowbaseItem::class,
                'users_id'     => getItemByTypeName('User', 'normal', true),
            ])
        );

        $this->assertGreaterThan(
            0,
            $document_item->add([
                'documents_id' => $unrelatedDocument->getID(),
                'items_id'     => \getItemByTypeName(\Computer::class, '_test_pc01', true),
                'itemtype'     => \Computer::class,
                'users_id'     => getItemByTypeName('User', 'normal', true),
            ])
        );

        // anonymous cannot see documents if not linked to FAQ items
        $this->assertFalse($basicDocument->canViewFile());
        $this->assertFalse($inlinedDocument->canViewFile());
        $this->assertFalse($unrelatedDocument->canViewFile());

        // anonymous cannot see documents linked to FAQ items if public FAQ is not active
        $CFG_GLPI['use_public_faq'] = 0;

        $this->assertTrue(
            $kbItem->update(
                [
                    'id'     => $kbItem->getID(),
                    'is_faq' => true,
                ]
            )
        );

        // faq items in multiple entity mode need to be set in root entity +recursive to be viewed
        $entity_kbitems = new \Entity_KnowbaseItem();
        $ent_kb_id = $entity_kbitems->add([
            'knowbaseitems_id' => $kbItem->getID(),
            'entities_id'      => 0,
            'is_recursive'     => 1,
        ]);
        $this->assertGreaterThan(0, $ent_kb_id);

        $this->assertFalse($basicDocument->canViewFile());
        $this->assertFalse($inlinedDocument->canViewFile());
        $this->assertFalse($unrelatedDocument->canViewFile());

        // anonymous can see documents linked to FAQ items when public FAQ is active
        $CFG_GLPI['use_public_faq'] = 1;

        $this->assertTrue($basicDocument->canViewFile());
        $this->assertTrue($inlinedDocument->canViewFile());
        $this->assertFalse($unrelatedDocument->canViewFile());

        $CFG_GLPI['use_public_faq'] = 0;

        // post-only can see documents linked to FAQ items
        $this->login('post-only', 'postonly');

        $this->assertTrue($basicDocument->canViewFile());
        $this->assertTrue($inlinedDocument->canViewFile());
        $this->assertFalse($unrelatedDocument->canViewFile());

        // post-only cannot see documents if not linked to FAQ items
        $this->assertTrue(
            $kbItem->update(
                [
                    'id'     => $kbItem->getID(),
                    'is_faq' => false,
                ]
            )
        );
        $this->assertTrue(
            $entity_kbitems->delete([
                'id' => $ent_kb_id,
            ])
        );

        $this->assertFalse($basicDocument->canViewFile());
        $this->assertFalse($inlinedDocument->canViewFile());
        $this->assertFalse($unrelatedDocument->canViewFile());

        // KB admin cannot see documents if not linked to FAQ items
        $this->login('tech', 'tech');
        $_SESSION["glpiactiveprofile"][\Document::$rightname] = 0; // remove rights on documents
        $_SESSION["glpiactiveprofile"][\KnowbaseItem::$rightname] = READ | \KnowbaseItem::KNOWBASEADMIN; // give KB admin rights

        $this->assertTrue($basicDocument->canViewFile());
        $this->assertTrue($inlinedDocument->canViewFile());
        $this->assertFalse($unrelatedDocument->canViewFile());
    }

    public function testCannotViewFileOfAnExpiredFaqItem(): void
    {
        global $CFG_GLPI;

        $this->login();
        $kb_item = $this->createItem(\KnowbaseItem::class, [
            'name'     => __FUNCTION__,
            'answer'   => '<p>Text</p>',
            'is_faq'   => 1,
            'users_id' => getItemByTypeName(User::class, 'glpi', true),
            'end_date' => date('Y-m-d H:i:s', strtotime('-1 day')),
        ]);
        $this->createItem(\Entity_KnowbaseItem::class, [
            'knowbaseitems_id' => $kb_item->getID(),
            'entities_id'      => 0,
            'is_recursive'     => 1,
        ]);
        $document = $this->createItem(\Document::class, [
            'name'     => __FUNCTION__,
            'filename' => 'doc.xls',
        ], ['filename']);
        $this->createItem(\Document_Item::class, [
            'documents_id' => $document->getID(),
            'items_id'     => $kb_item->getID(),
            'itemtype'     => \KnowbaseItem::class,
        ]);

        $this->login('post-only', 'postonly');
        $this->assertFalse($document->canViewFile());

        $this->logOut();
        $CFG_GLPI['use_public_faq'] = 1;
        $this->assertFalse($document->canViewFile());

        // Back in the publication window, the file is readable again.
        $this->login();
        $this->updateItem(\KnowbaseItem::class, $kb_item->getID(), ['end_date' => null]);
        $this->logOut();
        $this->assertTrue($document->canViewFile());
    }

    /**
     * Data provider for self::testCanViewItilFile().
     */
    public static function itilTypeProvider()
    {
        return [
            [
                'itemtype' => \Change::class,
            ],
            [
                'itemtype' => \Problem::class,
            ],
            [
                'itemtype' => \Ticket::class,
            ],
        ];
    }

    /**
     * Check visibility of document attached to ITIL objects.
     */
    #[DataProvider('itilTypeProvider')]
    public function testCanViewItilFile($itemtype)
    {

        $this->login('glpi', 'glpi'); // Login with glpi to prevent link to post-only

        $basicDocument = new \Document();
        $this->assertGreaterThan(
            0,
            $basicDocument->add([
                'name'     => 'basic document',
                'filename' => 'doc.xls',
                'users_id' => '2', // user "glpi"
            ])
        );

        $inlinedDocument = new \Document();
        $this->assertGreaterThan(
            0,
            $inlinedDocument->add([
                'name'     => 'inlined document',
                'filename' => 'inlined.png',
                'users_id' => '2', // user "glpi"
            ])
        );

        $item = new $itemtype();
        $fkey = $item->getForeignKeyField();

        $this->assertGreaterThan(
            0,
            $item->add([
                'name'     => 'New ' . $itemtype,
                'content'  => '<img src="/front/document.send.php?docid=' . $inlinedDocument->getID() . '" />',
            ])
        );

        $document_item = new \Document_Item();
        $this->assertGreaterThan(
            0,
            $document_item->add([
                'documents_id' => $basicDocument->getID(),
                'items_id'     => $item->getID(),
                'itemtype'     => $itemtype,
            ])
        );

        $this->assertGreaterThan(
            0,
            $document_item->add([
                'documents_id' => $inlinedDocument->getID(),
                'items_id'     => $item->getID(),
                'itemtype'     => $itemtype,
            ])
        );

        // post-only cannot see documents if not able to view ITIL (ITIL content)
        $this->login('post-only', 'postonly');
        $_SESSION["glpiactiveprofile"][$item::$rightname] = READ; // force READ write for tested ITIL type
        $this->assertFalse($basicDocument->canViewFile());
        $this->assertFalse($inlinedDocument->canViewFile());
        $this->assertFalse($basicDocument->canViewFile([$fkey => $item->getID()]));
        $this->assertFalse($inlinedDocument->canViewFile([$fkey => $item->getID()]));
        $this->assertFalse($basicDocument->canViewFile(['itemtype' => $item->getType(), 'items_id' => $item->getID()]));
        $this->assertFalse($inlinedDocument->canViewFile(['itemtype' => $item->getType(), 'items_id' => $item->getID()]));

        // post-only can see documents linked to its own ITIL (ITIL content)
        $itil_user_class = $itemtype . '_User';
        $itil_user = new $itil_user_class();
        $this->assertGreaterThan(
            0,
            $itil_user->add([
                $fkey      => $item->getID(),
                'type'     => \CommonITILActor::OBSERVER,
                'users_id' => \Session::getLoginUserID(),
            ])
        );

        $this->assertFalse($basicDocument->canViewFile()); // False without params
        $this->assertFalse($inlinedDocument->canViewFile()); // False without params
        $this->assertTrue($basicDocument->canViewFile([$fkey => $item->getID()]));
        $this->assertTrue($inlinedDocument->canViewFile([$fkey => $item->getID()]));
        $this->assertTrue($basicDocument->canViewFile(['itemtype' => $item->getType(), 'items_id' => $item->getID()]));
        $this->assertTrue($inlinedDocument->canViewFile(['itemtype' => $item->getType(), 'items_id' => $item->getID()]));
    }

    /**
     * Data provider for self::testCanViewTicketChildFile().
     */
    public static function ticketChildClassProvider()
    {
        return [
            [
                'itil_itemtype'  => \Change::class,
                'child_itemtype' => \ITILSolution::class,
            ],
            [
                'itil_itemtype'  => \Change::class,
                'child_itemtype' => \ChangeTask::class,
            ],
            [
                'itil_itemtype'  => \Change::class,
                'child_itemtype' => \ITILFollowup::class,
            ],
            [
                'itil_itemtype'  => \Problem::class,
                'child_itemtype' => \ITILSolution::class,
            ],
            [
                'itil_itemtype'  => \Problem::class,
                'child_itemtype' => \ProblemTask::class,
            ],
            [
                'itil_itemtype'  => \Problem::class,
                'child_itemtype' => \ITILFollowup::class,
            ],
            [
                'itil_itemtype'  => \Ticket::class,
                'child_itemtype' => \ITILSolution::class,
            ],
            [
                'itil_itemtype'  => \Ticket::class,
                'child_itemtype' => \TicketTask::class,
            ],
            [
                'itil_itemtype'  => \Ticket::class,
                'child_itemtype' => \ITILFollowup::class,
            ],
        ];
    }

    /**
     * Check visibility of document inlined in ITIL followup, tasks, solutions.
     */
    #[DataProvider('ticketChildClassProvider')]
    public function testCanViewTicketChildFile($itil_itemtype, $child_itemtype)
    {

        $this->login('glpi', 'glpi'); // Login with glpi to prevent link to post-only

        $inlinedDocument = new \Document();
        $this->assertGreaterThan(
            0,
            $inlinedDocument->add([
                'name'     => 'inlined document',
                'filename' => 'inlined.png',
                'users_id' => '2', // user "glpi"
            ])
        );

        $itil = new $itil_itemtype();
        $fkey = $itil->getForeignKeyField();
        $this->assertGreaterThan(
            0,
            $itil->add([
                'name'     => 'New ' . $itil_itemtype,
                'content'  => 'No image in content',
            ])
        );

        $child = new $child_itemtype();
        $this->assertGreaterThan(
            0,
            $child->add([
                'content'    => '<img src="/front/document.send.php?docid=' . $inlinedDocument->getID() . '" />',
                $fkey        => $itil->getID(),
                'items_id'   => $itil->getID(),
                'itemtype'   => $itil_itemtype,
                'users_id'   => '2', // user "glpi"
            ])
        );

        $document_item = new \Document_Item();
        $this->assertGreaterThan(
            0,
            $document_item->add([
                'documents_id' => $inlinedDocument->getID(),
                'items_id'     => $itil->getID(),
                'itemtype'     => $itil_itemtype,
            ])
        );

        // post-only cannot see documents if not able to view ITIL
        $this->login('post-only', 'postonly');
        $_SESSION["glpiactiveprofile"][$itil::$rightname] = READ; // force READ write for tested ITIL type
        $this->assertFalse($inlinedDocument->canViewFile());
        $this->assertFalse($inlinedDocument->canViewFile([$fkey => $itil->getID()]));
        $this->assertFalse($inlinedDocument->canViewFile(['itemtype' => $itil->getType(), 'items_id' => $itil->getID()]));

        // post-only can see documents linked to its own ITIL
        $itil_user_class = $itil_itemtype . '_User';
        $itil_user = new $itil_user_class();
        $this->assertGreaterThan(
            0,
            $itil_user->add([
                $fkey => $itil->getID(),
                'type'       => \CommonITILActor::OBSERVER,
                'users_id'   => \Session::getLoginUserID(),
            ])
        );

        $this->assertFalse($inlinedDocument->canViewFile()); // False without params
        $this->assertTrue($inlinedDocument->canViewFile([$fkey => $itil->getID()]));
        $this->assertTrue($inlinedDocument->canViewFile(['itemtype' => $itil->getType(), 'items_id' => $itil->getID()]));
    }

    public static function taskDocumentVisibilityProvider(): iterable
    {
        yield 'helpdesk user, public task' => [
            'login'       => 'post-only',
            'password'    => 'postonly',
            'is_private'  => false,
            'is_author'   => false,
            'is_assigned' => false,
            'expected'    => true,
        ];
        yield 'helpdesk user, private task' => [
            'login'       => 'post-only',
            'password'    => 'postonly',
            'is_private'  => true,
            'is_author'   => false,
            'is_assigned' => false,
            'expected'    => false,
        ];
        yield 'helpdesk user, author of the private task' => [
            'login'       => 'post-only',
            'password'    => 'postonly',
            'is_private'  => true,
            'is_author'   => true,
            'is_assigned' => false,
            'expected'    => false,
        ];
        yield 'helpdesk user, author of the private task assigned to their group' => [
            'login'             => 'post-only',
            'password'          => 'postonly',
            'is_private'        => true,
            'is_author'         => true,
            'is_assigned'       => false,
            'expected'          => true,
            'is_group_assigned' => true,
        ];
        yield 'helpdesk user, author of the private task assigned to a child of their recursive group' => [
            'login'              => 'post-only',
            'password'           => 'postonly',
            'is_private'         => true,
            'is_author'          => true,
            'is_assigned'        => false,
            'expected'           => true,
            'is_group_assigned'  => true,
            'is_group_inherited' => true,
        ];
        yield 'helpdesk user, assigned to the private task' => [
            'login'       => 'post-only',
            'password'    => 'postonly',
            'is_private'  => true,
            'is_author'   => false,
            'is_assigned' => true,
            'expected'    => true,
        ];
        yield 'central user, private task' => [
            'login'       => 'tech',
            'password'    => 'tech',
            'is_private'  => true,
            'is_author'   => false,
            'is_assigned' => false,
            'expected'    => false,
        ];
        yield 'central user, author of the private task' => [
            'login'       => 'tech',
            'password'    => 'tech',
            'is_private'  => true,
            'is_author'   => true,
            'is_assigned' => false,
            'expected'    => true,
        ];
        yield 'central user, assigned to the private task' => [
            'login'       => 'tech',
            'password'    => 'tech',
            'is_private'  => true,
            'is_author'   => false,
            'is_assigned' => true,
            'expected'    => true,
        ];
    }

    #[DataProvider('taskDocumentVisibilityProvider')]
    public function testCanViewTaskFileFromTicket(
        string $login,
        string $password,
        bool $is_private,
        bool $is_author,
        bool $is_assigned,
        bool $expected,
        bool $is_group_assigned = false,
        bool $is_group_inherited = false
    ): void {
        $this->login();

        $user_id = getItemByTypeName(User::class, $login, true);
        [$ticket, $task_id, $document] = $this->createTicketTaskWithDocument($user_id, $is_private, $is_author, $is_assigned, $is_group_assigned, $is_group_inherited);

        $this->login($login, $password);
        $_SESSION['glpiactiveprofile'][\Document::$rightname] = 0;
        $_SESSION['glpiactiveprofile'][\TicketTask::$rightname] = \TicketTask::SEEPUBLIC;

        $this->assertSame($expected, \TicketTask::getById($task_id)->canViewItem());
        $this->assertSame(
            $expected,
            $document->canViewFile(['itemtype' => \Ticket::class, 'items_id' => $ticket->getID()])
        );
    }

    #[DataProvider('taskDocumentVisibilityProvider')]
    public function testTaskDocumentCriteriaForGivenUserWithoutSession(
        string $login,
        string $password,
        bool $is_private,
        bool $is_author,
        bool $is_assigned,
        bool $expected,
        bool $is_group_assigned = false,
        bool $is_group_inherited = false
    ): void {
        global $DB;

        $this->login();

        $user = getItemByTypeName(User::class, $login);
        [$ticket, , $document] = $this->createTicketTaskWithDocument($user->getID(), $is_private, $is_author, $is_assigned, $is_group_assigned, $is_group_inherited);
        foreach (['Self-Service', 'Technician'] as $profile_name) {
            \ProfileRight::updateProfileRights(
                getItemByTypeName(Profile::class, $profile_name, true),
                [\TicketTask::$rightname => \TicketTask::SEEPUBLIC]
            );
        }

        \Session::destroy();
        $_SESSION['glpiactiveprofile'] = [];

        $document_items = $DB->request([
            'SELECT' => ['documents_id'],
            'FROM'   => \Document_Item::getTable(),
            'WHERE'  => $ticket->getAssociatedDocumentsCriteria(false, $user),
        ]);
        $documents_ids = array_column(iterator_to_array($document_items, false), 'documents_id');

        $this->assertSame($expected, in_array($document->getID(), $documents_ids, true));
    }

    public static function taskDocumentRecipientGroupsProvider(): iterable
    {
        yield 'only the sender belongs to the assigned group' => [
            'group_member' => 'tech',
            'expected'     => false,
        ];
        yield 'only the recipient belongs to the assigned group' => [
            'group_member' => 'post-only',
            'expected'     => true,
        ];
    }

    #[DataProvider('taskDocumentRecipientGroupsProvider')]
    public function testTaskDocumentCriteriaUsesRecipientGroupsInsteadOfSenderSession(
        string $group_member,
        bool $expected
    ): void {
        global $DB;

        $this->login();

        [$ticket, , $document] = $this->createTicketTaskWithDocument(
            getItemByTypeName(User::class, $group_member, true),
            is_private: true,
            is_author: false,
            is_assigned: false,
            is_group_assigned: true,
            is_group_inherited: false
        );
        foreach (['Self-Service', 'Technician'] as $profile_name) {
            \ProfileRight::updateProfileRights(
                getItemByTypeName(Profile::class, $profile_name, true),
                [\TicketTask::$rightname => \TicketTask::SEEPUBLIC | \TicketTask::SEEPRIVATEGROUPS]
            );
        }

        $this->login('tech', 'tech');

        $recipient = getItemByTypeName(User::class, 'post-only');
        $document_items = $DB->request([
            'SELECT' => ['documents_id'],
            'FROM'   => \Document_Item::getTable(),
            'WHERE'  => $ticket->getAssociatedDocumentsCriteria(false, $recipient),
        ]);
        $documents_ids = array_column(iterator_to_array($document_items, false), 'documents_id');

        $this->assertSame($expected, in_array($document->getID(), $documents_ids, true));
    }

    /**
     * @return array{\Ticket, int, \Document}
     */
    private function createTicketTaskWithDocument(
        int $user_id,
        bool $is_private,
        bool $is_author,
        bool $is_assigned,
        bool $is_group_assigned,
        bool $is_group_inherited
    ): array {
        $parent_group = $this->createItem(\Group::class, [
            'name'                 => 'Parent group',
            'entities_id'          => $this->getTestRootEntity(true),
            'recursive_membership' => 1,
        ]);
        $group = $this->createItem(\Group::class, [
            'name'        => 'Task group',
            'entities_id' => $this->getTestRootEntity(true),
            'groups_id'   => $parent_group->getID(),
        ]);
        $this->createItem(\Group_User::class, [
            'groups_id' => $is_group_inherited ? $parent_group->getID() : $group->getID(),
            'users_id'  => $user_id,
        ]);

        $ticket = $this->createItem(\Ticket::class, [
            'name'                => 'Ticket with a task document',
            'content'             => 'Ticket content',
            'entities_id'         => $this->getTestRootEntity(true),
            '_users_id_requester' => $user_id,
        ]);

        $task = new \TicketTask();
        $task->keep_input_author = true;
        $task_id = $task->add([
            'tickets_id'     => $ticket->getID(),
            'content'        => 'Task content',
            'is_private'     => (int) $is_private,
            'users_id'       => $is_author ? $user_id : \Session::getLoginUserID(),
            'users_id_tech'  => $is_assigned ? $user_id : 0,
            'groups_id_tech' => $is_group_assigned ? $group->getID() : 0,
        ]);
        $this->assertGreaterThan(0, $task_id);
        $this->assertSame($is_author, $task->fields['users_id'] === $user_id);

        $document = $this->createDocumentWithFilename([
            'name'     => 'Task document',
            'filename' => 'doc.xls',
        ]);
        $this->createItem(\Document_Item::class, [
            'documents_id' => $document->getID(),
            'itemtype'     => \TicketTask::class,
            'items_id'     => $task_id,
        ]);

        return [$ticket, $task_id, $document];
    }

    /**
     * Check visibility of document attached to an item identified in URL.
     */
    public function testCanViewFileFromItem()
    {
        global $CFG_GLPI;

        $glpi_user_id   = \getItemByTypeName('User', 'glpi', true);
        $normal_user_id = \getItemByTypeName('User', 'normal', true);

        $computer_id = \getItemByTypeName(\Computer::class, '_test_pc01', true);
        $printer_id  = \getItemByTypeName(\Printer::class, '_test_printer_all', true);

        $document_1 = $this->createDocumentWithFilename(
            [
                'name'     => 'document 1',
                'filename' => 'doc.xls',
                'users_id' => $glpi_user_id,
            ]
        );
        $this->createItem(
            \Document_Item::class,
            [
                'documents_id' => $document_1->getID(),
                'items_id'     => $computer_id,
                'itemtype'     => \Computer::class,
                'users_id'     => $glpi_user_id,
            ]
        );
        $document_2 = $this->createDocumentWithFilename(
            [
                'name'     => 'document 2',
                'filename' => 'whatever.xls',
            ]
        );
        $this->createItem(
            \Document_Item::class,
            [
                'documents_id' => $document_2->getID(),
                'items_id'     => $printer_id,
                'itemtype'     => \Printer::class,
                'users_id'     => $glpi_user_id,
            ]
        );

        // `glpi` user can access all documents, options does not alter the result
        $this->login('glpi', 'glpi');
        $this->assertTrue($document_1->canViewFile());
        $this->assertTrue($document_1->canViewFile(['items_id' => $computer_id, 'itemtype' => \Computer::class]));
        $this->assertTrue($document_1->canViewFile(['items_id' => $printer_id, 'itemtype' => \Printer::class]));
        $this->assertTrue($document_2->canViewFile());
        $this->assertTrue($document_2->canViewFile(['items_id' => $computer_id, 'itemtype' => \Computer::class]));
        $this->assertTrue($document_2->canViewFile(['items_id' => $printer_id, 'itemtype' => \Printer::class]));

        // check that viewing document is only allowed if reading item specified in the options is allowed and
        // document is attached to it
        $this->login('normal', 'normal');
        $_SESSION["glpiactiveprofile"][\Document::$rightname] = 0; // remove access to all documents
        $_SESSION["glpiactiveprofile"][\Computer::$rightname] = 1; // give access to all computers
        $_SESSION["glpiactiveprofile"][\Printer::$rightname] = 0; // remove access to all printers
        $this->assertFalse($document_1->canViewFile());
        $this->assertTrue($document_1->canViewFile(['items_id' => $computer_id, 'itemtype' => \Computer::class]));
        $this->assertFalse($document_1->canViewFile(['items_id' => $printer_id, 'itemtype' => \Printer::class]));
        $this->assertFalse($document_2->canViewFile());
        $this->assertFalse($document_2->canViewFile(['items_id' => $computer_id, 'itemtype' => \Computer::class]));
        $this->assertFalse($document_2->canViewFile(['items_id' => $printer_id, 'itemtype' => \Printer::class]));
    }

    public function testGetDownloadLinkEncodesNamespacedItemtype(): void
    {
        $this->login();

        $form = $this->createForm(new FormBuilder());
        $document = $this->addDocumentToItem('doc.txt', 'content', $form);

        $link = $document->getDownloadLink($form);

        $this->assertStringContainsString('itemtype=Glpi%5CForm%5CForm&amp;items_id=' . $form->getID(), $link);
        $this->assertStringNotContainsString('\\', $link);
    }

    public function testCronCleanOrphansDocument()
    {

        $this->login(); // must be logged as Document_Item uses Session::getLoginUserID()

        $doc = new \Document();

        $did1 = (int) $doc->add([
            'name'   => 'test doc',
        ]);
        $this->assertGreaterThan(0, $did1);

        $did2 = (int) $doc->add([
            'name'   => 'test doc',
        ]);
        $this->assertGreaterThan(0, $did2);

        $did3 = (int) $doc->add([
            'name'   => 'test doc',
        ]);
        $this->assertGreaterThan(0, $did3);

        // create a ticket and link one document
        $ticket = new \Ticket();
        $tickets_id_1 = $ticket->add([
            'name'            => "test 1",
            'content'         => "test 1",
            'entities_id'     => 0,
            '_documents_id'   => [$did3],
        ]);
        $this->assertGreaterThan(0, (int) $tickets_id_1);
        $this->assertTrue($ticket->getFromDB($tickets_id_1));

        $docitem = new \Document_Item();
        $this->assertTrue($docitem->getFromDBByCrit(['itemtype' => 'Ticket', 'items_id' => $tickets_id_1]));

        // launch Cron for closing tickets
        $mode = - \CronTask::MODE_EXTERNAL; // force
        \CronTask::launch($mode, 5, 'cleanorphansdocument');

        // check documents presence
        $this->assertFalse($doc->getFromDB($did1));
        $this->assertFalse($doc->getFromDB($did2));
        $this->assertTrue($doc->getFromDB($did3));
    }

    public function testGetDuplicateOf()
    {
        $instance = new \Document();

        // Test when the file is not in the DB
        $output = $instance->getDuplicateOf(0, FIXTURE_DIR . '/uploads/foo.png');
        $this->assertFalse($output);

        $filename = 'foo.png';
        copy(FIXTURE_DIR . '/uploads/foo.png', GLPI_TMP_DIR . '/' . $filename);
        $tag = \Rule::getUuid();
        $input = [
            'filename' => 'foo.png',
            '_filename' => [
                $filename,
            ],
            '_tag_filename' => [
                $tag,
            ],
            '_prefix_filename' => [
                '5e5e92ffd9bd91.11111111',
            ],
        ];
        $document = new \Document();
        $document->add($input);
        $this->assertFalse($document->isnewItem());

        // Check the file is found in the FB
        $instance = new \Document();
        $output = $instance->getDuplicateOf(0, FIXTURE_DIR . '/uploads/foo.png');
        $this->assertTrue($output);

        // toggle the blacklisted flag
        $success = $instance->update([
            'id'             => $instance->getID(),
            'is_blacklisted' => '1',
        ]);
        $this->assertTrue($success);

        // Test when the document exists and is blacklisted
        $output = $instance->getDuplicateOf(0, FIXTURE_DIR . '/uploads/foo.png');
        $this->assertFalse($output);
    }

    public function testDefaultDocumentCategoryForOtherCommonDBTM()
    {
        global $CFG_GLPI;

        $document = new \Document();
        $document_item = new \Document_Item();
        $documentCategory = new DocumentCategory();

        ///////////////////////////////////////////////////////////////////////
        // Create KnowbaseItem with document, check document has no category //
        ///////////////////////////////////////////////////////////////////////
        $kb = new \KnowbaseItem();
        $filename = 'wdgrgserh5515rgg.222222' . 'foo.txt';
        $input = [
            'name' => 'KnowbaseItem 1',
            'content' => 'testUploadDocumentWithoutCategory',
            '_filename' => [
                $filename,
            ],
            '_tag_filename' => [ '564grgt4-684vfv8-fvs8b81.0000',
            ],
            '_prefix_filename' => [
                'wdgrgserh5515rgg.222222',
            ],
        ];

        copy(FIXTURE_DIR . '/uploads/foo.txt', GLPI_TMP_DIR . '/' . $filename);
        $kb_id = $kb->add($input);
        $this->assertGreaterThan(0, $kb_id);

        $data = $document_item->find([
            'itemtype' => \KnowbaseItem::class,
            'items_id' => $kb_id,
        ]);
        $this->assertCount(1, $data);

        $this->assertTrue($document->getFromDB(current($data)['documents_id']));
        $this->assertEquals(0, $document->fields['documentcategories_id']);


        /////////////////////////////////////////////////////////////////////////////////////
        // Update config to have default category for document uploaded during kb creation //
        /////////////////////////////////////////////////////////////////////////////////////
        $documentCategory_id = $documentCategory->add([
            'name'        => 'Default Category',
        ]);
        $this->assertGreaterThan(0, $documentCategory_id);
        $CFG_GLPI['documentcategories_id_forticket'] = $documentCategory_id;


        /////////////////////////////////////////////////////////////////////////////////////////////
        // Create KnowbaseItem with document, check document has category defined in configuration //
        /////////////////////////////////////////////////////////////////////////////////////////////
        $kb = new \KnowbaseItem();
        $filename = 'azerty987654.444444' . 'foo2.txt';
        $input2 = [
            'name' => 'KnowbaseItem 2',
            'content' => 'testUploadDocumentWithoutCategory',
            '_filename' => [
                $filename,
            ],
            '_tag_filename' => [
                'abc123-def456-ghi789.2222',
            ],
            '_prefix_filename' => [
                'azerty987654.444444',
            ],
        ];

        copy(FIXTURE_DIR . '/uploads/bar.txt', GLPI_TMP_DIR . '/' . $filename);
        $kb_id = $kb->add($input2);

        $data = $document_item->find([
            'itemtype' => \KnowbaseItem::class,
            'items_id' => $kb_id,
        ]);
        $this->assertCount(1, $data);

        $this->assertTrue($document->getFromDB(current($data)['documents_id']));
        $this->assertEquals(0, $document->fields['documentcategories_id']);
    }


    public function testDefaultDocumentCategoryFromDocumentForm()
    {
        global $CFG_GLPI;

        $this->login();

        $document = new \Document();
        $documentCategory = new DocumentCategory();

        ///////////////////////////////////////////////////////////////////////////////////////
        // Create Ticket, add new document via form with itemtype, check category is not set //
        //////////////////////////////////////////////////////////////////////////////////////
        $input = [
            'name' => 'Ticket 1',
            'content' => 'testDefaultDocumentCategoryFromDocumentForm',
            'entities_id' => 0,
        ];
        $ticket_id = $this->createItem(\Ticket::class, $input)->getID();


        $filename = 'qsdfg789.555555' . 'foo.txt';
        $input2 = [
            '_filename' => [
                $filename,
            ],
            '_tag_filename' => [ 'xyz987-uvw654-rst321.3333',
            ],
            '_prefix_filename' => [
                'qsdfg789.555555',
            ],
            'itemtype' => \Ticket::class,
            'items_id' => $ticket_id,
        ];

        copy(FIXTURE_DIR . '/uploads/foo.txt', GLPI_TMP_DIR . '/' . $filename);
        $document_id = $document->add($input2);

        // Verify document was created and linked to ticket with default category
        $this->assertTrue($document->getFromDB($document_id));
        $this->assertEquals(0, $document->fields['documentcategories_id']);

        // Verify relation document_item exists
        $docItem = new \Document_Item();
        $this->assertTrue($docItem->getFromDBByCrit([
            'documents_id' => $document_id,
            'items_id'     => $ticket_id,
            'itemtype'     => \Ticket::class,
        ]));

        ////////////////////////////////////////////////////////////////////////////////////////
        // Update config to have default category for document uploaded during ticket tracking //
        ////////////////////////////////////////////////////////////////////////////////////////

        $documentCategory_id = $documentCategory->add([
            'name'        => 'Default Category',
        ]);
        $this->assertGreaterThan(0, $documentCategory_id);
        $CFG_GLPI['documentcategories_id_forticket'] = $documentCategory_id;

        ///////////////////////////////////////////////////////////////////////////////////
        // Create Ticket, add new document via form with itemtype, check category is set //
        ///////////////////////////////////////////////////////////////////////////////////

        $input3 = [
            'name' => 'Ticket 2',
            'content' => 'testDefaultDocumentCategoryFromDocumentForm 2',
            'entities_id' => 0,
        ];
        $ticket2_id = $this->createItem(\Ticket::class, $input3)->getID();

        $this->assertGreaterThan(0, $ticket2_id);
        $filename2 = 'plmokn456.666666' . 'foo2.txt';

        $input4 = [
            '_filename' => [
                $filename2,
            ],
            '_tag_filename' => [ 'lmn456-opq789-rst012.444',
            ],
            '_prefix_filename' => [
                'plmokn456.666666',
            ],
            'itemtype' => \Ticket::class,
            'items_id' => $ticket2_id,
        ];

        copy(FIXTURE_DIR . '/uploads/bar.txt', GLPI_TMP_DIR . '/' . $filename2);
        $document2_id = $document->add($input4);

        // Verify document was created and linked to ticket with default category
        $this->assertTrue($document->getFromDB($document2_id));
        $this->assertEquals($documentCategory_id, $document->fields['documentcategories_id']);

        // Verify relation document_item exists
        $this->assertTrue($docItem->getFromDBByCrit([
            'documents_id' => $document2_id,
            'items_id'     => $ticket2_id,
            'itemtype'     => \Ticket::class,
        ]));
    }

    public function testDefaultDocumentCategoryForTicket()
    {
        global $CFG_GLPI;

        $document = new \Document();
        $document_item = new \Document_Item();
        $documentCategory = new DocumentCategory();

        /////////////////////////////////////////////////////////////////
        // Create Ticket with document, check document has no category //
        /////////////////////////////////////////////////////////////////
        $ticket = new \Ticket();
        $filename = 'wdgrgserh5515rgg.222222' . 'foo.txt';
        $input = [
            'name' => 'Ticket 1',
            'content' => 'testUploadDocumentWithoutCategory',
            '_filename' => [
                $filename,
            ],
            '_tag_filename' => [ '564grgt4-684vfv8-fvs8b81.0000',
            ],
            '_prefix_filename' => [
                'wdgrgserh5515rgg.222222',
            ],
        ];

        copy(FIXTURE_DIR . '/uploads/foo.txt', GLPI_TMP_DIR . '/' . $filename);
        $tickets_id = $ticket->add($input);
        $this->assertGreaterThan(0, $tickets_id);

        $data = $document_item->find([
            'itemtype' => \Ticket::class,
            'items_id' => $tickets_id,
        ]);
        $this->assertCount(1, $data);

        $this->assertTrue($document->getFromDB(current($data)['documents_id']));
        $this->assertEquals(0, $document->fields['documentcategories_id']);


        /////////////////////////////////////////////////////////////////////////////////////////
        // Update config to have default category for document uploaded during ticket creation //
        /////////////////////////////////////////////////////////////////////////////////////////
        $documentCategory_id = $documentCategory->add([
            'name'        => 'Default Category',
        ]);
        $this->assertGreaterThan(0, $documentCategory_id);
        $CFG_GLPI['documentcategories_id_forticket'] = $documentCategory_id;


        ///////////////////////////////////////////////////////////////////////////////////////
        // Create Ticket with document, check document has category defined in configuration //
        ///////////////////////////////////////////////////////////////////////////////////////
        $ticket = new \Ticket();
        $filename = 'azerty987654.444444' . 'foo2.txt';
        $input2 = [
            'name' => 'Ticket 2',
            'content' => 'testUploadDocumentWithDefaultCategory',
            '_filename' => [
                $filename,
            ],
            '_tag_filename' => [
                'abc123-def456-ghi789.2222',
            ],
            '_prefix_filename' => [
                'azerty987654.444444',
            ],
        ];

        copy(FIXTURE_DIR . '/uploads/bar.txt', GLPI_TMP_DIR . '/' . $filename);
        $tickets_id = $ticket->add($input2);

        $data = $document_item->find([
            'itemtype' => \Ticket::class,
            'items_id' => $tickets_id,
        ]);
        $this->assertCount(1, $data);

        $this->assertTrue($document->getFromDB(current($data)['documents_id']));
        $this->assertEquals($documentCategory_id, $document->fields['documentcategories_id']);
    }

    public function testDefaultDocumentCategoryForTicketWithChangeTask()
    {
        global $CFG_GLPI;
        $documentCategory = new DocumentCategory();

        /////////////////////////////////////////////////////////////////////////////////////////
        // Update config to have default category for document uploaded during ticket creation //
        /////////////////////////////////////////////////////////////////////////////////////////
        $documentCategory_id = $documentCategory->add([
            'name'        => 'Default Category',
        ]);
        $this->assertGreaterThan(0, $documentCategory_id);
        $CFG_GLPI['documentcategories_id_forticket'] = $documentCategory_id;

        $input = [
            'name' => 'Ticket 1',
            'content' => 'testDefaultDocumentCategoryFromDocumentForm',
            'entities_id' => 0,
        ];
        $ticket_id = $this->createItem(\Ticket::class, $input)->getID();

        $this->assertGreaterThan(0, $ticket_id);

        $ticketTask = new \TicketTask();
        $filename = 'wdgrgserh5515rgg.222222' . 'foo.txt';

        //ajouter un ticket tast avec un document et vérifier si ce document a bien la catégorie par defaut
        $input2 = [
            'tickets_id' => $ticket_id,
            'content' => 'test ticket task with document',
            '_filename' => [
                $filename,
            ],
            '_tag_filename' => [ '564grgt4-684vfv8-fvs8b81.0000',
            ],
            '_prefix_filename' => [
                'wdgrgserh5515rgg.222222',
            ],
        ];

        copy(FIXTURE_DIR . '/uploads/foo.txt', GLPI_TMP_DIR . '/' . $filename);
        $ticketTask_id = $ticketTask->add($input2);
        $this->assertGreaterThan(0, $ticketTask_id);

        $document = new \Document();
        $document_item = new \Document_Item();

        $data = $document_item->find([
            'itemtype' => \TicketTask::class,
            'items_id' => $ticketTask_id,
        ]);
        $this->assertCount(1, $data);

        $this->assertTrue($document->getFromDB(current($data)['documents_id']));
        $this->assertEquals($documentCategory_id, $document->fields['documentcategories_id']);

    }

    public function testDefaultDocumentCategoryForTicketWithITILFollowup()
    {
        $this->login();
        global $CFG_GLPI;
        $documentCategory = new DocumentCategory();

        /////////////////////////////////////////////////////////////////////////////////////////
        // Update config to have default category for document uploaded during ticket creation //
        /////////////////////////////////////////////////////////////////////////////////////////
        $documentCategory_id = $documentCategory->add([
            'name'        => 'Default Category',
        ]);

        $CFG_GLPI['documentcategories_id_forticket'] = $documentCategory_id;

        $ticket = new \Ticket();
        $tickets_id = $ticket->add([
            'name'       => 'Ticket for ITIL followup',
            'content'    => 'Ticket content for followup',
            'entities_id' => 0,
        ]);
        $this->assertGreaterThan(0, $tickets_id);

        $itilFollowup = new \ITILFollowup();
        $filename = 'itilfollowup_doc.999999' . 'foo.txt';
        $inputFollowup = [
            'items_id'          => $tickets_id,
            'itemtype'          => \Ticket::class,
            'content'           => 'Followup with document',
            '_filename'         => [$filename],
            '_tag_filename'     => ['tag-itilfollowup-999999'],
            '_prefix_filename'  => ['itilfollowup_doc.999999'],
        ];

        copy(FIXTURE_DIR . '/uploads/foo.txt', GLPI_TMP_DIR . '/' . $filename);
        $itilFollowups_id = $itilFollowup->add($inputFollowup);
        $this->assertGreaterThan(0, $itilFollowups_id);

        $document = new \Document();
        $document_item = new \Document_Item();

        $data = $document_item->find([
            'itemtype' => \ITILFollowup::class,
            'items_id' => $itilFollowups_id,
        ]);
        $this->assertCount(1, $data);

        $this->assertTrue($document->getFromDB(current($data)['documents_id']));
        $this->assertEquals($documentCategory_id, $document->fields['documentcategories_id']);

    }

    public function testDefaultDocumentCategoryForTicketWithITILSolution()
    {
        $this->login();
        global $CFG_GLPI;
        $documentCategory = new DocumentCategory();

        /////////////////////////////////////////////////////////////////////////////////////////
        // Update config to have default category for document uploaded during ticket creation //
        /////////////////////////////////////////////////////////////////////////////////////////
        $documentCategory_id = $documentCategory->add([
            'name'        => 'Default Category',
        ]);

        $CFG_GLPI['documentcategories_id_forticket'] = $documentCategory_id;

        $ticket = new \Ticket();
        $tickets_id = $ticket->add([
            'name'       => 'Ticket for ITIL solution',
            'content'    => 'Ticket content for solution',
            'entities_id' => 0,
        ]);
        $this->assertGreaterThan(0, $tickets_id);

        $itilSolution = new \ITILSolution();
        $filename = 'itilsolution_doc.888888' . 'foo.txt';
        $inputSolution = [
            'items_id'          => $tickets_id,
            'itemtype'          => \Ticket::class,
            'content'           => 'Solution with document',
            '_filename'         => [$filename],
            '_tag_filename'     => ['tag-itilsolution-888888'],
            '_prefix_filename'  => ['itilsolution_doc.888888'],
        ];
        copy(FIXTURE_DIR . '/uploads/foo.txt', GLPI_TMP_DIR . '/' . $filename);
        $itilSolutions_id = $itilSolution->add($inputSolution);
        $this->assertGreaterThan(0, $itilSolutions_id);

        $document = new \Document();
        $document_item = new \Document_Item();

        $data = $document_item->find([
            'itemtype' => \ITILSolution::class,
            'items_id' => $itilSolutions_id,
        ]);
        $this->assertCount(1, $data);
        $this->assertTrue($document->getFromDB(current($data)['documents_id']));
        $this->assertEquals($documentCategory_id, $document->fields['documentcategories_id']);

    }

    public function testDefaultDocumentCategoryForChange()
    {
        $this->login();

        $document = new \Document();
        $document_item = new \Document_Item();

        ///////////////////////////////////////////////////////////////////////
        // Create Change with document, check document has no category //
        ///////////////////////////////////////////////////////////////////////
        $change = new \Change();
        $changes_id = $change->add([
            'name'           => "test new change",
            'content'        => "test new change",
        ]);

        $this->assertGreaterThan(0, $changes_id);

        // ajouter un document à un change
        $filename = 'wdgrgserh5515rgg.222222' . 'foo.txt';
        $input = [
            'name' => 'Change 1 Document',
            'content' => 'testUploadDocumentWithoutCategory',
            '_filename' => [
                $filename,
            ],
            '_tag_filename' => [ '564grgt4-684vfv8-fvs8b81.0000',
            ],
            '_prefix_filename' => [
                'wdgrgserh5515rgg.222222',
            ],
            'itemtype' => \Change::class,
            'items_id' => $changes_id,
        ];
        copy(FIXTURE_DIR . '/uploads/foo.txt', GLPI_TMP_DIR . '/' . $filename);
        $doc_id = $document->add($input);
        $this->assertGreaterThan(0, $doc_id);
        $data = $document_item->find([
            'itemtype' => \Change::class,
            'items_id' => $changes_id,
        ]);
        $this->assertCount(1, $data);
        $this->assertTrue($document->getFromDB(current($data)['documents_id']));
        $this->assertEquals(0, $document->fields['documentcategories_id']);

    }

    public function testDefaultDocumentCategoryForChangeWithChangeTask()
    {
        $this->login();

        $change = new \Change();
        $changes_id = $change->add([
            'name'           => "test new change",
            'content'        => "test new change",
        ]);
        $this->assertGreaterThan(0, $changes_id);

        // add a change task to the change
        $changeTask = new \ChangeTask();
        $changeTasks_id = $changeTask->add([
            'changes_id'    => $changes_id,
            'name'          => "test change task",
            'content'       => "test change task",
        ]);
        $this->assertGreaterThan(0, $changeTasks_id);
        $document = new \Document();
        $document_item = new \Document_Item();
        $filename = 'wdgrgserh5515rgg.222222' . 'foo.txt';
        $input = [
            'name' => 'ChangeTask Document',
            'content' => 'testUploadDocumentWithoutCategory',
            '_filename' => [
                $filename,
            ],
            '_tag_filename' => [ '564grgt4-684vfv8-fvs8b81.0000',
            ],
            '_prefix_filename' => [
                'wdgrgserh5515rgg.222222',
            ],
            'itemtype' => \ChangeTask::class,
            'items_id' => $changeTasks_id,
        ];
        copy(FIXTURE_DIR . '/uploads/foo.txt', GLPI_TMP_DIR . '/' . $filename);
        $doc_id = $document->add($input);
        $this->assertGreaterThan(0, $doc_id);
        $data = $document_item->find([
            'itemtype' => \ChangeTask::class,
            'items_id' => $changeTasks_id,
        ]);
        $this->assertCount(1, $data);
        $this->assertTrue($document->getFromDB(current($data)['documents_id']));
        $this->assertEquals(0, $document->fields['documentcategories_id']);
    }

    public function testDefaultDocumentCategoryForChangeWithITILFollowup()
    {

        $this->login();
        global $CFG_GLPI;
        $documentCategory = new DocumentCategory();

        /////////////////////////////////////////////////////////////////////////////////////////
        // Update config to have default category for document uploaded during ticket creation //
        /////////////////////////////////////////////////////////////////////////////////////////
        $documentCategory_id = $documentCategory->add([
            'name'        => 'Default Category',
        ]);

        $change = new \Change();
        $changes_id = $change->add([
            'name' => "test new change",
            'content' => "test new change",
        ]);
        $this->assertGreaterThan(0, $changes_id);

        // add an itil followup to the change
        $itilFollowup = new \ITILFollowup();
        $itilFollowups_id = $itilFollowup->add([
            'items_id' => $changes_id,
            'itemtype' => \Change::class,
            'content' => "test itil followup",
        ]);
        $this->assertGreaterThan(0, $itilFollowups_id);
        $document = new \Document();
        $document_item = new \Document_Item();
        $filename = 'wdgrgserh5515rgg.222222' . 'foo.txt';
        $input = [
            'name' => 'ITILFollowup Document',
            'content' => 'testUploadDocumentWithoutCategory',
            '_filename' => [
                $filename,
            ],
            '_tag_filename' => ['564grgt4-684vfv8-fvs8b81.0000',
            ],
            '_prefix_filename' => [
                'wdgrgserh5515rgg.222222',
            ],
            'itemtype' => \ITILFollowup::class,
            'items_id' => $itilFollowups_id,
        ];
        copy(FIXTURE_DIR . '/uploads/foo.txt', GLPI_TMP_DIR . '/' . $filename);
        $doc_id = $document->add($input);
        $this->assertGreaterThan(0, $doc_id);
        $data = $document_item->find([
            'itemtype' => \ITILFollowup::class,
            'items_id' => $itilFollowups_id,
        ]);
        $this->assertCount(1, $data);
        $this->assertTrue($document->getFromDB(current($data)['documents_id']));
        $this->assertEquals(0, $document->fields['documentcategories_id']);
    }

    public function testDefaultDocumentCategoryForChangeWithITILSolution()
    {
        $this->login();
        global $CFG_GLPI;
        $documentCategory = new DocumentCategory();

        /////////////////////////////////////////////////////////////////////////////////////////
        // Update config to have default category for document uploaded during ticket creation //
        /////////////////////////////////////////////////////////////////////////////////////////
        $documentCategory_id = $documentCategory->add([
            'name'        => 'Default Category',
        ]);

        $CFG_GLPI['documentcategories_id_forticket'] = $documentCategory_id;

        $change = new \Change();
        $changes_id = $change->add([
            'name'           => "test new change",
            'content'        => "test new change",
        ]);
        $this->assertGreaterThan(0, $changes_id);

        $itilSolution = new \ITILSolution();
        $filename = 'itilsolution_doc.888888' . 'foo.txt';
        $inputSolution = [
            'items_id'          => $changes_id,
            'itemtype'          => \Change::class,
            'content'           => 'Solution with document',
            '_filename'         => [$filename],
            '_tag_filename'     => ['tag-itilsolution-888888'],
            '_prefix_filename'  => ['itilsolution_doc.888888'],
        ];
        copy(FIXTURE_DIR . '/uploads/foo.txt', GLPI_TMP_DIR . '/' . $filename);
        $itilSolutions_id = $itilSolution->add($inputSolution);
        $this->assertGreaterThan(0, $itilSolutions_id);

        $document = new \Document();
        $document_item = new \Document_item();

        $data = $document_item->find([
            'itemtype' => \ITILSolution::class,
            'items_id' => $itilSolutions_id,
        ]);

        $this->assertCount(1, $data);
        $this->assertTrue($document->getFromDB(current($data)['documents_id']));
        $this->assertEquals(0, $document->fields['documentcategories_id']);

    }

    public function testLinkedDocumentsCanBeViewedByFormUsers(): void
    {
        // Arrange: create a form and attach a document
        $builder = new FormBuilder();
        $builder->setUseDefaultAccessPolicies(false);
        $builder->addAccessControl(AllowList::class, new AllowListConfig(
            user_ids: [getItemByTypeName(User::class, "post-only", true)],
        ));
        $builder->addQuestion('My question', QuestionTypeLongText::class);
        $form = $this->createForm($builder);
        $question = Question::getById($this->getQuestionId($form, 'My question'));
        $document1 = $this->addDocumentToItem("foo.txt", "content", $form);
        $document2 = $this->addDocumentToItem("foo.txt", "content", $question);

        // Act: try to view document as a user allowed to see the form
        $this->login("post-only");
        $can_view_1 = $document1->canViewFile([
            'itemtype' => Form::class,
            'items_id' => $form->getID(),
        ]);
        $can_view_2 = $document2->canViewFile([
            'itemtype' => Question::class,
            'items_id' => $question->getID(),
        ]);

        // Assert: the user should be allowed to see the form
        $this->assertTrue($can_view_1);
        $this->assertTrue($can_view_2);
    }

    public function testLinkedDocumentsCantBeViewedByNonFormUsers(): void
    {
        // Arrange: create a form and attach a document
        $builder = new FormBuilder();
        $builder->setUseDefaultAccessPolicies(false);
        $builder->addAccessControl(AllowList::class, new AllowListConfig(
            user_ids: [getItemByTypeName(User::class, "tech", true)],
        ));
        $builder->addQuestion('My question', QuestionTypeLongText::class);
        $form = $this->createForm($builder);
        $question = Question::getById($this->getQuestionId($form, 'My question'));
        $document1 = $this->addDocumentToItem("foo.txt", "content", $form);
        $document2 = $this->addDocumentToItem("foo.txt", "content", $question);

        // Act: try to view document as a user that is not allowed to see the form
        $this->login("post-only");
        $can_view_1 = $document1->canViewFile([
            'itemtype' => Form::class,
            'items_id' => $form->getID(),
        ]);
        $can_view_2 = $document2->canViewFile([
            'itemtype' => Question::class,
            'items_id' => $question->getID(),
        ]);

        // Assert: the user should not be allowed to see the form
        $this->assertFalse($can_view_1);
        $this->assertFalse($can_view_2);
    }

    public function testLinkedDocumentsCantBeViewedOnUnrelatedItem(): void
    {
        // Arrange: create two forms with attached documents
        $builder = new FormBuilder();
        $builder->setUseDefaultAccessPolicies(false);
        $builder->addAccessControl(AllowList::class, new AllowListConfig(
            user_ids: [getItemByTypeName(User::class, "post-only", true)],
        ));
        $builder->addQuestion('My question', QuestionTypeLongText::class);
        $form = $this->createForm($builder);
        $question = Question::getById($this->getQuestionId($form, 'My question'));
        $this->addDocumentToItem("foo.txt", "content", $form);
        $this->addDocumentToItem("foo.txt", "content", $question);

        $other_builder = new FormBuilder();
        $other_builder->setUseDefaultAccessPolicies(false);
        $other_builder->addAccessControl(AllowList::class, new AllowListConfig(
            user_ids: [getItemByTypeName(User::class, "normal", true)],
        ));
        $other_builder->addQuestion('My question', QuestionTypeLongText::class);
        $other_form = $this->createForm($builder);
        $other_question = Question::getById($this->getQuestionId($other_form, 'My question'));
        $document3 = $this->addDocumentToItem("foo.txt", "content", $other_form);
        $document4 = $this->addDocumentToItem("foo.txt", "content", $other_question);

        // Act: try to view document from the second form using a reference
        // to the first form
        $this->login("post-only");
        $can_view_3 = $document3->canViewFile([
            'itemtype' => Form::class,
            // Document 3 is linked to $other_form, not $form
            'items_id' => $form->getID(),
        ]);
        $can_view_4 = $document4->canViewFile([
            'itemtype' => Question::class,
            // Document 4 is linked to $other_question, not $question
            'items_id' => $question->getID(),
        ]);

        // Assert: the user should not be able to view the documents as they
        // are not linked to the form he is allowed to see.
        $this->assertFalse($can_view_3);
        $this->assertFalse($can_view_4);
    }

    public static function formFileQuestionDestinationEntityProvider(): iterable
    {
        $cases = [
            [EntityFieldStrategy::FORM_FILLER, '_test_root_entity', 'Root entity'],
            [EntityFieldStrategy::FROM_FORM, '_test_child_1', '_test_child_1'],
            [EntityFieldStrategy::SPECIFIC_VALUE, '_test_child_2', '_test_child_2'],
            // Anonymous users have no access to any entity: their entity answer is ignored
            [EntityFieldStrategy::SPECIFIC_ANSWER, '_test_child_2', 'Root entity'],
            [EntityFieldStrategy::LAST_VALID_ANSWER, '_test_child_2', 'Root entity'],
            [EntityFieldStrategy::REQUESTER_ENTITY, '_test_child_3', '_test_child_3'],
        ];

        foreach ($cases as $case) {
            [$strategy, $expected_entity_name, $expected_anonymous_entity_name] = $case;
            yield [$strategy, $expected_entity_name, false];
            yield [$strategy, $expected_anonymous_entity_name, true];
        }
    }

    #[DataProvider('formFileQuestionDestinationEntityProvider')]
    public function testFormFileQuestionDoesNotDuplicateDocumentWithDestinationEntity(
        EntityFieldStrategy $strategy,
        string $expected_entity_name,
        bool $anonymous,
    ): void {
        global $CFG_GLPI;

        $this->login();

        // Define a default heading for documents attached to tickets
        $document_category = $this->createItem(DocumentCategory::class, ['name' => 'Default Category']);
        $CFG_GLPI['documentcategories_id_forticket'] = $document_category->getID();

        $root_entities_id = $this->getTestRootEntity(only_id: true);
        $child_1_entities_id = getItemByTypeName(\Entity::class, '_test_child_1', true);
        $child_2_entities_id = getItemByTypeName(\Entity::class, '_test_child_2', true);
        $child_3_entities_id = getItemByTypeName(\Entity::class, '_test_child_3', true);

        // Create a form with a file question, an entity question, and a requester question
        $builder = new FormBuilder();
        $builder->setEntitiesId($child_1_entities_id);
        $builder->addQuestion('Attachment', QuestionTypeFile::class);
        $builder->addQuestion('Entity', QuestionTypeItem::class, 0, json_encode([
            'itemtype'             => \Entity::class,
            'root_items_id'        => 0,
            'subtree_depth'        => 0,
            'selectable_tree_root' => false,
        ]));
        $builder->addQuestion('Requester', QuestionTypeRequester::class);
        $form = $this->createForm($builder);
        $question_id = $this->getQuestionId($form, 'Attachment');

        $requester = $this->createItem(User::class, [
            'name'          => 'Form file question requester',
            '_profiles_id'  => getItemByTypeName(Profile::class, 'Self-Service', true),
            '_entities_id'  => $child_3_entities_id,
            '_is_recursive' => false,
        ]);

        // Set the destination field configuration for the requester and entity questions
        $this->setDestinationFieldConfig(
            form: $form,
            key: RequesterField::getKey(),
            config: new RequesterFieldConfig(
                strategies: [ITILActorFieldStrategy::SPECIFIC_ANSWERS],
                specific_question_ids: [$this->getQuestionId($form, 'Requester')]
            ),
        );

        $this->setDestinationFieldConfig(
            form: $form,
            key: EntityField::getKey(),
            config: new EntityFieldConfig(
                strategy: $strategy,
                specific_question_id: $this->getQuestionId($form, 'Entity'),
                specific_entity_id: $child_2_entities_id,
            ),
        );

        // Logout the user if we are testing the anonymous case
        if ($anonymous) {
            $this->logOut();
        } else {
            // Recursive, so the answered child entity is accessible to the form filler
            $this->assertTrue(\Session::changeActiveEntities($root_entities_id, true));
        }

        // Copy the test file
        $prefix = 'testFormFileQuestionDoesNotDuplicateDocumentWithDestinationEntity';
        $tag = \Rule::getUuid();
        $filename = $prefix . 'foo.txt';
        copy(FIXTURE_DIR . '/uploads/foo.txt', GLPI_TMP_DIR . '/' . $filename);
        $_POST['_prefix_answers_' . $question_id] = $prefix;

        // Submit the form and get the created ticket
        $ticket = $this->sendFormAndGetCreatedTicket(
            $form,
            [
                'Attachment' => [$filename],
                'Entity'     => ['itemtype' => \Entity::class, 'items_id' => $child_2_entities_id],
                'Requester'  => ["users_id-{$requester->getID()}"],
            ],
            ['filename' => [$filename], 'prefix' => [$prefix], 'tag' => [$tag], 'question_id' => [$question_id]],
        );
        unset($_POST['_prefix_answers_' . $question_id]);

        // Assert that the ticket was created and has the expected entity
        $this->assertEquals(
            getItemByTypeName(\Entity::class, $expected_entity_name, true),
            (int) $ticket->fields['entities_id']
        );

        // Assert that the document was created and linked to the ticket with the default category
        $document = new \Document();
        $documents = $document->find([
            'sha1sum' => sha1_file(FIXTURE_DIR . '/uploads/foo.txt'),
        ]);
        $this->assertCount(
            1,
            $documents,
            'Submitting a form file question must not create a duplicate, orphaned Document.'
        );
        $document = current($documents);
        $this->assertEquals($document_category->getID(), $document['documentcategories_id']);

        $docitem = new \Document_Item();
        $this->assertTrue($docitem->getFromDBByCrit([
            'documents_id' => $document['id'],
            'itemtype'     => \Ticket::class,
            'items_id'     => $ticket->getID(),
        ]));
    }

    public function testFormFileQuestionWithMultipleFilesDoesNotDuplicateDocuments(): void
    {
        global $CFG_GLPI;

        $this->login();

        // Define a default heading for documents attached to tickets
        $document_category = $this->createItem(DocumentCategory::class, ['name' => 'Default Category']);
        $CFG_GLPI['documentcategories_id_forticket'] = $document_category->getID();

        // Form is in a sub-entity, the ticket is created in the form entity
        $child_1_entities_id = getItemByTypeName(\Entity::class, '_test_child_1', true);
        $builder = new FormBuilder();
        $builder->setEntitiesId($child_1_entities_id);
        $builder->addQuestion('Attachment', QuestionTypeFile::class);
        $form = $this->createForm($builder);
        $question_id = $this->getQuestionId($form, 'Attachment');
        $this->setDestinationFieldConfig(
            form: $form,
            key: EntityField::getKey(),
            config: new EntityFieldConfig(strategy: EntityFieldStrategy::FROM_FORM),
        );

        $this->assertTrue(\Session::changeActiveEntities($this->getTestRootEntity(only_id: true), false));

        // Copy the test files
        $prefixes = [
            'testFormFileQuestionWithMultipleFiles1',
            'testFormFileQuestionWithMultipleFiles2',
        ];
        $filenames = [
            $prefixes[0] . 'foo.txt',
            $prefixes[1] . 'bar.txt',
        ];
        copy(FIXTURE_DIR . '/uploads/foo.txt', GLPI_TMP_DIR . '/' . $filenames[0]);
        copy(FIXTURE_DIR . '/uploads/bar.txt', GLPI_TMP_DIR . '/' . $filenames[1]);
        $_POST['_prefix_answers_' . $question_id] = $prefixes;

        // Submit the form with multiple files and get the created ticket
        $ticket = $this->sendFormAndGetCreatedTicket(
            $form,
            ['Attachment' => $filenames],
            [
                'filename'    => $filenames,
                'prefix'      => $prefixes,
                'tag'         => [\Rule::getUuid(), \Rule::getUuid()],
                'question_id' => [$question_id, $question_id],
            ],
        );
        unset($_POST['_prefix_answers_' . $question_id]);

        // Assert that the ticket was created and has the expected entity
        $this->assertEquals($child_1_entities_id, (int) $ticket->fields['entities_id']);

        // Assert that the documents were created and linked to the ticket with the default category
        $documents = (new \Document())->find([
            'sha1sum' => [
                sha1_file(FIXTURE_DIR . '/uploads/foo.txt'),
                sha1_file(FIXTURE_DIR . '/uploads/bar.txt'),
            ],
        ]);
        $this->assertCount(
            2,
            $documents,
            'Submitting two files in a form file question must create exactly two Documents.'
        );
        $this->assertEqualsCanonicalizing(
            ['foo.txt', 'bar.txt'],
            array_column($documents, 'filename')
        );

        $docitem = new \Document_Item();
        foreach ($documents as $document) {
            $this->assertEquals($document_category->getID(), $document['documentcategories_id']);
            $this->assertTrue($docitem->getFromDBByCrit([
                'documents_id' => $document['id'],
                'itemtype'     => \Ticket::class,
                'items_id'     => $ticket->getID(),
            ]));
        }
    }
}
