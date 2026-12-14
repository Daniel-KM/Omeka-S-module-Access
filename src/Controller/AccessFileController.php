<?php declare(strict_types=1);

namespace Access\Controller;

use Access\Entity\AccessLog;
use Access\File\Store\RemoteStore;
use Access\Stdlib\FileSignature;
use Common\Stdlib\PsrMessage;
use Doctrine\ORM\EntityManager;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\ViewModel;
use Omeka\Api\Adapter\MediaAdapter;
use Omeka\Api\Representation\AbstractResourceEntityRepresentation;
use Omeka\Api\Representation\MediaRepresentation;
use Omeka\Permissions\Acl;

class AccessFileController extends AbstractActionController
{
    /**
     * Cache duration of a file free for everybody, in seconds.
     */
    const CACHE_MAX_AGE_PUBLIC = 86400;

    /**
     * Cache duration of a file allowed to the current user only, in seconds.
     */
    const CACHE_MAX_AGE_PRIVATE = 3600;

    /**
     * @var \Doctrine\ORM\EntityManager
     */
    protected $entityManager;

    /**
     * @var \Omeka\Api\Adapter\MediaAdapter
     */
    protected $mediaAdapter;

    /**
     * @var \Omeka\Permissions\Acl
     */
    protected $acl;

    /**
     * @var string
     */
    protected $basePath;

    /**
     * @var \Access\File\Store\RemoteStore|null
     */
    protected $remoteStore;

    /**
     * Valid signature of the requested file, if any.
     *
     * @var string|null
     */
    protected $signature;

    public function __construct(
        EntityManager $entityManager,
        MediaAdapter $mediaAdapter,
        Acl $acl,
        string $basePath,
        ?RemoteStore $remoteStore = null
    ) {
        $this->entityManager = $entityManager;
        $this->mediaAdapter = $mediaAdapter;
        $this->acl = $acl;
        $this->basePath = $basePath;
        $this->remoteStore = $remoteStore;
    }

    /**
     * Forward to the action "file".
     *
     * If the user has no right to send a file, a fake file is sent.
     * @todo In a previous version, there was a redirect to a specific page 403.
     *
     * @see self::filesAction()
     */
    public function indexAction()
    {
        $params = $this->params()->fromRoute();
        $params['action'] = 'file';
        return $this->forward()->dispatch(__CLASS__, $params);
    }

