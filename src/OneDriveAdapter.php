<?php

namespace Justus\FlysystemOneDrive;

use Exception;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\StreamWrapper;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Http;
use League\Flysystem\Config;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\StorageAttributes;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToSetVisibility;
use Microsoft\Graph\Generated\Models\DriveItem;
use Microsoft\Graph\Generated\Models\UploadSession;
use Microsoft\Graph\GraphServiceClient;

class OneDriveAdapter extends OneDriveUtilityAdapter implements FilesystemAdapter
{

    /**
     * @throws Exception
     */
    public function __construct(
        protected GraphServiceClient $graph,
        protected string             $drive,
        protected array              $options = []
    )
    {

        $default_options = [
            'request_timeout' => 90,
            'chunk_size' => 320 * 1024 * 10,
        ];

        $this->options = array_merge($default_options, $options);

        if ($this->options['chunk_size'] % (320 * 1024)) {
            throw new Exception('Chunk size must be a multiple of 320KB');
        }
    }

    public function getDriveRootUrl(): string
    {
        return '/' . $this->options['directory_type'] . '/' . $this->drive . '/root';
    }

    public function getUrlToPath(string $path): string
    {
        if ($path === '' || $path === '.' || $path === '/') {
            return $this->getDriveRootUrl();
        }

        return $this->getDriveRootUrl() . ':/' . $path;
    }

    /**
     * @throws GuzzleException
     */
    protected function getDriveItemUrl(string $path): string
    {
        return '/' . $this->options['directory_type'] . '/' . $this->drive . '/items/' . $this->getDriveItem($path)->getId();
    }

    /**
     * @throws Exception|GuzzleException
     */
    public function fileExists(string $path): bool
    {
        $path = $this->getUrlToPath($path);
        try {
            $this->getFile($path);

            return true;
        } catch (Exception) {
            return false;
        }
    }

    /**
     * @param string $path
     * @return bool
     * @throws Exception|GuzzleException
     */
    public function directoryExists(string $path): bool
    {
        $path = $this->getUrlToPath($path);
        try {
            $this->getDirectory($path);

            return true;
        } catch (Exception) {
            return false;
        }
    }

    /**
     * @throws GuzzleException
     */
    protected function ensureValidPath(string $path)
    {
        if (str_contains($path, '/')) {
            $this->ensureDirectoryExists(dirname($path));
        }
    }

    /**
     * @throws Exception|GuzzleException
     */
    public function write(string $path, string $contents, Config $config): void
    {
        if (strlen($contents) > 4194304) {
            $stream = fopen('php://temp', 'r+');
            fwrite($stream, $contents);
            rewind($stream);
            $this->writeStream($path, $stream, $config);

            return;
        }

        $path = trim($path, '/');
        $this->ensureValidPath($path);

        $file_name = basename($path);
        $parentItem = $this->getUrlToPath(dirname($path));
        $url = rtrim($this->graph->getRequestAdapter()->getBaseUrl(), '/') . '/' . ltrim($this->getDriveItemUrl($parentItem) . ":/$file_name:/content", '/');
        $builder = new \Microsoft\Graph\Generated\Drives\Item\Items\Item\Content\ContentRequestBuilder($url, $this->graph->getRequestAdapter());
        $stream = \GuzzleHttp\Psr7\Utils::streamFor($contents);
        $builder->put($stream)->wait();
    }

    private function getUploadSessionUrl(string $path): string
    {
        return "/{$this->options['directory_type']}/$this->drive/items/root:/$path:/createUploadSession";
    }

    /**
     * @throws Exception
     * @throws GuzzleException
     */
    public function createUploadSession($path): UploadSession
    {
        return (
        function () use ($path) {
            $url = rtrim($this->graph->getRequestAdapter()->getBaseUrl(), '/') . '/' . ltrim($this->getUploadSessionUrl($path), '/');
            $builder = new \Microsoft\Graph\Generated\Drives\Item\Items\Item\CreateUploadSession\CreateUploadSessionRequestBuilder($url, $this->graph->getRequestAdapter());
            $body = new \Microsoft\Graph\Generated\Drives\Item\Items\Item\CreateUploadSession\CreateUploadSessionPostRequestBody();
            $item = new \Microsoft\Graph\Generated\Models\DriveItemUploadableProperties();
            $body->setItem($item);
            return $builder->post($body)->wait();
        }
        )();
    }

