<?php declare(strict_types=1);

namespace Access\Service\File\Store;

use Access\File\Store\RemoteStore;
use Laminas\ServiceManager\Factory\DelegatorFactoryInterface;
use Omeka\File\Store\Local;
use Psr\Container\ContainerInterface;

/**
 * Wrap the remote stores, that are not protected by the rules of Apache.
 */
class RemoteStoreDelegatorFactory implements DelegatorFactoryInterface
{
    public function __invoke(ContainerInterface $services, $name, callable $callback, ?array $options = null)
    {
        $store = $callback();
        if ($store instanceof Local || $store instanceof RemoteStore) {
            return $store;
        }
        return new RemoteStore($store, $services->get('Omeka\Settings'), $services);
    }
}
