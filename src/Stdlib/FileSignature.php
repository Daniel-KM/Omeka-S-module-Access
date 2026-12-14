<?php declare(strict_types=1);

namespace Access\Stdlib;

/**
 * Sign the urls of the files allowed to the current user.
 *
 * A page rendered by Omeka checks the rights of each thumbnail, then signs its
 * url, so the browser gets the thumbnails via a light script, without starting
 * Omeka for each of them. The key derives from the secret key of Omeka when it
 * is set in the local config, else from the config of the database, that is
 * private too.
 *
 * This class has no dependency, because it is used by the script too.
 *
 * @see data/scripts/file.php
 */
class FileSignature
{
    /**
     * Name of the argument of the url that contains the signature.
     */
    public const QUERY_ARG = 'access_signature';

    /**
     * Name of the argument of the url that contains the encrypted uri of the
     * file in a remote store.
     */
    public const SOURCE_ARG = 'access_source';

    /**
     * Validity of a signature, in hours. The expiry is rounded to the hour, so
     * the urls remain stable during one hour and valid one hour at least.
     */
    public const HOURS = 2;

    /**
     * Maximum duration of the cache of a file sent with a signature, in seconds.
     */
    public const CACHE_MAX_AGE = 3600;

    /**
     * @var string
     */
    protected $key;

    public function __construct(string $key)
    {
        $this->key = $key;
    }

    public static function fromOmekaPath(string $omekaPath): ?self
    {
        $secretKey = static::secretKey($omekaPath);
        if ($secretKey !== null) {
            return new self(hash_hkdf('sha256', $secretKey, 32, 'access-file-signature'));
        }
        $config = @file_get_contents($omekaPath . '/config/database.ini');
        return $config
            ? new self(hash('sha256', 'access-file-signature' . $config, true))
            : null;
    }

    /**
     * Get the secret key of Omeka set in the local config, if any.
     *
     * The file is not included, because it may use classes that are not loaded
     * in the script, so only a key written as a literal string is read. The
     * comments are skipped.
     *
     * @see \Common\Stdlib\Cipher
     */
    protected static function secretKey(string $omekaPath): ?string
    {
        $config = @file_get_contents($omekaPath . '/config/local.config.php');
        if (!$config) {
            return null;
        }
        if (function_exists('token_get_all')) {
            $code = '';
            foreach (token_get_all($config) as $token) {
                if (!is_array($token)) {
                    $code .= $token;
                } elseif (!in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    $code .= $token[1];
                }
            }
            $config = $code;
        }
        if (!preg_match('~[\'"]security[\'"]\s*=>\s*\[[^\]]*?[\'"]secret_key[\'"]\s*=>\s*[\'"]([A-Za-z0-9+/=]+)[\'"]~s', $config, $matches)) {
            return null;
        }
        $key = base64_decode($matches[1], true);
        return $key !== false && strlen($key) >= 32 ? $key : null;
    }

    /**
     * Sign a path relative to the directory of the files, like "square/x.jpg".
     *
     * @param int $userId The user the file is signed for, kept for the logs.
     */
    public function sign(string $path, ?int $now = null, int $userId = 0): string
    {
        $expires = (intdiv($now ?? time(), 3600) + self::HOURS) * 3600;
        return $expires . '.' . $userId . '.' . $this->hash($path, $expires, $userId);
    }

    public function isValid(string $path, string $signature, ?int $now = null): bool
    {
        [$expires, $userId, $hash] = array_pad(explode('.', $signature, 3), 3, '');
        return ctype_digit($expires)
            && ctype_digit($userId)
            && (int) $expires >= ($now ?? time())
            && hash_equals($this->hash($path, (int) $expires, (int) $userId), $hash);
    }

    /**
     * Encrypt the uri of a file in a remote store, so it is not disclosed.
     */
    public function encryptSource(string $path, string $uri): string
    {
        // The nonce derives from the content, so the url of a file is stable
        // and can be cached by the browser.
        $plain = $path . "\n" . $uri;
        $nonce = substr(hash_hmac('sha256', $plain, $this->sourceKey(), true), 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return sodium_bin2base64(
            $nonce . sodium_crypto_secretbox($plain, $nonce, $this->sourceKey()),
            SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING
        );
    }

    /**
     * Get the uri of a file in a remote store, only for its own path.
     */
    public function decryptSource(string $path, string $source): ?string
    {
        try {
            $data = sodium_base642bin($source, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (\SodiumException $e) {
            return null;
        }
        if (strlen($data) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $plain = sodium_crypto_secretbox_open(
            substr($data, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($data, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->sourceKey()
        );
        if ($plain === false) {
            return null;
        }
        [$sourcePath, $uri] = array_pad(explode("\n", $plain, 2), 2, '');
        return hash_equals($path, $sourcePath) && preg_match('~^https?://~i', $uri) ? $uri : null;
    }

    /**
     * Get the user a signature was created for, or 0 for a visitor.
     */
    public static function userId(string $signature): int
    {
        return (int) (explode('.', $signature, 3)[1] ?? 0);
    }

    /**
     * Get the duration of the cache of a file sent with a signature.
     */
    public static function cacheMaxAge(string $signature, ?int $now = null): int
    {
        $expires = (int) strtok($signature, '.');
        return max(0, min(self::CACHE_MAX_AGE, $expires - ($now ?? time())));
    }

    /**
     * Get the storage id from a path like "square/x.jpg" or "original/a/b.pdf".
     */
    public static function storageId(string $path): string
    {
        $filename = (string) substr($path, (int) strpos($path, '/') + 1);
        $extension = pathinfo($filename, PATHINFO_EXTENSION);
        return strlen($extension) ? substr($filename, 0, -strlen($extension) - 1) : $filename;
    }

    protected function sourceKey(): string
    {
        return hash_hmac('sha256', 'access-file-source', $this->key, true);
    }

    protected function hash(string $path, int $expires, int $userId): string
    {
        return substr(hash_hmac('sha256', $path . '|' . $userId . '|' . $expires, $this->key), 0, 32);
    }
}