    /**
     * @param $contents
     * @throws Exception|GuzzleException
     */
    public function writeStream(string $path, $contents, Config $config): void
    {
        $path = trim($path, '/');
        $this->ensureValidPath($path);
        $upload_session = $this->createUploadSession($path);
        $upload_url = $upload_session->getUploadUrl();

        $meta = fstat($contents);
        $chunk_size = $config->withDefaults($this->options)->get('chunk_size');
        $offset = 0;

        $guzzle = new Http();
        while ($chunk = fread($contents, $chunk_size)) {
            $this->writeChunk($guzzle, $upload_url, $meta['size'], $chunk, $offset);
            $offset += $chunk_size;
        }
    }

    /**
     * @throws Exception
     * @throws Exception
     */
    private function writeChunk(Http $http, string $upload_url, int $file_size, string $chunk, int $first_byte, int $retries = 0): void
    {
        $last_byte_pos = $first_byte + strlen($chunk) - 1;
        $headers = [
            'Content-Range' => "bytes $first_byte-$last_byte_pos/$file_size",
            'Content-Length' => strlen($chunk),
        ];

        $response = $http::withHeaders($headers)
            ->withBody($chunk, 'application/octet-stream')
            ->timeout($this->options['request_timeout'])
            ->put($upload_url);

        if ($response->status() === 404) {
            throw new Exception('Upload URL has expired, please create new upload session');
        }

        if ($response->status() === 429) {
            sleep($response->header('Retry-After')[0] ?? 1);
            $this->writeChunk($http, $upload_url, $file_size, $chunk, $first_byte, $retries + 1);
        }

        if ($response->status() >= 500) {
            if ($retries > 9) {
                throw new Exception('Upload failed after 10 attempts.');
            }
            sleep(pow(2, $retries));
            $this->writeChunk($http, $upload_url, $file_size, $chunk, $first_byte, $retries + 1);
        }

        if (($file_size - 1) == $last_byte_pos) {
            if ($response->status() === 409) {
                throw new Exception('File name conflict. A file with the same name already exists at target destination.');
            }

            if (in_array($response->status(), [200, 201])) {
                return;
            }

            throw new Exception(
                'Unknown error occurred while uploading last part of file. HTTP response code is ' . $response->status()
            );
        }

        if ($response->status() !== 202) {
            throw new Exception('Unknown error occurred while trying to upload file chunk. HTTP status code is ' . $response->status());
        }

    }

    /**
     * @throws Exception|GuzzleException
     */
    public function read(string $path): string
    {
        try {
            if (!($object = $this->readStream($path))) {
                throw new UnableToReadFile('Unable to read file at ' . $path);
            }

            $object['contents'] = stream_get_contents($object['stream']);
            unset($object['stream']);

            return $object['contents'];
        } catch (Exception $e) {
            throw new Exception($e);
        }
    }

    /**
     * @return resource
     * @throws GuzzleException
     * @throws Exception
     */
    public function readStream(string $path)
    {
        try {
            $path = $this->getUrlToPath($path);

            $driveItem = $this->getDriveItem($path);
            //ensure we're dealing with a file
            if ($driveItem->getFile() == null) {
                throw new UnableToReadFile("Drive item at $path is not a file");
            }
            $download_url = $driveItem->getAdditionalData()['@microsoft.graph.downloadUrl'];

            $response = Http::get(
                $download_url
            );

            return StreamWrapper::getResource(Utils::streamFor($response->body()));
        } catch (Exception $e) {
            throw new Exception($e);
        }
    }

    /**
     * @throws GuzzleException
     * @throws Exception
     */
    public function delete(string $path): void
    {
        try {
            $path = $this->getUrlToPath($path);

            $url = rtrim($this->graph->getRequestAdapter()->getBaseUrl(), '/') . '/' . ltrim($this->getDriveItemUrl($path), '/');
            $builder = new \Microsoft\Graph\Generated\Drives\Item\Items\Item\DriveItemItemRequestBuilder($url, $this->graph->getRequestAdapter());
            $builder->delete()->wait();
        } catch (Exception $e) {
            throw new Exception($e);
        }
    }

