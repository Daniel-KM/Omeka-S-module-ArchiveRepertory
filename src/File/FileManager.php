<?php declare(strict_types=1);

namespace ArchiveRepertory\File;

use Common\Stdlib\PsrMessage;
use Laminas\Log\LoggerInterface;
use Laminas\Mvc\I18n\Translator;
use Omeka\Entity\Media;
use Omeka\Entity\Resource;
use Omeka\File\Exception\RuntimeException;
use Omeka\Mvc\Controller\Plugin\Messenger;
use Omeka\Settings\Settings;

class FileManager
{
    /**
     * @var \ArchiveRepertory\File\FileWriter
     */
    protected $fileWriter;

    /**
     * @var \Omeka\Mvc\Controller\Plugin\Messenger
     */
    protected $messenger;

    /**
     * @var \Omeka\Settings\Settings
     */
    protected $settings;

    /**
     * @var \Laminas\Mvc\I18n\Translator
     */
    protected $translator;

    /**
     * @var \Laminas\Log\LoggerInterface
     */
    protected $logger;

    /**
     * @var string
     */
    protected $basePath;

    /**
     * @var array
     */
    protected $ingesters;

    /**
     * @var array
     */
    protected $thumbnailTypes;

    /**
     * List of types (original, derivative and others), paths and extensions.
     *
     * @var array
     */
    protected $derivatives;

    public function __construct(
        FileWriter $fileWriter,
        Messenger $messenger,
        Settings $settings,
        Translator $translator,
        LoggerInterface $logger,
        string $basePath,
        array $ingesters,
        array $thumbnailTypes
    ) {
        $this->fileWriter = $fileWriter;
        $this->messenger = $messenger;
        $this->settings = $settings;
        $this->translator = $translator;
        $this->logger = $logger;
        $this->basePath = $basePath;
        $this->ingesters = $ingesters;
        $this->thumbnailTypes = $thumbnailTypes;
    }

    /**
     * Get the base filename from a filename path (remove the extension only).
     *
     * This method is used with standard hash name ("afbecd1234567890afbecd.jpg")
     * and Archive Repertory relative name ("1706/alpha.jpg"). In fact, this is
     * the central method of the module.
     *
     * @param string $name
     * @return string
     */
    public function getBaseName($name): string
    {
        $positionExtension = mb_strrpos($name, '.');
        return $positionExtension !== false && $positionExtension > 0
            ? mb_substr($name, 0, $positionExtension)
            : $name;
    }

    /**
     * Get the full storage id of a media according to current settings.
     *
     * Note: The directory separator is always "/" to simplify management of
     * files and checks.
     * Note: Unlike Omeka Classic, the storage id doesn’t include the extension.
     *
     * @param Media $media
     * @return string
     */
    public function getStorageId(Media $media): string
    {
        $storageId = $media->getStorageId();
        $currentFilename = $media->getFilename();

        [$folderName, $storageName] = $this->getExpectedStorageName($media);
        if ($this->settings->get('archiverepertory_media_convert') === 'hash') {
            $storageId = $storageName;
        }

        // Process the check of the storage name to get the storage id.
        if ($folderName) {
            $storageName = $folderName . $storageName;
        }
        $storageName = $this->getSingleFilename($storageName, $currentFilename);
        $newStorageId = pathinfo($storageName, PATHINFO_FILENAME);
        if ($folderName) {
            $newStorageId = $folderName . $newStorageId;
        }
        // The column "storage_id" is a varchar(190) with charset utf8mb4, so
        // the limit is 190 characters, not bytes.
        if (mb_strlen($newStorageId) > 190) {
            $message = $folderName
                ? new PsrMessage(
                    'Cannot move file "{file}" inside archive directory ("{dir}"): filepath longer than 190 characters.', // @translate
                    ['file' => pathinfo($media->getSource(), PATHINFO_BASENAME), 'dir' => $folderName]
                )
                : new PsrMessage(
                    'Cannot move file "{file}" inside archive directory: filepath longer than 190 characters.', // @translate
                    ['file' => pathinfo($media->getSource(), PATHINFO_BASENAME)]
                );
            $this->messenger->addError($message);
            $this->logger->err($message);
            return $storageId;
        }

        // The database allows 190 characters, but most file systems limit each
        // part of a path to 255 bytes, so a name in a non-latin script may be
        // rejected earlier. The stored file appends the extension to the
        // storage id, and the derivative files use ".jpg".
        $mediaExtension = (string) $media->getExtension();
        $extensionLength = max(strlen($mediaExtension) + 1, strlen('.jpg'));
        foreach (explode('/', $newStorageId) as $part) {
            if (strlen($part) + $extensionLength <= 255) {
                continue;
            }
            $message = new PsrMessage(
                'Cannot move file "{file}" inside archive directory: a part of the filepath is longer than 255 bytes, the limit of the file system.', // @translate
                ['file' => pathinfo($media->getSource(), PATHINFO_BASENAME)]
            );
            $this->messenger->addError($message);
            $this->logger->err($message);
            return $storageId;
        }

        return $newStorageId;
    }

