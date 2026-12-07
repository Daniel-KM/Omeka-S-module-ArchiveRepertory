<?php declare(strict_types=1);

/*
 * Archive Repertory
 *
 * Keeps original names of files and put them in a hierarchical structure.
 *
 * Copyright Daniel Berthereau 2012-2024
 * Copyright BibLibre, 2016
 *
 * This software is governed by the CeCILL license under French law and abiding
 * by the rules of distribution of free software.  You can use, modify and/ or
 * redistribute the software under the terms of the CeCILL license as circulated
 * by CEA, CNRS and INRIA at the following URL "http://www.cecill.info".
 *
 * As a counterpart to the access to the source code and rights to copy, modify
 * and redistribute granted by the license, users are provided only with a
 * limited warranty and the software's author, the holder of the economic
 * rights, and the successive licensors have only limited liability.
 *
 * In this respect, the user's attention is drawn to the risks associated with
 * loading, using, modifying and/or developing or reproducing the software by
 * the user in light of its specific status of free software, that may mean that
 * it is complicated to manipulate, and that also therefore means that it is
 * reserved for developers and experienced professionals having in-depth
 * computer knowledge. Users are therefore encouraged to load and test the
 * software's suitability as regards their requirements in conditions enabling
 * the security of their systems and/or data to be ensured and, more generally,
 * to use and operate it in the same conditions as regards security.
 *
 * The fact that you are presently reading this means that you have had
 * knowledge of the CeCILL license and that you accept its terms.
 */

namespace ArchiveRepertory;

// Common may be installed but not registered in autoloader, in particular
// during upgrade. So dynamically register all classes of the module.
if (!defined('COMMON_PSR4_FALLBACK')) {
    foreach ([
        OMEKA_PATH . '/modules/Common/src',
        OMEKA_PATH . '/composer-addons/modules/Common/src',
        dirname(__DIR__) . '/Common/src',
    ] as $commonSrc) {
        if (file_exists($commonSrc . '/TraitModule.php')) {
            define('COMMON_PSR4_FALLBACK', $commonSrc);
            spl_autoload_register(static function ($class): void {
                if (str_starts_with($class, 'Common\\')) {
                    $file = COMMON_PSR4_FALLBACK . '/' . strtr(substr($class, 7), '\\', '/') . '.php';
                    if (file_exists($file)) {
                        require_once $file;
                    }
                }
            });
            break;
        }
    }
}

use ArchiveRepertory\Form\ConfigForm;
use ArchiveRepertory\Job\MoveItemFiles;
use Common\Stdlib\PsrMessage;
use Common\TraitModule;
use Laminas\EventManager\Event;
use Laminas\EventManager\SharedEventManagerInterface;
use Laminas\View\Renderer\PhpRenderer;
use Omeka\Entity\Item;
use Omeka\Entity\Media;
use Omeka\Module\AbstractModule;

/**
 * Archive Repertory.
 *
 * @copyright Daniel Berthereau, 2012-2026
 * @copyright BibLibre, 2016
 * @license http://www.cecill.info/licences/Licence_CeCILL_V2.1-en.txt
 */
class Module extends AbstractModule
{
    use TraitModule;

    const NAMESPACE = __NAMESPACE__;

    /**
     * Number of media to move from which the files are moved in background.
     */
    const BACKGROUND_THRESHOLD = 50;

    /**
     * Seconds a job waits for the end of a save that moves the same files.
     */
    const JOB_LOCK_TIMEOUT = 600;

    const LOCK_PREFIX = 'archiverepertory_item_';

    protected function preInstall(): void
    {
        $services = $this->getServiceLocator();
        $translator = $services->get('MvcTranslator');

        if (!method_exists($this, 'checkModuleActiveVersion') || !$this->checkModuleActiveVersion('Common', '3.4.98')) {
            $message = new \Omeka\Stdlib\Message(
                $translator->translate('The module %1$s should be upgraded to version %2$s or later.'), // @translate
                'Common', '3.4.98'
            );
            throw new \Omeka\Module\Exception\ModuleCannotInstallException((string) $message->setTranslator($translator));
        }
    }