    public function fileAction()
    {
        $params = $this->params()->fromRoute();
        $storageType = $params['type'] ?? '';
        $filename = $params['filename'] ?? '';

        $filepath = sprintf('%s/%s/%s', $this->basePath, $storageType, $filename);

        // A security. Don't check the realpath to avoid issue on some configs.
        // A remote file is checked when it is sent.
        if (strpos($filepath, '../') !== false
            || (!$this->remoteStore && (!file_exists($filepath) || !is_readable($filepath)))
            || ($this->remoteStore && !$this->hasResourceForFilename($filename))
        ) {
            // A missing file of an existing resource is an issue to fix, but an
            // old url of a deleted media, often requested by bots, is a simple
            // page not found.
            if (strpos($filepath, '../') === false && $this->hasResourceForFilename($filename)) {
                $message = new PsrMessage(
                    'The file {file} (derivative: {derivative}) is invalid or not available.', // @translate
                    ['file' => $filename, 'derivative' => $storageType]
                );
                $this->logger()->err($message->getMessage(), $message->getContext());
            }
            return $this->notFound();
        }

        // A valid signature was created for a user allowed to get the file.
        $media = $this->mediaFromSignature($storageType . '/' . $filename);
        if ($media) {
            $signerId = FileSignature::userId((string) $this->signature);
            $signer = $signerId ? $this->entityManager->find(\Omeka\Entity\User::class, $signerId) : null;
            if ($storageType === 'original'
                && !($signer && $this->acl->isAllowed($signer, \Omeka\Entity\Resource::class, 'view-all'))
            ) {
                $this->logAccess($media, $signerId, true);
            }
            $downloadFilename = $media->source() ? basename($media->source()) : basename($filepath);
            $this->getResponse()->getHeaders()->addHeaderLine('Omeka-S-Access-Status: signed');
            return $this->remoteStore
                ? $this->sendRemoteFile($storageType . '/' . $filename, $media, $downloadFilename, $storageType, 'signed', (bool) $this->params()->fromQuery('download'))
                : $this->sendFile($filepath, $media, null, $downloadFilename, $storageType, 'signed', (bool) $this->params()->fromQuery('download'));
        }

        $media = $this->mediaFromFilename($filename);
        if (!$media) {
            /** @var \Omeka\Entity\User  $user */
            $user = $this->identity();
            if ($user) {
                $message = new PsrMessage(
                    'The user #{user_id} ({user_email}) has no rights to get the file {file} or the file is invalid.', // @translate
                    ['user_id' => $user->getId(), 'user_email' => $user->getEmail(), 'file' => $filename]
                );
            } else {
                $message = new PsrMessage(
                    'The visitor has no rights to get the file {file} or the file is invalid.', // @translate
                    ['file' => $filename]
                );
            }
            // Only warn: this is a rights issue, nearly never a file issue.
            $this->logger()->warn($message->getMessage(), $message->getContext());
            return $this->notFound();
        }

        // Here, the media exists and is readable by the user (public/private).

        // Only mode "media only" is managed for now. The check is generic on
        // AbstractResourceEntityRepresentation, so both Media and DigitalObject
        // are handled (Media-specific paths short-circuit inside the plugin).
        $isAllowedMediaContent = $this->isAllowedMediaContent($media);

        // Log only non-admin individual access to original records.
        if ($storageType === 'original'
            && !$this->acl->userIsAllowed(\Omeka\Entity\Resource::class, 'view-all')
        ) {
            $user = $this->identity();
            $this->logAccess($media, $user ? (int) $user->getId() : 0, $isAllowedMediaContent);
        }

        $forceDownload = (bool) $this->params()->fromQuery('download');

        $sourceFilename = $media->source();
        $downloadFilename = $sourceFilename ? basename($sourceFilename) : basename($filepath);

        // The status code is always 200, even with the fake file, so add an
        // explicit header to allow monitoring protection without checking body.
        $this->getResponse()->getHeaders()
            ->addHeaderLine('Omeka-S-Access-Status: ' . ($isAllowedMediaContent ? 'allowed' : 'denied'));

        $cache = $this->isFreeForAll($media) ? 'public' : 'private';
        if (!$isAllowedMediaContent) {
            return $this->sendFakeFile($media, $downloadFilename, $forceDownload);
        }
        return $this->remoteStore
            ? $this->sendRemoteFile($storageType . '/' . $filename, $media, $downloadFilename, $storageType, $cache, $forceDownload)
            : $this->sendFile($filepath, $media, null, $downloadFilename, $storageType, $cache, $forceDownload);
    }