    /**
     * Get the storage ids of the originals stored under the expected name of a
     * media, with or without the suffix added to make it unique.
     *
     * They are the candidates of a move interrupted before the update of the
     * database. The caller checks that they belong to the media.
     *
     * @return string[]
     */
    public function getExpectedStorageIdsOnDisk(Media $media): array
    {
        [$folderName, $storageName] = $this->getExpectedStorageName($media);
        $base = pathinfo($storageName, PATHINFO_FILENAME);
        $extension = (string) $media->getExtension();
        $fileExtension = $extension === '' ? '' : '.' . $extension;
        $folder = $this->concatWithSeparator($this->getFullArchivePath('original'), rtrim($folderName, '/'));
        $pattern = $this->escapeGlob($folder . DIRECTORY_SEPARATOR . $base)
            . '{,.[0-9]*}' . $this->escapeGlob($fileExtension);
        $regex = '~^' . preg_quote($base, '~') . '(?:\.\d+)?' . preg_quote($fileExtension, '~') . '$~';
        $storageIds = [];
        foreach ($this->fileWriter->glob($pattern, GLOB_BRACE) ?: [] as $filepath) {
            $filename = basename($filepath);
            if (preg_match($regex, $filename)) {
                $storageIds[] = $folderName . substr($filename, 0, strlen($filename) - strlen($fileExtension));
            }
        }
        return $storageIds;
    }

    /**
     * Get the folder and the name of the file of a media, before the check of
     * the duplicates.
     *
     * @return array The folder, empty or with a trailing "/", and the name.
     */
    protected function getExpectedStorageName(Media $media): array
    {
        $item = $media->getItem();
        $itemFolderName = $this->getResourceFolderName($item);
        $itemSet = $item->getItemSets()->first();
        $itemSetFolderName = $itemSet ? $this->getResourceFolderName($itemSet) : '';
        $folderName = ($itemSetFolderName ? $itemSetFolderName . '/' : '')
            . ($itemFolderName ? $itemFolderName . '/' : '');

        $mediaConvert = $this->settings->get('archiverepertory_media_convert');
        if ($mediaConvert == 'hash') {
            return [$folderName, $this->hashStorageName($media)];
        }

        $extension = $media->getExtension();
        $storageName = \ArchiveRepertory\Helpers::pathinfo($media->getSource(), PATHINFO_BASENAME);
        $storageName = $this->sanitizeName($storageName);
        $storageName = \ArchiveRepertory\Helpers::pathinfo($storageName, PATHINFO_FILENAME);
        $storageName = $this->convertFilenameTo($storageName, $mediaConvert);
        if ($extension) {
            $storageName = $storageName . '.' . $extension;
        }
        return [$folderName, $storageName];
    }

    /**
     * Get the archive folder from a type.
     *
     * @example "original" returns "/var/www/omeka/files/original".
     *
     * @param string $type
     * @return string Full archive path, or empty if none.
     */
    public function getFullArchivePath($type): string
    {
        $deriv = $this->getDerivatives();
        return isset($deriv[$type]) ? $deriv[$type]['path'] : '';
    }

