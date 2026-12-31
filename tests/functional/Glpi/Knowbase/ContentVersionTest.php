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

namespace tests\unit\Glpi\Knowbase;

use Glpi\Tests\DbTestCase;
use KnowbaseItem;
use KnowbaseItem_Revision;
use KnowbaseItemTranslation;

final class ContentVersionTest extends DbTestCase
{
    private function createArticle(): KnowbaseItem
    {
        $this->login();

        return $this->createItem(KnowbaseItem::class, [
            'name'   => 'Content version',
            'answer' => '<p>First answer</p>',
        ]);
    }

    private function createTranslation(KnowbaseItem $article): KnowbaseItemTranslation
    {
        return $this->createItem(KnowbaseItemTranslation::class, [
            'knowbaseitems_id' => $article->getID(),
            'language'         => 'fr_FR',
            'name'             => 'Version du contenu',
            'answer'           => '<p>Première réponse</p>',
        ]);
    }

    /** @param class-string<KnowbaseItem|KnowbaseItemTranslation> $itemtype */
    private function storedVersion(string $itemtype, int $id): int
    {
        $item = getItemForItemtype($itemtype);
        $this->assertTrue($item->getFromDB($id));

        return $item->fields['content_version'];
    }

    public function testANewArticleWithoutImageStartsAtVersionOne(): void
    {
        $article = $this->createArticle();

        $this->assertSame(1, $this->storedVersion(KnowbaseItem::class, $article->getID()));
    }

    public function testAChangedAnswerGivesANewVersion(): void
    {
        $article = $this->createArticle();

        $this->assertTrue($article->update(['id' => $article->getID(), 'answer' => '<p>Second answer</p>']));

        $this->assertSame(2, $article->fields['content_version']);
        $this->assertSame(2, $this->storedVersion(KnowbaseItem::class, $article->getID()));
    }

    public function testAChangeOfAnotherFieldKeepsTheVersion(): void
    {
        $article = $this->createArticle();

        $this->assertTrue($article->update(['id' => $article->getID(), 'name' => 'Renamed']));

        $this->assertSame(1, $this->storedVersion(KnowbaseItem::class, $article->getID()));
    }

    public function testAnUnchangedAnswerKeepsTheVersion(): void
    {
        $article = $this->createArticle();

        $this->assertTrue($article->update(['id' => $article->getID(), 'answer' => '<p>First answer</p>']));

        $this->assertSame(1, $this->storedVersion(KnowbaseItem::class, $article->getID()));
    }

    public function testAnAnswerWrittenWithoutTheUpdateMethodGivesANewVersion(): void
    {
        $article = $this->createArticle();

        // What the handling of pasted images does after an article is added or updated.
        $article->fields['answer'] = '<p>Rewritten answer</p>';
        $this->assertTrue($article->updateInDB(['answer']));

        $this->assertSame(2, $this->storedVersion(KnowbaseItem::class, $article->getID()));
    }

    public function testAVersionReceivedInTheInputIsIgnored(): void
    {
        $article = $this->createArticle();

        $date_mod = $article->fields['date_mod'];
        $_SESSION['glpi_currenttime'] = '2030-01-01 00:00:00';

        $article->update(['id' => $article->getID(), 'content_version' => 99]);
        $this->assertSame(1, $article->fields['content_version']);
        $this->assertSame(1, $this->storedVersion(KnowbaseItem::class, $article->getID()));
        $this->assertSame($date_mod, $article->fields['date_mod']);

        $this->assertTrue($article->update(['id' => $article->getID(), 'answer' => '<p>Second answer</p>', 'content_version' => 99]));
        $this->assertSame(2, $this->storedVersion(KnowbaseItem::class, $article->getID()));
    }

    public function testAVersionReceivedForATranslationCreatesNoRevision(): void
    {
        $translation = $this->createTranslation($this->createArticle());
        $criteria = ['knowbaseitems_id' => $translation->fields['knowbaseitems_id'], 'language' => 'fr_FR'];
        $revisions = countElementsInTable(KnowbaseItem_Revision::getTable(), $criteria);

        $translation->update(['id' => $translation->getID(), 'content_version' => 99]);

        $this->assertSame($revisions, countElementsInTable(KnowbaseItem_Revision::getTable(), $criteria));
        $this->assertSame(1, $this->storedVersion(KnowbaseItemTranslation::class, $translation->getID()));
    }

