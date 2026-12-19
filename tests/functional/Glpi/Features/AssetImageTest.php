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

namespace tests\units\Glpi\Features;

use Glpi\Api\HL\FileUpload\FileManager;
use Glpi\Features\AssetImage;
use Glpi\Tests\DbTestCase;
use ReflectionMethod;
use Supplier;
use Toolbox;

/**
 * Test for the {@link AssetImage} feature
 */
class AssetImageTest extends DbTestCase
{
    private function savePictureFixture(): string
    {
        $picture_path = Toolbox::savePicture(GLPI_ROOT . '/tests/fixtures/uploads/bar.png', '', true);
        $this->assertIsString($picture_path);
        $this->assertFileExists(GLPI_PICTURE_DIR . '/' . $picture_path);
        return $picture_path;
    }

    /**
     * Removed pictures must go through the deferrable deletion so that they are kept on disk if the surrounding
     * HLAPI transaction is rolled back, and only deleted once the caller applies the deferred deletions.
     */
    public function testManagePicturesHLAPIDefersPictureDeletion(): void
    {
        $this->login();
        $picture_path = $this->savePictureFixture();
        $kept_picture_path = $this->savePictureFixture();

        $supplier = $this->createItem(Supplier::class, [
            'name' => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
            'pictures' => exportArrayToDB([$picture_path, $kept_picture_path]),
        ]);

        $rm = new ReflectionMethod($supplier, 'managePicturesHLAPI');

        FileManager::beginDeferredPictureDeletions();
        try {
            $input = $rm->invoke($supplier, ['pictures_remove' => [$picture_path]]);
        } finally {
            $deferred = FileManager::endDeferredPictureDeletions();
        }

        // The picture is dropped from the item's list, but the file is untouched and handed back to the caller
        $this->assertSame([$kept_picture_path], array_values(importArrayFromDB($input['pictures'])));
        $this->assertSame([$picture_path], $deferred);
        $this->assertFileExists(GLPI_PICTURE_DIR . '/' . $picture_path);
        $this->assertFileExists(GLPI_PICTURE_DIR . '/' . $kept_picture_path);

        FileManager::deletePicture($picture_path);
        FileManager::deletePicture($kept_picture_path);
    }

    public function testManagePicturesHLAPIIgnoresPicturesNotOnItem(): void
    {
        $this->login();
        $other_picture_path = $this->savePictureFixture();

        $supplier = $this->createItem(Supplier::class, [
            'name' => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        $rm = new ReflectionMethod($supplier, 'managePicturesHLAPI');

        FileManager::beginDeferredPictureDeletions();
        try {
            $rm->invoke($supplier, ['pictures_remove' => [$other_picture_path]]);
        } finally {
            $deferred = FileManager::endDeferredPictureDeletions();
        }

        // A picture that isn't in the item's own list must never be deleted, deferred or not
        $this->assertSame([], $deferred);
        $this->assertFileExists(GLPI_PICTURE_DIR . '/' . $other_picture_path);

        FileManager::deletePicture($other_picture_path);
    }
}