    /**
     * Moves/renames a file and its derivatives inside archive/files subfolders.
     *
     * New folders are created if needed. Old folders are removed if empty.
     * No update of the database is done.
     *
     * The files are moved all or none: a file already at the destination is a
     * conflict and nothing is moved, and the files are moved back when a move
     * fails. A file absent from the source is skipped: no derivative, or file
     * already moved by an interrupted process.
     *
     * @param string $currentArchiveFilename Name of the current archive file to
     * move.
     * @param string $newArchiveFilename Name of the new archive file, with
     * archive folder if any (usually "collection/dc:identifier/").
     * @return bool True if files are moved, else set a message error.
     */
    public function moveFilesInArchiveFolders($currentArchiveFilename, $newArchiveFilename): bool
    {
        // A quick check to avoid some errors.
        $currentArchiveFilename = (string) $currentArchiveFilename;
        $newArchiveFilename = (string) $newArchiveFilename;
        if (trim($currentArchiveFilename) === '' || trim($newArchiveFilename) === '') {
            $message = new PsrMessage(
                'Cannot move file inside archive directory: no filename.' // @translate
            );
            $this->messenger->addError($message);
            $this->logger->err($message);
            return false;
        }

        // Move file only if it is not in the right place.
        // If the main file is at the right place, this is always the case for
        // the derivatives.
        $newArchiveFilename = str_replace('//', '/', $newArchiveFilename);
        if ($currentArchiveFilename == $newArchiveFilename) {
            return true;
        }

        $currentArchiveFolder = dirname($currentArchiveFilename);
        $newArchiveFolder = dirname($newArchiveFilename);

        // Determine the current and new derivative filename, standard
        // or not.
        $currentBase = $this->getBaseName($currentArchiveFilename);
        $newBase = $this->getBaseName($newArchiveFilename);

        // Check all the files before moving any of them.
        $moves = [];
        foreach ($this->getDerivatives() as $derivative) {
            foreach ($derivative['extension'] as $extension) {
                // Manage the original.
                if (is_null($extension)) {
                    $currentDerivativeFilename = $currentArchiveFilename;
                    $newDerivativeFilename = $newArchiveFilename;
                } elseif ($extension === '') {
                    $extension = pathinfo($currentArchiveFilename, PATHINFO_EXTENSION);
                    $extension = strlen($extension) ? '.' . $extension : '';
                    $currentDerivativeFilename = $currentBase . $extension;
                    $newDerivativeFilename = $newBase . $extension;
                } else {
                    $currentDerivativeFilename = $currentBase . $extension;
                    $newDerivativeFilename = $newBase . $extension;
                }

                $source = $this->concatWithSeparator($derivative['path'], $currentDerivativeFilename);
                if (!$this->fileWriter->fileExists($source)) {
                    continue;
                }
                $destination = $this->concatWithSeparator($derivative['path'], $newDerivativeFilename);
                if ($this->fileWriter->fileExists($destination)) {
                    $message = new PsrMessage(
                        'Cannot move file "{source}" to "{destination}": the destination exists already, so no file was moved.', // @translate
                        ['source' => $source, 'destination' => $destination]
                    );
                    $this->messenger->addError($message);
                    $this->logger->err($message);
                    return false;
                }
                $moves[] = [$source, $destination];
            }
        }

        $moved = [];
        foreach ($moves as [$source, $destination]) {
            if (!$this->moveFile($source, $destination)) {
                $this->moveFilesBack($moved);
                return false;
            }
            $moved[] = [$source, $destination];
        }

        // Remove all old empty folders.
        if ($currentArchiveFolder != $newArchiveFolder) {
            $this->removeArchiveFolders($currentArchiveFolder);
        }

        return true;
    }

    /**
     * Move back the files moved before a failure, last first.
     *
     * @param array $moved List of pairs of source and destination full paths.
     */
    protected function moveFilesBack(array $moved): void
    {
        foreach (array_reverse($moved) as [$source, $destination]) {
            if (@$this->fileWriter->rename($destination, $source)) {
                continue;
            }
            $message = new PsrMessage(
                'Cannot move back file "{destination}" to "{source}": move it manually.', // @translate
                ['source' => $source, 'destination' => $destination]
            );
            $this->messenger->addError($message);
            $this->logger->err($message);
        }
    }

    /**
     * Removes empty folders in the archive repertory.
     *
     * @param string $archiveFolder Name of folder to delete, without files dir.
     */
    public function removeArchiveFolders($archiveFolder): void
    {
        if (in_array($archiveFolder, ['.', '..', '/', '\\', ''])) {
            return;
        }

        foreach ($this->getDerivatives() as $derivative) {
            $folderPath = $this->concatWithSeparator($derivative['path'], $archiveFolder);
            // Of course, the main storage dir is not removed (in the case there
            // is no item folder).
            if (realpath($derivative['path']) != realpath($folderPath)) {
                // Check if there is an empty directory and remove it only in
                // that case. The directory may be not empty in multiple cases,
                // for example when the config changes or when there is a
                // duplicate name.
                $this->fileWriter->removeDir($folderPath, false);
            }
        }
    }

