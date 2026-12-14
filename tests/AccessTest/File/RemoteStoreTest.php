<?php declare(strict_types=1);

namespace AccessTest\File;

use Access\File\Store\RemoteStore;
use Omeka\File\Store\StoreInterface;
use Omeka\Test\AbstractHttpControllerTestCase;

class RemoteStoreTest extends AbstractHttpControllerTestCase
{
    protected function remoteStore(): RemoteStore
    {
        $services = $this->getApplication()->getServiceManager();
        $settings = $services->get('Omeka\Settings');
        $settings->set('access_htaccess_types', ['original', 'large']);
        $settings->set('access_htaccess_custom_types', '');
        $store = new class implements StoreInterface {
            public function put($source, $storagePath)
            {
            }

            public function delete($storagePath)
            {
            }

            public function getUri($storagePath)
            {
                return 'https://bucket.example.org/' . $storagePath;
            }

            public function hasFile($storagePath): bool
            {
                return $storagePath === 'original/a.jpg';
            }
        };
        return new RemoteStore($store, $settings, $services);
    }

    public function testProtectedTypesPointToTheModule(): void
    {
        $store = $this->remoteStore();
        $this->assertMatchesRegularExpression('~/access/files/original/a%20b\.jpg$~', $store->getUri('original/a b.jpg'));
        $this->assertMatchesRegularExpression('~/access/files/large/c\.jpg$~', $store->getUri('large/c.jpg'));
        $this->assertSame('https://bucket.example.org/original/a b.jpg', $store->getStoreUri('original/a b.jpg'));
    }

    public function testOtherTypesKeepTheUriOfTheStore(): void
    {
        $store = $this->remoteStore();
        $this->assertSame('https://bucket.example.org/medium/c.jpg', $store->getUri('medium/c.jpg'));
        $this->assertSame('https://bucket.example.org/asset/d.png', $store->getUri('asset/d.png'));
    }

    public function testMethodsOfTheStoreAreForwarded(): void
    {
        $this->assertTrue($this->remoteStore()->hasFile('original/a.jpg'));
    }

    public function testSignedUri(): void
    {
        $this->assertTrue(RemoteStore::isSignedUri('https://b.s3.amazonaws.com/original/a.jpg?X-Amz-Algorithm=AWS4&X-Amz-Signature=abc'));
        $this->assertTrue(RemoteStore::isSignedUri('https://storage.googleapis.com/b/a.jpg?X-Goog-Signature=abc'));
        $this->assertTrue(RemoteStore::isSignedUri('https://a.blob.core.windows.net/c/a.jpg?sv=1&sig=abc'));
        $this->assertFalse(RemoteStore::isSignedUri('https://b.s3.amazonaws.com/original/a.jpg'));
    }
}