    /**
     * Send a file of a remote store, after the check of the rights.
     *
     * A signed uri expires, so the user is redirected to it. Else the file is
     * read by the server, so the uri of the store is never disclosed.
     */
    protected function sendRemoteFile(
        string $storagePath,
        AbstractResourceEntityRepresentation $media,
        string $filename,
        string $storageType,
        string $cache,
        bool $forceDownload
    ) {
        $uri = $this->remoteStore->getStoreUri($storagePath);

        if (!$forceDownload && RemoteStore::isSignedUri($uri)) {
            $response = $this->redirect()->toUrl($uri);
            $response->getHeaders()->addHeaderLine('Cache-Control: no-store');
            return $response;
        }

        if (!preg_match('~^https?://~i', $uri)) {
            return $this->sendFile($uri, $media, null, $filename, $storageType, $cache, $forceDownload);
        }

        $requestHeaders = [];
        if (!empty($_SERVER['HTTP_RANGE'])) {
            $requestHeaders[] = 'Range: ' . $_SERVER['HTTP_RANGE'];
        }

        /** @var \Laminas\Http\PhpEnvironment\Response $response */
        $response = $this->getResponse();
        $mediaType = $storageType === 'original' ? $media->mediaType() : 'image/jpeg';

        // Send the headers once the status of the store is known.
        $start = function (array $remoteHeaders) use ($response, $mediaType, $filename, $cache, $forceDownload): bool {
            $status = $remoteHeaders[':status'] ?? 0;
            if ($status !== 200 && $status !== 206) {
                return false;
            }
            $response->setStatusCode($status);
            $headers = $response->getHeaders()
                ->addHeaderLine('Content-Type: ' . $mediaType)
                ->addHeaderLine(sprintf('Content-Disposition: %s; filename="%s"', $forceDownload ? 'attachment' : 'inline', basename($filename)))
                ->addHeaderLine('Accept-Ranges: bytes');
            foreach (['content-length' => 'Content-Length', 'content-range' => 'Content-Range', 'last-modified' => 'Last-Modified'] as $key => $name) {
                if (isset($remoteHeaders[$key])) {
                    $headers->addHeaderLine($name . ': ' . $remoteHeaders[$key]);
                }
            }
            $maxAge = $this->cacheMaxAge($cache);
            $headers
                ->addHeaderLine(sprintf('Cache-Control: %s, max-age=%d', $cache === 'public' ? 'public' : 'private', $maxAge))
                ->addHeaderLine('Expires: ' . gmdate('D, d M Y H:i:s', time() + $maxAge) . ' GMT');
            if (!headers_sent()) {
                header_remove('Pragma');
            }

            // Fix deprecated warning in \Laminas\Http\PhpEnvironment\Response::sendHeaders() (l. 113).
            $errorReporting = error_reporting();
            error_reporting($errorReporting & ~E_DEPRECATED);
            $response->sendHeaders();
            error_reporting($errorReporting);

            $response->setContent('');
            while (ob_get_level()) {
                ob_end_clean();
            }
            set_time_limit(0);
            return true;
        };

        $remoteHeaders = [];
        if (ini_get('allow_url_fopen')) {
            $context = stream_context_create(['http' => [
                'header' => $requestHeaders,
                'ignore_errors' => true,
                'follow_location' => 1,
            ]]);
            $fp = @fopen($uri, 'rb', false, $context);
            $remoteHeaders = $this->parseRemoteHeaders($http_response_header ?? []);
            $isStarted = $fp && $start($remoteHeaders);
            if ($isStarted) {
                while (!feof($fp) && connection_status() === CONNECTION_NORMAL) {
                    echo fread($fp, 1024 * 64);
                    flush();
                }
            }
            if ($fp) {
                fclose($fp);
            }
        } elseif (function_exists('curl_init')) {
            $rawHeaders = [];
            $isStarted = null;
            $curl = curl_init($uri);
            curl_setopt_array($curl, [
                CURLOPT_HTTPHEADER => $requestHeaders,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HEADERFUNCTION => function ($curl, string $line) use (&$rawHeaders): int {
                    if (trim($line) !== '') {
                        $rawHeaders[] = trim($line);
                    }
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => function ($curl, string $data) use (&$isStarted, &$rawHeaders, &$remoteHeaders, $start): int {
                    if ($isStarted === null) {
                        $remoteHeaders = $this->parseRemoteHeaders($rawHeaders);
                        $isStarted = $start($remoteHeaders);
                    }
                    if (!$isStarted || connection_status() !== CONNECTION_NORMAL) {
                        return 0;
                    }
                    echo $data;
                    flush();
                    return strlen($data);
                },
            ]);
            curl_exec($curl);
            curl_close($curl);
            // An empty file has no body.
            if ($isStarted === null) {
                $remoteHeaders = $this->parseRemoteHeaders($rawHeaders);
                $isStarted = $start($remoteHeaders);
            }
        } else {
            $isStarted = false;
        }

        if (!$isStarted) {
            $message = new PsrMessage(
                'The file {file} cannot be read from the remote store (status {status}).', // @translate
                ['file' => $storagePath, 'status' => ($remoteHeaders[':status'] ?? 0) ?: '-']
            );
            $this->logger()->err($message->getMessage(), $message->getContext());
            return $this->notFound();
        }

        ini_set('display_errors', '0');

        return $response;
    }

    /**
     * Get the duration of the cache: a signed file is private and short-lived.
     */
    protected function cacheMaxAge(string $cache): int
    {
        if ($cache === 'signed') {
            return FileSignature::cacheMaxAge((string) $this->signature);
        }
        return $cache === 'public' ? self::CACHE_MAX_AGE_PUBLIC : self::CACHE_MAX_AGE_PRIVATE;
    }

    /**
     * Get the status and the headers of the last response of a remote uri.
     *
     * The redirections are followed, so the headers of each response are set.
     */
    protected function parseRemoteHeaders(array $rawHeaders): array
    {
        $result = [];
        foreach ($rawHeaders as $line) {
            if (preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $matches)) {
                $result = [':status' => (int) $matches[1]];
            } elseif (strpos($line, ':') !== false) {
                [$name, $value] = explode(':', $line, 2);
                $result[strtolower(trim($name))] = trim($value);
            }
        }
        return $result;
    }

