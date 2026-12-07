<?php declare(strict_types=1);

namespace ArchiveRepertoryTest;

use ArchiveRepertory\Job\MoveItemFiles;
use Omeka\Entity\Job;
use Omeka\Entity\Media;

/**
 * Guarantees the core invariant of the module: whenever a file is relocated,
 * whether by this module or triggered by another module or the API, the file is
 * never lost and the name stored in database always matches the file on disk.
 */
class FileRelocationTest extends AbstractArchiveRepertoryTestCase
{
    /**
     * @var \Omeka\Api\Representation\ItemRepresentation
     */
    protected $item;

    public function setUp(): void
    {
        parent::setUp();
        $this->item = $this->createItem([]);
    }

    /**
     * Upload a single file into the item and return its stored media id.
     */
    protected function uploadFile(string $name): int
    {
        $this->editItem($this->item->id(), [
            'o:media' => [$this->uploadMedia(0)],
        ], $this->buildFiles([0 => $name]));
        $this->assertResponseStatusCode(302);
        $item = $this->api()->read('items', $this->item->id())->getContent();
        $medias = $item->media();
        return (int) $medias[count($medias) - 1]->id();
    }

    protected function mediaEntity(int $mediaId): Media
    {
        // Read through a fresh application so the entity reflects the database.
        return $this->getEntityManager()->find(Media::class, $mediaId);
    }

    /**
     * When metadata changes the target folder, the file (and its derivatives)
     * must be physically moved: present at the new place, gone from the old,
     * content preserved and database in sync.
     */
    public function testRelocationOnFolderChangeKeepsFile(): void
    {
        $this->settings()->set('archiverepertory_item_folder', 'id');
        $this->settings()->set('archiverepertory_media_convert', 'keep');

        $mediaId = $this->uploadFile('photo.png');
        $itemId = $this->item->id();
        $oldFilename = $itemId . '/photo.png';

        $this->assertSame($oldFilename, $this->mediaEntity($mediaId)->getFilename());
        $this->assertMediaFileConsistency($oldFilename);
        $this->assertDerivativesExist($oldFilename);

        // Another change (here a title used as folder) relocates the file
        // without re-uploading it.
        $this->settings()->set('archiverepertory_item_folder', 1);
        $this->settings()->set('archiverepertory_item_convert', 'full');
        $this->editItem($itemId, [
            'dcterms:title' => [$this->literal(1, 'New Folder')],
            'o:media' => [$this->existingMedia($mediaId)],
        ]);
        $this->assertResponseStatusCode(302);

        $newFilename = 'New_Folder/photo.png';
        $media = $this->mediaEntity($mediaId);
        $this->assertSame($newFilename, $media->getFilename(), 'Database name not updated.');
        $this->assertMediaFileConsistency($newFilename);
        $this->assertDerivativesExist($newFilename);

        // Nothing left behind.
        $this->assertFileDoesNotExist($this->storePath('original', $oldFilename), 'Old original was not moved.');
        $this->assertDerivativesAbsent($oldFilename);
    }

    /**
     * Re-saving without any folder change must be a no-op: no move, no loss,
     * stable database name.
     */
    public function testResaveWithoutChangeIsStable(): void
    {
        $this->settings()->set('archiverepertory_item_folder', 'id');
        $this->settings()->set('archiverepertory_media_convert', 'keep');

        $mediaId = $this->uploadFile('photo.png');
        $filename = $this->item->id() . '/photo.png';
        $this->assertMediaFileConsistency($filename);

        $this->editItem($this->item->id(), [
            'o:media' => [$this->existingMedia($mediaId)],
        ]);
        $this->assertResponseStatusCode(302);

        $this->assertSame($filename, $this->mediaEntity($mediaId)->getFilename());
        $this->assertMediaFileConsistency($filename);
    }

