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

use Glpi\Tests\DbTestCase;
use KnowbaseItem;
use KnowbaseItem_Comment;
use KnowbaseItem_User;
use Session;

class KnowbaseItem_CommentTest extends DbTestCase
{
    public function testGetTypeName()
    {
        $expected = 'Comment';
        $this->assertSame($expected, KnowbaseItem_Comment::getTypeName(1));

        $expected = 'Comments';
        foreach ([0, 2, 10] as $i) {
            $this->assertSame($expected, KnowbaseItem_Comment::getTypeName($i));
        }
    }

    public function testGetCommentsForKbItem()
    {
        $kb1 = getItemByTypeName(KnowbaseItem::getType(), '_knowbaseitem01');

        //first, set data
        $this->addComments($kb1);
        $this->addComments($kb1, 'fr_FR');

        $nb = countElementsInTable(
            'glpi_knowbaseitems_comments'
        );
        $this->assertSame(12, $nb);

        // second, test what we retrieve
        $comments = KnowbaseItem_Comment::getCommentsForKbItem($kb1->getID(), null);
        $this->assertCount(3, $comments);
        $this->assertCount(10, $comments[0]);
        $this->assertCount(2, $comments[0]['answers']);
        $this->assertCount(1, $comments[0]['answers'][0]['answers']);
        $this->assertCount(0, $comments[0]['answers'][1]['answers']);
        $this->assertArrayHasKey('avatar', $comments[0]['user_info']);
        $this->assertArrayHasKey('link', $comments[0]['user_info']);
        $this->assertArrayHasKey('initials', $comments[0]['user_info']);
        $this->assertArrayHasKey('initials_bg_color', $comments[0]['user_info']);
        $this->assertCount(10, $comments[1]);
        $this->assertCount(0, $comments[1]['answers']);
    }

    /**
     * Add comments into database
     *
     * @param KnowbaseItem $kb   KB item instance
     * @param string        $lang KB item language, defaults to null
     *
     * @return void
     */
    private function addComments(KnowbaseItem $kb, string $lang = 'NULL')
    {
        $this->login();
        $kbcom = new KnowbaseItem_Comment();
        $input = [
            'knowbaseitems_id' => $kb->getID(),
            'users_id'         => getItemByTypeName('User', TU_USER, true),
            'comment'          => 'Comment 1 for KB1',
            'language'         => $lang,
        ];
        $kbcom1 = $kbcom->add($input);
        $this->assertTrue($kbcom1 > 0);

        $input['comment'] = 'Comment 2 for KB1';
        $kbcom2 = $kbcom->add($input);
        $this->assertTrue($kbcom2 > $kbcom1);

        //this one is from another user.
        $input['comment'] = 'Comment 1 - 1 for KB1';
        $input['parent_comment_id'] = $kbcom1;
        $input['users_id'] = getItemByTypeName('User', 'glpi', true);
        $kbcom11 = $kbcom->add($input);
        $this->assertTrue($kbcom11 > $kbcom2);

        $input['comment'] = 'Comment 1 - 2 for KB1';
        $input['users_id'] = getItemByTypeName('User', TU_USER, true);
        $kbcom12 = $kbcom->add($input);
        $this->assertTrue($kbcom12 > $kbcom11);

        $input['comment'] = 'Comment 1 - 1 - 1 for KB1';
        $input['parent_comment_id'] = $kbcom11;
        $kbcom111 = $kbcom->add($input);
        $this->assertTrue($kbcom111 > $kbcom12);

        // comment from non-existent user to simulate deleted user
        $this->assertGreaterThan(0, $kbcom->add([
            'knowbaseitems_id' => $kb->getID(),
            'users_id'         => 9999999,
            'comment'          => 'Comment 3 for KB1',
            'language'         => $lang,
        ]));
    }

    public function testGetTabNameForItemNotLogged()
    {
        //we are not logged, we should not see comment tab
        $kb1 = getItemByTypeName(KnowbaseItem::getType(), '_knowbaseitem01');
        $kbcom = new KnowbaseItem_Comment();

        $name = $kbcom->getTabNameForItem($kb1, true);
        $this->assertSame('', $name);
    }

