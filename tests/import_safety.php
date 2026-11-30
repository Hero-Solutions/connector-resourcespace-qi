<?php
// Standalone offline regression tests. Deliberately do not load Composer,
// Symfony, application configuration, .env files, or real database/HTTP clients.
namespace Doctrine\ORM {
    interface EntityManagerInterface {}
    class EntityManager implements EntityManagerInterface
    {
        public array $persisted = [];
        public function __construct(public object $connection, public array $resources = []) {}
        public function getConnection(): object { return $this->connection; }
        public function persist($entity): void { $this->persisted[] = $entity; }
        public function flush(): void {}
        public function remove($entity): void { throw new \RuntimeException('Import registrations must not be deleted'); }
        public function createQueryBuilder(): object
        {
            return new class($this->resources) {
                private \DateTimeInterface $cutoff;
                public function __construct(private array $resources) {}
                public function select(...$args): self { return $this; }
                public function from(...$args): self { return $this; }
                public function where(...$args): self { return $this; }
                public function setParameter($name, $value): self { $this->cutoff = $value; return $this; }
                public function getQuery(): self { return $this; }
                public function getResult(): array
                {
                    return array_values(array_filter($this->resources,
                        fn($resource) => $resource->getImportTimestamp() > $this->cutoff));
                }
            };
        }
    }
}
namespace Symfony\Component\Console\Command { class Command {} }
namespace Symfony\Component\Console\Input { interface InputInterface {} }
namespace Symfony\Component\Console\Output { interface OutputInterface {} }
namespace Symfony\Component\DependencyInjection\ParameterBag { interface ParameterBagInterface {} }
namespace App\Command {
    // Local file-copy fixtures never change ownership.
    function chown($path, $owner): bool { return true; }
    function chgrp($path, $group): bool { return true; }
    function tempnam(string $directory, string $prefix): string|false
    {
        return \tempnam($GLOBALS['fixtureTempFallbackDirectory'] ?? $directory, $prefix);
    }
    function copy(string $source, string $destination): bool
    {
        if (isset($GLOBALS['fixtureCopy'])) {
            return ($GLOBALS['fixtureCopy'])($source, $destination);
        }
        return \copy($source, $destination);
    }
}
namespace JsonPath {
    class JsonObject
    {
        public function __construct(private object $record) {}
        public function get(string $path): mixed { return $this->record->{substr($path, 2)} ?? null; }
    }
}
namespace App\ResourceSpace {
    require __DIR__ . '/../src/ResourceSpace/ResourceSpace.php';
    class FixtureResourceSpace extends ResourceSpace
    {
        public array $imageRequests = [];
        public array $images = [['size_code' => 'scr', 'extension' => 'jpg', 'url' => 'fixture-only']];
        public array $imagesByResource = [];
        public array $fields = [];
        public array $fieldWrites = [];
        public function __construct() {}
        public function getRawResourceFieldData($id): mixed { return $this->fields[$id] ?? null; }
        public function updateField($id, $field, $value, $nodeValue = false): mixed
        {
            $this->fieldWrites[$id][$field] = $value;
            return true;
        }
        public function getAllImages($id): array
        {
            $this->imageRequests[] = $id;
            return $this->imagesByResource[$id] ?? $this->images;
        }
    }
}
namespace App\Util {
    function stat(string $path): array|false
    {
        $result = \stat($path);
        if ($result !== false && $path === ($GLOBALS['fixtureOtherDeviceDirectory'] ?? null)) {
            $result['dev']++;
        }
        return $result;
    }
    class HttpUtil
    {
        public array $requests = [];
        public array $delta = [];
        public array $objects = [];
        public array $objectResponses = [];
        public array $objectsAfterReindex = [];
        public array $puts = [];
        public string|bool $putResult = 'ok';
        public function put($url, $headers, $json, $username, $password): string|bool
        {
            $this->puts[] = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            return $this->putResult;
        }
        public function get($url, $username = null, $password = null): string|bool
        {
            $this->requests[] = $url;
            if (preg_match('~^fixture:reindex/(\d+)$~', $url, $matches)) {
                $id = (int) $matches[1];
                if (isset($this->objectsAfterReindex[$id])) {
                    $this->objects[$id] = $this->objectsAfterReindex[$id];
                }
                return 'ok';
            }
            if (preg_match('~/get/object/id/(\d+)/~', $url, $matches)) {
                if (array_key_exists((int) $matches[1], $this->objectResponses)) {
                    return $this->objectResponses[(int) $matches[1]];
                }
                $records = isset($this->objects[(int) $matches[1]]) ? [$this->objects[(int) $matches[1]]] : [];
            } else {
                $records = $this->delta;
            }
            return json_encode((object) ['records' => $records], JSON_THROW_ON_ERROR);
        }
    }
}
namespace {
    require __DIR__ . '/../src/Entity/Resource.php';
    require __DIR__ . '/../src/Util/ImageQueue.php';
    require __DIR__ . '/../src/Qi/Qi.php';
    require __DIR__ . '/../src/Command/ProcessCommand.php';
    require __DIR__ . '/../src/Command/PlaceImagesInFtpFolderCommand.php';

    use App\Command\ProcessCommand;
    use App\Entity\Resource;
    use App\Qi\Qi;
    use App\ResourceSpace\FixtureResourceSpace;
    use App\ResourceSpace\ResourceSpace;
    use App\Util\HttpUtil;
    use Doctrine\ORM\EntityManager;

    class FixtureConnection
    {
        public array $cache = [];
        public array $staging = [];
        public array $archives = [];
        public array $writes = [];
        public int $closes = 0;
        public bool $failNextWrite = false;
        public int $failSelectOne = 0;
        public function executeQuery(string $sql): object
        {
            if ($sql === 'SELECT metadata FROM qi_object') {
                $rows = array_map(fn($record) => ['metadata' => json_encode($record, JSON_THROW_ON_ERROR)], array_values($this->cache));
            } elseif ($sql === 'SELECT DISTINCT resource_id, object_id FROM unlinked_resource WHERE linked > 0') {
                $rows = array_values(array_filter($this->archives, fn($row) => $row['linked'] > 0));
            } elseif ($sql === 'SELECT 1') {
                if ($this->failSelectOne > 0) {
                    $this->failSelectOne--;
                    throw new RuntimeException('Simulated idle connection');
                }
                $rows = [];
            } else {
                throw new RuntimeException('Unexpected fixture query: ' . $sql);
            }
            return new class($rows) {
                public function __construct(private array $rows) {}
                public function iterateAssociative(): iterable { yield from $this->rows; }
                public function free(): void {}
            };
        }
        public function fetchOne(string $sql): int
        {
            return match ($sql) {
                'SELECT COUNT(*) FROM qi_object' => count($this->cache),
                'SELECT COUNT(*) FROM qi_object_staging' => count($this->staging),
                default => throw new RuntimeException('Unexpected fixture count: ' . $sql)
            };
        }
        public function executeStatement(string $sql, array $params = []): void
        {
            if ($this->failNextWrite) {
                $this->failNextWrite = false;
                throw new RuntimeException('Simulated idle connection');
            }
            if ($sql === 'RENAME TABLE qi_object TO qi_object_previous, qi_object_staging TO qi_object') {
                $this->cache = $this->staging;
                $this->staging = [];
                return;
            }
            if ($sql === 'DROP TABLE IF EXISTS qi_object_staging' || $sql === 'CREATE TABLE qi_object_staging LIKE qi_object') {
                $this->staging = [];
                return;
            }
            if ($sql === 'DROP TABLE IF EXISTS qi_object_previous' || $sql === 'DROP TABLE qi_object_previous') {
                return;
            }
            if (!preg_match('/^INSERT INTO (qi_object|qi_object_staging) /', $sql, $matches)) {
                throw new RuntimeException('Unexpected fixture statement: ' . $sql);
            }
            $this->writes[] = $matches[1];
            $record = json_decode($params['metadata'], false, 512, JSON_THROW_ON_ERROR);
            if ($matches[1] === 'qi_object') {
                $this->cache[$params['object_id']] = $record;
            } else {
                $this->staging[$params['object_id']] = $record;
            }
        }
        public function close(): void { $this->closes++; }
    }

    class FixtureQi extends Qi
    {
        public array $metadataWrites = [];
        public int $rsMetadataUpdates = 0;
        public array $rsSources = [];
        public bool $writeSucceeds = true;
        public bool $applyRsMapping = false;
        public int $matchingAttempts = 0;
        public function __construct(...$arguments)
        {
            if ($arguments !== []) { parent::__construct(...$arguments); }
        }
        public function updateMetadata($image, $resource, $fields, $mapping, $prefix, $addLink, $reindex): bool
        {
            $this->metadataWrites[] = ['id' => $image['id'], 'addLink' => $addLink];
            return $this->writeSucceeds;
        }
        public function updateResourceSpaceData($object, $resource, $id, $fields, $mapping, $fullFields, $url, ResourceSpace $rs): void
        {
            $this->rsMetadataUpdates++;
            $this->rsSources[] = [$id, $object->id];
            if ($this->applyRsMapping) {
                parent::updateResourceSpaceData($object, $resource, $id, $fields, $mapping, $fullFields, $url, $rs);
            }
        }
        public function getMatchingImageToBeLinked($images, $filename, $width, $height, $filesize, $folders): array|null
        {
            $this->matchingAttempts++;
            return parent::getMatchingImageToBeLinked($images, $filename, $width, $height, $filesize, $folders);
        }
    }

