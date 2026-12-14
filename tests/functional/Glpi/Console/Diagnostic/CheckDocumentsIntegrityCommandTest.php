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

namespace tests\units\Glpi\Console\Diagnostic;

use Document;
use Glpi\Console\Diagnostic\CheckDocumentsIntegrityCommand;
use Glpi\DBAL\QueryExpression;
use Glpi\Tests\DbTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Console\Tester\CommandTester;

use function Safe\chmod;
use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\glob;
use function Safe\mkdir;
use function Safe\preg_match;
use function Safe\preg_replace;
use function Safe\rmdir;
use function Safe\unlink;

class CheckDocumentsIntegrityCommandTest extends DbTestCase
{
    private string $documents_dir;

    /**
     * Log files existing before the test.
     *
     * @var string[]
     */
    private array $existing_log_files;

    public function setUp(): void
    {
        parent::setUp();

        $this->documents_dir = GLPI_TMP_DIR . '/check_documents_integrity_' . bin2hex(random_bytes(4));
        mkdir($this->documents_dir);

        $this->existing_log_files = glob(GLPI_LOG_DIR . '/check_documents_integrity-*.log');
    }

    public function tearDown(): void
    {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->documents_dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            if ($file->isDir()) {
                rmdir($file->getPathname());
            } else {
                chmod($file->getPathname(), 0o644);
                unlink($file->getPathname());
            }
        }
        rmdir($this->documents_dir);

        foreach (array_diff(glob(GLPI_LOG_DIR . '/check_documents_integrity-*.log'), $this->existing_log_files) as $log_file) {
            unlink($log_file);
        }