    public function concatWithSeparator($firstDir, $secondDir): string
    {
        if (empty($firstDir)) {
            return $secondDir;
        }
        if (empty($secondDir)) {
            return $firstDir;
        }
        $firstDir = rtrim($firstDir, DIRECTORY_SEPARATOR);
        $secondDir = ltrim($secondDir, DIRECTORY_SEPARATOR);
        return $firstDir . DIRECTORY_SEPARATOR . $secondDir;
    }

    /**
     * Get all archive folders with full paths and extensions.
     *
     * @return array
     */
    protected function getDerivatives(): array
    {
        if (is_null($this->derivatives)) {
            $this->derivatives = [];

            // Prepare standard paths and extensions.
            $derivatives = $this->getConfiguredTypes();
            $storagePath = $this->getLocalStoragePath();

            // Add specific paths and extensions
            foreach ($this->ingesters as $name => $params) {
                // Bypass internal ingesters.
                if ($params) {
                    $params['path'] = $this->concatWithSeparator($storagePath, $params['path']);
                    $derivatives[$name] = $params;
                }
            }
            $this->derivatives = $derivatives;
        }

        return $this->derivatives;
    }

    /**
     * Get the list of original and standard derivatives by type.
     *
     * Note: In Omeka S, the name and the path are the same.
     *
     * @return array
     */
    protected function getConfiguredTypes(): array
    {
        // No need to be static, it is called only from getDerivatives().
        $storagePath = $this->getLocalStoragePath();
        $types = [];
        $types['original'] = [
            'path' => $this->concatWithSeparator($storagePath, 'original'),
            'extension' => [null],
        ];
        foreach ($this->thumbnailTypes as $path => $value) {
            $value = [];
            $value['path'] = $this->concatWithSeparator($storagePath, $path);
            $value['extension'] = ['.jpg'];
            $types[$path] = $value;
        }
        return $types;
    }

    /**
     * Check if a file is a duplicate and return it with a suffix if needed.
     *
     * Note: The check is done on the basename, without extension, to avoid
     * issues with derivatives and because the table uses the basename too.
     * No check via database, because the file can be unsaved yet.
     *
     * @param string $filename
     * @param string $currentFilename It avoids to change when it is single.
     * @return string The unique filename, that can be the same as input name.
     */
    protected function getSingleFilename($filename, $currentFilename): string
    {
        // Get the partial path.
        $dirname = pathinfo($filename, PATHINFO_DIRNAME);

        // Get the real archive path.
        $fullOriginalPath = $this->getFullArchivePath('original');
        $filepath = $this->concatWithSeparator($fullOriginalPath, $filename);
        $folder = pathinfo($filepath, PATHINFO_DIRNAME);
        $name = pathinfo($filepath, PATHINFO_FILENAME);
        $extension = pathinfo($filepath, PATHINFO_EXTENSION);
        $currentFilepath = $this->concatWithSeparator($fullOriginalPath, $currentFilename);

        // Check the name.
        $checkName = $name;
        $existingFilepaths = $this->fileWriter->glob($this->escapeGlob($folder . DIRECTORY_SEPARATOR . $checkName) . '{.*,.,\,,}', GLOB_BRACE);

        // Check if the filename exists.
        if (empty($existingFilepaths)) {
            // Nothing to do.
        }
        // There are filenames, so check if the current one is inside.
        elseif (in_array($currentFilepath, $existingFilepaths)) {
            // Keep the existing one if there are many filepaths, but use the
            // default one if it is unique.
            if (count($existingFilepaths) > 1) {
                $checkName = pathinfo($currentFilename, PATHINFO_FILENAME);
            }
        }
        // Check folder for file with any extension or without any extension.
        else {
            $i = 0;
            while ($this->fileWriter->glob($this->escapeGlob($folder . DIRECTORY_SEPARATOR . $checkName) . '{.*,.,\,,}', GLOB_BRACE)) {
                $checkName = $name . '.' . ++$i;
            }
        }

        $result = ($dirname && $dirname !== '.' ? $dirname . DIRECTORY_SEPARATOR : '')
            . $checkName
            . ($extension ? '.' . $extension : '');
        return $result;
    }