    protected function logAccess(AbstractResourceEntityRepresentation $media, int $userId, bool $isAllowed): void
    {
        // Return the content even when an issue occurs.
        if (!$this->entityManager->isOpen()) {
            return;
        }
        $log = new AccessLog();
        $log
            ->setAction($isAllowed ? 'accessed' : 'no_access')
            ->setUserId($userId)
            ->setAccessId($media->id())
            ->setAccessType(AccessLog::TYPE_ACCESS)
            ->setDate(new \DateTime());
        $this->entityManager->persist($log);
        $this->entityManager->flush();
    }

    /**
     * Check if a file is free for everybody, so it can be cached by proxies.
     */
    protected function isFreeForAll(AbstractResourceEntityRepresentation $media): bool
    {
        if (!$media->isPublic()
            || ($media instanceof MediaRepresentation && !$media->item()->isPublic())
        ) {
            return false;
        }
        /** @var \Access\Entity\AccessStatus $accessStatus */
        $accessStatus = $this->accessStatus($media);
        return $accessStatus
            && $accessStatus->getLevel() === \Access\Entity\AccessStatus::FREE
            && !$accessStatus->isUnderEmbargo();
    }

    /**
     * Send the page not found without exception, so the core does not log it.
     *
     * The page is rendered without layout: the layout starts a session, that is
     * useless for a file and that is avoided for anonymous visitors.
     */
    protected function notFound(): ViewModel
    {
        $this->getResponse()->setStatusCode(404);
        return (new ViewModel())
            ->setTemplate('error/404')
            ->setTerminal(true);
    }

    /**
     * Get the storage id from a filename.
     *
     * For compatibility with module ArchiveRepertory, don't take the filename,
     * but remove the extension.
     */
    protected function storageIdFromFilename(string $filename): string
    {
        $extension = pathinfo($filename, PATHINFO_EXTENSION);
        return mb_strlen($extension)
            ? mb_substr($filename, 0, -mb_strlen($extension) - 1)
            : $filename;
    }

    /**
     * Check if a media or a digital object uses a filename, whatever the rights.
     */
    protected function hasResourceForFilename(string $filename): bool
    {
        $storageId = $this->storageIdFromFilename($filename);
        if (!$storageId) {
            return false;
        }
        $connection = $this->entityManager->getConnection();
        if ($connection->fetchOne('SELECT 1 FROM `media` WHERE `storage_id` = ? LIMIT 1', [$storageId])) {
            return true;
        }
        return class_exists('DigitalObject\Module', false)
            && (bool) $this->entityManager
                ->getRepository(\DigitalObject\Entity\DigitalObject::class)
                ->findOneBy(['storageId' => $storageId]);
    }

    /**
     * Get the media of a file whose signature is valid.
     */
    protected function mediaFromSignature(string $path): ?MediaRepresentation
    {
        $signature = (string) $this->params()->fromQuery(FileSignature::QUERY_ARG, '');
        if ($signature === '') {
            return null;
        }
        $signer = FileSignature::fromOmekaPath(OMEKA_PATH);
        if (!$signer) {
            return null;
        }
        if (!$signer->isValid($path, $signature)) {
            return null;
        }
        $media = $this->entityManager->getRepository(\Omeka\Entity\Media::class)
            ->findOneBy(['storageId' => FileSignature::storageId($path)]);
        if (!$media) {
            return null;
        }
        $this->signature = $signature;
        return $this->mediaAdapter->getRepresentation($media);
    }

