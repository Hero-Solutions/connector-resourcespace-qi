<?php

namespace App\Command;

use App\Entity\Resource;
use App\Qi\Qi;
use App\ResourceSpace\ResourceSpace;
use App\Util\HttpUtil;
use App\Util\ImageQueue;
use App\Util\StringUtil;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Parameter;
use JsonPath\JsonObject;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

class ProcessCommand extends Command
{
    private const DOWNLOAD_SUBDIRECTORY = 'downloads';

    private ParameterBagInterface $params;
    private EntityManagerInterface $entityManager;
    private bool $update;

    private ResourceSpace $resourceSpace;
    private Qi $qi;

    private bool $debug;
    private bool $verbose;
    private bool $fullProcessing;
    private array $fileSizes;
    private string $ftpFolder;
    private string $tmpFtpFolder;
    private string $ftpUser;
    private string $ftpGroup;
    private array $rsImportMapping;
    private array $rsFields;
    private array $rsFullDataFields;
    private string $qiUrl;
    private array $qiMappingToSelf;
    private string $qiLinkDamsPrefix;
    private array $qiMediaFolderIds;
    private array $qiImportMapping;

    private array $resourcesByResourceId;
    private array $inventoryNumbersByResourceId;
    private array $resourcesByFilename;
    private array $objectsByObjectId;
    private array $objectsByInventoryNumber;
    private array $qiImages;
    private array $linkedResources;
    /* @var $importedResources Resource[] */
    private array $importedResources;
    private array $previouslyLinkedResources = [];

    private HttpUtil $httpUtil;
    private string $qiReindexUrl;

    protected function configure(): void
    {
        $this
            ->setName('app:process')
            ->addOption('full-processing', null, InputOption::VALUE_NONE, 'Perform full processing, loading all Qi objects instead of only the recent ones.')
            ->setDescription('Links ResourceSpace resources to Qi objects, offloads resources where needed and exchanges metadata between both systems.');
    }

    public function __construct(ParameterBagInterface $params, EntityManagerInterface $entityManager)
    {
        $this->params = $params;
        $this->entityManager = $entityManager;
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $lockFile = fopen('/tmp/connector_process.lock', 'c');
        if($lockFile === false) {
            throw new RuntimeException('Could not open the connector process lock file.');
        }
        if(!flock($lockFile, LOCK_EX | LOCK_NB)) {
            fclose($lockFile);
            $output->writeln('<error>Another connector process is already running.</error>');
            return Command::FAILURE;
        }

        file_put_contents('/tmp/connector_process.pid', getmypid());
        try {
            $this->verbose = $input->getOption('verbose');
            $this->fullProcessing = $input->getOption('full-processing');
            $this->process();
            return Command::SUCCESS;
        } finally {
            if(file_exists('/tmp/connector_process.pid')) {
                unlink('/tmp/connector_process.pid');
            }
            flock($lockFile, LOCK_UN);
            fclose($lockFile);
        }
    }