        parent::tearDown();
    }

    public function testCheckDocuments(): void
    {
        global $DB;

        // Only documents created by this test must be checked
        $DB->delete(Document::getTable(), [new QueryExpression('true')]);

        $this->createDocument('valid.txt', 'valid content');
        $this->createDocument('without file (empty filepath)', null, ['filepath' => '']);
        $this->createDocument('without file (null filepath)', null, ['filepath' => null]);
        $this->createDocument('without checksum.txt', 'old document', ['sha1sum' => null]);
        $this->createDocument('missing.txt', null, ['filepath' => 'TXT/00/missing.TXT', 'sha1sum' => sha1('missing')]);
        $altered_path = $this->createDocument('altered.txt', 'original content');
        file_put_contents($this->documents_dir . '/' . $altered_path, 'altered content');

        $check_unreadable = !function_exists('posix_geteuid') || posix_geteuid() !== 0; // root can read anything
        if ($check_unreadable) {
            $unreadable_path = $this->createDocument('unreadable.txt', 'unreadable content');
            chmod($this->documents_dir . '/' . $unreadable_path, 0o000);
        }

        $tester    = new CommandTester(new CheckDocumentsIntegrityCommand($this->documents_dir));
        $exit_code = $tester->execute([]);
        $display   = $tester->getDisplay();

        $this->assertSame(1, $exit_code);
        $this->assertStringContainsString('"missing.txt" (TXT/00/missing.TXT): File not found.', $display);
        $this->assertStringContainsString('"altered.txt" (' . $altered_path . '): Invalid checksum.', $display);
        // Not reported as an issue (they only appear in the progress messages)
        $this->assertDoesNotMatchRegularExpression('/"without (file|checksum)[^"]*" \\([^)]*\\): /', $display);

        $this->assertStringContainsString('Checked documents: ' . ($check_unreadable ? 7 : 6), $display);
        $this->assertStringContainsString('Valid documents: 1', $display);
        $this->assertStringContainsString('Documents without file: 2', $display);
        $this->assertStringContainsString('Documents without checksum: 1', $display);
        $this->assertStringContainsString('File not found: 1', $display);
        $this->assertStringContainsString('Invalid checksum: 1', $display);
        $this->assertStringContainsString('Unreadable file: ' . ($check_unreadable ? 1 : 0), $display);

        $this->assertLogFileContains($display, ['File not found.', 'Invalid checksum.', 'Valid documents: 1']);
    }

    public function testCheckDocumentsWithoutIssue(): void
    {
        global $DB;

        $DB->delete(Document::getTable(), [new QueryExpression('true')]);

        $this->createDocument('valid.txt', 'valid content');
        $this->createDocument('link only', null, ['filepath' => '']);

        $tester    = new CommandTester(new CheckDocumentsIntegrityCommand($this->documents_dir));
        $exit_code = $tester->execute([]);

        $this->assertSame(0, $exit_code);
        $this->assertStringContainsString('Valid documents: 1', $tester->getDisplay());
        $this->assertStringContainsString('Documents without file: 1', $tester->getDisplay());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function documentsDirProvider(): iterable
    {
        yield 'without trailing slash' => [false];
        yield 'with trailing slash' => [true];
    }

    #[DataProvider('documentsDirProvider')]
    public function testCheckOrphans(bool $trailing_slash): void
    {
        // Linked document
        $this->createDocument('linked.txt', 'linked content');

        // Linked image, with a valid thumbnail
        $image_path = $this->createDocument('image.png', 'image content');
        $this->createFile(preg_replace('/\.PNG$/', '_300-300.png', $image_path), 'thumbnail');

        // Orphan thumbnail, its original document does not exist anymore
        $this->createFile('PNG/ef/' . sha1('removed image') . '_300-300.png', 'orphan thumbnail');

        // Orphan file
        $orphan_path = 'PDF/12/' . sha1('orphan') . '.PDF';
        $this->createFile($orphan_path, 'orphan');

        // Ignored directories
        $this->createFile('_tmp/ignored.txt', 'ignored');
        $this->createFile('.hidden/ignored.txt', 'ignored');

        $documents_dir = $this->documents_dir . ($trailing_slash ? '/' : '');
        $tester        = new CommandTester(new CheckDocumentsIntegrityCommand($documents_dir));
        $exit_code     = $tester->execute(['--check-orphans' => true]);
        $display       = $tester->getDisplay();

        $this->assertSame(1, $exit_code);
        $this->assertStringContainsString($orphan_path . ': no matching document in database.', $display);
        $this->assertStringContainsString('Orphan thumbnail', $display);
        $this->assertStringNotContainsString('ignored.txt', $display);

        $this->assertStringContainsString('Checked files: 5', $display);
        $this->assertStringContainsString('Document files: 2', $display);
        $this->assertStringContainsString('Thumbnails: 1', $display);
        $this->assertStringContainsString('Orphan files: 1', $display);
        $this->assertStringContainsString('Orphan thumbnails: 1', $display);

        $this->assertLogFileContains($display, [$orphan_path, 'Orphan thumbnails: 1']);
    }

    #[DataProvider('documentsDirProvider')]
    public function testCheckOrphansWithoutIssue(bool $trailing_slash): void
    {
        $this->createDocument('linked.txt', 'linked content');
        $image_path = $this->createDocument('image.jpg', 'image content');
        $this->createFile(preg_replace('/\.JPG$/', '_1024-768.jpg', $image_path), 'thumbnail');

        $documents_dir = $this->documents_dir . ($trailing_slash ? '/' : '');
        $tester        = new CommandTester(new CheckDocumentsIntegrityCommand($documents_dir));
        $exit_code     = $tester->execute(['--check-orphans' => true]);

        $this->assertSame(0, $exit_code);
        $this->assertStringContainsString('Checked files: 3', $tester->getDisplay());
        $this->assertStringContainsString('Document files: 2', $tester->getDisplay());
        $this->assertStringContainsString('Thumbnails: 1', $tester->getDisplay());
        $this->assertStringContainsString('Unreadable directories: 0', $tester->getDisplay());
    }

    public function testCheckOrphansWithUnreadableDirectory(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('Root user can read any directory.');
        }

        $this->createDocument('linked.txt', 'linked content');
        $this->createFile('PDF/12/' . sha1('orphan') . '.PDF', 'orphan');
        $this->createFile('PDF/34/' . sha1('hidden') . '.PDF', 'not scanned');
        $unreadable_dir = $this->documents_dir . '/PDF/34';

        chmod($unreadable_dir, 0o000);
        try {
            $tester    = new CommandTester(new CheckDocumentsIntegrityCommand($this->documents_dir));
            $exit_code = $tester->execute(['--check-orphans' => true]);
        } finally {
            chmod($unreadable_dir, 0o755);
        }
        $display = $tester->getDisplay();

        // Scan is not stopped by the unreadable directory: other files are checked and the summary is displayed
        $this->assertSame(1, $exit_code);
        $this->assertStringContainsString('Unreadable directory ' . $unreadable_dir . ': its files cannot be checked.', $display);
        $this->assertStringContainsString('Checked files: 2', $display);
        $this->assertStringContainsString('Document files: 1', $display);
        $this->assertStringContainsString('Orphan files: 1', $display);
        $this->assertStringContainsString('Unreadable directories: 1', $display);

        $this->assertLogFileContains($display, ['Unreadable directory', 'Unreadable directories: 1']);
    }

    public function testDocumentAddedDuringOrphansCheckIsNotAnOrphan(): void
    {
        $command  = new CheckDocumentsIntegrityCommand($this->documents_dir);
        $filepath = 'PDF/56/' . sha1('uploaded during scan') . '.PDF';

        // Not linked yet: the file would be reported as an orphan
        $this->assertFalse($this->callPrivateMethod($command, 'isLinkedToDocument', $filepath));

        // Document added after the known filepaths have been loaded: the check made before reporting an orphan finds it
        $this->createDocument('uploaded during scan.pdf', null, ['filepath' => $filepath]);
        $this->assertTrue($this->callPrivateMethod($command, 'isLinkedToDocument', $filepath));
    }

    /**
     * Create a document in database, and its file (unless `$content` is null).
     *
     * @param array<string, mixed> $fields Fields overriding the default ones
     *
     * @return string The document filepath
     */
    private function createDocument(string $name, ?string $content, array $fields = []): string
    {
        global $DB;

        $sha1     = sha1($content ?? $name);
        $ext      = strtoupper(pathinfo($name, PATHINFO_EXTENSION) ?: 'TXT');
        $filepath = sprintf('%s/%s/%s.%s', $ext, substr($sha1, 0, 2), substr($sha1, 2), $ext);

        $fields = array_merge(
            [
                'name'     => $name,
                'filename' => $name,
                'filepath' => $filepath,
                'sha1sum'  => $sha1,
            ],
            $fields
        );
        $this->assertTrue($DB->insert(Document::getTable(), $fields));

        if ($content !== null) {
            $this->createFile($fields['filepath'], $content);
        }

        return (string) $fields['filepath'];
    }

    private function createFile(string $relative_path, string $content): void
    {
        $path = $this->documents_dir . '/' . $relative_path;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o755, true);
        }
        file_put_contents($path, $content);
    }

    /**
     * Check that the log file displayed by the command contains the given strings.
     *
     * @param string[] $expected
     */
    private function assertLogFileContains(string $display, array $expected): void
    {
        // Path may contain spaces, so it is captured until the end of the line
        $this->assertSame(1, preg_match('/Log file: (.+?)\r?$/m', $display, $matches));
        $log_file = $matches[1] ?? '';
        $this->assertFileExists($log_file);

        $log = file_get_contents($log_file);
        foreach ($expected as $string) {
            $this->assertStringContainsString($string, $log);
        }
    }
}