    protected function mediaFromFilename(string $filename): ?AbstractResourceEntityRepresentation
    {
        $storageId = $this->storageIdFromFilename($filename);
        if (!$storageId) {
            return null;
        }

        // "storage_id" is not available via default api, so use entity manager.
        // Nevertheless, the call to api allows to check rights. So double read.
        // Anyway, the cache is used, so the second request is direct.

        $media = $this->entityManager
            ->getRepository(\Omeka\Entity\Media::class)
            ->findOneBy(['storageId' => $storageId]);
        if ($media) {
            // Rights are automatically checked, so an exception may be thrown.
            $media = $this->api()->read('media', ['id' => $media->getId()], [], ['initialize' => false, 'finalize' => false])->getContent();
            return $this->mediaAdapter->getRepresentation($media);
        }

        // Fallback: module DigitalObject. Same storage layout, same rights
        // model based on the AbstractResourceEntity ACL.
        if (class_exists('DigitalObject\Module', false)) {
            $do = $this->entityManager
                ->getRepository(\DigitalObject\Entity\DigitalObject::class)
                ->findOneBy(['storageId' => $storageId]);
            if ($do) {
                $doEntity = $this->api()->read('digital_objects', ['id' => $do->getId()], [], ['initialize' => false, 'finalize' => false])->getContent();
                $adapterManager = $this->getEvent()->getApplication()->getServiceManager()->get('Omeka\ApiAdapterManager');
                return $adapterManager->get('digital_objects')->getRepresentation($doEntity);
            }
        }

        return null;
    }

    /**
     * This is the "file" action that is invoked when a user wants to download
     * the given file.
     *
     * @see \Access\Controller\AccessFileController::sendFile()
     * @see \DerivativeMedia\Controller\IndexController::sendFile()
     * @see \Analytics\Controller\DownloadController::sendFile()
     * and
     * @see \ImageServer\Controller\ImageController::fetchAction()
     */
    protected function sendFile(
        string $filepath,
        ?AbstractResourceEntityRepresentation $media = null,
        ?string $mediaType = null,
        ?string $filename = null,
        ?string $storageType = null,
        string $cache = '',
        bool $forceDownload = false
    ): \Laminas\Http\PhpEnvironment\Response {
        if (!$mediaType) {
            $mediaType = $storageType === 'original' ? $media->mediaType() : 'image/jpeg';
        }

        $filename = $filename ? basename($filename) : basename($filepath);
        $filesize = (int) filesize($filepath);

        $dispositionMode = $forceDownload
            ? 'attachment'
            : 'inline';

        /** @var \Laminas\Http\PhpEnvironment\Response $response */
        $response = $this->getResponse();

        // Write headers.
        $headers = $response->getHeaders()
            ->addHeaderLine('Content-Type: ' . $mediaType)
            ->addHeaderLine(sprintf('Content-Disposition: %s; filename="%s"', $dispositionMode, $filename))
            // ->addHeaderLine('Content-Description', 'File Transfer')
            ->addHeaderLine('Content-Transfer-Encoding: binary');

        // The cache may be "public" (free for everybody), "private" (allowed to
        // the current user) or none (fake file). The headers of the session (no
        // store, pragma) are replaced.
        if ($cache) {
            $maxAge = $this->cacheMaxAge($cache);
            $lastModified = (int) filemtime($filepath);
            $headers
                ->addHeaderLine(sprintf('Cache-Control: %s, max-age=%d', $cache === 'public' ? 'public' : 'private', $maxAge))
                ->addHeaderLine('Expires: ' . gmdate('D, d M Y H:i:s', time() + $maxAge) . ' GMT')
                ->addHeaderLine('Last-Modified: ' . gmdate('D, d M Y H:i:s', $lastModified) . ' GMT');
            if (!headers_sent()) {
                header_remove('Pragma');
            }
            $ifModifiedSince = strtotime((string) ($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '')) ?: 0;
            if ($lastModified && $ifModifiedSince >= $lastModified) {
                return $response->setStatusCode($response::STATUS_CODE_304);
            }
        } else {
            $headers->addHeaderLine('Cache-Control: no-store');
        }

        $headers
            ->addHeaderLine('Accept-Ranges: bytes');

        // TODO Check for Apache XSendFile or Nginx: https://stackoverflow.com/questions/4022260/how-to-detect-x-accel-redirect-nginx-x-sendfile-apache-support-in-php
        // TODO Use Laminas stream response?
        // $response = new \Laminas\Http\Response\Stream();

        // Adapted from https://stackoverflow.com/questions/15797762/reading-mp4-files-with-php.
        $hasRange = !empty($_SERVER['HTTP_RANGE']);
        if ($hasRange) {
            // Start/End are pointers that are 0-based.
            $start = 0;
            $end = $filesize - 1;
            $matches = [];
            $result = preg_match('/bytes=\h*(?<start>\d+)-(?<end>\d*)[\D.*]?/i', $_SERVER['HTTP_RANGE'], $matches);
            if ($result) {
                $start = (int) $matches['start'];
                if (!empty($matches['end'])) {
                    $end = (int) $matches['end'];
                }
            }
            // Check valid range to avoid hack.
            $hasRange = $start >= 0 && $start <= $end && $end < $filesize;
        }

        if ($hasRange) {
            // Set partial content.
            $response
                ->setStatusCode($response::STATUS_CODE_206);
            $headers
                ->addHeaderLine('Content-Length: ' . ($end - $start + 1))
                ->addHeaderLine("Content-Range: bytes $start-$end/$filesize");
        } else {
            $headers
               ->addHeaderLine('Content-Length: ' . $filesize);
        }

        // Fix deprecated warning in \Laminas\Http\PhpEnvironment\Response::sendHeaders() (l. 113).
        $errorReporting = error_reporting();
        error_reporting($errorReporting & ~E_DEPRECATED);

        // Send headers separately to handle large files.
        $response->sendHeaders();

        error_reporting($errorReporting);

        // Clears all active output buffers to avoid memory overflow.
        $response->setContent('');
        while (ob_get_level()) {
            ob_end_clean();
        }

        if ($hasRange) {
            $fp = @fopen($filepath, 'rb');
            $buffer = 1024 * 8;
            $pointer = $start;
            fseek($fp, $start, SEEK_SET);
            while (!feof($fp)
                && $pointer <= $end
                && connection_status() === CONNECTION_NORMAL
            ) {
                set_time_limit(0);
                echo fread($fp, min($buffer, $end - $pointer + 1));
                flush();
                $pointer += $buffer;
            }
            fclose($fp);
        } else {
            readfile($filepath);
        }

        // TODO Fix issue with session. See readme of module XmlViewer.
        ini_set('display_errors', '0');

        // Return response to avoid default view rendering and to manage events.
        return $response;
    }