    public function testTheSameAnswerWrittenAgainKeepsTheVersion(): void
    {
        $article = $this->createArticle();

        // What the handling of an uploaded document does when the text did not change.
        $this->assertTrue($article->updateInDB(['answer']));

        $this->assertSame(1, $article->fields['content_version']);
        $this->assertSame(1, $this->storedVersion(KnowbaseItem::class, $article->getID()));
    }

    public function testAChangeOfLetterCaseOnlyGivesANewVersion(): void
    {
        $article = $this->createArticle();

        $this->assertTrue($article->update(['id' => $article->getID(), 'answer' => '<p>FIRST ANSWER</p>']));

        $this->assertSame(2, $this->storedVersion(KnowbaseItem::class, $article->getID()));
        $this->assertSame('<p>FIRST ANSWER</p>', $article->fields['answer']);
    }

    public function testAnAnswerThatIsNotLoadedChangesNoVersion(): void
    {
        $article = $this->createArticle();
        unset($article->fields['answer']);

        @$article->updateInDB(['answer']);

        $this->assertSame(1, $this->storedVersion(KnowbaseItem::class, $article->getID()));
    }

    public function testAVersionReceivedAtCreationIsIgnored(): void
    {
        $this->login();

        $article = new KnowbaseItem();
        $id = $article->add(['name' => 'Content version', 'answer' => '<p>First answer</p>', 'content_version' => 99]);

        $this->assertIsInt($id);
        $this->assertSame(1, $article->fields['content_version']);
        $this->assertSame(1, $this->storedVersion(KnowbaseItem::class, $id));
    }

    public function testAClonedArticleStartsAtVersionOne(): void
    {
        $article = $this->createArticle();
        $translation = $this->createTranslation($article);
        $this->assertTrue($article->update(['id' => $article->getID(), 'answer' => '<p>Second answer</p>']));
        $this->assertTrue($translation->update(['id' => $translation->getID(), 'answer' => '<p>Seconde réponse</p>']));

        $clone_id = $article->clone();

        $this->assertIsInt($clone_id);
        $this->assertSame(1, $this->storedVersion(KnowbaseItem::class, $clone_id));
        $cloned_translations = (new KnowbaseItemTranslation())->find(['knowbaseitems_id' => $clone_id]);
        $this->assertCount(1, $cloned_translations);
        $this->assertSame(1, current($cloned_translations)['content_version']);
    }

    public function testARestoredRevisionGivesANewVersion(): void
    {
        $article = $this->createArticle();
        $this->assertTrue($article->update(['id' => $article->getID(), 'answer' => '<p>Second answer</p>']));

        $revisions = (new KnowbaseItem_Revision())->find(['knowbaseitems_id' => $article->getID()]);
        $this->assertCount(1, $revisions);
        $this->assertTrue($article->revertTo((int) array_key_first($revisions)));

        $this->assertSame(3, $this->storedVersion(KnowbaseItem::class, $article->getID()));
    }

    public function testATranslationHasItsOwnVersion(): void
    {
        $article = $this->createArticle();
        $translation = $this->createTranslation($article);
        $this->assertSame(1, $this->storedVersion(KnowbaseItemTranslation::class, $translation->getID()));

        $this->assertTrue($translation->update(['id' => $translation->getID(), 'answer' => '<p>Seconde réponse</p>']));

        $this->assertSame(2, $this->storedVersion(KnowbaseItemTranslation::class, $translation->getID()));
        $this->assertSame(1, $this->storedVersion(KnowbaseItem::class, $article->getID()));
    }

    public function testARenamedTranslationKeepsItsVersion(): void
    {
        $translation = $this->createTranslation($this->createArticle());

        $this->assertTrue($translation->update(['id' => $translation->getID(), 'name' => 'Renommée']));

        $this->assertSame(1, $this->storedVersion(KnowbaseItemTranslation::class, $translation->getID()));
    }
}
