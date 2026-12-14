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
     * Validity of a signature, in hours. The expiry is rounded to the hour, so
     * the urls remain stable during one hour and valid one hour at least.
     */
    public const HOURS = 2;

    /**
     * Maximum duration of the cache of a file sent with a signature, in seconds.
     */
    public const CACHE_MAX_AGE = 3600;

    /**
     * Query of the state of a file, whose change invalidates its signatures.
     *
     * The argument is the storage id of the media.
     */
    public const STATE_SQL = <<<'SQL'
        SELECT `s`.`level`, `s`.`embargo_start`, `s`.`embargo_end`, `r`.`is_public` AS `media_public`, `ri`.`is_public` AS `item_public`
        FROM `media` `m`
        JOIN `resource` `r` ON `r`.`id` = `m`.`id`
        JOIN `resource` `ri` ON `ri`.`id` = `m`.`item_id`
        LEFT JOIN `access_status` `s` ON `s`.`id` = `m`.`id`
        WHERE `m`.`storage_id` = ?
        LIMIT 1
        SQL;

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
     * @param string $state The state of the file, so a signature is invalid as
     *   soon as the file is restricted.
     */
    public function sign(string $path, ?int $now = null, string $state = ''): string
    {
        $expires = (intdiv($now ?? time(), 3600) + self::HOURS) * 3600;
        return $expires . '.' . $this->hash($path, $expires, $state);
    }

    public function isValid(string $path, string $signature, ?int $now = null, string $state = ''): bool
    {
        [$expires, $hash] = array_pad(explode('.', $signature, 2), 2, '');
        return ctype_digit($expires)
            && (int) $expires >= ($now ?? time())
            && hash_equals($this->hash($path, (int) $expires, $state), $hash);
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

    /**
     * Get the state of a file from the row of the query STATE_SQL.
     */
    public static function stateFromRow($row): string
    {
        if (!is_array($row)) {
            return '';
        }
        return static::state(
            (string) $row['level'],
            $row['embargo_start'] ? (string) $row['embargo_start'] : null,
            $row['embargo_end'] ? (string) $row['embargo_end'] : null,
            (bool) $row['media_public'],
            (bool) $row['item_public']
        );
    }

    /**
     * Get the state of a file, with the dates formatted like the database.
     *
     * @param \DateTimeInterface|string|null $embargoStart
     * @param \DateTimeInterface|string|null $embargoEnd
     */
    public static function state(string $level, $embargoStart, $embargoEnd, bool $mediaPublic, bool $itemPublic): string
    {
        $date = fn ($value) => $value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i:s') : (string) $value;
        return implode('|', [$level, $date($embargoStart), $date($embargoEnd), (int) $mediaPublic, (int) $itemPublic]);
    }

    protected function hash(string $path, int $expires, string $state): string
    {
        return substr(hash_hmac('sha256', $path . '|' . $expires . '|' . $state, $this->key), 0, 32);
    }
}