    /**
     * If the original file is missing (deleted elsewhere, or an undetected
     * error during a previous conversion), the module must not update the
     * database name to a place where no file exists: the stored name stays
     * consistent with what is actually on disk and an error is reported.
     */
    public function testMissingOriginalDoesNotBreakConsistency(): void
    {
        $this->settings()->set('archiverepertory_item_folder', 'id');
        $this->settings()->set('archiverepertory_media_convert', 'keep');

        $mediaId = $this->uploadFile('photo.png');
        $itemId = $this->item->id();
        $filename = $itemId . '/photo.png';

        // Simulate an external removal of the original file.
        unlink($this->storePath('original', $filename));

        // Trigger a relocation attempt.
        $this->settings()->set('archiverepertory_item_folder', 1);
        $this->settings()->set('archiverepertory_item_convert', 'full');
        $this->editItem($itemId, [
            'dcterms:title' => [$this->literal(1, 'New Folder')],
            'o:media' => [$this->existingMedia($mediaId)],
        ]);
        $this->assertResponseStatusCode(302);

        // The database name is unchanged (no move claimed for a missing file).
        $this->assertSame($filename, $this->mediaEntity($mediaId)->getFilename());
        // No file was created at the hypothetical new location.
        $this->assertFileDoesNotExist($this->storePath('original', 'New_Folder/photo.png'));
        // A missing local original is legitimate: a warning, not an error.
        $this->assertNotEmpty($this->warningMessages(), 'A missing original should raise a warning.');
    }

    /**
     * A dry run (validateOnly, as used by module Contribute to validate a
     * contribution) must not move any file nor flush: the file stays in place
     * and the database name is unchanged, even though the proposed metadata
     * would have changed the target folder.
     */
    public function testValidateOnlyDoesNotMoveFileNorFlush(): void
    {
        $this->settings()->set('archiverepertory_item_folder', 'id');
        $this->settings()->set('archiverepertory_media_convert', 'keep');

        $mediaId = $this->uploadFile('photo.png');
        $itemId = $this->item->id();
        $filename = $itemId . '/photo.png';
        $this->assertMediaFileConsistency($filename);

        // Simulate a contribution validation: the proposed title would move the
        // file to another folder, but the resource must not be persisted.
        $this->settings()->set('archiverepertory_item_folder', 1);
        $this->settings()->set('archiverepertory_item_convert', 'full');
        $this->api()->update('items', $itemId, [
            'dcterms:title' => [$this->literal(1, 'New Folder')],
        ], [], [
            'isPartial' => true,
            'flushEntityManager' => false,
            'validateOnly' => true,
        ]);
        $this->getEntityManager()->clear();

        // File untouched, database name unchanged, no phantom file created.
        $this->assertMediaFileConsistency($filename);
        $this->assertSame($filename, $this->mediaEntity($mediaId)->getFilename());
        $this->assertFileDoesNotExist($this->storePath('original', 'New_Folder/photo.png'));
    }

    /**
     * A duplicate target name must be suffixed, so no existing file is ever
     * overwritten or lost.
     */
    public function testDuplicateTargetIsSuffixedNotOverwritten(): void
    {
        $this->settings()->set('archiverepertory_item_folder', 'id');
        $this->settings()->set('archiverepertory_media_convert', 'keep');

        $this->editItem($this->item->id(), [
            'o:media' => [$this->uploadMedia(0), $this->uploadMedia(1)],
        ], $this->buildFiles([0 => 'photo.png', 1 => 'photo.png']));
        $this->assertResponseStatusCode(302);

        $item = $this->api()->read('items', $this->item->id())->getContent();
        $itemId = $this->item->id();
        $filenames = $this->mediaFilenames($item);
        $this->assertEquals([
            $itemId . '/photo.png',
            $itemId . '/photo.1.png',
        ], $filenames);
        foreach ($filenames as $filename) {
            $this->assertMediaFileConsistency($filename);
        }
    }