    private function process(): void
    {
        $test = $this->params->get('test');
        $this->debug = $this->params->get('debug');
        $this->update = $this->params->get('update');
        $this->ftpFolder = $this->params->get('ftp_folder');
        if (!str_ends_with($this->ftpFolder, '/')) {
            $this->ftpFolder .= '/';
        }
        $this->tmpFtpFolder = $this->params->get('tmp_ftp_folder');
        if (!str_ends_with($this->tmpFtpFolder, '/')) {
            $this->tmpFtpFolder .= '/';
        }
        $this->ftpUser = $this->params->get('ftp_user');
        $this->ftpGroup = $this->params->get('ftp_group');
        $onlyOnlineRecords = $this->params->get('only_online_records');
        $recordsUpdatedSince = $this->params->get('records_updated_since');

        $allowedExtensions = $this->params->get('allowed_extensions');
        $allowedFiletypes = $this->params->get('allowed_filetypes');
        $this->fileSizes = $this->params->get('file_sizes');
        $forbiddenInventoryNumberPrefixes = $this->params->get('forbidden_inventory_number_prefixes');
        $forbiddenFilenamePostfixes = $this->params->get('forbidden_filename_postfixes');
        $creditConfig = $this->params->get('credit');

        $rsConfig = $this->params->get('resourcespace');
        $this->rsFields = $rsConfig['fields'];
        $rsLinkWithCmsValues = [];
        foreach ($rsConfig['linkwithcmsvalues'] as $value) {
            $rsLinkWithCmsValues[$value] = $value;
        }
        $this->rsImportMapping = $rsConfig['import_mapping'];
        $this->rsFullDataFields = $rsConfig['full_data_fields'];
        $maxFieldValueLength = $rsConfig['api']['max_field_value_length'];

        $qiConfig = $this->params->get('qi');
        $this->qiUrl = $qiConfig['url'];
        $this->qiReindexUrl = $qiConfig['reindex_url'];
        $this->qiLinkDamsPrefix = $qiConfig['link_dams_prefix'];
        $this->qiMediaFolderIds = $qiConfig['media_folder_ids'];
        $this->qiImportMapping = $qiConfig['import_mapping'];
        $this->qiMappingToSelf = $qiConfig['mapping_to_self'];

        $sslCertificateAuthority = $this->params->get('ssl_certificate_authority');

        $this->httpUtil = new HttpUtil($sslCertificateAuthority, $this->debug);

        //Do not reindex orphaned resources that never managed to get linked when they are older than 1 month
        //TODO rethink this approach, because when these older linked and orphaned resources are being manually removed from objects, the object gets bugged
//        $oneMonthAgo = new DateTime('-1 month');

        /* @var $importedResourcesObjects Resource[] */
        $importedResourcesObjects = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(Resource::class, 'r')
            // Doctrine hydrates one entity per pair even when the table contains duplicate rows.
            ->orderBy('r.linked', 'DESC')
//            ->where('r.importTimestamp > :oneMonthAgo')
//            ->setParameter('oneMonthAgo', $oneMonthAgo)
            ->getQuery()
            ->getResult();
        $this->resourceSpace = new ResourceSpace($rsConfig['api'], $this->httpUtil);
        $allResources = $this->resourceSpace->getAllResources(urlencode($rsConfig['search_query']));
        $this->storeResources($allResources, $rsLinkWithCmsValues, $allowedExtensions, $allowedFiletypes, $forbiddenInventoryNumberPrefixes, $forbiddenFilenamePostfixes);
        echo count($this->resourcesByResourceId) . ' resources total for ' . count($this->resourcesByFilename) . ' unique inventory numbers.' . PHP_EOL;
        $this->initializeImportTracking($importedResourcesObjects);

        $this->qi = new Qi($this->entityManager, $qiConfig, $creditConfig, $test, $this->debug, $this->update, $this->fullProcessing, $onlyOnlineRecords, $this->httpUtil, $maxFieldValueLength);
        $this->qi->retrieveAllObjects($recordsUpdatedSince);
        $this->objectsByObjectId = $this->qi->getObjectsByObjectId();
        $this->objectsByInventoryNumber = $this->qi->getObjectsByInventoryNumber();
        echo count($this->objectsByInventoryNumber) . ' Qi objects with inventory number (' . count($this->objectsByObjectId) . ' total).' . PHP_EOL;

        $this->qiImages = [];
        foreach($this->objectsByObjectId as $objectId => $object) {
            $this->qiImages[$objectId] = $this->qi->getMediaInfos($object, $this->qiImportMapping, $this->qiMappingToSelf);
        }

        $this->linkedResources = [];

        // An individual lookup for a new photo can also invalidate existing links on that object.
        $this->refreshNewImportTargets();

        // Missing Qi data must never erase the history that prevents duplicate imports.
        $this->reportMissingLinks();

        // Add Link DAMS and metadata to images in Qi that were imported in a previous run
        $this->linkImportedResources();

        // Update Qi image metadata with metadata from Qi objects
        $this->updateQiSelfMetadata();

        //Loop through all resources to offload images
        $this->offloadResources();
    }

    private function resourceKey(int $resourceId, int $objectId): string
    {
        return $resourceId . ':' . $objectId;
    }

    /** @param Resource[] $importedResourcesObjects */
    private function initializeImportTracking(array $importedResourcesObjects): void
    {
        $this->importedResources = [];
        $this->loadPreviouslyLinkedResources();
        foreach($importedResourcesObjects as $importedResource) {
            $key = $this->resourceKey($importedResource->getResourceId(), $importedResource->getObjectId());
            if($importedResource->getLinked() > 0) {
                $this->previouslyLinkedResources[$key] = true;
            }
            if (!isset($this->importedResources[$key]) || $importedResource->getLinked() > $this->importedResources[$key]->getLinked()) {
                $this->importedResources[$key] = $importedResource;
            }
        }
    }

    private function loadPreviouslyLinkedResources(): void
    {
        $this->previouslyLinkedResources = [];
        $result = $this->entityManager->getConnection()->executeQuery(
            'SELECT DISTINCT resource_id, object_id FROM unlinked_resource WHERE linked > 0'
        );
        foreach($result->iterateAssociative() as $row) {
            $this->previouslyLinkedResources[$this->resourceKey((int) $row['resource_id'], (int) $row['object_id'])] = true;
        }
        $result->free();
    }

    private function refreshNewImportTargets(): void
    {
        if ($this->fullProcessing) {
            return;
        }
        foreach ($this->inventoryNumbersByResourceId as $resourceId => $numbers) {
            foreach ($numbers as $number) {
                $object = $this->objectsByInventoryNumber[strtolower($number)] ?? null;
                if ($object !== null) {
                    $this->checkNewImportTarget($object, $number, $resourceId);
                }
            }
        }
    }

    private function checkNewImportTarget(object $object, string $number, int $resourceId): ?object
    {
        $id = (int) $object->id;
        if ($this->fullProcessing || $this->qi->objectRetrievalAttempted($id)) {
            return $this->qi->objectRetrievalFailed($id) ? null : $object;
        }
        $key = $this->resourceKey($resourceId, $id);
        if (isset($this->importedResources[$key]) || isset($this->previouslyLinkedResources[$key])
            || $this->findResourceLink($this->qiImages[$id], $resourceId) !== null) {
            return $object;
        }
        return $this->getObjectForNewLink($object, $number);
    }