    function check(bool $condition, string $message): void
    {
        if (!$condition) { throw new RuntimeException($message); }
    }
    function setValue(object $object, string $property, mixed $value): void
    {
        (new ReflectionProperty($object, $property))->setValue($object, $value);
    }
    function value(object $object, string $property): mixed
    {
        return (new ReflectionProperty($object, $property))->getValue($object);
    }
    function call(object $object, string $method, mixed ...$arguments): mixed
    {
        return (new ReflectionMethod($object, $method))->invoke($object, ...$arguments);
    }
    function capture(callable $action): string
    {
        ob_start();
        try { $action(); return ob_get_contents(); }
        finally { ob_end_clean(); }
    }
    function runFixtureMover(string $ftp, string $waiting): string
    {
        $params = new class($ftp, $waiting) implements \Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface {
            public function __construct(private string $ftp, private string $waiting) {}
            public function get(string $name): mixed
            {
                return match ($name) {
                    'ftp_folder' => $this->ftp, 'tmp_ftp_folder' => $this->waiting,
                    'debug', 'update' => true, 'ftp_user', 'ftp_group' => 'fixture'
                };
            }
        };
        $mover = (new ReflectionClass(\App\Command\PlaceImagesInFtpFolderCommand::class))->newInstanceWithoutConstructor();
        setValue($mover, 'params', $params);
        $input = new class implements \Symfony\Component\Console\Input\InputInterface {};
        $output = new class implements \Symfony\Component\Console\Output\OutputInterface {};
        return capture(fn() => call($mover, 'execute', $input, $output));
    }
    function resource(int $id = 196614, int $object = 13720, int $linked = 1, int $age = 45): Resource
    {
        $resource = new Resource();
        $resource->setResourceId($id);
        $resource->setObjectId($object);
        $resource->setLinked($linked);
        $resource->setImportTimestamp(new DateTime('-' . $age . ' days'));
        $resource->setInventoryNumber('fixture');
        $resource->setOriginalFilename($object . '-1.jpg');
        $resource->setWidth(2000);
        $resource->setHeight(1500);
        $resource->setFilesize(12345);
        return $resource;
    }
    function archive(int $id = 196614, int $object = 13720, int $linked = 1): array
    {
        return ['resource_id' => $id, 'object_id' => $object, 'linked' => $linked];
    }
    function image(int $id, ?int $rsId = null, int $folder = 10): array
    {
        return ['id' => $id, 'link_dams' => $rsId === null ? '' : 'fixture:rs/' . $rsId,
            'media_folder_id' => $folder, 'filename' => 'fixture.jpg', 'original_filename' => '13720-1.jpg',
            'width' => 2000, 'height' => 1500, 'filesize' => 12345];
    }
    function storeInventoryFields(ProcessCommand $command, array $numbersById, array $forbiddenPrefixes = []): void
    {
        $rows = [];
        foreach ($numbersById as $id => $numbers) {
            $rows[] = ['ref' => $id, 'inventory_number' => $numbers, 'original_filename' => 'fixture.jpg', 'link' => 'yes'];
        }
        call($command, 'storeResources', $rows, ['yes' => 'yes'], ['jpg'], [], $forbiddenPrefixes, []);
    }
    function context(array $active = [], array $archives = [], array $images = [], int $object = 13720, array $rsIds = [196614], ?array $numbersById = null): array
    {
        $connection = new FixtureConnection();
        $connection->archives = $archives;
        $em = new EntityManager($connection, $active);
        $rs = new FixtureResourceSpace();
        $http = new HttpUtil();
        $qi = realQi($connection, $http, $active, true, FixtureQi::class);
        $command = (new ReflectionClass(ProcessCommand::class))->newInstanceWithoutConstructor();
        $qiObject = (object) ['id' => $object, 'object_number' => 'fixture'];
        $http->objects[$object] = mediaRecord($images, id:$object);
        foreach ([
            'entityManager' => $em, 'qi' => $qi, 'resourceSpace' => $rs, 'httpUtil' => $http, 'update' => true, 'fullProcessing' => true,
            'objectsByObjectId' => [$object => $qiObject], 'objectsByInventoryNumber' => ['fixture' => $qiObject],
            'qiImages' => [$object => array_column($images, null, 'id')], 'qiLinkDamsPrefix' => 'fixture:rs/',
            'linkedResources' => [], 'debug' => false, 'rsFields' => ['inventorynumber' => 'inventory_number', 'originalfilename' => 'original_filename',
                'linkwithcms' => 'link', 'fileextension' => 'extension', 'filetype' => 'type'],
            'qiImportMapping' => [], 'qiMappingToSelf' => [], 'rsImportMapping' => [], 'rsFullDataFields' => [],
            'qiUrl' => 'fixture:qi/', 'qiReindexUrl' => 'fixture:reindex/', 'fileSizes' => ['scr'], 'qiMediaFolderIds' => [10]
        ] as $property => $val) { setValue($command, $property, $val); }
        storeInventoryFields($command, $numbersById ?? array_fill_keys($rsIds, 'fixture'));
        call($command, 'initializeImportTracking', $active);
        return compact('command', 'connection', 'em', 'qi', 'rs', 'http');
    }
    function cycle(array $context): string
    {
        return capture(function () use ($context) {
            foreach (['refreshNewImportTargets', 'reportMissingLinks', 'linkImportedResources', 'updateQiSelfMetadata', 'offloadResources'] as $method) {
                call($context['command'], $method);
            }
        });
    }
    function realQi(FixtureConnection $connection, HttpUtil $http, array $resources = [], bool $full = false, string $class = Qi::class): Qi
    {
        return new $class(new EntityManager($connection, $resources),
            ['api' => ['url' => 'https://offline.invalid/api', 'username' => 'fake', 'password' => 'fake'], 'get_fields' => 'fixture'],
            ['qi_field_prefix' => 'credits', 'languages' => []], false, false, true, $full, false, $http, 1000);
    }
    function record(bool $withImage): object
    {
        $record = (object) ['id' => 13720, 'object_number' => 'fixture'];
        if ($withImage) {
            $record->{'media.image.id'} = [5916];
            $record->{'media.image.link_dams'} = ['fixture:rs/196614'];
        }
        return $record;
    }
    function inventoryContext(string $rsNumber, array $records, array $active = [], array $images = [], ?HttpUtil $partialHttp = null): array
    {
        $objectId = (int) $records[0]->id;
        $context = context($active, [], $images, $objectId, numbersById: [196614 => $rsNumber]);
        $db = $context['connection'];
        foreach ($records as $record) { $db->cache[(int) $record->id] = $record; }
        $http = $partialHttp ?? $context['http'];
        $full = $partialHttp === null;
        if ($full) { $http->delta = $records; }
        $qi = realQi($db, $http, $active, $full, FixtureQi::class);
        $context['matchingLog'] = capture(fn() => $qi->retrieveAllObjects('1 week'));
        $context['qi'] = $qi;
        $context['http'] = $http;
        setValue($context['command'], 'qi', $qi);
        setValue($context['command'], 'httpUtil', $http);
        setValue($context['command'], 'fullProcessing', $full);
        setValue($context['command'], 'objectsByObjectId', $qi->getObjectsByObjectId());
        setValue($context['command'], 'objectsByInventoryNumber', $qi->getObjectsByInventoryNumber());
        $byObject = [];
        foreach ($qi->getObjectsByObjectId() as $id => $object) {
            $byObject[$id] = $qi->getMediaInfos($object, [], []);
        }
        if ($images !== []) { $byObject[$objectId] = array_column($images, null, 'id'); }
        setValue($context['command'], 'qiImages', $byObject);
        setValue($context['command'], 'update', false);
        return $context;
    }
    function test(string $name, callable $action): void
    {
        static $count = 0;
        $action();
        $GLOBALS['passedTests'] = ++$count;
        echo 'PASS ' . $name . PHP_EOL;
    }

    function mediaRecord(array $images = [], string $number = 'fixture', string $online = '1', int $id = 13720): object
    {
        $record = (object) ['id'=>$id, 'object_number'=>$number, 'online'=>$online];
        if ($images !== []) {
            foreach (array_keys($images[0]) as $field) {
                $record->{'media.image.' . $field} = array_column($images, $field);
            }
        }
        return $record;
    }
    function partialContext(HttpUtil $http, array $images = [], array $active = [], array $rsIds = [196614], array $archives = []): array
    {
        $c = context($active, $archives, $images, 13720, $rsIds);
        $c['connection']->cache[13720] = mediaRecord($images);
        $qi = realQi($c['connection'], $http, $active, false, FixtureQi::class);
        capture(fn() => $qi->retrieveAllObjects('1 week'));
        $imagesByObject = [];
        foreach ($qi->getObjectsByObjectId() as $id => $object) {
            $imagesByObject[$id] = $qi->getMediaInfos($object, [], []);
        }
        foreach (['qi'=>$qi, 'httpUtil'=>$http, 'fullProcessing'=>false, 'update'=>false,
                  'qiImages'=>$imagesByObject,
                  'objectsByObjectId'=>$qi->getObjectsByObjectId(),
                  'objectsByInventoryNumber'=>$qi->getObjectsByInventoryNumber()] as $property=>$val) {
            setValue($c['command'], $property, $val);
        }
        $c['qi'] = $qi;
        $c['http'] = $http;
        return $c;
    }
    function objectRequestCount(HttpUtil $http): int
    {
        return count(array_filter($http->requests, fn($url)=>str_contains($url,'/get/object/id/')));
    }

    check(ini_get('allow_url_fopen') === '0', 'Run these tests with php -n -d allow_url_fopen=0');