    /**
     * Get the media type and the asset file sent instead of a reserved file.
     *
     * @return array{0: string, 1: string}
     */
    public static function fakeFile(string $mediaType): array
    {
        switch (strtok($mediaType, '/')) {
            case 'image':
                return ['image/png', 'img/locked-file.png'];
            case 'audio':
                return ['audio/mpeg', 'img/locked-file.mp3'];
            case 'video':
                return ['video/mp4', 'img/locked-file.mp4'];
        }
        switch ($mediaType) {
            case 'application/pdf':
                return [$mediaType, 'img/locked-file.pdf'];
            case 'application/vnd.oasis.opendocument.text':
                return [$mediaType, 'img/locked-file.odt'];
        }
        return ['image/png', 'img/locked-file.png'];
    }

    /**
     * This is the 'file' action that is invoked when a user wants to download
     * the given file without rights.
     */
    protected function sendFakeFile(
        ?AbstractResourceEntityRepresentation $media,
        ?string $filename = null,
        bool $forceDownload = false
    ) {
        [$mediaType, $file] = static::fakeFile($media ? (string) $media->mediaType() : 'image/png');

        // Manage custom asset file from the theme.
        $viewHelpers = $this->viewHelpers();
        $assetUrl = $viewHelpers->get('assetUrl');
        $filepath = $assetUrl($file, 'Access', true, false);
        $serverBasePath = $viewHelpers->get('BasePath')();
        if ($serverBasePath && $serverBasePath !== '/') {
            $filepath = mb_substr($filepath, mb_strlen($serverBasePath));
        }
        $filepath = OMEKA_PATH . $filepath;

        // "asset" means theme asset, not Asset entity.
        return $this->sendFile($filepath, $media, $mediaType, $filename, 'asset', '', $forceDownload);
    }
}