    /**
     * @throws GuzzleException
     * @throws Exception
     */
    public function deleteDirectory(string $path): void
    {
        try {
            $this->delete($path);
        } catch (Exception $e) {
            throw new Exception($e);
        }
    }

    /**
     * @throws GuzzleException
     * @throws Exception
     */
    public function createDirectory(string $path, Config $config): void
    {
        try {
            $newDirPathArray = explode('/', $path);
            $newDirName = array_pop($newDirPathArray);
            $parentItem = count($newDirPathArray)
                ? $this->getUrlToPath(implode('/', $newDirPathArray))
                : $this->getDriveRootUrl();

            $url = rtrim($this->graph->getRequestAdapter()->getBaseUrl(), '/') . '/' . ltrim($this->getDriveItemUrl($parentItem) . '/children', '/');
            $builder = new \Microsoft\Graph\Generated\Drives\Item\Items\Item\Children\ChildrenRequestBuilder($url, $this->graph->getRequestAdapter());
            $item = new DriveItem();
            $item->setName($newDirName);
            $item->setFolder(new \Microsoft\Graph\Generated\Models\Folder());
            $builder->post($item)->wait();
        } catch (Exception $e) {
            throw new Exception($e);
        }
    }

    /**
     * @throws Exception
     */
    public function setVisibility(string $path, string $visibility): void
    {
        throw UnableToSetVisibility::atLocation($path, 'Unsupported Operation');
    }

    /**
     * @throws Exception
     */
    public function visibility(string $path): FileAttributes
    {
        throw UnableToRetrieveMetadata::visibility($path, 'Unsupported Operation');
    }

    /**
     * @throws Exception|GuzzleException
     */
    public function mimeType(string $path): FileAttributes
    {
        try {
            $item = $this->getDriveItem(
                $path = $this->getUrlToPath($path)
            );

            return FileAttributes::fromArray([
                StorageAttributes::ATTRIBUTE_PATH => $path,
                StorageAttributes::ATTRIBUTE_MIME_TYPE => $item->getFile()
                    ? $item->getFile()->getMimeType()
                    : null,
            ]);
        } catch (Exception $e) {
            throw new Exception($e);
        }
    }

    /**
     * @throws Exception|GuzzleException
     */
    public function lastModified(string $path): FileAttributes
    {
        try {
            return FileAttributes::fromArray([
                StorageAttributes::ATTRIBUTE_PATH => $path,
                StorageAttributes::ATTRIBUTE_LAST_MODIFIED => $this->getDriveItem(
                    $this->getUrlToPath($path)
                )
                    ->getLastModifiedDateTime()
                    ->getTimestamp(),
            ]);
        } catch (Exception $e) {
            throw new Exception($e);
        }
    }

    /**
     * @throws Exception|GuzzleException
     */
    public function fileSize(string $path): FileAttributes
    {
        try {
            return FileAttributes::fromArray([
                StorageAttributes::ATTRIBUTE_PATH => $path,
                StorageAttributes::ATTRIBUTE_FILE_SIZE => $this->getDriveItem(
                    $this->getUrlToPath($path)
                )->getSize(),
            ]);
        } catch (Exception $e) {
            throw new Exception($e);
        }
    }


    /**
     * @return iterable
     * @throws Exception|GuzzleException
     */
    public function listContents(string $path, bool $deep = true): iterable
    {
        try {
            $path = $path ? $this->getUrlToPath($path) . ':/children' : '/' . $this->options['directory_type'] . '/' . $this->drive . '/root/children';

            /** @var DriveItem[] $items */
            $items = [];
            $url = rtrim($this->graph->getRequestAdapter()->getBaseUrl(), '/') . '/' . ltrim($path, '/');
            $builder = new \Microsoft\Graph\Generated\Drives\Item\Items\Item\Children\ChildrenRequestBuilder($url, $this->graph->getRequestAdapter());
            $response = $builder->get()->wait();
            if ($response && $response->getValue()) {
                $pageIterator = new \Microsoft\Graph\Core\Tasks\PageIterator($response, $this->graph->getRequestAdapter());
                $pageIterator->iterate(function (DriveItem $item) use (&$items) {
                    $items[] = $item;
                    return true;
                });
            }
            if ($deep) {
                $folders = array_filter($items, fn($item) => $item->getFolder() !== null);
                while (count($folders)) {
                    $folder = array_pop($folders);
                    $folder_path = $folder->getParentReference()->getPath() . DIRECTORY_SEPARATOR . $folder->getName();
                    $children = $this->getChildren($folder_path);
                    $items = array_merge($items, $children);
                    $folders = array_merge($folders, array_filter($children, fn($child) => $child->getFolder() !== null));
                }
            }

            return $this->convertDriveItemsToStorageAttributes($items);

        } catch (Exception $e) {
            throw new Exception($e);
        }
    }