    test('Old successful registrations survive repeated missing/incomplete Qi responses', function () {
        $active = [resource(196614), resource(196615), resource(196616)];
        $c = context($active, [], [], 13720, [196614, 196615, 196616]);
        for ($i = 0; $i < 4; $i++) { cycle($c); }
        check(count(value($c['command'], 'importedResources')) === 3, 'Registrations were lost');
        check($c['rs']->imageRequests === [] && $c['qi']->metadataWrites === [], 'Unexpected import or relinking');
        check($c['em']->persisted === [], 'Successful history was modified');
    });
    test('Keeping any one of the four duplicates preserves metadata sync without reimport', function () {
        foreach ([[5916,5917,5918], [71709,71710,71708]] as $ids) {
            $c = context([resource(196614),resource(196615),resource(196616)], [],
                [image($ids[0],196614),image($ids[1],196615),image($ids[2],196616)], 13720, [196614,196615,196616]);
            cycle($c);
            check($c['rs']->imageRequests === [], 'Cleanup triggered reimport');
            check(count($c['qi']->metadataWrites) === 3 && $c['qi']->rsMetadataUpdates === 3, 'Metadata sync stopped');
            check(!in_array(true, array_column($c['qi']->metadataWrites, 'addLink'), true), 'Existing links were recreated');
        }
    });
    test('Successful archived history blocks both upload and filename-based relinking', function () {
        foreach ([1,2] as $status) {
            $c = context([], [archive(linked:$status)], [image(5916, null, 99)]);
            cycle($c);
            check($c['rs']->imageRequests === [] && $c['qi']->metadataWrites === [], 'Archived pair was imported or relinked');
            capture(fn() => call($c['command'], 'checkAndUploadImage', (object)['id'=>13720], 'fixture', 196614));
            check($c['rs']->imageRequests === [], 'Upload guard was bypassed');
        }
    });
    test('Archived history permits updates on an existing correct RS link', function () {
        $c = context([], [archive()], [image(5916,196614)]);
        cycle($c);
        check(count($c['qi']->metadataWrites) === 1 && !$c['qi']->metadataWrites[0]['addLink'], 'Metadata updates were blocked');
        check($c['rs']->imageRequests === [], 'Existing image was reimported');
    });
    test('An existing correct RS link without a registration is remembered for future runs', function () {
        $c = context([], [], [['id'=>5916,'link_dams'=>'fixture:rs/196614']]);
        cycle($c);
        $registrations = value($c['command'], 'importedResources');
        check(isset($registrations['196614:13720']) && $registrations['196614:13720']->getLinked() === 2,
            'Observed existing link was not registered');
        check($registrations['196614:13720']->getWidth() === 0, 'Missing optional metadata was not initialized');
        setValue($c['command'], 'qiImages', [13720=>[]]);
        cycle($c);
        check($c['rs']->imageRequests === [], 'Previously observed link was reimported');
    });
    test('A timed-out pending import stays reserved and requires manual review', function () {
        $c = context([resource(linked:0,age:15)], [], [image(71709)]);
        $output = cycle($c);
        check(str_contains($output, 'manual review'), 'Missing review warning');
        check($c['http']->requests === [] && $c['qi']->matchingAttempts === 0, 'Expired import was retried');
        check(count(value($c['command'], 'importedResources')) === 1 && $c['rs']->imageRequests === [], 'Expired import was requeued');
    });
    test('A pending duplicate from before the fix is not linked when success history exists', function () {
        $c = context([resource(linked:0,age:1)], [archive()], [image(71709)]);
        cycle($c);
        check($c['http']->requests === [] && $c['qi']->matchingAttempts === 0, 'Known duplicate was retried');
        check($c['qi']->metadataWrites === [] && $c['rs']->imageRequests === [], 'Known duplicate was linked or reimported');
    });
    test('Normal recent pending import can still finish and becomes protected', function () {
        $pending = resource(linked:0,age:1);
        $c = context([$pending], [], [image(71709)]);
        cycle($c);
        check(count($c['http']->requests) === 1 && $pending->getLinked() === 1, 'Normal import did not finish');
        check(count($c['qi']->metadataWrites) === 1 && $c['qi']->metadataWrites[0]['addLink'], 'Missing first link');
        check($c['rs']->imageRequests === [], 'Pending import was uploaded twice');
        setValue($c['command'], 'qiImages', [13720=>[]]);
        setValue($c['command'], 'linkedResources', []);
        cycle($c);
        check($c['rs']->imageRequests === [], 'Finished import was requeued after a missing response');
    });
    test('Unmatched recent imports stay pending instead of being uploaded again', function () {
        $c = context([resource(linked:0,age:1)]);
        cycle($c);
        check($c['qi']->matchingAttempts === 2 && objectRequestCount($c['http']) === 1
            && count(value($c['command'], 'importedResources')) === 1, 'Pending import did not survive the post-reindex check');
        check($c['rs']->imageRequests === [], 'Recent import was uploaded twice');
    });
    test('History is specific to the RS-resource/Qi-object pair', function () {
        $c = context([resource()], [archive()], [], 99999);
        setValue($c['command'], 'update', false);
        $output = cycle($c);
        check($c['rs']->imageRequests === [196614] && str_contains($output, 'Uploading resource'), 'Another object was incorrectly blocked');
    });
    test('The same resource can retain active registrations for two different objects', function () {
        $c = context([resource(), resource(object:99999)], [], [], 99999);
        cycle($c);
        check(count(value($c['command'], 'importedResources')) === 2, 'Pair registrations overwrote one another');
        check($c['rs']->imageRequests === [], 'A tracked pair was imported again');
    });
    test('Unsuccessful archived attempts do not count as successful history', function () {
        $c = context([], [archive(linked:0)]);
        setValue($c['command'], 'update', false);
        cycle($c);
        check($c['rs']->imageRequests === [196614], 'An unsuccessful archive blocked a new import');
    });
    test('A first filename match still links an existing image and records successful history', function () {
        $c = context([], [], [image(5916,null,99)]);
        cycle($c);
        check(count($c['qi']->metadataWrites) === 1 && $c['qi']->metadataWrites[0]['addLink'], 'First manual-image link was blocked');
        check(isset(value($c['command'], 'previouslyLinkedResources')['196614:13720']), 'Successful first link was not protected');
        check($c['rs']->imageRequests === [], 'Matching image was unnecessarily uploaded');
    });
    test('Partial delta refresh persists across later runs outside the two-week window', function () {
        $db = new FixtureConnection(); $http = new HttpUtil();
        $db->cache[13720] = record(false);
        $http->delta = [record(true)];
        realQi($db,$http)->retrieveAllObjects('1 week');
        $http->delta = [];
        $next = realQi($db,$http,[resource(age:40)]);
        $next->retrieveAllObjects('1 week');
        check(count($next->getMediaInfos($next->getObjectsByObjectId()[13720],[],[])) === 1, 'Fresh media disappeared from cache');
        check(count($http->requests) === 2, 'Cache persistence added remote requests');
    });
    test('Individual refresh is cached before the import ages past two weeks', function () {
        $db = new FixtureConnection(); $http = new HttpUtil();
        $db->cache[13720] = record(false); $http->objects[13720] = record(true);
        realQi($db,$http,[resource(age:13)])->retrieveAllObjects('1 week');
        $next = realQi($db,$http,[resource(age:15)]);
        $next->retrieveAllObjects('1 week');
        check(count($next->getMediaInfos($next->getObjectsByObjectId()[13720],[],[])) === 1, 'Two-week cache regression returned');
        check(count(array_filter($http->requests,fn($url)=>str_contains($url,'/get/object/id/'))) === 1, 'Extra individual fetches were added');
    });
    test('Full runs still write to staging without replacing the active cache early', function () {
        $db = new FixtureConnection(); $http = new HttpUtil(); $db->cache[13720] = record(false);
        call(realQi($db,$http,[],true),'storeObjects',(object)['records'=>[record(true)]],false);
        check(isset($db->staging[13720]->{'media.image.id'}), 'Staging did not receive fresh data');
        check(!isset($db->cache[13720]->{'media.image.id'}), 'Active cache changed before full-run completion');
    });
    test('Partial cache writes still recover from an idle database connection', function () {
        $db = new FixtureConnection(); $http = new HttpUtil(); $db->failNextWrite = true; $http->delta = [record(true)];
        capture(fn() => realQi($db,$http)->retrieveAllObjects('1 week'));
        check($db->closes === 1 && isset($db->cache[13720]), 'Cache retry did not recover');
    });
    test('Inventory matching ignores case for every prefix and preserves source spelling', function () {
        foreach ([['s2022/9','S2022/9'],['DMK08/02a','DMK08/02A'],['DMK10/02D','DMK10/02d'],
                  ['tb2024/140','TB2024/140'],['p75/5','P75/5']] as [$rsNumber,$qiNumber]) {
            $c = inventoryContext($rsNumber, [(object)['id'=>13720,'object_number'=>$qiNumber]]);
            $output = cycle($c);
            check($c['rs']->imageRequests === [196614] && str_contains($output,'Uploading resource'), 'Case-only match failed: ' . $rsNumber);
            check(value($c['command'],'resourcesByResourceId')[196614]['inventory_number'] === $rsNumber, 'RS spelling was changed');
            check(value($c['command'],'objectsByObjectId')[13720]->object_number === $qiNumber, 'Qi spelling was changed');
        }
    });
    test('Case-only matching keeps an existing RS link without creating another copy', function () {
        $c = inventoryContext('S1646A', [(object)['id'=>13720,'object_number'=>'S1646a']], [resource()], [image(5916,196614)]);
        cycle($c);
        check($c['rs']->imageRequests === [], 'Case-only match duplicated an existing image');
        check(count($c['qi']->metadataWrites) === 1 && !$c['qi']->metadataWrites[0]['addLink'], 'Existing link was not used');
    });
    test('Resources with case variants share one sorted inventory group', function () {
        $c = context();
        setValue($c['command'],'debug',false);
        setValue($c['command'],'rsFields', ['linkwithcms'=>'link','originalfilename'=>'filename',
            'inventorynumber'=>'inventory','fileextension'=>'extension','filetype'=>'type']);
        $resources = [
            ['ref'=>1,'link'=>'yes','filename'=>'photo_02.jpg','inventory'=>'DMK10/02D','extension'=>'jpg','type'=>'image'],
            ['ref'=>2,'link'=>'yes','filename'=>'photo_01.jpg','inventory'=>'dmk10/02d','extension'=>'jpg','type'=>'image']
        ];
        call($c['command'],'storeResources',$resources,['yes'=>'yes'],['jpg'],[],[],[]);
        $files = value($c['command'],'resourcesByFilename');
        check(count($files) === 1 && count($files['dmk10/02d']) === 2, 'Case variants formed separate groups');
        check(array_keys($files['dmk10/02d']) === ['01','02'], 'Cross-case image ordering was lost');
        check(value($c['command'],'resourcesByResourceId')[1]['inventory'] === 'DMK10/02D', 'Source resource was lowercased');
    });
    test('Different Qi objects with case-only conflicting numbers are not matched arbitrarily', function () {
        $c = inventoryContext('S1646A', [(object)['id'=>13720,'object_number'=>'S1646A'],
                                      (object)['id'=>13721,'object_number'=>'s1646a']]);
        cycle($c);
        check($c['rs']->imageRequests === [] && $c['qi']->metadataWrites === [], 'Ambiguous inventory number was matched');
        check(str_contains($c['matchingLog'],'ambiguous inventory numbers'), 'Missing ambiguity warning');
        check(!isset(value($c['command'],'objectsByInventoryNumber')['s1646a']), 'Ambiguous lookup remained enabled');
    });
    test('A case change on the same Qi object is not considered a collision', function () {
        $db = new FixtureConnection(); $http = new HttpUtil();
        $db->cache[13720] = (object)['id'=>13720,'object_number'=>'s2022/9'];
        $http->delta = [(object)['id'=>13720,'object_number'=>'S2022/9']];
        $qi = realQi($db,$http);
        $output = capture(fn()=>$qi->retrieveAllObjects('1 week'));
        check($qi->getObjectsByInventoryNumber()['s2022/9']->id === 13720, 'Same-object case change blocked matching');
        check($db->cache[13720]->object_number === 'S2022/9', 'Updated Qi spelling was not preserved');
        check(!str_contains($output,'ambiguous inventory numbers'), 'Same object produced an ambiguity warning');
    });
    test('A comma-separated list offloads the resource once per matching object', function () {
        $c = inventoryContext('TB2024/140, TB2024/141', [(object)['id'=>13720,'object_number'=>'TB2024/140'],
                                                       (object)['id'=>13721,'object_number'=>'TB2024/141']]);
        $output = cycle($c);
        check($c['rs']->imageRequests === [196614,196614] && str_contains($output, '13720-1.jpg') && str_contains($output, '13721-1.jpg'),
            'The image was not offered to both distinct Qi objects');
    });
    test('A comma inside an inventory number keeps the original Qi match by itself and in a list', function () {
        $number = 'B543/32 (Sm.1468.A, Sm.1468.B)';
        $other = 'S96/36';
        $records = [
            mediaRecord([image(31,196614)], $number),
            mediaRecord([image(32,196614)], $other, id:13721),
            mediaRecord([image(33,196614)], 'B543/32 (Sm.1468.A', id:13722),
            mediaRecord([image(34,196614)], 'Sm.1468.B)', id:13723)
        ];
        foreach ([[$number,[31],13720], [$number . ', ' . $other,[31,32],13720],
                  [$other . ', ' . $number,[32,31],13721]] as [$input,$mediaIds,$source]) {
            $c = inventoryContext($input, $records);
            setValue($c['command'], 'update', true);
            cycle($c);
            check(array_column($c['qi']->metadataWrites,'id') === $mediaIds, 'Matched a fragment of a parenthesized number');
            check($c['qi']->rsSources === [[196614,$source]] && $c['rs']->imageRequests === [], 'Lost the original metadata source or requeued an image');
            check(value($c['command'],'importedResources')['196614:13720']->getInventoryNumber() === $number, 'The registered number lost its literal comma');
        }
    });
    test('Only commas enclosed in matching parentheses are part of an inventory number', function () {
        $cmd = context()['command'];
        $nested = 'X (a, b (c, d), e)';
        check(call($cmd, 'parseInventoryNumbers', ', ' . $nested . ', B, ' . $nested, [], 1) === [1=>$nested,2=>'B'],
            'Nested parentheses, empty primary or duplicate changed the positions');
        check(call($cmd, 'parseInventoryNumbers', 'A), B (old, C', [], 1) === ['A)','B (old','C'],
            'An unmatched parenthesis hid a list separator');
        $c = inventoryContext('A, B', [mediaRecord([image(1,196614)], 'A, B'), mediaRecord([image(2,196614)], 'A', id:13721),
            mediaRecord([image(3,196614)], 'B', id:13722)]);
        setValue($c['command'], 'update', true);
        cycle($c);
        check(array_column($c['qi']->metadataWrites, 'id') === [2,3] && $c['qi']->rsSources === [[196614,13721]],
            'An old Qi number containing an outside comma took precedence over the list');
    });
    test('Punctuation in inventory numbers remains significant', function () {
        $c = inventoryContext('DMK08/02a', [(object)['id'=>13720,'object_number'=>'DMK08/02-a']]);
        cycle($c);
        check($c['rs']->imageRequests === [], 'Matching ignored punctuation');
    });
    test('Partial imports refresh a cached object only once for multiple new resources', function () {
        $http = new HttpUtil(); $http->objects[13720] = mediaRecord();
        $c = partialContext($http, rsIds:[196614,196615]);
        cycle($c);
        check(objectRequestCount($http) === 1, 'A cache hit counted as fresh or the object was fetched repeatedly');
        check($c['rs']->imageRequests === [196614,196615], 'Freshly checked new imports were blocked');
        check(count($c['connection']->writes) === 1, 'The fresh object was not cached once');
    });
    test('A fresh RS link replaces stale images and prevents another upload', function () {
        $http = new HttpUtil(); $http->objects[13720] = mediaRecord([image(5916,196614)]);
        $c = partialContext($http);
        setValue($c['command'], 'update', true);
        cycle($c);
        check(objectRequestCount($http) === 1 && $c['rs']->imageRequests === [], 'Fresh existing link was ignored');
        check(isset(value($c['command'],'qiImages')[13720][5916]), 'Matching used the stale image list');
        check(isset(value($c['command'],'previouslyLinkedResources')['196614:13720']), 'Observed link was not protected');
        check(!$c['qi']->metadataWrites[0]['addLink'], 'Existing link was unnecessarily recreated');
    });
    test('A refreshed filename match links the existing image instead of uploading', function () {
        $http = new HttpUtil(); $http->objects[13720] = mediaRecord([image(5916,null,99)]);
        $c = partialContext($http);
        setValue($c['command'], 'update', true);
        cycle($c);
        check($c['rs']->imageRequests === [] && count($c['qi']->metadataWrites) === 1, 'Fresh filename match was not used');
        check($c['qi']->metadataWrites[0] === ['id'=>5916,'addLink'=>true], 'Wrong image was linked');
    });
    test('Delta results count as fresh even when a recent import also refers to that object', function () {
        $http = new HttpUtil(); $http->delta = [mediaRecord()]; $http->objectResponses[13720] = false;
        $c = partialContext($http, active:[resource(196615,age:1)]);
        cycle($c);
        check(objectRequestCount($http) === 0 && count($http->requests) === 1, 'A delta object was fetched again');
        check($c['rs']->imageRequests === [196614], 'Already-fresh object could not receive a new import');
    });
    test('Successful recent-import refreshes are reused for another new resource', function () {
        $http = new HttpUtil(); $http->objects[13720] = mediaRecord();
        $c = partialContext($http, active:[resource(196615,age:1)]);
        cycle($c);
        check(objectRequestCount($http) === 1 && $c['rs']->imageRequests === [196614], 'Recent refresh was repeated or not reused');
    });
    test('Failed or invalid checks postpone first links and uploads without repeated requests', function () {
        foreach ([false,'invalid JSON','{}','{"records":[]}',
                  '{"records":[{"id":99999,"object_number":"fixture"}]}',
                  '{"records":[{"id":13720},{"id":13720}]}'] as $response) {
            $http = new HttpUtil(); $http->objectResponses[13720] = $response;
            $c = partialContext($http, [image(5916,null,99)], rsIds:[196614,196615]);
            setValue($c['command'], 'update', true);
            $output = cycle($c);
            check(objectRequestCount($http) === 1, 'Failed object was requested repeatedly');
            check(str_contains($output,'Deferring new links'), 'Missing postponement warning');
            check($c['qi']->metadataWrites === [] && $c['rs']->imageRequests === [], 'Stale data allowed a link or upload');
            check($c['em']->persisted === [] && $c['connection']->writes === [], 'Failed retrieval changed registrations or cache');
        }
    });
    test('A failed recent-import refresh cannot finish a pending link using stale images', function () {
        $http = new HttpUtil(); $http->objectResponses[13720] = false;
        $pending = resource(linked:0,age:1);
        $c = partialContext($http, [image(5916)], [$pending]);
        setValue($c['command'], 'update', true);
        cycle($c);
        check(objectRequestCount($http) === 1 && $c['qi']->matchingAttempts === 0, 'A failed recent refresh was retried or ignored');
        check($pending->getLinked() === 0 && $c['qi']->metadataWrites === [] && $c['rs']->imageRequests === [], 'Pending link used stale images');
    });
    test('A successfully refreshed pending first import can still finish without another request', function () {
        $http = new HttpUtil(); $http->objects[13720] = mediaRecord([image(71709)]);
        $pending = resource(linked:0,age:1);
        $c = partialContext($http, active:[$pending]);
        setValue($c['command'], 'update', true);
        cycle($c);
        check(objectRequestCount($http) === 1 && $pending->getLinked() === 1, 'Pending first link did not reuse its fresh object');
        check($c['rs']->imageRequests === [] && $c['qi']->metadataWrites[0]['addLink'], 'Pending first import was duplicated');
    });
    test('Full-run new imports and first filename links make no extra Qi requests', function () {
        foreach ([[],[image(5916,null,99)]] as $images) {
            $c = context(images:$images);
            if ($images === []) { setValue($c['command'],'update',false); }
            cycle($c);
            check($c['http']->requests === [], 'Full run made an extra retrieval');
            check($images === [] ? $c['rs']->imageRequests === [196614] : $c['qi']->metadataWrites[0]['addLink'], 'Full-run import behavior changed');
        }
        $http = new HttpUtil(); $qi = realQi(new FixtureConnection(),$http,[],true);
        check($qi->ensureObjectRetrieved(13720) && $http->requests === [], 'Full Qi retrieval guard made a request');
    });
    test('Successful history and observed existing links do not trigger the new partial check', function () {
        foreach ([[[resource()],[],[]],[[],[archive()],[]],[[],[],[image(5916,196614)]]] as [$active,$archives,$images]) {
            $http = new HttpUtil(); $http->objectResponses[13720] = false;
            $c = partialContext($http,$images,$active,archives:$archives);
            cycle($c);
            check(objectRequestCount($http) === 0 && $c['rs']->imageRequests === [], 'Protected or existing link caused a new retrieval/import');
            check(!in_array(true,array_column($c['qi']->metadataWrites,'addLink'),true), 'A successful pair was linked again');
        }
    });
    test('Changed inventory numbers and offline objects do not receive new partial imports', function () {
        foreach ([mediaRecord(number:'different'),mediaRecord(online:'0')] as $fresh) {
            $http = new HttpUtil(); $http->objects[13720] = $fresh;
            $c = partialContext($http);
            (new ReflectionProperty(Qi::class,'onlyOnlineRecords'))->setValue($c['qi'],true);
            cycle($c);
            check(objectRequestCount($http) === 1 && $c['rs']->imageRequests === [], 'Unavailable or changed object received a new import');
            check(!isset(value($c['command'],'objectsByInventoryNumber')['fixture']), 'Stale inventory lookup survived refresh');
        }
    });
    test('Failed freshness checks are retried in the next partial run, not permanently blocked', function () {
        $db = new FixtureConnection(); $http = new HttpUtil(); $db->cache[13720] = mediaRecord();
        $http->objectResponses[13720] = false;
        $qi = realQi($db,$http);
        capture(fn()=>$qi->retrieveAllObjects('1 week'));
        $first = null;
        capture(function () use ($qi,&$first) { $first=$qi->ensureObjectRetrieved(13720); });
        check($first === false && !$qi->ensureObjectRetrieved(13720) && objectRequestCount($http) === 1, 'Failed check was not remembered within the run');
        unset($http->objectResponses[13720]); $http->objects[13720] = mediaRecord();
        capture(fn()=>$qi->retrieveAllObjects('1 week'));
        check($qi->ensureObjectRetrieved(13720) && objectRequestCount($http) === 2, 'Failed check blocked a later run');
    });
    test('Existing RS links take priority over filename matches regardless of image order', function () {
        foreach ([[image(71709,null,99),image(5916,196614)],
                  [image(5916,196614),image(71709,null,99)]] as $images) {
            $http = new HttpUtil(); $http->objects[13720] = mediaRecord($images);
            $c = partialContext($http);
            setValue($c['command'],'update',true);
            cycle($c);
            check(objectRequestCount($http) === 1 && $c['rs']->imageRequests === [], 'Existing resource was uploaded again');
            check($c['qi']->metadataWrites === [['id'=>5916,'addLink'=>false]], 'An unlinked filename match gained a duplicate RS link');
            check(isset(value($c['command'],'previouslyLinkedResources')['196614:13720']), 'Existing correct link was not protected');
        }
    });
    test('A pending first import recognizes an existing RS link before linking another image', function () {
        foreach ([[image(71709),image(5916,196614)],
                  [image(5916,196614),image(71709)]] as $images) {
            $http = new HttpUtil(); $http->objects[13720] = mediaRecord($images);
            $pending = resource(linked:0,age:1);
            $c = partialContext($http,active:[$pending]);
            setValue($c['command'],'update',true);
            cycle($c);
            check(objectRequestCount($http) === 1 && $c['qi']->matchingAttempts === 0, 'Pending import ignored an existing RS link');
            check($pending->getLinked() === 1 && $c['rs']->imageRequests === [], 'Known existing link did not complete the pending registration');
            check($c['qi']->metadataWrites === [['id'=>5916,'addLink'=>false]], 'Pending import linked a second image');
        }
    });
    test('A local upload queues one file and one registration per object, then leaves both reserved', function () {
        $c = inventoryContext(" \u{00A0}A , b\u{00A0}, a,, B ", [mediaRecord(number:'A'), mediaRecord(number:'B', id:13721)]);
        $dir = sys_get_temp_dir() . '/rs-qi-fixture-' . bin2hex(random_bytes(8));
        $ftp = $dir . '/ftp';
        $waiting = $dir . '/tmp';
        mkdir($dir);
        try {
            $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aP3sAAAAASUVORK5CYII=', true);
            file_put_contents($dir . '/source.png', $bytes);
            $c['rs']->images = [['size_code'=>'scr','extension'=>'png','url'=>$dir . '/source.png']];
            foreach (['ftpFolder'=>$ftp . '/', 'tmpFtpFolder'=>$waiting . '/', 'ftpUser'=>'fixture', 'ftpGroup'=>'fixture', 'update'=>true] as $property=>$val) {
                setValue($c['command'], $property, $val);
            }
            $duringCopy = [];
            $GLOBALS['fixtureCopy'] = function ($source, $download) use ($ftp, $waiting, &$duringCopy) {
                $data = file_get_contents($source);
                file_put_contents($download, substr($data, 0, 8));
                check(realpath(dirname($download)) === realpath($waiting . '/downloads')
                    && scandir($waiting) === ['.','..','downloads'], 'The partial download was written outside the downloads subdirectory');
                runFixtureMover($ftp, $waiting);
                check(file_get_contents($download) === substr($data, 0, 8), 'The mover took an unfinished download');
                $duringCopy[] = is_dir($ftp) ? scandir($ftp) : [];
                return file_put_contents($download, substr($data, 8), FILE_APPEND) === strlen($data) - 8;
            };
            cycle($c);
            check($duringCopy === [[], ['.','..','13720-1.png']], 'An unfinished file or directory appeared in the pickup folder');
            check(scandir($waiting . '/downloads') === ['.','..'], 'A working copy was left behind');
            $rows = value($c['command'], 'importedResources');
            check(count($rows) === 2 && $rows['196614:13720']->getInventoryNumber() === 'A'
                && $rows['196614:13721']->getInventoryNumber() === 'b', 'The database did not receive one original token per pair');
            foreach ($rows as $row) {
                check($row->getLinked() === 0 && $row->getWidth() === 1 && $row->getFilesize() === strlen($bytes), 'Invalid pending image details');
                check(file_get_contents($ftp . '/' . $row->getObjectId() . '-1.png') === $bytes, 'Wrong file queued');
            }
            check($c['qi']->rsSources === [[196614,13720]], 'A secondary upload wrote back to ResourceSpace');
            call($c['command'], 'initializeImportTracking', array_values($rows));
            cycle($c);
            check($c['rs']->imageRequests === [196614,196614] && count($c['em']->persisted) === 2, 'A pending pair was requeued');
        } finally {
            unset($GLOBALS['fixtureCopy']);
            foreach ([$dir . '/source.png',$ftp . '/13720-1.png',$ftp . '/13721-1.png'] as $file) {
                if (is_file($file)) { unlink($file); }
            }
            foreach ([$waiting . '/downloads',$waiting,$ftp,$dir] as $folder) {
                if (is_dir($folder)) { rmdir($folder); }
            }
        }
    });
    test('Reordering two existing links switches the metadata source and keeps both images', function () {
        $c = inventoryContext('A, B', [mediaRecord([image(10,196614)],'A'), mediaRecord([image(11,196614)],'B',id:13721)]);
        setValue($c['command'], 'update', true);
        cycle($c);
        storeInventoryFields($c['command'], [196614=>'B, A']);
        cycle($c);
        check($c['qi']->rsSources === [[196614,13720],[196614,13721]], 'Metadata did not follow the first listed number');
        check(array_column($c['qi']->metadataWrites,'id') === [10,11,11,10], 'Image metadata did not reach both objects');
        check(count($c['em']->persisted) === 2 && $c['rs']->imageRequests === [], 'Reordering caused another import');
    });
    test('An empty, missing, excluded or ambiguous first number cannot promote the second', function () {
        $records = [mediaRecord(number:'A'), mediaRecord(number:'A',id:13722), mediaRecord(number:'TB1',id:13723),
            mediaRecord([image(11,196614)],'B',id:13721)];
        foreach (['', 'unknown', 'TB1', 'A'] as $first) {
            $c = inventoryContext($first . ', B', $records);
            capture(fn() => storeInventoryFields($c['command'], [196614=>$first . ', B'], ['TB']));
            setValue($c['command'], 'update', true);
            cycle($c);
            check($c['qi']->rsSources === [], 'A secondary object supplied metadata for ' . $first);
            check(array_column($c['qi']->metadataWrites,'id') === [11] && $c['rs']->imageRequests === [], 'The valid secondary object was skipped');
        }
    });
    test('Per-number exclusions keep their case and each target keeps filename order', function () {
        $c = context();
        $rows = [];
        foreach ([[1,'photo_02.jpg','TB9, B'],[2,'photo_01.jpg','tb9, B'],[3,'photo_WF.jpg','B'],[4,'photo.txt','B']] as [$id,$file,$numbers]) {
            $rows[] = ['ref'=>$id,'link'=>'yes','original_filename'=>$file,'inventory_number'=>$numbers];
        }
        $rows[] = ['ref'=>5,'link'=>'no','original_filename'=>'photo.jpg','inventory_number'=>'B'];
        capture(fn() => call($c['command'],'storeResources',$rows,['yes'=>'yes'],['jpg'],[],['TB'],['_WF']));
        $files = value($c['command'],'resourcesByFilename');
        check($files['tb9'] === ['01'=>[2=>0]] && $files['b'] === ['01'=>[2=>1],'02'=>[1=>1]], 'Resource eligibility or image order changed');
    });
    test('Full and partial runs finish a listed secondary import and leave a removed number alone', function () {
        foreach ([false,true] as $partial) {
            foreach (['A, b', 'b, A', 'A', ''] as $list) {
                $pending = resource(object:13721,linked:0,age:1);
                $pending->setInventoryNumber('B');
                $incoming = image(11);
                $incoming['original_filename'] = '13721-1.jpg';
                $a = mediaRecord([image(10,196614)],'A');
                $b = mediaRecord([$incoming],'B',id:13721);
                $http = new HttpUtil();
                $http->objects = [13720=>$a,13721=>$b];
                $c = inventoryContext($list, [$a,$b], [$pending], partialHttp: $partial ? $http : null);
                setValue($c['command'], 'update', true);
                call($c['command'], 'initializeImportTracking', [$pending]);
                cycle($c);
                $listed = str_contains($list, 'b');
                check($pending->getLinked() === (int) $listed && $c['qi']->matchingAttempts === (int) $listed, 'Wrong pending decision for ' . $list);
                check(in_array('fixture:reindex/13721',$c['http']->requests,true) === $listed, 'A removed pending number triggered a reindex');
                $sources = $list === '' ? [] : [[196614, $list === 'b, A' ? 13721 : 13720]];
                check($c['qi']->rsSources === $sources, 'The wrong pending object updated ResourceSpace');
                check($c['rs']->imageRequests === [], 'Removing or completing a pending import queued another copy');
            }
        }
    });
    test('A pending import cannot attach to an old Qi object after its number is reassigned', function () {
        $pending = resource(linked:0,age:1);
        $pending->setInventoryNumber('A');
        $c = inventoryContext('A, B', [mediaRecord([image(10)],'renamed'), mediaRecord([image(12,196614)],'A',id:13722)], [$pending]);
        setValue($c['command'], 'update', true);
        cycle($c);
        check($pending->getLinked() === 0 && array_column($c['qi']->metadataWrites,'id') === [12], 'A different object inherited the pending link');
        check($c['qi']->rsSources === [[196614,13722]] && $c['rs']->imageRequests === [], 'The current unique primary was ignored');
    });
    test('A failed primary lookup leaves ResourceSpace alone and the other object can proceed', function () {
        foreach ([[],[resource(linked:1,age:1)]] as $active) {
            $http = new HttpUtil();
            $http->objectResponses[13720] = false;
            $http->objects[13721] = mediaRecord([image(11,196614)],'B',id:13721);
            $a = mediaRecord($active === [] ? [] : [image(10,196614)],'A');
            $c = inventoryContext('A, B', [$a,mediaRecord(number:'B',id:13721)], $active, partialHttp:$http);
            setValue($c['command'], 'update', true);
            cycle($c);
            check(objectRequestCount($http) === 2 && $c['rs']->imageRequests === [], 'Failed retrieval triggered another request or import');
            check($c['qi']->rsSources === [] && array_column($c['qi']->metadataWrites,'id') === [11], 'Stale or secondary data was used');
        }
    });
    test('A primary object with no usable image cannot borrow a secondary image to trigger metadata', function () {
        $c = inventoryContext('A, B', [mediaRecord(number:'A'),mediaRecord([image(11,196614)],'B',id:13721)]);
        $c['rs']->images = [];
        setValue($c['command'], 'update', true);
        cycle($c);
        check($c['qi']->rsSources === [] && !isset(value($c['command'],'importedResources')['196614:13720']), 'Failed primary upload triggered a write');
        check(array_column($c['qi']->metadataWrites,'id') === [11], 'Valid secondary image was skipped');
    });
    test('Failed Link DAMS writes neither mark a pair successful nor upload a replacement', function () {
        foreach ([true,false] as $wasPending) {
            $pending = resource(linked:0,age:1);
            $c = context($wasPending ? [$pending] : [], images:[image(10,folder:$wasPending ? 10 : 99)]);
            $c['qi']->writeSucceeds = false;
            cycle($c);
            check($pending->getLinked() === 0 && $c['em']->persisted === [] && $c['rs']->imageRequests === [], 'Failed write was registered or requeued');
            check($c['qi']->rsSources === [], 'A failed first link triggered a ResourceSpace update');
            $c['qi']->writeSucceeds = true;
            cycle($c);
            check(isset(value($c['command'],'previouslyLinkedResources')['196614:13720']), 'A later successful retry stayed blocked');
        }
        $http = new HttpUtil();
        $http->putResult = false;
        $qi = realQi(new FixtureConnection(), $http);
        check(!$qi->updateMetadata(image(10), ['ref'=>1], ['credit'=>'credit'], [], 'rs/', true, 'reindex/1'), 'Real Qi write hid the HTTP failure');
        check($http->requests === [], 'A failed HTTP write triggered a reindex');
    });
    test('A successful duplicate registration wins in either row order', function () {
        $pending = resource(linked:0,age:1);
        $done = resource();
        foreach ([[$done,$pending],[$pending,$done]] as $rows) {
            $c = context($rows, images:[image(10)]);
            cycle($c);
            check(value($c['command'],'importedResources')['196614:13720'] === $done, 'A pending duplicate replaced a successful registration');
            check($c['qi']->metadataWrites === [] && $c['http']->requests === [] && $c['rs']->imageRequests === [], 'A successful pair was retried');
        }
    });
    test('Long lists use the full field and never match a cut-off last number', function () {
        $c = context();
        $fields = value($c['command'],'rsFields');
        $fields['inventorynumber'] = 'field105';
        setValue($c['command'],'rsFields',$fields);
        $first = str_repeat('X',177);
        $search = [['ref'=>1,'link'=>'yes','original_filename'=>'photo.jpg','field105'=>$first . ', B']];
        $full = $first . ', B123, ' . str_repeat('Y',100);
        $c['rs']->fields[1] = [['ref'=>105,'name'=>'local_field_name','value'=>$full]];
        call($c['command'],'storeResources',$search,['yes'=>'yes'],['jpg'],[],[],[]);
        check(value($c['command'],'inventoryNumbersByResourceId')[1] === [$first,'B123',str_repeat('Y',100)], 'The shortened search value was used');
        check(value($c['command'],'resourcesByResourceId')[1]['field105'] === $full, 'Image metadata received a shortened inventory list');
        $c['rs']->fields[1] = [['ref'=>99,'name'=>'inventorynumber','value'=>'wrong field']];
        capture(fn() => call($c['command'],'storeResources',$search,['yes'=>'yes'],['jpg'],[],[],[]));
        check(value($c['command'],'resourcesByFilename') === [], 'Incomplete data enabled a partial list');
    });
    test('The primary can write its title and Link CMS even if a mapping targets the inventory field', function () {
        $qi = realQi(new FixtureConnection(),new HttpUtil());
        $rs = new FixtureResourceSpace();
        $fields = ['inventorynumber'=>'field105','alias'=>'field105','linkcms'=>'field150','title'=>'field8'];
        $mapping = ['inventorynumber'=>['path'=>'$.object_number'],'alias'=>['path'=>'$.object_number'],
            'linkcms'=>['path'=>'$.object_number'],'title'=>['path'=>'$.title']];
        $qi->updateResourceSpaceData((object)['id'=>13720,'object_number'=>'A','title'=>'Ring'],
            ['ref'=>196614,'field105'=>'A, B'],196614,$fields,$mapping,[],'fixture:qi/',$rs);
        check($rs->fieldWrites === [196614=>['linkcms'=>'fixture:qi/13720','title'=>'Ring']], 'A mapping overwrote the original inventory list');
    });
    test('A failed copy for the primary leaves the linked secondary independent', function () {
        $c = inventoryContext('A, B', [mediaRecord(number:'A'),mediaRecord([image(11,196614)],'B',id:13721)]);
        $dir = sys_get_temp_dir() . '/rs-qi-fixture-' . bin2hex(random_bytes(8));
        mkdir($dir);
        try {
            foreach (['ftpFolder'=>$dir . '/ftp/', 'tmpFtpFolder'=>$dir . '/tmp/', 'ftpUser'=>'fixture', 'ftpGroup'=>'fixture', 'update'=>true] as $property=>$val) {
                setValue($c['command'], $property, $val);
            }
            $c['rs']->images = [['size_code'=>'scr','extension'=>'png','url'=>$dir . '/missing.png']];
            $output = cycle($c);
            check(str_contains($output,'Error downloading') && $c['qi']->rsSources === [], 'A failed copy supplied primary metadata');
            check(array_keys(value($c['command'],'importedResources')) === ['196614:13721'], 'Copy failure suppressed or falsely registered a pair');
            check(scandir($dir . '/tmp/downloads') === ['.','..'] && !is_dir($dir . '/ftp'), 'A failed download reached a queue');
            $GLOBALS['fixtureCopy'] = function ($source, $destination) {
                file_put_contents($destination, 'interrupted transfer');
                return false;
            };
            $output = cycle($c);
            check(str_contains($output, 'Error downloading') && scandir($dir . '/tmp/downloads') === ['.','..'] && !is_dir($dir . '/ftp')
                && array_keys(value($c['command'],'importedResources')) === ['196614:13721'], 'A partial transfer survived a download error');
        } finally {
            unset($GLOBALS['fixtureCopy']);
            if (is_dir($dir . '/tmp/downloads')) { rmdir($dir . '/tmp/downloads'); }
            if (is_dir($dir . '/tmp')) { rmdir($dir . '/tmp'); }
            rmdir($dir);
        }
    });
    test('Unreadable images leave both queues untouched and the next photo is still registered', function () {
        foreach ([false, true] as $occupied) {
            $c = context(rsIds:[196614,196615]);
            $dir = sys_get_temp_dir() . '/rs-qi-fixture-' . bin2hex(random_bytes(8));
            mkdir($dir);
            $ftp = $dir . '/ftp/';
            $overflow = $dir . '/overflow/';
            mkdir($ftp);
            try {
                $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aP3sAAAAASUVORK5CYII=', true);
                file_put_contents($dir . '/good.png', $bytes);
                file_put_contents($dir . '/bad.png', '<html>Image temporarily unavailable</html>');
                if ($occupied) { file_put_contents($ftp . '13720-1.png', 'earlier image'); }
                $c['rs']->imagesByResource = [
                    196614=>[['size_code'=>'scr','extension'=>'png','url'=>$dir . '/bad.png']],
                    196615=>[['size_code'=>'scr','extension'=>'png','url'=>$dir . '/good.png']]
                ];
                foreach (['ftpFolder'=>$ftp,'tmpFtpFolder'=>$overflow,'ftpUser'=>'fixture','ftpGroup'=>'fixture'] as $property=>$val) {
                    setValue($c['command'], $property, $val);
                }
                $output = cycle($c);
                check(str_contains($output, 'Unreadable image for resource 196614 on object 13720'), 'Missing diagnostic for a bad download');
                check($c['rs']->imageRequests === [196614,196615], 'A bad image stopped the run');
                check(array_keys(value($c['command'], 'importedResources')) === ['196615:13720']
                    && count($c['em']->persisted) === 1 && $c['qi']->rsSources === [[196615,13720]], 'The bad image created a registration or wrote metadata');
                $published = $occupied ? $overflow . '13720/0.png' : $ftp . '13720-1.png';
                check(file_get_contents($published) === $bytes && $c['em']->persisted[0]->getFilesize() === strlen($bytes)
                    && $c['em']->persisted[0]->getWidth() === 1 && $c['em']->persisted[0]->getHeight() === 1, 'Wrong file or dimensions registered');
                if ($occupied) {
                    check(file_get_contents($ftp . '13720-1.png') === 'earlier image' && scandir($overflow . '13720') === ['.','..','0.png'],
                        'A bad transfer replaced or added a queued file');
                } else {
                    check(scandir($ftp) === ['.','..','13720-1.png'] && !is_dir($overflow . '13720'), 'An unreadable file reached the queue');
                }
                $c['rs']->imagesByResource[196614] = $c['rs']->imagesByResource[196615];
                cycle($c);
                check($c['rs']->imageRequests === [196614,196615,196614] && count($c['em']->persisted) === 2,
                    'A corrected source image was blocked or the good photo was requeued');
            } finally {
                foreach ([$dir . '/good.png',$dir . '/bad.png',$ftp . '13720-1.png',$overflow . '13720/0.png',$overflow . '13720/1.png'] as $file) {
                    if (is_file($file)) { unlink($file); }
                }
                foreach ([$overflow . '13720',$overflow . 'downloads',$overflow,$ftp,$dir] as $folder) {
                    if (is_dir($folder)) { rmdir($folder); }
                }
            }
        }
    });
    test('An idle database reconnects before queuing and a dead one queues nothing', function () {
        foreach ([1, 2] as $failures) {
            $c = context();
            $dir = sys_get_temp_dir() . '/rs-qi-fixture-' . bin2hex(random_bytes(8));
            $ftp = $dir . '/ftp/';
            $waiting = $dir . '/tmp/';
            mkdir($dir);
            try {
                $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aP3sAAAAASUVORK5CYII=', true);
                file_put_contents($dir . '/source.png', $bytes);
                $c['rs']->images = [['size_code'=>'scr','extension'=>'png','url'=>$dir . '/source.png']];
                foreach (['ftpFolder'=>$ftp,'tmpFtpFolder'=>$waiting,'ftpUser'=>'fixture','ftpGroup'=>'fixture'] as $property=>$val) {
                    setValue($c['command'], $property, $val);
                }
                $closes = $c['connection']->closes;
                $c['connection']->failSelectOne = $failures;
                $failed = false;
                try { cycle($c); } catch (\Throwable) { $failed = true; }
                check($c['connection']->closes === $closes + 1, 'Queuing an image did not verify the database connection');
                check(scandir($waiting . 'downloads') === ['.','..'], 'A temporary download survived the connection check');
                if ($failures === 1) {
                    check(!$failed && file_get_contents($ftp . '13720-1.png') === $bytes && count($c['em']->persisted) === 1,
                        'A recovered connection lost the upload or its registration');
                } else {
                    check($failed && scandir($ftp) === ['.','..'] && $c['em']->persisted === [],
                        'A dead database queued an image that no registration can block later');
                }
            } finally {
                foreach ([$dir . '/source.png', $ftp . '13720-1.png'] as $file) {
                    if (is_file($file)) { unlink($file); }
                }
                foreach ([$waiting . 'downloads', $waiting, $ftp, $dir] as $folder) {
                    if (is_dir($folder)) { rmdir($folder); }
                }
            }
        }
    });
    test('A different FTP filesystem refuses new uploads and preserves files already waiting', function () {
        $c = context();
        $dir = sys_get_temp_dir() . '/rs-qi-fixture-' . bin2hex(random_bytes(8));
        $ftp = $dir . '/ftp';
        $waiting = $dir . '/waiting';
        $objectDir = $waiting . '/13720';
        mkdir($dir);
        $GLOBALS['fixtureOtherDeviceDirectory'] = realpath($dir) . DIRECTORY_SEPARATOR . 'ftp';
        try {
            $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aP3sAAAAASUVORK5CYII=', true);
            file_put_contents($dir . '/source.png', $bytes);
            $c['rs']->images = [['size_code'=>'scr','extension'=>'png','url'=>$dir . '/source.png']];
            foreach (['ftpFolder'=>$ftp . '/','tmpFtpFolder'=>$waiting . '/','ftpUser'=>'fixture','ftpGroup'=>'fixture'] as $property=>$val) {
                setValue($c['command'], $property, $val);
            }
            $log = cycle($c);
            check(str_contains($log, 'same mount') && $c['em']->persisted === [] && $c['qi']->rsSources === []
                && scandir($ftp) === ['.','..'] && scandir($waiting) === ['.','..','downloads']
                && scandir($waiting . '/downloads') === ['.','..'], 'A cross-device upload was published or registered');
            mkdir($objectDir);
            file_put_contents($objectDir . '/0.png', 'already waiting');
            $GLOBALS['fixtureOtherDeviceDirectory'] = realpath($objectDir);
            $log = cycle($c);
            check(str_contains($log, 'same mount') && $c['em']->persisted === [] && scandir($objectDir) === ['.','..','0.png'],
                'A new photo was registered in a waiting queue that cannot be promoted');
            $log = runFixtureMover($ftp, $waiting);
            check(str_contains($log, 'Error moving') && !str_contains($log, 'Moved file') && file_get_contents($objectDir . '/0.png') === 'already waiting'
                && scandir($ftp) === ['.','..'], 'The mover lost the queued original or reported a successful move');
            unset($GLOBALS['fixtureOtherDeviceDirectory']);
            runFixtureMover($ftp, $waiting);
            cycle($c);
            check(file_get_contents($ftp . '/13720-1.png') === 'already waiting' && file_get_contents($objectDir . '/0.png') === $bytes
                && count($c['em']->persisted) === 1, 'The queue failed to resume after the mount was corrected');
        } finally {
            unset($GLOBALS['fixtureOtherDeviceDirectory']);
            foreach ([$dir . '/source.png',$objectDir . '/0.png',$ftp . '/13720-1.png'] as $file) {
                if (is_file($file)) { unlink($file); }
            }
            foreach ([$objectDir,$waiting . '/downloads',$waiting,$ftp,$dir] as $folder) {
                if (is_dir($folder)) { rmdir($folder); }
            }
        }
    });
    test('Separate Linux mount points on the same device are detected', function () {
        $method = new ReflectionMethod(\App\Util\ImageQueue::class, 'shareLinuxMount');
        $mounts = ['10 1 8:1 / / rw - ext4 /dev/test rw',
            '21 10 8:1 /other /ftp/live/569 rw - ext4 /dev/test rw',
            '30 10 8:1 /other /ftp/with\040space rw - ext4 /dev/test rw'];
        check(!$method->invoke(null, '/ftp/tmp', '/ftp/live/569', $mounts), 'A separate bind mount was accepted');
        check(!$method->invoke(null, '/ftp/with space/work', '/ftp/live', $mounts), 'An escaped mount boundary was missed');
        check($method->invoke(null, '/ftp/tmp', '/ftp/live/5690', $mounts), 'A similarly named sibling directory was treated as a mount');
        check($method->invoke(null, '/ftp/live/569/tmp', '/ftp/live/569/pickup', $mounts), 'Two directories on the same mount were refused');
    });
    test('Two photos can have opposite primary objects in the same run', function () {
        $c = inventoryContext('A, B', [
            mediaRecord([image(10,196614),image(11,196615)],'A'),
            mediaRecord([image(20,196614),image(21,196615)],'B',id:13721)
        ]);
        storeInventoryFields($c['command'],[196614=>'A, B',196615=>'B, A']);
        setValue($c['command'],'update',true);
        cycle($c);
        check($c['qi']->rsSources === [[196614,13720],[196615,13721]], 'The source was chosen by object processing order');
        check(count($c['em']->persisted) === 4 && $c['rs']->imageRequests === [], 'The four existing pairs were not recognized');
    });
    test('One pending image cannot be assigned to two resources during the same run', function () {
        $first = resource(196614,linked:0,age:1);
        $second = resource(196615,linked:0,age:1);
        $http = new HttpUtil();
        $http->objects[13720] = mediaRecord([image(10)]);
        $c = partialContext($http, active:[$first,$second], rsIds:[196614,196615]);
        setValue($c['command'],'update',true);
        cycle($c);
        check($first->getLinked() === 1 && $second->getLinked() === 0, 'A second pending pair claimed the same image');
        check(objectRequestCount($http) === 2 && $c['rs']->imageRequests === [], 'The missing second image triggered an extra transfer or repeated refresh');
    });
    test('A refreshed object renamed from primary to secondary keeps its fresh image list', function () {
        $http = new HttpUtil();
        $http->objects[13720] = mediaRecord([image(11,196614)],'B');
        $c = inventoryContext('A, B', [mediaRecord(number:'A')], partialHttp:$http);
        setValue($c['command'],'update',true);
        cycle($c);
        check(objectRequestCount($http) === 1 && $c['rs']->imageRequests === [], 'Stale images caused a duplicate after the rename');
        check($c['qi']->rsSources === [] && array_column($c['qi']->metadataWrites,'id') === [11], 'Renamed object supplied primary metadata');
    });
    test('ResourceSpace gets the refreshed primary title and URL through the actual field mapping', function () {
        $cached = mediaRecord(number:'A');
        $cached->title = 'Old ring title';
        $ring = mediaRecord([image(10,196614)],'A');
        $ring->title = 'Ring';
        $box = mediaRecord([image(11,196614)],'B',id:13721);
        $box->title = 'Box';
        $http = new HttpUtil();
        $http->objects[13720] = $ring;
        $c = inventoryContext('A, B', [$cached,$box], partialHttp:$http);
        setValue($c['command'],'rsFields',value($c['command'],'rsFields') + ['title'=>'field8','linkcms'=>'field150']);
        setValue($c['command'],'rsImportMapping',['title'=>['path'=>'$.title']]);
        setValue($c['command'],'update',true);
        $c['qi']->applyRsMapping = true;
        cycle($c);
        check($c['rs']->fieldWrites === [196614=>['linkcms'=>'fixture:qi/13720','title'=>'Ring']], 'Primary metadata used a stale or secondary object');
        check(objectRequestCount($http) === 1 && $c['rs']->imageRequests === [], 'An existing image was uploaded or fetched again');
    });
    test('Full snapshots and existing caches apply the deletion flag independently of the online filter', function () {
        $records = [mediaRecord(number:'legacy', id:1), mediaRecord(number:'offline', online:'0', id:2)];
        foreach ([null, '', 0, '0', false, 1, '1', 2, '2'] as $index => $flag) {
            $id = $index + 3;
            $record = mediaRecord(number:'object-' . $id, id:$id);
            $record->deleted = $flag;
            $records[] = $record;
        }
        foreach ([true, false] as $full) {
            foreach ([true, false] as $onlyOnline) {
                $db = new FixtureConnection();
                $http = new HttpUtil();
                if ($full) {
                    $http->delta = $records;
                } else {
                    $db->cache = array_column($records, null, 'id');
                }
                $qi = realQi($db, $http, full:$full);
                setValue($qi, 'onlyOnlineRecords', $onlyOnline);
                capture(fn() => $qi->retrieveAllObjects('1 week'));
                $active = $onlyOnline ? [1,3,4,5,6,7] : [1,2,3,4,5,6,7];
                check(array_keys($qi->getObjectsByObjectId()) === $active, 'Wrong objects eligible by ID');
                check(array_column($qi->getObjectsByInventoryNumber(), 'id') === $active, 'Wrong objects eligible by number');
                check(count($db->cache) === count($records) && $db->cache[11]->deleted === '2', 'The raw deletion status was lost');
                check(preg_match('#/_fields/fixture(/|$)#', urldecode($http->requests[0])) === 1, 'The Qi query changed the configured fields');
            }
        }
    });
    test('A deletion in a partial run stops both metadata directions, uploads and pending reindexes for the primary', function () {
        $old = mediaRecord([image(101,196614)], 'B542/31');
        $old->title = ['Old title'];
        $deleted = clone $old;
        $deleted->deleted = '2';
        $secondary = mediaRecord([image(102,196614)], 'S96/36', id:13721);
        $http = new HttpUtil();
        $http->delta = [$deleted, $secondary];
        $pending = resource(linked:0, age:1);
        $pending->setInventoryNumber('B542/31');
        $c = inventoryContext('B542/31, S96/36', [$old, $secondary], [$pending], partialHttp:$http);
        setValue($c['command'], 'update', true);
        setValue($c['command'], 'qiMappingToSelf', ['title'=>'$.title']);
        cycle($c);
        check($c['qi']->rsSources === [] && $http->puts === [], 'Deleted metadata was written to ResourceSpace or a Qi image');
        check($c['qi']->metadataWrites === [['id'=>102,'addLink'=>false]] && $c['rs']->imageRequests === [], 'A deleted photo was updated or uploaded');
        check($pending->getLinked() === 0 && count($http->requests) === 1
            && str_contains($http->requests[0], '/_since/'), 'The deleted object was reindexed or the pending link was changed');
        check($c['connection']->cache[13720]->deleted === '2' && !isset($c['qi']->getObjectsByObjectId()[13720]), 'A stale object survived the delta');

        $http->delta = [];
        $http->objectResponses[13720] = false;
        $next = realQi($c['connection'], $http, [$pending]);
        capture(fn() => $next->retrieveAllObjects('1 week'));
        check(!isset($next->getObjectsByInventoryNumber()['b542/31']) && $c['connection']->cache[13720]->deleted === '2',
            'Reloading the cache or failing an individual request revived a deleted object');
        $restored = clone $old;
        $restored->deleted = '0';
        $http->delta = [$restored];
        capture(fn() => $next->retrieveAllObjects('1 week'));
        check($next->getObjectsByInventoryNumber()['b542/31']->id === 13720, 'An explicit restoration was ignored');
    });
    test('An individual deletion immediately resolves the inventory number when one active object remains', function () {
        $db = new FixtureConnection();
        $http = new HttpUtil();
        foreach ([31,32,33] as $id) {
            $db->cache[$id] = mediaRecord(number:$id === 32 ? 'tb9' : 'TB9', id:$id);
        }
        $qi = realQi($db, $http);
        capture(fn() => $qi->retrieveAllObjects('1 week'));
        foreach ([32,33] as $id) {
            // A deletion response need not repeat the old inventory number.
            $http->objects[$id] = (object) ['id'=>$id, 'deleted'=>'2'];
            check($qi->ensureObjectRetrieved($id), 'The deletion was not recorded');
            $active = $qi->getObjectsByInventoryNumber();
            $expectedId = $id === 32 ? null : 31;
            check(($active['tb9']->id ?? null) === $expectedId, 'The remaining active objects were counted incorrectly');
            check(!isset($qi->getObjectsByObjectId()[$id]) && $db->cache[$id]->deleted === '2', 'Deleted ID still eligible');
        }
    });
    test('A new active object with the same number receives the photo without inheriting the old pending link', function () {
        $old = mediaRecord([image(111)], 'TB9');
        $deleted = clone $old;
        $deleted->deleted = 2;
        $replacement = mediaRecord([image(112,196614)], 'tb9', id:13721);
        foreach ([[$replacement, $deleted], [$deleted, $replacement]] as $delta) {
            $http = new HttpUtil();
            $http->delta = $delta;
            $pending = resource(linked:0, age:1);
            $pending->setInventoryNumber('TB9');
            $c = inventoryContext('TB9', [$old], [$pending], partialHttp:$http);
            setValue($c['command'], 'update', true);
            cycle($c);
            check(!str_contains($c['matchingLog'], 'ambiguous') && $c['qi']->rsSources === [[196614,13721]], 'A deleted duplicate blocked the replacement');
            check($pending->getLinked() === 0 && $c['qi']->metadataWrites === [['id'=>112,'addLink'=>false]], 'A pending registration moved to another Qi object');
            check(count($http->requests) === 1 && $c['rs']->imageRequests === [], 'The deleted object was reindexed or reimported');
        }
    });
    test('A lookup needed for a new photo can stop writes to an existing photo earlier in the same run', function () {
        foreach (['deleted', 'failed'] as $result) {
            $old = mediaRecord([image(101,196614)]);
            $old->title = ['Old title'];
            $http = new HttpUtil();
            if ($result === 'deleted') {
                $http->objects[13720] = (object) ['id'=>13720, 'deleted'=>2];
            } else {
                $http->objectResponses[13720] = false;
            }
            $c = inventoryContext('fixture', [$old], partialHttp:$http);
            storeInventoryFields($c['command'], [196614=>'fixture', 196615=>'fixture']);
            setValue($c['command'], 'update', true);
            setValue($c['command'], 'qiMappingToSelf', ['title'=>'$.title']);
            cycle($c);
            check(objectRequestCount($http) === 1 && $c['qi']->metadataWrites === [] && $http->puts === []
                && $c['qi']->rsSources === [] && $c['rs']->imageRequests === [], 'A write used the old record before its individual check');
            check(($c['connection']->cache[13720]->deleted ?? null) === ($result === 'deleted' ? 2 : null), 'A failed request changed the last known status');
        }
    });
    test('Only an active pending object is reindexed and the post-reindex response is checked before linking', function () {
        foreach ([true, false] as $full) {
            foreach (['visible', 'deleted', 'failed'] as $result) {
                $pending = resource(linked:0, age:1);
                $initial = mediaRecord();
                $http = new HttpUtil();
                $http->delta = [$initial];
                $c = inventoryContext('fixture', [$initial], [$pending], partialHttp:$full ? null : $http);
                $http = $c['http'];
                $fresh = mediaRecord([image(71709)]);
                $fresh->deleted = $result === 'deleted' ? '2' : '0';
                $http->objectsAfterReindex[13720] = $fresh;
                if ($result === 'failed') { $http->objectResponses[13720] = false; }
                setValue($c['command'], 'update', true);
                cycle($c);
                check(count($http->requests) === 3 && $http->requests[1] === 'fixture:reindex/13720'
                    && str_contains($http->requests[2], '/get/object/id/13720/'), 'Wrong order or repeated reload after reindex');
                check($pending->getLinked() === (int) ($result === 'visible')
                    && count($c['qi']->metadataWrites) === (int) ($result === 'visible')
                    && count($c['qi']->rsSources) === (int) ($result === 'visible'), 'Pending import used stale data or missed a newly visible photo');
                $cached = $c['connection']->cache[13720];
                check(($cached->deleted ?? null) === ($result === 'failed' ? null : $fresh->deleted)
                    && $c['connection']->staging === [], 'A re-read changed the wrong cache or treated a failure as deletion');
                check($c['rs']->imageRequests === [], 'The pending image was requeued');
            }
        }
    });
    test('Blank inventory fields are logged once and excluded numbers keep their own reason', function () {
        $command = context()['command'];
        $output = capture(fn() => storeInventoryFields($command, [1=>'', 2=>" ,\u{00A0},", 3=>'TB9', 4=>'A'], ['TB']));
        check(substr_count($output, 'has no inventory number') === 2 && str_contains($output, '3 has forbidden inventory number'), 'Missing or misleading empty-field diagnostic');
        check(array_keys(value($command, 'resourcesByResourceId')) === [4], 'Logging changed resource eligibility');
    });
    test('With updates disabled a pending photo can be inspected and its raw Qi cache refreshed', function () {
        $http = new HttpUtil();
        $http->delta = [mediaRecord([image(71709)])];
        $pending = resource(linked:0, age:1);
        $c = inventoryContext('fixture', [mediaRecord()], [$pending], partialHttp:$http);
        cycle($c);
        check(isset($c['connection']->cache[13720]->{'media.image.id'}) && count($http->requests) === 1, 'A preview reindexed an object or skipped its cache update');
        check($pending->getLinked() === 0 && $c['em']->persisted === [] && $c['qi']->rsSources === []
            && $c['qi']->metadataWrites === [] && $http->puts === [] && $c['rs']->imageRequests === [], 'A preview wrote a pending link or transferred a file');
    });
    test('A temporary folder inside the pickup folder or an unusable one cannot start a download', function () {
        $c = context();
        $dir = sys_get_temp_dir() . '/rs-qi-fixture-' . bin2hex(random_bytes(8));
        $ftp = $dir . '/ftp';
        mkdir($ftp . '/nested', 0700, true);
        file_put_contents($dir . '/not-a-directory', 'keep');
        setValue($c['command'], 'ftpFolder', $ftp . '/');
        $GLOBALS['fixtureCopy'] = function () { throw new RuntimeException('Unsafe staging location used for download'); };
        try {
            foreach ([$ftp, $ftp . '/nested', $ftp . '/not-created', $dir . '/not-a-directory'] as $workingDirectory) {
                setValue($c['command'], 'tmpFtpFolder', $workingDirectory . '/');
                $log = cycle($c);
                check(str_contains($log, 'Error') && $c['em']->persisted === [] && $c['qi']->rsSources === [], 'Unsafe staging did not defer the upload');
            }
            check(scandir($ftp) === ['.','..','nested'] && scandir($ftp . '/nested') === ['.','..']
                && file_get_contents($dir . '/not-a-directory') === 'keep', 'Unsafe staging changed an existing file or created a transfer');
        } finally {
            unset($GLOBALS['fixtureCopy']);
            unlink($dir . '/not-a-directory');
            rmdir($ftp . '/nested');
            rmdir($ftp);
            rmdir($dir);
        }
    });
    test('An unusable downloads subdirectory cannot redirect an upload into a queue', function () {
        $c = context();
        $dir = sys_get_temp_dir() . '/rs-qi-fixture-' . bin2hex(random_bytes(8));
        $waiting = $dir . '/tmp';
        $downloads = $waiting . '/downloads';
        mkdir($waiting, 0700, true);
        foreach (['ftpFolder'=>$dir . '/ftp/', 'tmpFtpFolder'=>$waiting . '/', 'ftpUser'=>'fixture', 'ftpGroup'=>'fixture'] as $property=>$val) {
            setValue($c['command'], $property, $val);
        }
        $GLOBALS['fixtureCopy'] = function () { throw new RuntimeException('Download started in an unsafe location'); };
        try {
            file_put_contents($downloads, 'existing file');
            $log = cycle($c);
            check(str_contains($log, 'Error creating a temporary download') && file_get_contents($downloads) === 'existing file',
                'The connector overwrote the existing downloads entry');
            unlink($downloads);

            setValue($c['command'], 'ftpFolder', $downloads . '/');
            $log = cycle($c);
            check(str_contains($log, 'outside ftp_folder') && !file_exists($downloads), 'The pickup folder was created as the download workspace');

            setValue($c['command'], 'ftpFolder', $dir . '/ftp/');
            mkdir($downloads);
            $GLOBALS['fixtureOtherDeviceDirectory'] = realpath($downloads);
            $log = cycle($c);
            check(str_contains($log, 'same mount') && scandir($downloads) === ['.','..']
                && !is_dir($dir . '/ftp') && $c['em']->persisted === [] && $c['qi']->rsSources === [],
                'A download on a separate mount was queued or registered');
        } finally {
            unset($GLOBALS['fixtureCopy'], $GLOBALS['fixtureOtherDeviceDirectory']);
            if (is_file($downloads)) { unlink($downloads); }
            if (is_dir($downloads)) { rmdir($downloads); }
            rmdir($waiting);
            rmdir($dir);
        }
    });
    test('A temporary file returned outside the configured folder stays empty and is removed', function () {
        $c = context();
        $dir = sys_get_temp_dir() . '/rs-qi-fixture-' . bin2hex(random_bytes(8));
        $fallback = $dir . '/fallback';
        $waiting = $dir . '/tmp';
        mkdir($fallback, 0700, true);
        mkdir($waiting);
        setValue($c['command'], 'ftpFolder', $dir . '/ftp/');
        setValue($c['command'], 'tmpFtpFolder', $waiting . '/');
        setValue($c['command'], 'ftpUser', 'fixture');
        setValue($c['command'], 'ftpGroup', 'fixture');
        $GLOBALS['fixtureTempFallbackDirectory'] = $fallback;
        $GLOBALS['fixtureCopy'] = function () { throw new RuntimeException('Image data was sent to the fallback folder'); };
        try {
            $log = cycle($c);
            check(str_contains($log, 'Error creating a temporary download') && scandir($fallback) === ['.','..']
                && scandir($waiting . '/downloads') === ['.','..'] && !is_dir($dir . '/ftp') && $c['em']->persisted === [], 'A system temp fallback was used or left behind');
        } finally {
            unset($GLOBALS['fixtureTempFallbackDirectory'], $GLOBALS['fixtureCopy']);
            if (is_dir($waiting . '/downloads')) { rmdir($waiting . '/downloads'); }
            rmdir($waiting);
            rmdir($fallback);
            rmdir($dir);
        }
    });
    test('The FTP mover ignores working downloads and keeps earlier queued photos first', function () {
        $dir = sys_get_temp_dir() . '/rs-qi-fixture-' . bin2hex(random_bytes(8));
        $ftp = $dir . '/ftp';
        $waiting = $dir . '/waiting';
        $objectDir = $waiting . '/13720';
        $download = $waiting . '/downloads/rs-qi-fixture';
        $oldDownload = $waiting . '/rs-qi-older';
        mkdir($objectDir, 0700, true);
        mkdir($waiting . '/downloads');
        mkdir($ftp);
        try {
            file_put_contents($download, 'unfinished');
            file_put_contents($oldDownload, 'previously interrupted');
            file_put_contents($objectDir . '/0.png', 'waiting photo');
            file_put_contents($ftp . '/13720-1.png', 'previous photo');
            runFixtureMover($ftp, $waiting);
            check(file_get_contents($ftp . '/13720-1.png') === 'previous photo' && file_get_contents($objectDir . '/0.png') === 'waiting photo',
                'The mover overwrote a queued photo');
            unlink($ftp . '/13720-1.png');
            runFixtureMover($ftp, $waiting);
            check(file_get_contents($ftp . '/13720-1.png') === 'waiting photo' && !is_dir($objectDir)
                && file_get_contents($download) === 'unfinished' && file_get_contents($oldDownload) === 'previously interrupted',
                'The mover failed to promote the waiting file independently of the unfinished downloads');
        } finally {
            foreach ([$download, $oldDownload, $objectDir . '/0.png', $ftp . '/13720-1.png'] as $file) {
                if (is_file($file)) { unlink($file); }
            }
            foreach ([$objectDir, $waiting . '/downloads', $waiting, $ftp, $dir] as $folder) {
                if (is_dir($folder)) { rmdir($folder); }
            }
        }
    });
    echo 'All ' . $GLOBALS['passedTests'] . ' offline regression tests passed.' . PHP_EOL;
}
