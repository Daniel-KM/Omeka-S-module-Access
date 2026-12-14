<?php declare(strict_types=1);

namespace Access\File\Store;

use Laminas\ServiceManager\ServiceLocatorInterface;
use Omeka\File\Store\StoreInterface;
use Omeka\Settings\Settings;

/**
 * Send the protected files of a remote store through the module.
 *
 * The urls of the protected types point to the module, that checks the rights
 * before sending the file. The other operations are the ones of the store.
 */
class RemoteStore implements StoreInterface
{
    /**
     * @var StoreInterface
     */
    protected $store;

    /**
     * @var Settings
     */
    protected $settings;

    /**
     * @var ServiceLocatorInterface
     */
    protected $services;

    /**
     * @var string[]|null
     */
    protected $protectedTypes;

    /**
     * @var string|null
     */
    protected $baseUrl;

    public function __construct(StoreInterface $store, Settings $settings, ServiceLocatorInterface $services)
    {
        $this->store = $store;
        $this->settings = $settings;
        $this->services = $services;
    }

    public function put($source, $storagePath)
    {
        return $this->store->put($source, $storagePath);
    }

    public function delete($storagePath)
    {
        return $this->store->delete($storagePath);
    }

    public function getUri($storagePath)
    {
        $storagePath = (string) $storagePath;
        $type = strtok($storagePath, '/');
        if ($type === false
            || $type === $storagePath
            || !in_array($type, $this->protectedTypes(), true)
        ) {
            return $this->store->getUri($storagePath);
        }
        return $this->baseUrl() . '/access/files/'
            . implode('/', array_map('rawurlencode', explode('/', $storagePath)));
    }

    /**
     * Get the uri of the file in the store, to be used only after the check.
     */
    public function getStoreUri(string $storagePath): string
    {
        return (string) $this->store->getUri($storagePath);
    }

    public function getStore(): StoreInterface
    {
        return $this->store;
    }

    /**
     * Check if an uri expires, so it can be sent to the user.
     */
    public static function isSignedUri(string $uri): bool
    {
        return (bool) preg_match('~[?&](X-Amz-Signature|X-Goog-Signature|Signature|sig)=~i', $uri);
    }

    /**
     * Get the protected types (directories) of the files.
     *
     * @return string[]
     */
    public static function protectedTypesFromSettings(Settings $settings): array
    {
        return array_values(array_unique(array_merge(
            (array) $settings->get('access_htaccess_types', []),
            array_filter(array_map('trim', preg_split('/[\s,|]+/', (string) $settings->get('access_htaccess_custom_types', ''))))
        )));
    }

    /**
     * Forward the methods specific to the store (move, hasFile, etc.).
     */
    public function __call($name, $arguments)
    {
        return $this->store->$name(...$arguments);
    }

    protected function protectedTypes(): array
    {
        return $this->protectedTypes ??= static::protectedTypesFromSettings($this->settings);
    }

    protected function baseUrl(): string
    {
        return $this->baseUrl ??= rtrim((string) $this->services->get('ViewHelperManager')
            ->get('url')('top', [], ['force_canonical' => true]), '/');
    }
}