    /**
     * @param DriveItem[] $drive_items
     * @return array<int, FileAttributes|DirectoryAttributes>
     */
    private function convertDriveItemsToStorageAttributes(array $drive_items): array
    {
        return array_map(function (DriveItem $item) {
            $class = $item->getFile() ? FileAttributes::class : DirectoryAttributes::class;
            $path = $item->getParentReference()->getPath() . DIRECTORY_SEPARATOR . $item->getName();
            $driveLessPath = array_reverse(explode('root:', $path, 2))[0];
            return $class::fromArray([
                StorageAttributes::ATTRIBUTE_TYPE => $item->getFile() ? StorageAttributes::TYPE_FILE : StorageAttributes::TYPE_DIRECTORY,
                StorageAttributes::ATTRIBUTE_PATH => $driveLessPath,
                StorageAttributes::ATTRIBUTE_LAST_MODIFIED => $item->getLastModifiedDateTime()->getTimestamp(),
                StorageAttributes::ATTRIBUTE_FILE_SIZE => $item->getSize(),
                StorageAttributes::ATTRIBUTE_MIME_TYPE => $item->getFile()
                    ? $item->getFile()->getMimeType()
                    : null,
                'visibility' => 'public',
            ]);
        }, $drive_items);
    }

    /**
     * @throws GuzzleException
     * @throws Exception
     */
    private function getChildren($directory): array
    {
        $path = $directory . ':/children';
        $url = rtrim($this->graph->getRequestAdapter()->getBaseUrl(), '/') . '/' . ltrim($path, '/');
        $builder = new \Microsoft\Graph\Generated\Drives\Item\Items\Item\Children\ChildrenRequestBuilder($url, $this->graph->getRequestAdapter());
        $response = $builder->get()->wait();
        $items = [];
        if ($response && $response->getValue()) {
            $pageIterator = new \Microsoft\Graph\Core\Tasks\PageIterator($response, $this->graph->getRequestAdapter());
            $pageIterator->iterate(function (DriveItem $item) use (&$items) {
                $items[] = $item;
                return true;
            });
        }

        return $items;
    }

    /**
     * @throws Exception
     */
    public function move(string $source, string $destination, Config $config): void
    {
        try {
            $destination = trim($destination, '/');
            $this->ensureValidPath($destination);
            $source = $this->getUrlToPath($source);

            $newFilePathArray = explode('/', $destination);
            $newFileName = array_pop($newFilePathArray);
            $newPath = count($newFilePathArray)
                ? $this->getUrlToPath(implode('/', $newFilePathArray))
                : $this->getDriveRootUrl();

            $url = rtrim($this->graph->getRequestAdapter()->getBaseUrl(), '/') . '/' . ltrim($this->getDriveItemUrl($source), '/');
            $builder = new \Microsoft\Graph\Generated\Drives\Item\Items\Item\DriveItemItemRequestBuilder($url, $this->graph->getRequestAdapter());
            $body = new DriveItem();
            $parentRef = new \Microsoft\Graph\Generated\Models\ItemReference();
            $parentRef->setDriveId($this->getDrive()->getId());
            $parentRef->setId($this->getDriveItem($newPath)->getId());
            $body->setParentReference($parentRef);
            $body->setName($newFileName);
            $builder->patch($body)->wait();
        } catch (Exception|GuzzleException $e) {
            throw new Exception($e);
        }
    }