    /**
     * Escape all glob patterns, starting with "\\".
     *
     * The names should already be sanitized, but they are escaped anyway.
     */
    protected function escapeGlob(string $string): string
    {
        return str_replace(['\\', '[', ']', '{', '}', '?', '*'], ['\\\\', '\[', '\]', '\{', '\}', '\?', '\*'], $string);
    }

    /**
     * Gets resource folder name from a resource and create folder if needed.
     *
     * @param Resource $resource
     * @return string Unique sanitized name of the resource.
     */
    protected function getResourceFolderName(?Resource $resource = null): string
    {
        // This check may allow to make Archive Repertory more compatible.
        if (is_null($resource)) {
            return '';
        }

        $resourceName = $resource->getResourceName();
        switch ($resourceName) {
            case 'item_sets':
                $folder = $this->settings->get('archiverepertory_item_set_folder');
                $prefix = $this->settings->get('archiverepertory_item_set_prefix');
                $convert = $this->settings->get('archiverepertory_item_set_convert');
                break;
            case 'items':
                $folder = $this->settings->get('archiverepertory_item_folder');
                $prefix = $this->settings->get('archiverepertory_item_prefix');
                $convert = $this->settings->get('archiverepertory_item_convert');
                break;
            default:
                throw new RuntimeException('[ArchiveRepertory] ' . (new PsrMessage(
                    'Unallowed resource type "{resource_name}".', // @translate
                    ['resource_name' => $resourceName]
                ))->setTranslator($this->translator));
        }

        if (empty($folder)) {
            return '';
        }

        switch ($folder) {
            case '':
                return '';
            case 'id':
                return (string) $resource->getId();
            default:
                $identifier = $this->getResourceIdentifier($resource, $folder, $prefix);
                $name = $this->sanitizeName($identifier);
                return empty($name)
                    ? (string) $resource->getId()
                    : $this->convertFilenameTo($name, $convert) ;
        }
    }

    /**
     * Gets first identifier of a resource.
     *
     * @param Resource $resource An item set or an item.
     * @param string $termId
     * @param string $prefix
     * @return string
     */
    protected function getResourceIdentifier(Resource $resource, $termId, $prefix): string
    {
        foreach ($resource->getValues() as $value) {
            if ($value->getProperty()->getId() != $termId) {
                continue;
            }
            if ($prefix) {
                $matches = [];
                preg_match('/^' . preg_quote($prefix, '/') . '(.*)/u', (string) $value->getValue(), $matches);
                if (isset($matches[1])) {
                    return trim($matches[1]);
                }
                continue;
            }
            return $value->getValue();
        }
        return '';
    }

    /**
     * Hash a stable single storage name for a specific media.
     *
     * Note: A random name is not used to avoid possible issues when the option
     * changes.
     * @see \Omeka\File\TempFile::getStorageId()
     *
     * @param Media $media
     * @return string
     */
    protected function hashStorageName(Media $media): string
    {
        return substr(hash('sha256', $media->getId() . '/' . $media->getSource()), 0, 40);
    }

    /**
     * Returns a sanitized string for folder or file path.
     *
     * The string should be a simple name, not a full path or url, because "/",
     * "\" and ":" are removed (so a path should be sanitized by part).
     *
     * @param string $string The string to sanitize.
     * @return string The sanitized string.
     */
    protected function sanitizeName($string): string
    {
        $string = (string) $string;
        // Ensure valid utf-8 storage id in database for each mode, so convert
        // to utf-8 even when the mode is "keep". It avoids issue when a "©" is
        // stored as Latin-1 or Windows-1252.
        if (!mb_check_encoding($string, 'UTF-8')) {
            $string = mb_convert_encoding($string, 'UTF-8', 'Windows-1252');
        }
        $string = strip_tags($string);
        // The first character is a space and the last one is a no-break space.
        $string = trim($string, ' /\\?<>:*%|"\'`&#; ');
        $string = $this->settings->get('archiverepertory_keep_parenthesis')
            ? str_replace(['{', '}'], ['[', ']'], $string)
            : str_replace(['(', '{', '}', ')'], ['[', '[', ']', ']'], $string);
        $string = preg_replace('/[[:cntrl:]\/\\\?<>:\*\%\|\"\'`\&\;#+\^\$\s]/', ' ', $string);
        // Use mb_substr(): in mode "keep" the name is still utf-8, so a cut
        // on bytes may split a multibyte character and store an invalid
        // storage id.
        $string = mb_substr(preg_replace('/\s+/', ' ', $string), -180);
        // Avoid name only with dots (".", "..", …) to avoid path traversal.
        return trim($string, '.');
    }