    /**
     * Upload a file in the folder of the item, then set the folder to the
     * title, so the next save relocates it to "New_Folder/photo.png".
     *
     * @return array The media id and the current filename.
     */
    protected function prepareRelocation(): array
    {
        $this->settings()->set('archiverepertory_item_folder', 'id');
        $this->settings()->set('archiverepertory_media_convert', 'keep');
        $mediaId = $this->uploadFile('photo.png');
        $filename = $this->item->id() . '/photo.png';
        $this->assertMediaFileConsistency($filename);
        $this->assertDerivativesExist($filename);
        $this->settings()->set('archiverepertory_item_folder', 1);
        $this->settings()->set('archiverepertory_item_convert', 'full');
        return [$mediaId, $filename];
    }

    protected function relocate(int $mediaId): void
    {
        $this->editItem($this->item->id(), [
            'dcterms:title' => [$this->literal(1, 'New Folder')],
            'o:media' => [$this->existingMedia($mediaId)],
        ]);
        $this->assertResponseStatusCode(302);
    }

    /**
     * When a file cannot be moved, the files already moved are moved back and
     * the database is not updated.
     */
    public function testFailedMoveRollsBackFilesAndKeepsDatabase(): void
    {
        [$mediaId, $filename] = $this->prepareRelocation();

        // A file in place of the folder of a derivative makes its move fail,
        // after the move of the original.
        @mkdir($this->storePath('large'), 0775, true);
        file_put_contents($this->storePath('large', 'New_Folder'), '');

        try {
            $this->relocate($mediaId);
        } finally {
            unlink($this->storePath('large', 'New_Folder'));
        }

        $this->assertSame($filename, $this->mediaEntity($mediaId)->getFilename());
        $this->assertMediaFileConsistency($filename);
        $this->assertDerivativesExist($filename);
        $this->assertFileDoesNotExist($this->storePath('original', 'New_Folder/photo.png'));
        $this->assertNotEmpty($this->errorMessages());
    }

    /**
     * A file already at the destination of a derivative is a conflict: nothing
     * is moved and the database is not updated.
     */
    public function testDestinationConflictMovesNothing(): void
    {
        [$mediaId, $filename] = $this->prepareRelocation();

        @mkdir($this->storePath('medium', 'New_Folder'), 0775, true);
        file_put_contents($this->storePath('medium', 'New_Folder/photo.jpg'), 'stale');

        $this->relocate($mediaId);

        $this->assertSame($filename, $this->mediaEntity($mediaId)->getFilename());
        $this->assertMediaFileConsistency($filename);
        $this->assertDerivativesExist($filename);
        $this->assertFileDoesNotExist($this->storePath('original', 'New_Folder/photo.png'));
        $this->assertSame('stale', file_get_contents($this->storePath('medium', 'New_Folder/photo.jpg')));
        $this->assertNotEmpty($this->errorMessages());
    }

    /**
     * A move interrupted after the move of the original (time limit, crash)
     * is completed on the next save: the derivatives are moved and the
     * database is updated.
     */
    public function testInterruptedMoveIsRecovered(): void
    {
        [$mediaId, $filename] = $this->prepareRelocation();

        @mkdir($this->storePath('original', 'New_Folder'), 0775, true);
        rename($this->storePath('original', $filename), $this->storePath('original', 'New_Folder/photo.png'));

        $this->relocate($mediaId);

        $newFilename = 'New_Folder/photo.png';
        $this->assertSame($newFilename, $this->mediaEntity($mediaId)->getFilename());
        $this->assertMediaFileConsistency($newFilename);
        $this->assertDerivativesExist($newFilename);
        $this->assertDerivativesAbsent($filename);
    }

    /**
     * A file found under the expected name is not used when it is not the
     * file of the media.
     */
    public function testRecoveryRejectsAnotherFile(): void
    {
        [$mediaId, $filename] = $this->prepareRelocation();

        @mkdir($this->storePath('original', 'New_Folder'), 0775, true);
        file_put_contents($this->storePath('original', 'New_Folder/photo.png'), 'another file');
        unlink($this->storePath('original', $filename));

        $this->relocate($mediaId);

        $this->assertSame($filename, $this->mediaEntity($mediaId)->getFilename());
        $this->assertSame('another file', file_get_contents($this->storePath('original', 'New_Folder/photo.png')));
        $this->assertNotEmpty($this->warningMessages());
    }