    private function offloadResources(): void
    {
        foreach ($this->resourcesByFilename as $inventoryNumberKey => $resourcesByEnding) {
            foreach ($resourcesByEnding as $resources) {
                foreach ($resources as $resourceId => $position) {
                    $inventoryNumber = $this->inventoryNumbersByResourceId[$resourceId][$position];
                    $object = $this->objectsByInventoryNumber[$inventoryNumberKey] ?? null;
                    if ($object === null) {
                        echo 'Skipping inventory number ' . $inventoryNumber . ' for resource ' . $resourceId . ': no unique Qi object found.' . PHP_EOL;
                        continue;
                    }
                    if ($this->qi->objectRetrievalFailed($object->id)) {
                        echo 'WARNING: Deferring processing of resource ' . $resourceId . ' for object ' . $object->id . ' after a failed Qi retrieval.' . PHP_EOL;
                        continue;
                    }

                    $resource = $this->resourcesByResourceId[$resourceId];
                    $hasImage = $this->offloadResourceImage($object, $inventoryNumber, $resource);
                    if ($position === 0 && $hasImage && $this->update) {
                        // The partial-run check may have refreshed the object and its metadata.
                        $source = $this->objectsByInventoryNumber[$inventoryNumberKey];
                        $this->qi->updateResourceSpaceData($source, $resource, $resourceId, $this->rsFields, $this->rsImportMapping, $this->rsFullDataFields, $this->qiUrl, $this->resourceSpace);
                    }
                }
            }
        }
    }

    /** Whether the resource's image was found or successfully queued on this object. */
    private function offloadResourceImage(object $object, string $inventoryNumber, array $resource): bool
    {
        $resourceId = (int) $resource['ref'];
        $key = $this->resourceKey($resourceId, (int) $object->id);
        if (isset($this->linkedResources[$key])) {
            return true;
        }

        $object = $this->checkNewImportTarget($object, $inventoryNumber, $resourceId);
        if ($object === null) {
            return false;
        }
        $registered = isset($this->importedResources[$key]) || isset($this->previouslyLinkedResources[$key]);

        // An existing Link DAMS takes priority over any filename match, regardless of image order.
        $hasMatchingImage = false;
        $reindexUrl = $this->qiReindexUrl . $object->id;
        foreach ($this->qiImages[$object->id] as $image) {
            if (($image['link_dams'] ?? null) !== $this->qiLinkDamsPrefix . $resourceId) {
                continue;
            }
            if (!$registered && $this->update) {
                $this->linkManuallyImportedImage($object, $inventoryNumber, $image, $resourceId);
                $registered = true;
            }
            $hasMatchingImage = true;
            $this->qi->updateMetadata($image, $resource, $this->rsFields, $this->qiImportMapping, $this->qiLinkDamsPrefix, false, $reindexUrl);
        }
        if ($hasMatchingImage) {
            return true;
        }
        if ($registered) {
            if (isset($this->previouslyLinkedResources[$key]) && !isset($this->importedResources[$key])) {
                echo 'WARNING: Resource ' . $resourceId . ' was previously linked to object ' . $object->id
                    . '; automatic import and relinking are blocked. Manual review required.' . PHP_EOL;
            }
            return false;
        }

        // Older manually copied images can be linked by filename outside the automatic import folders.
        foreach ($this->qiImages[$object->id] as $id => $image) {
            if ($this->qi->hasLinkDams($image) || !isset($image['filename'])
                || (isset($image['media_folder_id']) && in_array($image['media_folder_id'], $this->qiMediaFolderIds))) {
                continue;
            }
            if ($this->filenamesMatch($resourceId, $resource[$this->rsFields['originalfilename']], $image['filename'])) {
                echo 'Found matching image ' . $resourceId . ' for object ' . $object->id . ' (inv ' . $inventoryNumber . ')' . PHP_EOL;
                if ($this->update) {
                    if (!$this->qi->updateMetadata($image, $resource, $this->rsFields, $this->qiImportMapping, $this->qiLinkDamsPrefix, true, $reindexUrl)) {
                        return false;
                    }
                    $this->qiImages[$object->id][$id]['link_dams'] = $this->qiLinkDamsPrefix . $resourceId;
                    $this->linkManuallyImportedImage($object, $inventoryNumber, $image, $resourceId);
                }
                return true;
            }
        }
        return $this->checkAndUploadImage($object, $inventoryNumber, $resourceId);
    }

    private function findResourceLink(array $images, int $resourceId): ?array
    {
        foreach($images as $image) {
            if(($image['link_dams'] ?? null) === $this->qiLinkDamsPrefix . $resourceId) {
                return $image;
            }
        }
        return null;
    }