    /**
     * @throws Exception
     */
    public function copy(string $source, string $destination, Config $config): void
    {
        try {
            $destination = trim($destination, '/');
            $this->ensureValidPath($destination);

            $source = $this->getUrlToPath($source);

            $newFilePathArray = explode('/', $destination);
            $newFileName = array_pop($newFilePathArray);
            $newPath = count($newFilePathArray)
                ? $this->getUrlToPath(implode('/', $newFilePathArray))
                : $this->getDriveRootUrl();

            $url = rtrim($this->graph->getRequestAdapter()->getBaseUrl(), '/') . '/' . ltrim($this->getDriveItemUrl($source) . '/copy', '/');
            $builder = new \Microsoft\Graph\Generated\Drives\Item\Items\Item\Copy\CopyRequestBuilder($url, $this->graph->getRequestAdapter());
            $body = new \Microsoft\Graph\Generated\Drives\Item\Items\Item\Copy\CopyPostRequestBody();
            $parentRef = new \Microsoft\Graph\Generated\Models\ItemReference();
            $parentRef->setDriveId($this->getDrive()->getId());
            $parentRef->setId($this->getDriveItem($newPath)->getId());
            $body->setParentReference($parentRef);
            $body->setName($newFileName);
            $builder->post($body)->wait();

        } catch (Exception|GuzzleException $e) {
            throw new Exception($e);
        }
    }

    /**
     * @throws Exception
     * @throws GuzzleException
     */
    private function getFileAttributes(string $path): FileAttributes
    {
        $file = $this->getDriveItem($path);

        return new FileAttributes(
            $path,
            $file->getSize(),
            null,
            $file->getLastModifiedDateTime()->getTimestamp(),
            $file->getFile()->getMimeType(),
            $file->getFile()->getAdditionalData() ?? [],
        );
    }

    /**
     *
     * @throws GuzzleException
     * @throws Exception
     */
    private function getDrive(): \Microsoft\Graph\Generated\Models\Drive
    {
        $url = rtrim($this->graph->getRequestAdapter()->getBaseUrl(), '/') . '/' . ltrim(str_replace('root', '', $this->getDriveRootUrl()), '/');
        $builder = new \Microsoft\Graph\Generated\Drives\Item\DriveItemRequestBuilder($url, $this->graph->getRequestAdapter());
        return $builder->get()->wait();
    }

    /**
     * @throws GuzzleException
     */
    protected function ensureDirectoryExists(string $path)
    {
        $directories = explode('/', $path);
        $current_path = '';
        foreach ($directories as $directory) {
            $current_path = trim($current_path .= '/' . $directory, '/');
            if (!$this->directoryExists($current_path)) {
                $this->createDirectory($current_path, new Config());
            }
        }
    }

    /**
     * @throws Exception
     * @throws GuzzleException
     */
    public function getFile(string $path): DriveItem
    {
        $url = rtrim($this->graph->getRequestAdapter()->getBaseUrl(), '/') . '/' . ltrim($path, '/');
        $builder = new \Microsoft\Graph\Generated\Drives\Item\Items\Item\DriveItemItemRequestBuilder($url, $this->graph->getRequestAdapter());
        return $builder->get()->wait();
    }

    /**
     * @throws GuzzleException
     * @throws Exception
     */
    public function getDirectory(string $path): DriveItem
    {
        $url = rtrim($this->graph->getRequestAdapter()->getBaseUrl(), '/') . '/' . ltrim($path, '/');
        $builder = new \Microsoft\Graph\Generated\Drives\Item\Items\Item\DriveItemItemRequestBuilder($url, $this->graph->getRequestAdapter());
        return $builder->get()->wait();
    }

    /**
     * @throws GuzzleException
     * @throws Exception
     */
    public function getDriveItem(string $path): DriveItem
    {
        $url = rtrim($this->graph->getRequestAdapter()->getBaseUrl(), '/') . '/' . ltrim($path, '/');
        $builder = new \Microsoft\Graph\Generated\Drives\Item\Items\Item\DriveItemItemRequestBuilder($url, $this->graph->getRequestAdapter());
        return $builder->get()->wait();
    }

    public function setDrive(string $drive)
    {
        $this->drive = $drive;
    }
}