    public function testGetTabNameForItemLogged()
    {
        $this->login();

        $kb1 = getItemByTypeName(KnowbaseItem::getType(), '_knowbaseitem01');
        $this->addComments($kb1);
        $kbcom = new KnowbaseItem_Comment();

        $name = $kbcom->getTabNameForItem($kb1, true);
        $this->assertSame("Comments 6", strip_tags($name));

        $_SESSION['glpishow_count_on_tabs'] = 1;
        $name = $kbcom->getTabNameForItem($kb1);
        $this->assertSame("Comments 6", strip_tags($name));

        $_SESSION['glpishow_count_on_tabs'] = 0;
        $name = $kbcom->getTabNameForItem($kb1);
        $this->assertSame("Comments", strip_tags($name));

        // Change knowbase rights to be empty
        $_SESSION['glpiactiveprofile']['knowbase'] = 0;
        // Tab name should be empty
        $this->assertEmpty($kbcom->getTabNameForItem($kb1));

        // Add comment and read right
        $_SESSION['glpiactiveprofile']['knowbase'] = READ | KnowbaseItem::COMMENTS;
        // Tab name should be filled
        $this->assertSame("Comments", strip_tags($name));
    }

    public function testDisplayComments()
    {
        //TODO This should be part of an E2E test
        $kb1 = getItemByTypeName(KnowbaseItem::getType(), '_knowbaseitem01');
        $this->addComments($kb1);

        ob_start();
        KnowbaseItem_Comment::showForItem($kb1);
        $html = ob_get_clean();

        preg_match_all("/li id=\"kbcomment\d+\" class=\"comment\s+timeline-item KnowbaseItemComment /", $html, $results);
        $this->assertCount(3, $results[0]);

        preg_match_all("/li id=\"kbcomment\d+\" class=\"comment subcomment timeline-item KnowbaseItemComment /", $html, $results);
        $this->assertCount(3, $results[0]);

        preg_match_all("/button type=\"button\" class=\"btn btn-sm btn-ghost-secondary edit_item /", $html, $results);
        $this->assertCount(4, $results[0]);

        preg_match_all("/button type=\"button\" class=\"btn btn-sm btn-ghost-secondary add_answer /", $html, $results);
        $this->assertCount(6, $results[0]);

        //same tests, from another user
        $auth = new \Auth();
        $result = $auth->login('glpi', 'glpi', true);
        $this->assertTrue($result);

        ob_start();
        KnowbaseItem_Comment::showForItem($kb1);
        $html = ob_get_clean();

        preg_match_all("/li id=\"kbcomment\d+\" class=\"comment\s+timeline-item KnowbaseItemComment /", $html, $results);
        $this->assertCount(3, $results[0]);

        preg_match_all("/li id=\"kbcomment\d+\" class=\"comment subcomment timeline-item KnowbaseItemComment /", $html, $results);
        $this->assertCount(3, $results[0]);

        preg_match_all("/button type=\"button\" class=\"btn btn-sm btn-ghost-secondary edit_item /", $html, $results);
        $this->assertCount(1, $results[0]);

        preg_match_all("/button type=\"button\" class=\"btn btn-sm btn-ghost-secondary add_answer /", $html, $results);
        $this->assertCount(6, $results[0]);
    }

    public function testGetCommentFormWithCommentFromAnotherItem(): void
    {
        $this->login();

        $kb1 = getItemByTypeName(KnowbaseItem::getType(), '_knowbaseitem01');
        $kb2 = getItemByTypeName(KnowbaseItem::getType(), '_knowbaseitem02');

        $comment = $this->createItem(KnowbaseItem_Comment::class, [
            'knowbaseitems_id' => $kb2->getID(),
            'users_id'         => Session::getLoginUserID(),
            'comment'          => 'Restricted comment of KB2',
        ]);

        // Editing a comment of the displayed item shows its content
        $html = KnowbaseItem_Comment::getCommentForm($kb2->getID(), null, $comment->getID());
        $this->assertStringContainsString('Restricted comment of KB2', $html);

        // Editing a comment that does not belong to the given item must not disclose it
        $this->assertSame('', KnowbaseItem_Comment::getCommentForm($kb1->getID(), null, $comment->getID()));
        $this->assertSame('', KnowbaseItem_Comment::getCommentForm($kb1->getID(), null, (string) $comment->getID()));

        // Non-existent comment
        $this->assertSame('', KnowbaseItem_Comment::getCommentForm($kb1->getID(), null, 999999999));
    }