    private function getObjectForNewLink(object $object, string $inventoryNumber, bool $afterReindex = false): ?object
    {
        $objectId = (int) $object->id;
        if ($afterReindex || !$this->fullProcessing) {
            $retrieved = $afterReindex ? $this->qi->refreshObject($objectId) : $this->qi->ensureObjectRetrieved($objectId);
            if (!$retrieved) {
                echo 'WARNING: Deferring new links and imports for object ' . $objectId
                    . '; the Qi retrieval failed.' . PHP_EOL;
                return null;
            }
            $this->objectsByObjectId = $this->qi->getObjectsByObjectId();
            $this->objectsByInventoryNumber = $this->qi->getObjectsByInventoryNumber();
        }
        $freshObject = $this->objectsByObjectId[$objectId] ?? null;
        $matchingObject = $this->objectsByInventoryNumber[strtolower($inventoryNumber)] ?? null;
        if ($freshObject === null) {
            unset($this->qiImages[$objectId]);
        } elseif ($freshObject !== $object) {
            $this->qiImages[$objectId] = $this->qi->getMediaInfos($freshObject, $this->qiImportMapping, $this->qiMappingToSelf);
        }
        if($freshObject === null || (int) ($matchingObject->id ?? 0) !== $objectId) {
            echo 'WARNING: Deferring new links and imports for object ' . $objectId
                . '; the refreshed object is unavailable or no longer matches inventory number ' . $inventoryNumber . '.' . PHP_EOL;
            return null;
        }
        return $freshObject;
    }

    private function checkAndUploadImage(object $object, string $inventoryNumber, int $resourceId): bool
    {
        $objectId = (int) $object->id;
        $key = $this->resourceKey($resourceId, $objectId);
        if (isset($this->importedResources[$key]) || isset($this->previouslyLinkedResources[$key])) {
            echo 'Skipping resource ' . $resourceId . ' for object ' . $objectId
                . ' because it already has an import registration or successful link history.' . PHP_EOL;
            return false;
        }
        echo 'Checking if resource ' . $resourceId . ' is to be uploaded to object ' . $objectId . ' (inventory number ' . $inventoryNumber . ')' . PHP_EOL;
        $allImages = $this->resourceSpace->getAllImages($resourceId);
        if (!is_array($allImages)) {
            echo 'WARNING: Could not retrieve the image sizes for resource ' . $resourceId . '.' . PHP_EOL;
            return false;
        }
        foreach ($this->fileSizes as $fileSize) {
            foreach ($allImages as $image) {
                if (($image['size_code'] ?? null) === $fileSize && !empty($image['extension']) && !empty($image['url'])) {
                    $extension = strtolower($image['extension']);
                    echo 'Uploading resource ' . $resourceId . ' to ' . $objectId . '-1.' . $extension . ' (inventory number ' . $inventoryNumber . ').' . PHP_EOL;
                    return $this->update && $this->queueImage($image['url'], $extension, $objectId, $resourceId, $inventoryNumber);
                }
            }
        }
        return false;
    }

    private function queueImage(string $url, string $extension, int $objectId, int $resourceId, string $inventoryNumber): bool
    {
        $download = $this->createDownloadFile();
        if ($download === false) {
            echo 'Error creating a temporary download in ' . $this->tmpFtpFolder . self::DOWNLOAD_SUBDIRECTORY
                . ' for resource ' . $resourceId . ' on object ' . $objectId . '.' . PHP_EOL;
            return false;
        }
        try {
            if (!@copy($url, $download)) {
                echo 'Error downloading resource ' . $resourceId . ' for object ' . $objectId . ' (inventory number ' . $inventoryNumber . ').' . PHP_EOL;
                return false;
            }
            clearstatcache(true, $download);
            $size = @getimagesize($download);
            $bytes = @filesize($download);
            if ($size === false || $size[0] <= 0 || $size[1] <= 0 || $bytes === false || $bytes <= 0) {
                echo 'WARNING: Unreadable image for resource ' . $resourceId . ' on object ' . $objectId
                    . ' (inventory number ' . $inventoryNumber . '); skipping this upload.' . PHP_EOL;
                return false;
            }

            $filename = $objectId . '-1.' . $extension;
            $path = $this->imageQueuePath($objectId, $filename, $extension);
            if ($path === null) {
                return false;
            }
            if (!@chmod($download, 0600) || !@chgrp($download, $this->ftpGroup) || !@chown($download, $this->ftpUser)) {
                echo 'Error setting FTP permissions for resource ' . $resourceId . ' on object ' . $objectId . '.' . PHP_EOL;
                return false;
            }
            // The registration below is the only record of this upload, so verify the database first.
            // Hours of HTTP-only work can precede this write and an idle connection would fail it.
            $this->qi->ping();
            if (!ImageQueue::move($download, $path)) {
                echo 'Error queuing resource ' . $resourceId . ' for object ' . $objectId . ' at ' . $path . '.' . PHP_EOL;
                return false;
            }
        } finally {
            if (is_file($download)) {
                unlink($download);
            }
        }

        // Qi can pick up the file immediately. Use the details measured before it was queued.
        $registration = new Resource();
        $registration->setImportTimestamp(new DateTime());
        $registration->setResourceId($resourceId);
        $registration->setObjectId($objectId);
        $registration->setInventoryNumber($inventoryNumber);
        $registration->setOriginalFilename($filename);
        $registration->setWidth($size[0]);
        $registration->setHeight($size[1]);
        $registration->setFilesize($bytes);
        $registration->setLinked(0);
        $this->entityManager->persist($registration);
        $this->entityManager->flush();
        $this->importedResources[$this->resourceKey($resourceId, $objectId)] = $registration;
        return true;
    }

