<?php declare(strict_types=1);

namespace AccessTest\File;

use Access\File\Store\RemoteStore;
use Omeka\File\Store\StoreInterface;
use Omeka\Test\AbstractHttpControllerTestCase;

/**
 * A store that is not declared in the config of the module is wrapped too.
 */
class WrapRemoteStoreTest extends AbstractHttpControllerTestCase
{
    protected function fakeStore(): StoreInterface
    {
        return new class implements StoreInterface {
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
        };
    }

    protected function module(): \Access\Module
    {
        return $this->getApplication()->getServiceManager()->get('ModuleManager')->getModule('Access');
    }

    public function testUnknownStoreIsWrappedBeforeCreation(): void
    {
        $services = $this->getApplication()->getServiceManager();
        $store = $this->fakeStore();
        $services->setAllowOverride(true);
        $services->setFactory('AccessTest\UnknownStore', fn () => $store);
        $services->setAlias('Omeka\File\Store', 'AccessTest\UnknownStore');
        $services->setAllowOverride(false);

        $this->module()->wrapRemoteStore();

        $wrapped = $services->get('Omeka\File\Store');
        $this->assertInstanceOf(RemoteStore::class, $wrapped);
        $this->assertSame($store, $wrapped->getStore());
    }

    public function testCreatedUnknownStoreIsReplaced(): void
    {
        $services = $this->getApplication()->getServiceManager();
        $store = $this->fakeStore();
        $services->setAllowOverride(true);
        $services->setService('AccessTest\CreatedStore', $store);
        $services->setAlias('Omeka\File\Store', 'AccessTest\CreatedStore');
        $services->setAllowOverride(false);

        $this->module()->wrapRemoteStore();

        $this->assertInstanceOf(RemoteStore::class, $services->get('Omeka\File\Store'));
        $this->assertFalse($services->getAllowOverride());
    }

    public function testLocalStoreIsNotWrapped(): void
    {
        $this->module()->wrapRemoteStore();
        $this->assertInstanceOf(\Omeka\File\Store\Local::class, $this->getApplication()->getServiceManager()->get('Omeka\File\Store'));
    }
}