    /**
     * From the threshold, the files are moved by a background job, not during
     * the save.
     */
    public function testManyMediaAreMovedInBackground(): void
    {
        [$mediaId, $filename] = $this->prepareRelocation();
        $this->settings()->set('archiverepertory_background_threshold', 1);

        $this->relocate($mediaId);
        $this->assertSame($filename, $this->mediaEntity($mediaId)->getFilename());
        $this->assertMediaFileConsistency($filename);
        $this->assertNotEmpty($this->warningMessages());
        $this->assertCount(1, MockDispatchStrategy::$jobIds);

        $this->runMoveJob();
        $this->assertSame('New_Folder/photo.png', $this->mediaEntity($mediaId)->getFilename());
        $this->assertMediaFileConsistency('New_Folder/photo.png');
        $this->assertDerivativesExist('New_Folder/photo.png');
    }

    /**
     * While another process (a job or a save) moves the files of the item,
     * neither a save nor a job moves them.
     */
    public function testLockedItemIsNotMoved(): void
    {
        [$mediaId, $filename] = $this->prepareRelocation();
        $this->settings()->set('archiverepertory_background_threshold', 1);
        $this->relocate($mediaId);
        $this->assertCount(1, MockDispatchStrategy::$jobIds);
        $this->settings()->set('archiverepertory_background_threshold', 0);

        $connection = $this->getApplication()->getServiceManager()->get('Omeka\Connection');
        $other = \Doctrine\DBAL\DriverManager::getConnection($connection->getParams());
        $lock = \ArchiveRepertory\Module::LOCK_PREFIX . $this->item->id();
        $this->assertSame(1, (int) $other->fetchOne('SELECT GET_LOCK(?, 0)', [$lock]));
        try {
            $this->relocate($mediaId);
            $this->assertSame($filename, $this->mediaEntity($mediaId)->getFilename());
            $this->assertMediaFileConsistency($filename);
            $this->assertNotEmpty($this->warningMessages());

            $module = $this->getApplication()->getServiceManager()
                ->get('ModuleManager')->getModule('ArchiveRepertory');
            $start = microtime(true);
            $reflection = new \ReflectionMethod($module, 'lockItem');
            $reflection->setAccessible(true);
            $this->assertFalse($reflection->invoke($module, $this->item->id(), 1));
            $this->assertGreaterThanOrEqual(0.9, microtime(true) - $start);
            $this->assertSame($filename, $this->mediaEntity($mediaId)->getFilename());
        } finally {
            $other->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
            $other->close();
        }

        $this->runMoveJob();
        $this->assertSame('New_Folder/photo.png', $this->mediaEntity($mediaId)->getFilename());
        $this->assertMediaFileConsistency('New_Folder/photo.png');
    }

    /**
     * The job is declared to the module JobQueue, even when it is not installed,
     * so it is never queued twice and it is resumed when the server kills it.
     */
    public function testJobIsDeclaredToJobQueue(): void
    {
        $config = $this->getApplication()->getServiceManager()->get('Config');
        $rule = $config['jobqueue']['jobs'][MoveItemFiles::class] ?? null;
        $this->assertSame(['group' => 'default', 'resume' => 10], $rule);
    }

    /**
     * Run the last dispatched job like the cli does.
     */
    protected function runMoveJob(): void
    {
        $services = $this->getApplication()->getServiceManager();
        $entityManager = $services->get('Omeka\EntityManager');
        $entityManager->clear();
        $job = $entityManager->find(Job::class, end(MockDispatchStrategy::$jobIds));
        $this->assertSame(MoveItemFiles::class, $job->getClass());
        $job->setStatus(Job::STATUS_IN_PROGRESS);
        $entityManager->flush();
        (new MoveItemFiles($job, $services))->perform();
        $job->setStatus(Job::STATUS_COMPLETED);
        $entityManager->flush();
    }
}