    public function attachListeners(SharedEventManagerInterface $sharedEventManager): void
    {
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ItemAdapter::class,
            'api.create.post',
            [$this, 'afterSaveItem'],
            100
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ItemAdapter::class,
            'api.update.post',
            [$this, 'afterSaveItem'],
            100
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ItemAdapter::class,
            'api.delete.post',
            [$this, 'afterDeleteItem'],
            100
        );

        $sharedEventManager->attach(
            \Omeka\Api\Adapter\MediaAdapter::class,
            'api.create.post',
            [$this, 'afterUploadMedia'],
            100
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\MediaAdapter::class,
            'api.update.post',
            [$this, 'afterUploadMedia'],
            100
        );
    }

    public function getConfigForm(PhpRenderer $renderer)
    {
        $services = $this->getServiceLocator();
        $config = $services->get('Config');
        $settings = $services->get('Omeka\Settings');
        $form = $services->get('FormElementManager')->get(ConfigForm::class);

        $data = [];
        $defaultSettings = $config['archiverepertory']['config'];
        foreach ($defaultSettings as $name => $value) {
            $data[$name] = $settings->get($name, $value);
        }

        $form->init();
        $form->setData($data);
        $html = $renderer->render('archive-repertory/module/config', [
            'form' => $form,
        ]);
        return $html;
    }

    /**
     * Manage folders for attached files of items.
     */
    public function afterSaveItem(Event $event): void
    {
        // Do nothing during dry run, for example validation of a contribution
        // by module Contribute or tests. The resource should not be persisted,
        // so files should not be moved and the entity manager should not be
        // flushed.
        if ($event->getParam('request')?->getOption('validateOnly')) {
            return;
        }

        $this->moveItemFiles($event->getParam('response')->getContent());
    }

    /**
     * Move the files of the media of an item in a background job.
     *
     * The item is loaded once the lock is acquired, so its storage ids are the
     * ones of the database.
     *
     * @return int|null The number of media whose files were moved, or null
     * when another process moves the files of the item.
     */
    public function moveItemFilesInJob(int $itemId): ?int
    {
        if (!$this->lockItem($itemId, self::JOB_LOCK_TIMEOUT)) {
            return null;
        }
        try {
            $item = $this->getServiceLocator()->get('Omeka\EntityManager')->find(Item::class, $itemId);
            return $item ? $this->moveMediasFiles($item->getMedia()->toArray()) : 0;
        } finally {
            $this->unlockItem($itemId);
        }
    }

    /**
     * Move the files of the media of an item, or let a background job do it.
     *
     * Many files are moved in background, so the save is quick.
     */
    protected function moveItemFiles(Item $item): void
    {
        $medias = [];
        foreach ($item->getMedia() as $media) {
            if ($this->getNewStorageId($media) !== null) {
                $medias[] = $media;
            }
        }
        if (!$medias) {
            return;
        }

        $threshold = (int) $this->getServiceLocator()->get('Omeka\Settings')
            ->get('archiverepertory_background_threshold', self::BACKGROUND_THRESHOLD);
        if ($threshold && count($medias) >= $threshold) {
            $this->warnMoveInBackground($this->dispatchMoveJob($item), count($medias));
            return;
        }

        if (!$this->lockItem($item->getId(), 0)) {
            $this->warnItemLocked($item);
            return;
        }
        try {
            $this->moveMediasFiles($medias);
        } finally {
            $this->unlockItem($item->getId());
        }
    }

    /**
     * Move the files of media. The item should be locked.
     *
     * @param Media[] $medias
     * @return int The number of media whose files were moved.
     */
    protected function moveMediasFiles(array $medias): int
    {
        $moved = 0;
        foreach ($medias as $media) {
            $moved += (int) $this->afterSaveMedia($media);
        }
        return $moved;
    }

    /**
     * Lock the files of an item, so only one process moves them.
     *
     * Files and database are updated media by media, so two processes moving
     * the same files would break them. The lock of the database is released
     * when the process ends, even on a crash.
     */
    protected function lockItem(int $itemId, int $timeout): bool
    {
        return (bool) $this->getServiceLocator()->get('Omeka\Connection')
            ->fetchOne('SELECT GET_LOCK(?, ?)', [self::LOCK_PREFIX . $itemId, $timeout]);
    }

    protected function unlockItem(int $itemId): void
    {
        $this->getServiceLocator()->get('Omeka\Connection')
            ->fetchOne('SELECT RELEASE_LOCK(?)', [self::LOCK_PREFIX . $itemId]);
    }

    protected function warnItemLocked(Item $item): void
    {
        $services = $this->getServiceLocator();
        $message = new PsrMessage(
            'The files of item #{item_id} are being moved by another process, so they are not moved now.', // @translate
            ['item_id' => $item->getId()]
        );
        $services->get('ControllerPluginManager')->get('messenger')->addWarning($message);
        $services->get('Omeka\Logger')->warn($message);
    }

    /**
     * Get the storage id of a media when its files should be moved.
     */
    protected function getNewStorageId(Media $media): ?string
    {
        $services = $this->getServiceLocator();
        $ingesters = $services->get('Config')['archiverepertory']['ingesters'];
        if (!isset($ingesters[$media->getIngester()])) {
            return null;
        }
        $newStorageId = $services->get('ArchiveRepertory\FileManager')->getStorageId($media);
        return $media->getStorageId() == $newStorageId ? null : $newStorageId;
    }

    protected function dispatchMoveJob(Item $item): int
    {
        return (int) $this->getServiceLocator()->get('Omeka\Job\Dispatcher')
            ->dispatch(MoveItemFiles::class, ['item_id' => $item->getId()])
            ->getId();
    }

    protected function warnMoveInBackground(int $jobId, int $count): void
    {
        $services = $this->getServiceLocator();
        $message = new PsrMessage(
            'The files of {count} media are moved in background (job #{job_id}).', // @translate
            ['count' => $count, 'job_id' => $jobId]
        );
        $services->get('ControllerPluginManager')->get('messenger')->addWarning($message);
        $services->get('Omeka\Logger')->notice($message);
    }

    /**
     * Manage folders for media.
     */
    public function afterUploadMedia(Event $event): void
    {
        if ($event->getParam('request')?->getOption('validateOnly')) {
            return;
        }
        $media = $event->getParam('response')->getContent();
        if ($this->getNewStorageId($media) === null) {
            return;
        }
        $item = $media->getItem();
        if (!$this->lockItem($item->getId(), 0)) {
            $this->warnItemLocked($item);
            return;
        }
        try {
            $this->moveMediasFiles([$media]);
        } finally {
            $this->unlockItem($item->getId());
        }
    }

    /**
     * Set medias at the right place.
     *
     * @return bool True when the files were moved.
     */
    protected function afterSaveMedia(Media $media): bool
    {
        /**
         * @var \ArchiveRepertory\File\FileManager $fileManager
         * @var \ArchiveRepertory\File\FileWriter $fileWriter
         */
        $services = $this->getServiceLocator();
        $fileManager = $services->get('ArchiveRepertory\FileManager');
        $fileWriter = $services->get('ArchiveRepertory\FileWriter');

        // The storage id is computed just before the move, because it depends
        // on the files moved before (suffix for duplicate names).
        $newStorageId = $this->getNewStorageId($media);
        if ($newStorageId === null) {
            return false;
        }

        // The original file may be absent from the local storage for a
        // legitimate reason (remote store, media without a local original,
        // storage still in progress): warn and log, but do not move it.
        $path = $fileManager->getFullArchivePath('original');
        $filepath = $fileManager->concatWithSeparator($path, $media->getFilename());
        if (!$fileWriter->fileExists($filepath)) {
            if ($this->recoverMovedMedia($media)) {
                return true;
            }
            $message = new PsrMessage(
                'The original file is not in the local storage, so it is not moved: {filepath}.', // @translate
                ['filepath' => $filepath]
            );
            $services->get('ControllerPluginManager')->get('messenger')->addWarning($message);
            $services->get('Omeka\Logger')->warn($message);
            return false;
        }

        $extension = $media->getExtension();
        $newFilename = $extension ? $newStorageId . '.' . $extension : $newStorageId;

        // The files are moved all or none, so the database is updated only
        // when all of them are moved.
        if (!$fileManager->moveFilesInArchiveFolders($media->getFilename(), $newFilename)) {
            $message = new PsrMessage(
                'Cannot move files inside archive directory.' // @translate
            );
            $services->get('ControllerPluginManager')->get('messenger')->addError($message);
            $services->get('Omeka\Logger')->err($message);
            return false;
        }

        $this->updateStorageId($media, $newStorageId);
        return true;
    }

    /**
     * Complete the move of a media interrupted before the update of database.
     *
     * The original is searched under the expected name of the media, and it is
     * used only when no other media uses it and its hash is the media one.
     */
    protected function recoverMovedMedia(Media $media): bool
    {
        $sha256 = $media->getSha256();
        if (!$sha256) {
            return false;
        }

        $services = $this->getServiceLocator();
        /** @var \ArchiveRepertory\File\FileManager $fileManager */
        $fileManager = $services->get('ArchiveRepertory\FileManager');
        $connection = $services->get('Omeka\Connection');

        $storageIds = $fileManager->getExpectedStorageIdsOnDisk($media);
        if (!$storageIds) {
            return false;
        }

        $usedStorageIds = $connection->executeQuery(
            'SELECT `storage_id` FROM `media` WHERE `storage_id` IN (:storage_ids) AND `id` != :id',
            ['storage_ids' => $storageIds, 'id' => $media->getId()],
            ['storage_ids' => \Doctrine\DBAL\Connection::PARAM_STR_ARRAY]
        )->fetchFirstColumn();

        $extension = $media->getExtension();
        $path = $fileManager->getFullArchivePath('original');
        foreach (array_diff($storageIds, $usedStorageIds) as $storageId) {
            $filename = $extension ? $storageId . '.' . $extension : $storageId;
            if (hash_file('sha256', $fileManager->concatWithSeparator($path, $filename)) !== $sha256) {
                continue;
            }
            // Move the derivatives that may have been left behind.
            if (!$fileManager->moveFilesInArchiveFolders($media->getFilename(), $filename)) {
                return false;
            }
            $message = new PsrMessage(
                'The file of media #{media_id} was moved to "{filename}" by an interrupted process: the database was updated.', // @translate
                ['media_id' => $media->getId(), 'filename' => $filename]
            );
            $services->get('Omeka\Logger')->warn($message);
            $this->updateStorageId($media, $storageId);
            return true;
        }

        return false;
    }

    /**
     * Update the storage id in the database immediately, like the files.
     *
     * A flush by media would compute the changes of all the loaded entities
     * each time, so too long for an item with many media.
     */
    protected function updateStorageId(Media $media, string $storageId): void
    {
        $entityManager = $this->getServiceLocator()->get('Omeka\EntityManager');
        $entityManager->getConnection()->executeStatement(
            'UPDATE `media` SET `storage_id` = ? WHERE `id` = ?',
            [$storageId, $media->getId()]
        );
        $media->setStorageId($storageId);
        $entityManager->getUnitOfWork()
            ->setOriginalEntityProperty(spl_object_id($media), 'storageId', $storageId);
    }

    /**
     * Remove folders for attached files of items.
     *
     * The default files are removed with the standard process.
     */
    public function afterDeleteItem(Event $event): void
    {
        /** @var \ArchiveRepertory\File\FileManager $fileManager */
        $services = $this->getServiceLocator();
        $config = $services->get('Config');
        $fileManager = $services->get('ArchiveRepertory\FileManager');

        $item = $event->getParam('response')->getContent();
        $ingesters = $config['archiverepertory']['ingesters'];

        // Check if a folder was added without checking settings, because they
        // could change.
        foreach ($item->getMedia() as $media) {
            $ingester = $media->getIngester();
            if (!isset($ingesters[$ingester])) {
                continue;
            }

            // Check if there is a directory to remove. Note: only the "/" is
            // used during the saving.
            $filename = (string) $media->getFilename();
            if (strpos($filename, '/') === false) {
                continue;
            }

            $storageDir = dirname($filename);
            $fileManager->removeArchiveFolders($storageDir);
            // Whatever the result, continue the other medias.
        }
    }
}