    /**
     * Returns a formatted string for folder or file name.
     *
     * Note: The string should be already sanitized.
     * The string should be a simple name, not a full path or url, because "/",
     * "\" and ":" are removed (so a path should be sanitized by part).
     *
     * See \ArchiveRepertoryPlugin::sanitizeName()
     *
     * @param string $string The string to sanitize.
     * @param string $format The format to convert to.
     * @return string The sanitized string.
     */
    protected function convertFilenameTo($string, $format): string
    {
        switch ($format) {
            case 'keep':
                return $string;
            case 'first letter':
                return $this->convertFirstLetterToAscii($string);
            case 'spaces':
                return $this->convertSpacesToUnderscore($string);
            case 'first and spaces':
                $string = $this->convertFilenameTo($string, 'first letter');
                return $this->convertSpacesToUnderscore($string);
            case 'full':
            default:
                return $this->convertNameToAscii($string);
        }
    }

    /**
     * Returns an unaccentued string for folder or file name.
     *
     * Note: The string should be already sanitized (so a valid utf-8 string).
     * Transliteration is delegated to transliterateToAscii().
     *
     * See \ArchiveRepertoryPlugin::convertFilenameTo()
     *
     * @param string $string The string to convert to ascii.
     * @return string The converted string to use as a folder or a file name.
     */
    protected function convertNameToAscii($string): string
    {
        $string = $this->transliterateToAscii((string) $string);
        $string = $this->settings->get('archiverepertory_keep_parenthesis')
            ? preg_replace('/[^[:alnum:]\[\]_\-\.\(\)#~@+:]/', '_', $string)
            : preg_replace('/[^[:alnum:]\[\]_\-\.#~@+:]/', '_', $string);
        return mb_substr(preg_replace('/_+/', '_', $string), -180);
    }

    /**
     * Convert utf-8 string to a plain ASCII equivalent.
     *
     * So: "École" => "Ecole", "Привет" => "Privet", "北京" => "bei jing").
     *
     * Uses the ICU transliterator when available, else iconv, else a last
     * resort html entity mapping that only covers Latin-1. The caller filters
     * the remaining non-ASCII characters.
     *
     * @deprecated Use Common\Stdlib\TextTransliterator since Common 3.4.92.
     *
     * @param string $string A valid UTF-8 string (see sanitizeName()).
     * @return string
     */
    protected function transliterateToAscii(string $string): string
    {
        // Skip invalid utf-8 string, so the caller replaces its bytes.
        if ($string === '' || preg_match('//u', $string) !== 1) {
            return $string;
        }

        if (class_exists(\Transliterator::class)) {
            $transliterator = \Transliterator::create('Any-Latin; Latin-ASCII; [:Nonspacing Mark:] Remove; NFC');
            if ($transliterator) {
                $result = $transliterator->transliterate($string);
                if ($result !== false) {
                    return $result;
                }
            }
        }

        $previousLocale = setlocale(LC_CTYPE, '0');
        setlocale(LC_CTYPE, 'C.UTF-8', 'en_US.UTF-8', 'C');
        $result = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $string);
        if ($previousLocale !== false) {
            setlocale(LC_CTYPE, $previousLocale);
        }
        if ($result !== false && $result !== null) {
            return $result;
        }

        // When intl and iconv are missing, only Latin-1 characters are mapped.
        $string = htmlentities($string, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $string = preg_replace('#\&([A-Za-z])(?:acute|cedil|circ|grave|lig|orn|ring|slash|th|tilde|uml|caron)\;#', '\1', $string);
        $string = preg_replace('#\&([A-Za-z]{2})(?:lig)\;#', '\1', $string);
        return preg_replace('#\&[^;]+\;#', '_', $string);
    }