    public function testGetCommentFormWithoutCommentRights(): void
    {
        $this->login();

        $kb = getItemByTypeName(KnowbaseItem::getType(), '_knowbaseitem01');
        $own_comment = $this->createItem(KnowbaseItem_Comment::class, [
            'knowbaseitems_id' => $kb->getID(),
            'comment'          => 'Own comment',
        ]);
        $other_comment = $this->createItem(KnowbaseItem_Comment::class, [
            'knowbaseitems_id' => $kb->getID(),
            'users_id'         => getItemByTypeName('User', 'tech', true),
            'comment'          => 'Comment of another user',
        ]);

        $all_knowbase_rights = ALLSTANDARDRIGHT | KnowbaseItem::KNOWBASEADMIN | KnowbaseItem::COMMENTS;

        // Knowbase administrator can edit any comment
        $_SESSION['glpiactiveprofile']['knowbase'] = $all_knowbase_rights;
        $this->assertStringContainsString('Own comment', KnowbaseItem_Comment::getCommentForm($kb->getID(), null, $own_comment->getID()));
        $this->assertStringContainsString('Comment of another user', KnowbaseItem_Comment::getCommentForm($kb->getID(), null, $other_comment->getID()));

        // Without the admin right, only own comments can be edited
        $_SESSION['glpiactiveprofile']['knowbase'] = $all_knowbase_rights & ~KnowbaseItem::KNOWBASEADMIN;
        $this->assertStringContainsString('Own comment', KnowbaseItem_Comment::getCommentForm($kb->getID(), null, $own_comment->getID()));
        $this->assertSame('', KnowbaseItem_Comment::getCommentForm($kb->getID(), null, $other_comment->getID()));

        // Without the comments right, no comment content is disclosed
        $_SESSION['glpiactiveprofile']['knowbase'] = $all_knowbase_rights & ~KnowbaseItem::COMMENTS;
        $this->assertTrue($kb->can($kb->getID(), READ));
        $this->assertSame('', KnowbaseItem_Comment::getCommentForm($kb->getID(), null, $own_comment->getID()));
        $this->assertSame('', KnowbaseItem_Comment::getCommentForm($kb->getID(), null, $other_comment->getID()));
    }

    public function testAuthorAndItemCannotBeForged(): void
    {
        $this->login();

        $admin_id = getItemByTypeName('User', 'glpi', true);
        $tech_id  = getItemByTypeName('User', 'tech', true);

        $kb1 = getItemByTypeName(KnowbaseItem::getType(), '_knowbaseitem01');
        $kb2 = getItemByTypeName(KnowbaseItem::getType(), '_knowbaseitem02');

        $all_knowbase_rights = ALLSTANDARDRIGHT | KnowbaseItem::KNOWBASEADMIN | KnowbaseItem::COMMENTS;
        $_SESSION['glpiactiveprofile']['knowbase'] = $all_knowbase_rights & ~KnowbaseItem::KNOWBASEADMIN;

        // A non-admin user cannot post a comment on behalf of another user
        $comment = new KnowbaseItem_Comment();
        $comment_id = $comment->add([
            'knowbaseitems_id' => $kb1->getID(),
            'users_id'         => $admin_id,
            'comment'          => 'Forged author',
        ]);
        $this->assertGreaterThan(0, $comment_id);
        $this->assertSame(Session::getLoginUserID(), $comment->fields['users_id']);

        // A non-admin user cannot move their comment nor change its author
        $parent = $this->createItem(KnowbaseItem_Comment::class, [
            'knowbaseitems_id' => $kb2->getID(),
            'comment'          => 'Parent on KB2',
        ]);
        $this->assertTrue($comment->update([
            'id'                => $comment_id,
            'knowbaseitems_id'  => $kb2->getID(),
            'language'          => 'fr_FR',
            'parent_comment_id' => $parent->getID(),
            'users_id'          => $admin_id,
            'comment'           => 'Updated comment',
        ]));
        $this->assertTrue($comment->getFromDB($comment_id));
        $this->assertSame('Updated comment', $comment->fields['comment']);
        $this->assertSame($kb1->getID(), $comment->fields['knowbaseitems_id']);
        $this->assertNull($comment->fields['language']);
        $this->assertNull($comment->fields['parent_comment_id']);
        $this->assertSame(Session::getLoginUserID(), $comment->fields['users_id']);

        // A knowbase administrator can set the author, but still cannot move the comment
        $_SESSION['glpiactiveprofile']['knowbase'] = $all_knowbase_rights;
        $this->assertTrue($comment->update([
            'id'               => $comment_id,
            'knowbaseitems_id' => $kb2->getID(),
            'users_id'         => $tech_id,
        ]));
        $this->assertTrue($comment->getFromDB($comment_id));
        $this->assertSame($kb1->getID(), $comment->fields['knowbaseitems_id']);
        $this->assertSame($tech_id, $comment->fields['users_id']);

        $admin_comment = $this->createItem(KnowbaseItem_Comment::class, [
            'knowbaseitems_id' => $kb1->getID(),
            'users_id'         => $tech_id,
            'comment'          => 'Comment on behalf of tech',
        ]);
        $this->assertSame($tech_id, $admin_comment->fields['users_id']);
    }

