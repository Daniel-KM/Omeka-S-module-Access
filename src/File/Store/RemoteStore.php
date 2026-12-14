<?php declare(strict_types=1);

namespace Access\File\Store;

use Access\Stdlib\FileSignature;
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

    /**
     * @var FileSignature|false|null
     */
    protected $signer;

    /**
     * Signatures of the files allowed to the current user, by storage path.
     *
     * @var array
     */
    protected $signatures = [];

    /**
     * @var bool
     */
    protected $stableUris = false;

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
            $storeUri = $this->store->getUri($storagePath);
            // A signed uri expires, so the module sends a new one each time.
            return $this->stableUris && static::isSignedUri((string) $storeUri)
                ? $this->accessUri($storagePath)
                : $storeUri;
        }

        if ($this->stableUris) {
            return $this->accessUri($storagePath);
        }

        // The signature allows the server, for example to create tiles, to get
        // the file for the current user, without its session.
        $signature = $this->signature($storagePath);

        $uri = $this->accessUri($storagePath);
        if ($signature === null) {
            return $uri;
        }
        $uri .= '?' . FileSignature::QUERY_ARG . '=' . rawurlencode($signature);

        // An allowed thumbnail is not counted as a download, so it is sent by
        // the store directly when its url expires, else by the quick script of
        // the module, without starting Omeka.
        if ($type !== 'original') {
            $storeUri = (string) $this->store->getUri($storagePath);
            if (static::isSignedUri($storeUri)) {
                return $storeUri;
            }
            if (preg_match('~^https?://~i', $storeUri)) {
                $uri .= '&' . FileSignature::SOURCE_ARG . '=' . $this->signer->encryptSource($storagePath, $storeUri);
            }
        }

        return $uri;
    }

    /**
     * Return uris that do not expire, for example to build a cached manifest.
     *
     * The uris point to the module, that checks the rights of each request, so
     * they can be cached and served to any user.
     */
    public function setStableUris(bool $stableUris): self
    {
        $this->stableUris = $stableUris;
        return $this;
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

    /**
     * Sign the path of a file allowed to the current user.
     */
    protected function signature(string $storagePath): ?string
    {
        if (array_key_exists($storagePath, $this->signatures)) {
            return $this->signatures[$storagePath];
        }

        $this->signatures[$storagePath] = null;
        $this->signer ??= FileSignature::fromOmekaPath(OMEKA_PATH) ?: false;
        if (!$this->signer) {
            return null;
        }

        $entity = $this->services->get('Omeka\EntityManager')
            ->getRepository(\Omeka\Entity\Media::class)
            ->findOneBy(['storageId' => FileSignature::storageId($storagePath)]);
        if (!$entity) {
            return null;
        }

        try {
            // The api checks the visibility of the media for the current user.
            $media = $this->services->get('Omeka\ApiManager')->read('media', $entity->getId())->getContent();
        } catch (\Throwable $e) {
            return null;
        }

        $plugins = $this->services->get('ControllerPluginManager');
        if (!$plugins->get('isAllowedMediaContent')($media)) {
            return null;
        }

        $user = $this->services->get('Omeka\AuthenticationService')->getIdentity();
        return $this->signatures[$storagePath] = $this->signer
            ->sign($storagePath, null, $user ? (int) $user->getId() : 0);
    }

    protected function accessUri(string $storagePath): string
    {
        return $this->baseUrl() . '/access/files/'
            . implode('/', array_map('rawurlencode', explode('/', $storagePath)));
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