    /**
     * Returns a formatted string for folder or file path (first letter only).
     *
     * Note: The string should be already sanitized.
     *
     * See \ArchiveRepertoryPlugin::convertFilenameTo()
     *
     * @param string $string The string to sanitize.
     * @return string The sanitized string.
     */
    protected function convertFirstLetterToAscii($string): string
    {
        $first = $this->convertNameToAscii($string);
        if (empty($first)) {
            return '';
        }
        return $first[0] . $this->substr_unicode($string, 1);
    }

    /**
     * Returns a formatted string for folder or file path (spaces only).
     *
     * Note: The string should be already sanitized.
     *
     * @param string $string The string to sanitize.
     * @return string The sanitized string.
     */
    protected function convertSpacesToUnderscore($string): string
    {
        return preg_replace('/\s+/', '_', $string);
    }

    /**
     * Get a sub string from a string when mb_substr is not available.
     *
     * @see http://www.php.net/manual/en/function.mb-substr.php#107698
     *
     * @param string $string
     * @param int $start
     * @param int $length (optional)
     * @return string
     */
    protected function substr_unicode($string, $start, $length = null): string
    {
        return implode(
            '',
            array_slice(
                preg_split('//u', $string, -1, PREG_SPLIT_NO_EMPTY),
                $start,
                $length
            )
        );
    }

    /**
     * Get the local storage path (by default the Omeka path + "/files").
     *
     * @return string
     */
    protected function getLocalStoragePath(): string
    {
        return $this->basePath;
    }

    /**
     * Checks if the folders exist in the archive repertory, then creates them.
     *
     * @param string $archiveFolder
     *   Name of folder to create inside archive dir.
     * @param string $pathFolder
     *   (Optional) Name of folder where to create archive folder. If not set,
     *   the archive folder will be created in all derivative paths.
     * @return bool True if each path is created, Exception if an error occurs.
     */
    protected function createArchiveFolders($archiveFolder, $pathFolder = ''): bool
    {
        if ($archiveFolder != '') {
            $folders = empty($pathFolder)
                ? $this->getDerivatives()
                : [['path' => $pathFolder]];
            foreach ($folders as $derivative) {
                $fullpath = $this->concatWithSeparator($derivative['path'], $archiveFolder);
                $this->createFolder($fullpath);
            }
        }
        return true;
    }

    /**
     * Checks and creates a folder.
     *
     * @note Currently, Omeka API doesn't provide a function to create a folder.
     *
     * @param string $path Full path of the folder to create.
     * @return bool True if the path is created
     * @throws \Omeka\File\Exception\RuntimeException
     */
    protected function createFolder($path): bool
    {
        if ($path == '') {
            return true;
        }

        if ($this->fileWriter->fileExists($path)) {
            if ($this->fileWriter->is_dir($path)) {
                @chmod($path, 0775);
                if ($this->fileWriter->is_writeable($path)) {
                    return true;
                }
                throw new RuntimeException('[ArchiveRepertory] ' . (new PsrMessage(
                    'Error directory non writeable: "{dir}".', // @translate
                    ['dir' => $path]
                ))->setTranslator($this->translator));
            }
            throw new RuntimeException('[ArchiveRepertory] ' . (new PsrMessage(
                'Failed to create folder "{dir}": a file with the same name exists…', // @translate
                ['dir' => $path]
            ))->setTranslator($this->translator));
        }

        if (!$this->fileWriter->mkdir($path, 0775)) {
            throw new RuntimeException('[ArchiveRepertory] ' . (new PsrMessage(
                'Error making directory: "{dir}".', // @translate
                ['dir' => $path]
            ))->setTranslator($this->translator));
        }
        @chmod($path, 0775);

        return true;
    }

    /**
     * Move a file, creating its folder if needed.
     *
     * @param string $source Full path of the file to move.
     * @param string $destination Full path of the destination.
     * @return bool True if success, else set a message error.
     */
    protected function moveFile($source, $destination): bool
    {
        try {
            $result = $this->createFolder(dirname($destination))
                && $this->fileWriter->rename($source, $destination);
        } catch (\Throwable $e) {
            $result = false;
        }
        if (!$result) {
            $message = new PsrMessage(
                'Error during move of a file from "{source}" to "{destination}".', // @translate
                ['source' => $source, 'destination' => $destination]
            );
            $this->messenger->addError($message);
            $this->logger->err($message);
        }
        return $result;
    }
}