    public function testRights(): void
    {
        $this->login();
        $kb1 = getItemByTypeName(KnowbaseItem::getType(), '_knowbaseitem01');
        $comment = new KnowbaseItem_Comment();
        $new_comment_input = [
            'knowbaseitems_id' => $kb1->getID(),
            'users_id'         => Session::getLoginUserID(),
            'comment'          => 'Comment for rights test',
        ];

        $all_knowbase_rights = ALLSTANDARDRIGHT | KnowbaseItem::KNOWBASEADMIN | KnowbaseItem::COMMENTS;

        $this->assertTrue($comment::canCreate());
        $this->assertTrue($comment::canUpdate());
        $this->assertTrue($comment::canView());
        $this->assertTrue($comment::canDelete());
        $this->assertTrue($comment::canPurge());
        $this->assertTrue($comment->can(-1, CREATE, $new_comment_input));
        $this->assertNotFalse($comment->add($new_comment_input));
        $this->assertTrue($comment->can($comment->getID(), READ));
        $this->assertTrue($comment->can($comment->getID(), UPDATE));
        $this->assertTrue($comment->can($comment->getID(), PURGE));
        $_SESSION['glpiactiveprofile']['knowbase'] = $all_knowbase_rights & ~KnowbaseItem::COMMENTS;
        $this->assertFalse($comment::canCreate());
        $this->assertFalse($comment::canUpdate());
        $this->assertFalse($comment::canView());
        $this->assertFalse($comment::canDelete());
        $this->assertFalse($comment::canPurge());

        $kb2 = new KnowbaseItem();
        $this->assertNotFalse($kb2->add([
            'name' => 'KB item for rights test',
            'content' => 'Content of KB item for rights test',
        ]));
        $kb2_comment1 = new KnowbaseItem_Comment();
        $kb2_comment_input = [
            'knowbaseitems_id' => $kb2->getID(),
            'users_id'         => Session::getLoginUserID(),
            'comment'          => 'Comment 1 for KB2',
        ];
        $this->assertNotFalse($kb2_comment1->add($kb2_comment_input));
        $kb2_comment2 = new KnowbaseItem_Comment();
        $kb2_comment_input['comment'] = 'Comment 2 for KB2';
        $kb2_comment_input['users_id'] = getItemByTypeName('User', 'tech', true);
        $this->assertNotFalse($kb2_comment2->add($kb2_comment_input));

        $this->login('tech', 'tech');
        $new_comment_input['knowbaseitems_id'] = $kb2->getID();
        $this->assertFalse($kb2->canViewItem());
        $this->assertFalse($comment->can(-1, CREATE, $new_comment_input));
        $this->assertFalse($kb2_comment1->can($kb2_comment1->getID(), READ));
        $this->assertFalse($kb2_comment2->can($kb2_comment2->getID(), READ));
        $this->assertFalse($kb2_comment1->can($kb2_comment1->getID(), UPDATE));
        $this->assertFalse($kb2_comment2->can($kb2_comment2->getID(), UPDATE));
        $this->assertFalse($kb2_comment1->can($kb2_comment1->getID(), PURGE));
        $this->assertFalse($kb2_comment2->can($kb2_comment2->getID(), PURGE));

        // give visibility
        $kb_user = new KnowbaseItem_User();
        $this->assertNotFalse($kb_user->add([
            'knowbaseitems_id' => $kb2->getID(),
            'users_id'         => getItemByTypeName('User', 'tech', true),
        ]));
        $this->assertTrue($kb2->update([
            'id' => $kb2->getID(),
            'is_faq' => 1,
        ]));
        $this->assertTrue($kb2->canViewItem());
        $this->assertTrue($comment->can(-1, CREATE, $new_comment_input));
        $this->assertTrue($kb2_comment1->can($kb2_comment1->getID(), READ));
        $this->assertTrue($kb2_comment2->can($kb2_comment2->getID(), READ));
        $this->assertFalse($kb2_comment1->can($kb2_comment1->getID(), UPDATE));
        $this->assertTrue($kb2_comment2->can($kb2_comment2->getID(), UPDATE));
        $this->assertFalse($kb2_comment1->can($kb2_comment1->getID(), PURGE));
        $this->assertTrue($kb2_comment2->can($kb2_comment2->getID(), PURGE));
    }
}