    private function createDownloadFile(): string|false
    {
        // Both configured paths have a trailing slash. Reject a nested path before creating any directories.
        if (str_starts_with($this->tmpFtpFolder . self::DOWNLOAD_SUBDIRECTORY . '/', $this->ftpFolder)) {
            echo 'The download directory must be outside ftp_folder.' . PHP_EOL;
            return false;
        }
        if (!$this->ensureQueueDirectory($this->tmpFtpFolder)) {
            return false;
        }
        $queueDirectory = realpath($this->tmpFtpFolder);
        if ($queueDirectory === false) {
            return false;
        }
        $workingDirectory = rtrim($queueDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . self::DOWNLOAD_SUBDIRECTORY;
        $pickupDirectory = realpath($this->ftpFolder);
        if ($pickupDirectory !== false) {
            $pickupPrefix = rtrim($pickupDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            if (str_starts_with($workingDirectory . DIRECTORY_SEPARATOR, $pickupPrefix)) {
                echo 'The download directory must be outside ftp_folder.' . PHP_EOL;
                return false;
            }
            if (!ImageQueue::sameMount($queueDirectory, $pickupDirectory)) {
                echo 'Cannot confirm that tmp_ftp_folder and ftp_folder are on the same mount.' . PHP_EOL;
                return false;
            }
        }

        if (is_link($workingDirectory) || !$this->ensureQueueDirectory($workingDirectory)) {
            return false;
        }
        if (!ImageQueue::sameMount($queueDirectory, $workingDirectory)) {
            echo 'Cannot confirm that the download directory and tmp_ftp_folder are on the same mount.' . PHP_EOL;
            return false;
        }
        $download = @tempnam($workingDirectory, 'rs-qi-');
        // tempnam can fall back to the system temp directory. Only write image data in the configured folder.
        if ($download !== false && realpath(dirname($download)) !== $workingDirectory) {
            unlink($download);
            return false;
        }
        return $download;
    }

    private function imageQueuePath(int $objectId, string $filename, string $extension): ?string
    {
        if (!$this->ensureQueueDirectory($this->ftpFolder)) {
            return null;
        }
        $direct = $this->ftpFolder . $filename;
        $waiting = $this->tmpFtpFolder . $objectId . '/';
        // Check the waiting files first: the mover may be publishing one into the FTP slot.
        $hasWaitingFiles = is_dir($waiting) && glob($waiting . '*.' . $extension) !== [];
        clearstatcache(true, $direct);
        if (!$hasWaitingFiles && !file_exists($direct)) {
            return $direct;
        }
        if (!$this->ensureQueueDirectory($waiting)) {
            return null;
        }
        if (!ImageQueue::sameMount($waiting, $this->ftpFolder)) {
            echo 'Error queuing ' . $filename . ': the waiting and FTP directories must be on the same mount.' . PHP_EOL;
            return null;
        }
        $i = 0;
        do {
            $path = $waiting . $i . '.' . $extension;
            $i++;
        } while (file_exists($path));
        return $path;
    }

    private function ensureQueueDirectory(string $directory): bool
    {
        if (is_dir($directory)) {
            return true;
        }
        if (!@mkdir($directory, 0700, true)) {
            if (is_dir($directory)) {
                return true;
            }
            echo 'Error creating image queue directory ' . $directory . '.' . PHP_EOL;
            return false;
        }
        chgrp($directory, $this->ftpGroup);
        chown($directory, $this->ftpUser);
        return true;
    }

    private function linkManuallyImportedImage($object, $inventoryNumber, $image, $resourceId): void
    {
        $resourceObject = new Resource();
        $resourceObject->setImportTimestamp(new DateTime());
        $resourceObject->setResourceId($resourceId);
        $resourceObject->setObjectId($object->id);
        $resourceObject->setInventoryNumber($inventoryNumber);
        $resourceObject->setOriginalFilename('');
        $resourceObject->setWidth(0);
        $resourceObject->setHeight(0);
        $resourceObject->setFilesize(0);
        if (array_key_exists('original_filename', $image)) {
            if (!empty($image['original_filename'])) {
                $resourceObject->setOriginalFilename($image['original_filename']);
            }
        }
        if (array_key_exists('width', $image)) {
            if (!empty($image['width'])) {
                $resourceObject->setWidth(intval($image['width']));
            }
        }
        if (array_key_exists('height', $image)) {
            if (!empty($image['height'])) {
                $resourceObject->setHeight(intval($image['height']));
            }
        }
        if (array_key_exists('filesize', $image)) {
            if (!empty($image['filesize'])) {
                $resourceObject->setFilesize(intval($image['filesize']));
            }
        }
        $resourceObject->setLinked(2);
        $this->entityManager->persist($resourceObject);
        $this->entityManager->flush();

        $key = $this->resourceKey($resourceId, (int) $object->id);
        $this->importedResources[$key] = $resourceObject;
        $this->previouslyLinkedResources[$key] = true;
    }

    private function filenamesMatch($resourceId, $rsFilename, $qiFilename): bool
    {
        if(empty($rsFilename) || empty($qiFilename)) {
            return false;
        }

        $rsFilenameLower = strtolower($rsFilename);
        $qiFilenameLower = strtolower($qiFilename);

        if(preg_match('/^rs[0-9]+_.*$/', $qiFilenameLower)) {
            $resId = intval(preg_replace('/^rs([0-9]+)_.*$/', '$1', $qiFilenameLower));
            if($resId === $resourceId) {
                return true;
            }
        } else if(preg_match('/^rs[0-9]+-.*$/', $qiFilenameLower)) {
            $resId = intval(preg_replace('/^rs([0-9]+)-.*$/', '$1', $qiFilenameLower));
            if($resId === $resourceId) {
                return true;
            }
        }

        $rsFilenameWithoutExtension = pathinfo($rsFilenameLower, PATHINFO_FILENAME);
        $qiFilenameWithoutExtension = pathinfo($qiFilenameLower, PATHINFO_FILENAME);
        if ($rsFilenameWithoutExtension === $qiFilenameWithoutExtension) {
            return true;
        }

        if(preg_match('/^cat [0-9]+_.*$/', $rsFilenameWithoutExtension)) {
            $rsFilenameWithoutExtension = preg_replace('/^cat [0-9]+_(.*)$/', '$1', $rsFilenameWithoutExtension);
        }

        $rsFilenameUnderscores = str_replace('-', '_', $rsFilenameWithoutExtension);
        $qiFilenameUnderscores = str_replace('-', '_', $qiFilenameWithoutExtension);
        if ($rsFilenameUnderscores === $qiFilenameUnderscores) {
            return true;
        }

        if(str_ends_with($rsFilenameUnderscores, ' (r)')) {
            $rsFilenameUnderscores = substr($rsFilenameUnderscores, 0, -4) . '_r';
            if ($rsFilenameUnderscores === $qiFilenameUnderscores) {
                return true;
            }
        } else if(str_ends_with($rsFilenameUnderscores, ' (v)')) {
            $rsFilenameUnderscores = substr($rsFilenameUnderscores, 0, -4) . '_v';
            if ($rsFilenameUnderscores === $qiFilenameUnderscores) {
                return true;
            }
        }

        $rsFilenameUnderscores = str_replace(' ', '_', $rsFilenameUnderscores);
        $qiFilenameUnderscores = str_replace(' ', '_', $qiFilenameUnderscores);
        if ($rsFilenameUnderscores === $qiFilenameUnderscores) {
            return true;
        }

        if (str_ends_with($qiFilenameUnderscores, '_1')) {
            $qiFilenameUnderscores = substr($qiFilenameUnderscores, 0, -2);
            if ($rsFilenameUnderscores === $qiFilenameUnderscores) {
                return true;
            }
        }

        if (str_ends_with($rsFilenameUnderscores, '_1')) {
            $rsFilenameUnderscores = substr($rsFilenameUnderscores, 0, -2);
            if ($rsFilenameUnderscores === $qiFilenameUnderscores) {
                return true;
            }
        }

        if(str_starts_with($qiFilenameUnderscores, 'as')) {
            $qiFilenameUnderscores = substr($qiFilenameUnderscores, 1);
            if ($rsFilenameUnderscores === $qiFilenameUnderscores) {
                return true;
            }
        }
        if(str_starts_with($rsFilenameUnderscores, 'as')) {
            $rsFilenameUnderscores = substr($rsFilenameUnderscores, 1);
            if ($rsFilenameUnderscores === $qiFilenameUnderscores) {
                return true;
            }
        }
        return false;
    }

    private function storeResources($allResources, $rsLinkWithCmsValues, $allowedExtensions, $allowedFiletypes, $forbiddenInventoryNumberPrefixes, $forbiddenFilenamePostfixes): void
    {
        $this->resourcesByResourceId = [];
        $this->inventoryNumbersByResourceId = [];
        $this->resourcesByFilename = [];
        foreach($allResources as $resource) {
            $resourceId = (int) $resource['ref'];
            if (!isset($rsLinkWithCmsValues[$resource[$this->rsFields['linkwithcms']] ?? ''])) {
                continue;
            }
            $rsFilename = $resource[$this->rsFields['originalfilename']] ?? '';
            $extension = strtolower(pathinfo($rsFilename, PATHINFO_EXTENSION));
            $fileExtension = $resource[$this->rsFields['fileextension']] ?? '';
            $filetype = $resource[$this->rsFields['filetype']] ?? '';
            if (!in_array($extension, $allowedExtensions) && !in_array($fileExtension, $allowedExtensions) && !in_array($filetype, $allowedFiletypes)) {
                echo 'Resource ' . $resourceId . ($extension === '' ? ' has no extension (' : ' has forbidden extension (') . $rsFilename . ')' . PHP_EOL;
                continue;
            }
            $basename = pathinfo($rsFilename, PATHINFO_FILENAME);
            foreach ($forbiddenFilenamePostfixes as $postfix) {
                if (str_ends_with($basename, $postfix)) {
                    echo 'Resource ' . $resourceId . ' has forbidden filename (' . $basename . ')' . PHP_EOL;
                    continue 2;
                }
            }

            $field = $this->rsFields['inventorynumber'];
            $value = $resource[$field] ?? '';
            if (is_int($value)) {
                $value = (string) $value;
            }
            if (!is_string($value) || strlen($value) >= 180 || array_key_exists('inventorynumber', $this->rsFullDataFields)) {
                // A search result can end in the middle of a number that also exists in Qi.
                $value = $this->resourceSpace->getFullFieldValue($resourceId, $field);
                if ($value === null) {
                    echo 'WARNING: Could not read the complete inventory numbers for resource ' . $resourceId . '.' . PHP_EOL;
                    continue;
                }
            }
            if ($this->debug) {
                echo 'Resource ' . $resourceId . ' for inventory numbers ' . $value . PHP_EOL;
            }
            $numbers = $this->parseInventoryNumbers($value, $forbiddenInventoryNumberPrefixes, $resourceId);
            if ($numbers === []) {
                if (preg_match('/^[\s,]*$/u', $value)) {
                    echo 'Resource ' . $resourceId . ' has no inventory number.' . PHP_EOL;
                }
                continue;
            }
            $resource[$field] = $value;
            $this->resourcesByResourceId[$resourceId] = $resource;
            $this->inventoryNumbersByResourceId[$resourceId] = $numbers;
            // Keep the existing image order (_01, _01_det1, _02, ..., _M01) within each Qi object.
            preg_match('/_(M?[0-9]+(?:_retouche[0-9]*|_[rd]et[0-9]*)?)$/', $basename, $match);
            $ending = $match[1] ?? '9999999999999999999';
            foreach ($numbers as $position => $number) {
                $this->resourcesByFilename[strtolower($number)][$ending][$resourceId] = $position;
            }
        }
        foreach (array_keys($this->resourcesByFilename) as $key) {
            ksort($this->resourcesByFilename[$key]);
        }
    }

    /** The original position is significant: only position zero can supply ResourceSpace metadata. */
    private function parseInventoryNumbers(string $value, array $forbiddenPrefixes, int $resourceId): array
    {
        $numbers = [];
        $seen = [];
        foreach ($this->splitInventoryNumbers($value) as $position => $part) {
            $number = preg_replace('/^\s+|\s+$/u', '', $part);
            if ($number === null || $number === '') {
                continue;
            }
            // Each registration can store up to 255 characters for its individual number.
            if (preg_match('/^.{256}/us', $number)) {
                echo 'WARNING: Skipping an inventory number longer than 255 characters for resource ' . $resourceId . '.' . PHP_EOL;
                continue;
            }
            foreach ($forbiddenPrefixes as $prefix) {
                if (str_starts_with($number, $prefix)) {
                    echo 'Resource ' . $resourceId . ' has forbidden inventory number (' . $number . ')' . PHP_EOL;
                    continue 2;
                }
            }
            $key = strtolower($number);
            if (!isset($seen[$key])) {
                $numbers[$position] = $number;
                $seen[$key] = true;
            }
        }
        return $numbers;
    }

    private function splitInventoryNumbers(string $value): array
    {
        if (!str_contains($value, ',') || !str_contains($value, '(')) {
            return explode(',', $value);
        }

        // Only a matched pair protects a comma. Nested parentheses belong to the same number.
        $openings = [];
        $closingByOpening = [];
        $length = strlen($value);
        for ($i = 0; $i < $length; $i++) {
            if ($value[$i] === '(') {
                $openings[] = $i;
            } elseif ($value[$i] === ')' && $openings !== []) {
                $closingByOpening[array_pop($openings)] = $i;
            }
        }

        $parts = [];
        $start = 0;
        for ($i = 0; $i < $length; $i++) {
            if (isset($closingByOpening[$i])) {
                $i = $closingByOpening[$i];
            } elseif ($value[$i] === ',') {
                $parts[] = substr($value, $start, $i - $start);
                $start = $i + 1;
            }
        }
        $parts[] = substr($value, $start);
        return $parts;
    }

    private function reportMissingLinks(): void
    {
        foreach($this->importedResources as $ir) {
            if($ir->getLinked() > 0) {
                //TODO what if the object is gone from Qi?
                if(array_key_exists($ir->getObjectId(), $this->objectsByObjectId)) {
                    $linked = false;
                    $images = $this->qiImages[$ir->getObjectId()];
                    foreach($images as $id => $image) {
                        if (array_key_exists('link_dams', $image)) {
                            if($image['link_dams'] === $this->qiLinkDamsPrefix . $ir->getResourceId()) {
                                $linked = true;
                                break;
                            }
                        }
                    }
                    if(!$linked) {
                        echo 'WARNING: No RS link found for resource ' . $ir->getResourceId() . ' on object ' . $ir->getObjectId()
                            . '; keeping its successful import registration. No automatic reimport or relinking.' . PHP_EOL;
                    }
                }
            }
        }
    }

    private function linkImportedResources(): void
    {
        $twoWeeksAgo = new DateTime('-2 weeks');
        $pendingByObject = [];
        foreach ($this->importedResources as $key => $registration) {
            if ($registration->getLinked() !== 0) {
                continue;
            }
            if (isset($this->previouslyLinkedResources[$key]) || $registration->getImportTimestamp() < $twoWeeksAgo) {
                echo 'WARNING: Pending import for resource ' . $registration->getResourceId() . ' on object ' . $registration->getObjectId()
                    . ' requires manual review (successful link history or import older than two weeks).'
                    . ' Registration retained; no automatic reimport or relinking.' . PHP_EOL;
                continue;
            }
            if (!$this->isInventoryNumberStillListed($registration)) {
                echo 'Skipping pending link for resource ' . $registration->getResourceId() . ': inventory number ' . $registration->getInventoryNumber() . ' is no longer listed for processing.' . PHP_EOL;
                continue;
            }
            $pendingByObject[$registration->getObjectId()][$key] = $registration;
        }

        foreach ($pendingByObject as $objectId => $pending) {
            foreach ($pending as $key => $registration) {
                $object = $this->objectsByObjectId[$objectId] ?? null;
                if ($object === null) {
                    echo 'Skipping pending link for resource ' . $registration->getResourceId() . ': no active Qi object ' . $objectId . '.' . PHP_EOL;
                    unset($pending[$key]);
                } elseif ($this->getObjectForNewLink($object, $registration->getInventoryNumber()) === null) {
                    unset($pending[$key]);
                }
            }
            if ($pending === []) {
                continue;
            }
            $matches = $this->matchPendingImages($pending, $this->qiImages[$objectId]);
            $reindexUrl = $this->qiReindexUrl . $objectId;
            if ($this->update && $this->httpUtil->get($reindexUrl) !== false && count($matches) < count($pending)) {
                // Newly imported media can become visible only after Qi reindexes the active object.
                $number = reset($pending)->getInventoryNumber();
                if ($this->getObjectForNewLink($this->objectsByObjectId[$objectId], $number, afterReindex: true) === null) {
                    continue;
                }
                $matches = $this->matchPendingImages($pending, $this->qiImages[$objectId]);
            }
            foreach ($pending as $key => $registration) {
                $resourceId = $registration->getResourceId();
                $image = $matches[$key] ?? null;
                if ($image === null) {
                    echo 'ERROR: No matching image found for resource ' . $resourceId . ' with object ' . $objectId . ' (inventory number ' . $registration->getInventoryNumber() . ')' . PHP_EOL;
                    continue;
                }
                if ($this->update) {
                    $addLink = !$this->qi->hasLinkDams($image);
                    $updated = $this->qi->updateMetadata($image, $this->resourcesByResourceId[$resourceId], $this->rsFields,
                        $this->qiImportMapping, $this->qiLinkDamsPrefix, $addLink, $reindexUrl);
                    if ($addLink && !$updated) {
                        continue;
                    }
                    $this->qiImages[$objectId][$image['id']]['link_dams'] = $this->qiLinkDamsPrefix . $resourceId;
                    $registration->setLinked(1);
                    $this->entityManager->persist($registration);
                    $this->entityManager->flush();
                    $this->previouslyLinkedResources[$key] = true;
                }
                $this->linkedResources[$key] = true;
            }
        }
    }

    private function matchPendingImages(array $pending, array $images): array
    {
        $matches = [];
        foreach ($pending as $key => $registration) {
            $resourceId = $registration->getResourceId();
            $image = $this->findResourceLink($images, $resourceId)
                ?? $this->qi->getMatchingImageToBeLinked($images, $registration->getOriginalFilename(),
                    $registration->getWidth(), $registration->getHeight(), $registration->getFilesize(), $this->qiMediaFolderIds);
            if ($image !== null) {
                $matches[$key] = $image;
                // Reserve the image in this snapshot so two pending photos cannot claim it.
                $images[$image['id']]['link_dams'] = $this->qiLinkDamsPrefix . $resourceId;
            }
        }
        return $matches;
    }

    private function isInventoryNumberStillListed(Resource $registration): bool
    {
        foreach ($this->inventoryNumbersByResourceId[$registration->getResourceId()] ?? [] as $number) {
            if (strcasecmp($number, $registration->getInventoryNumber()) === 0) {
                return true;
            }
        }
        return false;
    }

    private function updateQiSelfMetadata(): void
    {
        foreach($this->objectsByObjectId as $objectId => $object) {
            if(!$this->qi->objectRetrievalFailed($objectId) && !empty($this->qiImages[$objectId])) {
                $hasLinkDams = false;
                foreach ($this->qiImages[$objectId] as $id => $image) {
                    if($this->qi->hasLinkDams($image)) {
                        $hasLinkDams = true;
                        break;
                    }
                }

                if($hasLinkDams) {
                    $toUpdate = [];
                    $jsonObject = new JsonObject($object);
                    foreach($this->qiMappingToSelf as $key => $jsonPath) {
                        $result = $jsonObject->get($jsonPath);
                        if (!empty($result) && is_array($result)) {
                            $result = $result[0];
                            foreach ($this->qiImages[$objectId] as $id => $image) {
                                if($this->qi->hasLinkDams($image)) {
                                    $changed = false;
                                    if (!array_key_exists($key, $image)) {
                                        $changed = true;
                                    } else if ($image[$key] !== $result && !(empty($image[$key]) && empty($result))) {
                                        $changed = true;
                                    }
                                    if ($changed) {
                                        if (!array_key_exists($image['id'], $toUpdate)) {
                                            $toUpdate[$image['id']] = [];
                                        }
                                        $toUpdate[$image['id']][$key] = $result;
                                    }
                                }
                            }
                        }
                    }
                    if(!empty($toUpdate)) {
                        foreach($toUpdate as $id => $newData) {
                            $data = [
                                'id' => $id,
                                'record' => $newData
                            ];
                            $this->qi->putMetadata($data);
                        }
                    }
                }
            }
        }
    }
}
