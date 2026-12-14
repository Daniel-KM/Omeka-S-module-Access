<?php declare(strict_types=1);

// Send a file whose url is signed by the module Access, without Omeka.
//
// A page rendered by Omeka checks the rights of each thumbnail and signs its
// url, so the files are sent here without starting Omeka for each of them. A
// request without valid signature is sent to Omeka, so the access is checked by
// the module as usual.
//
// The rule is managed by the module in the .htaccess, before the rule that
// redirects the files to the module:
//
//   RewriteCond %{QUERY_STRING} (^|&)access_signature= RewriteRule
//   "^files/(large|medium|square)/(.*)$" "modules/Access/data/scripts/file.php"
//   [END,E=ACCESS_FILE:$1/$2]
//
// If modules are installed via composer, replace "modules/" by
// "composer-addons/modules/".
//
// @see \Access\Stdlib\FileSignature

/**
 * Let Omeka serve the request, as if it was rewritten to its index.
 *
 * The script names should be the ones of the index, else Laminas cannot
 * determine the base path and no route matches.
 *
 * @see \ImageServer data/scripts/iiiftile.php
 */
function omekaIndex(string $omekaPath): void
{
    $scriptName = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
    $pos = strpos($scriptName, '/composer-addons/modules/');
    if ($pos === false) {
        $pos = strrpos($scriptName, '/modules/');
    }
    if ($pos !== false) {
        $_SERVER['SCRIPT_NAME'] = substr($scriptName, 0, $pos) . '/index.php';
        $_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
    }
    $_SERVER['SCRIPT_FILENAME'] = $omekaPath . '/index.php';
    chdir($omekaPath);
    require $omekaPath . '/index.php';
}

// The path of the script is used first, because __DIR__ is the real path, that
// is outside of Omeka when the module is a symbolic link.
$omekaPath = null;
foreach ([dirname((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')), __DIR__] as $scriptDir) {
    $path = dirname($scriptDir, 4);
    if (basename($path) === 'composer-addons') {
        $path = dirname($path);
    }
    if (is_file($path . '/config/database.ini')) {
        $omekaPath = $path;
        break;
    }
}
$omekaPath ??= dirname(__DIR__, 4);

require_once dirname(__DIR__, 2) . '/src/Stdlib/FileSignature.php';

/**
 * Relay a file of a remote store, or return false when it cannot be read.
 *
 * @see \Access\Controller\AccessFileController::sendRemoteFile()
 */
function sendRemoteFile(string $uri, string $mediaType, string $signature): bool
{
    $requestHeaders = empty($_SERVER['HTTP_RANGE']) ? [] : ['Range: ' . $_SERVER['HTTP_RANGE']];
    $rawHeaders = [];
    $isStarted = null;

    $start = function () use (&$rawHeaders, $mediaType, $signature): bool {
        $status = 0;
        $headers = [];
        foreach ($rawHeaders as $line) {
            if (preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $matches)) {
                $status = (int) $matches[1];
                $headers = [];
            } elseif (strpos($line, ':') !== false) {
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower(trim($name))] = trim($value);
            }
        }
        if ($status !== 200 && $status !== 206) {
            return false;
        }
        http_response_code($status);
        header('Content-Type: ' . $mediaType);
        header('Accept-Ranges: bytes');
        header('Cache-Control: private, max-age=' . \Access\Stdlib\FileSignature::cacheMaxAge($signature));
        header('Omeka-S-Access-Status: signed');
        foreach (['content-length' => 'Content-Length', 'content-range' => 'Content-Range', 'last-modified' => 'Last-Modified'] as $key => $name) {
            if (isset($headers[$key])) {
                header($name . ': ' . $headers[$key]);
            }
        }
        while (ob_get_level()) {
            ob_end_clean();
        }
        set_time_limit(0);
        return true;
    };

    if (ini_get('allow_url_fopen')) {
        $context = stream_context_create(['http' => ['header' => $requestHeaders, 'ignore_errors' => true, 'follow_location' => 1]]);
        $fp = @fopen($uri, 'rb', false, $context);
        $rawHeaders = $http_response_header ?? [];
        $isStarted = $fp && $start();
        while ($isStarted && !feof($fp) && connection_status() === CONNECTION_NORMAL) {
            echo fread($fp, 1024 * 64);
            flush();
        }
        if ($fp) {
            fclose($fp);
        }
        return $isStarted;
    }

    if (!function_exists('curl_init')) {
        return false;
    }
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
        CURLOPT_WRITEFUNCTION => function ($curl, string $data) use (&$isStarted, $start): int {
            $isStarted ??= $start();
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
    return (bool) ($isStarted ?? $start());
}

$mediaTypes = [
    'avif' => 'image/avif',
    'gif' => 'image/gif',
    'jpeg' => 'image/jpeg',
    'jpg' => 'image/jpeg',
    'png' => 'image/png',
    'webp' => 'image/webp',
];

$path = (string) ($_SERVER['REDIRECT_ACCESS_FILE'] ?? $_SERVER['ACCESS_FILE'] ?? '');
$signature = (string) ($_GET[\Access\Stdlib\FileSignature::QUERY_ARG] ?? '');
$extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
$filepath = $omekaPath . '/files/' . $path;
$signer = \Access\Stdlib\FileSignature::fromOmekaPath($omekaPath);

if (!preg_match('~^[a-zA-Z0-9][-a-zA-Z0-9]*/[^\0]+$~', $path)
    || strpos($path, '..') !== false
    || !isset($mediaTypes[$extension])
    || !$signer
    || !$signer->isValid($path, $signature)
) {
    omekaIndex($omekaPath);
    exit;
}

// The file of a remote store is relayed, its uri being encrypted in the url.
if (!is_file($filepath)) {
    $source = $signer->decryptSource($path, (string) ($_GET[\Access\Stdlib\FileSignature::SOURCE_ARG] ?? ''));
    if ($source === null || !sendRemoteFile($source, $mediaTypes[$extension], $signature)) {
        omekaIndex($omekaPath);
    }
    exit;
}

if (!is_readable($filepath)) {
    omekaIndex($omekaPath);
    exit;
}

// The signature is specific to the user, so the cache is private and short.
$lastModified = (int) filemtime($filepath);
header('Cache-Control: private, max-age=' . \Access\Stdlib\FileSignature::cacheMaxAge($signature));
header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $lastModified) . ' GMT');
$ifModifiedSince = strtotime((string) ($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '')) ?: 0;
if ($lastModified && $ifModifiedSince >= $lastModified) {
    http_response_code(304);
    exit;
}

header('Content-Type: ' . $mediaTypes[$extension]);
header('Content-Length: ' . filesize($filepath));
header('Omeka-S-Access-Status: signed');
readfile($filepath);
exit;
