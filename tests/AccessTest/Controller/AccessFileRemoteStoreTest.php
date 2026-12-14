<?php declare(strict_types=1);

namespace AccessTest\Controller;

use Access\Entity\AccessStatus;
use Access\File\Store\RemoteStore;
use AccessTest\AccessTestTrait;
use Omeka\File\Store\StoreInterface;
use Omeka\Test\AbstractHttpControllerTestCase;

/**
 * Tests for the files of a remote store.
 *
 * Only the redirections can be dispatched, because the controller cleans the
 * output buffers when it sends a file.
 *
 * @group file
 */
class AccessFileRemoteStoreTest extends AbstractHttpControllerTestCase
{
    use AccessTestTrait;

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
    }

    public function tearDown(): void
    {
        $this->loginAdmin();
        $this->cleanupResources();
        $this->logout();
        parent::tearDown();
    }

    /**
     * Use a remote store that returns signed uris.
     */
    protected function useRemoteStore(bool $isSigned = true): void
    {
        $services = $this->getApplication()->getServiceManager();
        $settings = $services->get('Omeka\Settings');
        $settings->set('access_htaccess_types', ['original', 'large']);
        $store = new class($isSigned) implements StoreInterface {
            protected $isSigned;

            public function __construct(bool $isSigned)
            {
                $this->isSigned = $isSigned;
            }

            public function put($source, $storagePath)
            {
            }

            public function delete($storagePath)
            {
            }

            public function getUri($storagePath)
            {
                return 'https://bucket.example.org/' . $storagePath . ($this->isSigned ? '?X-Amz-Signature=abc' : '');
            }
        };
        $services->setAllowOverride(true);
        $services->setService('AccessTest\RemoteStore', new RemoteStore($store, $settings, $services));
        $services->setAlias('Omeka\File\Store', 'AccessTest\RemoteStore');
        $services->setAllowOverride(false);
    }

    protected function createFile(string $level): array
    {
        $item = $this->createItem();
        $media = $this->createMedia($item);
        $storageId = 'access-remote-' . $media->id();
        $this->getConnection()->executeStatement(
            'UPDATE `media` SET `storage_id` = ?, `extension` = "jpg", `media_type` = "image/jpeg", `has_original` = 1, `has_thumbnails` = 1 WHERE `id` = ?',
            [$storageId, $media->id()]
        );
        $this->setAccessLevelSet($media->id(), $level);
        $this->rebuildAccessCascade();
        return [$media->id(), 'original/' . $storageId . '.jpg'];
    }

    public function testUrlOfProtectedFilePointsToTheModule(): void
    {
        [$mediaId, $storagePath] = $this->createFile(AccessStatus::FREE);
        $this->useRemoteStore();
        $services = $this->getApplication()->getServiceManager();
        // The storage was updated directly in the database.
        $services->get('Omeka\EntityManager')->clear();
        $media = $services->get('Omeka\ApiManager')->read('media', $mediaId)->getContent();
        $this->assertStringContainsString('/access/files/' . $storagePath . '?access_signature=', (string) $media->originalUrl());
    }

    public function testAllowedThumbnailPointsToTheSignedUriOfTheStore(): void
    {
        [$mediaId, $storagePath] = $this->createFile(AccessStatus::RESERVED);
        $this->useRemoteStore();
        $services = $this->getApplication()->getServiceManager();
        $services->get('Omeka\EntityManager')->clear();
        $media = $services->get('Omeka\ApiManager')->read('media', $mediaId)->getContent();
        $storageId = substr($storagePath, strlen('original/'), -4);
        $this->assertSame('https://bucket.example.org/large/' . $storageId . '.jpg?X-Amz-Signature=abc', $media->thumbnailUrl('large'));
        // The original still goes through the module, so it is logged.
        $this->assertStringContainsString('/access/files/' . $storagePath, (string) $media->originalUrl());
    }

    public function testAllowedThumbnailOfUnsignedStoreIsRelayedByTheQuickScript(): void
    {
        [$mediaId, $storagePath] = $this->createFile(AccessStatus::RESERVED);
        $this->useRemoteStore(false);
        $services = $this->getApplication()->getServiceManager();
        $services->get('Omeka\EntityManager')->clear();
        $media = $services->get('Omeka\ApiManager')->read('media', $mediaId)->getContent();
        $storageId = substr($storagePath, strlen('original/'), -4);
        $path = 'large/' . $storageId . '.jpg';
        $url = (string) $media->thumbnailUrl('large');
        $this->assertStringContainsString('/access/files/' . $path . '?access_signature=', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('https://bucket.example.org/' . $path, \Access\Stdlib\FileSignature::fromOmekaPath(OMEKA_PATH)->decryptSource($path, $query['access_source']));
        // The original goes through the module, so it is logged.
        $this->assertStringNotContainsString('access_source', (string) $media->originalUrl());
    }

    public function testStableUrisDoNotExpire(): void
    {
        [$mediaId, $storagePath] = $this->createFile(AccessStatus::RESERVED);
        $this->useRemoteStore();
        $services = $this->getApplication()->getServiceManager();
        $services->get('Omeka\EntityManager')->clear();
        $store = $services->get('Omeka\File\Store');
        $store->setStableUris(true);
        $media = $services->get('Omeka\ApiManager')->read('media', $mediaId)->getContent();
        $storageId = substr($storagePath, strlen('original/'), -4);
        // No signature of the store nor of the module, that both expire.
        $this->assertStringEndsWith('/access/files/' . $storagePath, (string) $media->originalUrl());
        $this->assertStringEndsWith('/access/files/large/' . $storageId . '.jpg', (string) $media->thumbnailUrl('large'));
        $this->assertStringEndsWith('/access/files/medium/' . $storageId . '.jpg', (string) $media->thumbnailUrl('medium'));
        $store->setStableUris(false);
        $this->assertStringStartsWith('https://bucket.example.org/medium/', (string) $media->thumbnailUrl('medium'));
    }

    public function testSignedReservedFileIsSentWithoutSession(): void
    {
        [$mediaId, $storagePath] = $this->createFile(AccessStatus::RESERVED);
        $this->useRemoteStore();
        $services = $this->getApplication()->getServiceManager();
        $services->get('Omeka\EntityManager')->clear();
        // The admin is allowed, so the url is signed for him.
        $url = (string) $services->get('Omeka\ApiManager')->read('media', $mediaId)->getContent()->originalUrl();
        $this->assertStringContainsString('access_signature=', $url);

        // A request of the server has no session.
        $this->logout();
        $this->useRemoteStore();
        $this->dispatch(substr($url, strpos($url, '/access/files/')));
        $this->assertResponseStatusCode(302);
        $this->assertResponseHeaderContains('Location', 'https://bucket.example.org/' . $storagePath . '?X-Amz-Signature=abc');
    }

    public function testAllowedFileIsRedirectedToTheSignedUri(): void
    {
        [, $storagePath] = $this->createFile(AccessStatus::FREE);
        $this->logout();
        $this->useRemoteStore();
        $this->dispatch('/access/files/' . $storagePath);
        $this->assertResponseStatusCode(302);
        $this->assertResponseHeaderContains('Location', 'https://bucket.example.org/' . $storagePath . '?X-Amz-Signature=abc');
        $this->assertResponseHeaderContains('Cache-Control', 'no-store');
    }

    public function testUnknownFileIsNotFound(): void
    {
        $this->logout();
        $this->useRemoteStore();
        $this->dispatch('/access/files/original/unknown-' . uniqid() . '.jpg');
        $this->assertResponseStatusCode(404);
    }
}
