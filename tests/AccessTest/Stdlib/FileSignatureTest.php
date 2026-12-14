<?php declare(strict_types=1);

namespace AccessTest\Stdlib;

use Access\Stdlib\FileSignature;
use PHPUnit\Framework\TestCase;

class FileSignatureTest extends TestCase
{
    public function testSignatureIsValidForItsPathUntilItsExpiry(): void
    {
        $signer = new FileSignature('key');
        $now = 1700000000;
        $signature = $signer->sign('square/a/b.jpg', $now);

        $this->assertTrue($signer->isValid('square/a/b.jpg', $signature, $now));
        $this->assertTrue($signer->isValid('square/a/b.jpg', $signature, $now + 3600));
        $this->assertFalse($signer->isValid('square/a/b.jpg', $signature, $now + 3 * 3600));
        $this->assertFalse($signer->isValid('large/a/b.jpg', $signature, $now));
        $this->assertFalse((new FileSignature('other'))->isValid('square/a/b.jpg', $signature, $now));
    }

    public function testSignatureIsStableDuringTheHour(): void
    {
        $signer = new FileSignature('key');
        $start = intdiv(1700000000, 3600) * 3600;
        $this->assertSame($signer->sign('square/b.jpg', $start), $signer->sign('square/b.jpg', $start + 3599));
    }

    public function testCacheOfASignedFileIsShort(): void
    {
        $signer = new FileSignature('key');
        $now = 1700000000;
        $this->assertSame(FileSignature::CACHE_MAX_AGE, FileSignature::cacheMaxAge($signer->sign('square/b.jpg', $now), $now));
        $this->assertSame(0, FileSignature::cacheMaxAge('', $now));
    }

    public function testStorageIdOfAPath(): void
    {
        $this->assertSame('abc', FileSignature::storageId('large/abc.jpg'));
        $this->assertSame('dir/abc.def', FileSignature::storageId('original/dir/abc.def.pdf'));
    }

    public function testTamperedSignatureIsInvalid(): void
    {
        $signer = new FileSignature('key');
        $now = 1700000000;
        [$expires, $userId, $hash] = explode('.', $signer->sign('square/b.jpg', $now, 5));
        $this->assertFalse($signer->isValid('square/b.jpg', ($expires + 3600) . '.' . $userId . '.' . $hash, $now));
        $this->assertFalse($signer->isValid('square/b.jpg', $expires . '.1.' . $hash, $now));
        $this->assertFalse($signer->isValid('square/b.jpg', $expires . '.' . $userId . '.' . strrev($hash), $now));
        $this->assertFalse($signer->isValid('square/b.jpg', $expires . '.' . $hash, $now));
        $this->assertFalse($signer->isValid('square/b.jpg', '', $now));
        $this->assertFalse($signer->isValid('square/b.jpg', 'abc.def.ghi', $now));
    }

    public function testSourceIsReadableOnlyForItsPath(): void
    {
        $signer = new FileSignature('key');
        $source = $signer->encryptSource('large/b.jpg', 'https://bucket.example.org/large/b.jpg');
        $this->assertStringNotContainsString('bucket', $source);
        $this->assertSame($source, $signer->encryptSource('large/b.jpg', 'https://bucket.example.org/large/b.jpg'));
        $this->assertSame('https://bucket.example.org/large/b.jpg', $signer->decryptSource('large/b.jpg', $source));
        $this->assertNull($signer->decryptSource('large/c.jpg', $source));
        $this->assertNull((new FileSignature('other'))->decryptSource('large/b.jpg', $source));
        $this->assertNull($signer->decryptSource('large/b.jpg', 'AAAA'));
        $this->assertNull($signer->decryptSource('large/b.jpg', $signer->encryptSource('large/b.jpg', 'file:///etc/passwd')));
    }

    public function testSignatureKeepsItsUser(): void
    {
        $signer = new FileSignature('key');
        $this->assertSame(5, FileSignature::userId($signer->sign('square/b.jpg', null, 5)));
        $this->assertSame(0, FileSignature::userId($signer->sign('square/b.jpg')));
        $this->assertSame(0, FileSignature::userId(''));
    }

    protected function omekaPath(?string $localConfig): string
    {
        $path = sys_get_temp_dir() . '/access-signature-' . bin2hex(random_bytes(4));
        mkdir($path . '/config', 0777, true);
        file_put_contents($path . '/config/database.ini', "user = \"omeka\"\npassword = \"secret\"\n");
        if ($localConfig !== null) {
            file_put_contents($path . '/config/local.config.php', $localConfig);
        }
        return $path;
    }

    protected function removeOmekaPath(string $path): void
    {
        @unlink($path . '/config/database.ini');
        @unlink($path . '/config/local.config.php');
        @rmdir($path . '/config');
        @rmdir($path);
    }

    public function testKeyDerivesFromTheSecretKeyWhenSet(): void
    {
        $secret = base64_encode(str_repeat("\x01", 32));
        $withSecret = $this->omekaPath("<?php\nreturn [\n    'logger' => ['priority' => \\Laminas\\Log\\Logger::NOTICE],\n    'security' => [\n        'secret_key' => '$secret',\n    ],\n];\n");
        $withoutSecret = $this->omekaPath(null);
        try {
            $signature = FileSignature::fromOmekaPath($withSecret)->sign('square/a.jpg', 1700000000);
            $expected = (new FileSignature(hash_hkdf('sha256', str_repeat("\x01", 32), 32, 'access-file-signature')))->sign('square/a.jpg', 1700000000);
            $this->assertSame($expected, $signature);
            $this->assertNotSame($signature, FileSignature::fromOmekaPath($withoutSecret)->sign('square/a.jpg', 1700000000));
        } finally {
            $this->removeOmekaPath($withSecret);
            $this->removeOmekaPath($withoutSecret);
        }
    }

    public function testCommentedOrInvalidSecretKeyIsIgnored(): void
    {
        $secret = base64_encode(str_repeat("\x01", 32));
        $commented = $this->omekaPath("<?php\nreturn [\n    'security' => [\n        // 'secret_key' => '$secret',\n    ],\n];\n");
        $invalid = $this->omekaPath("<?php\nreturn ['security' => ['secret_key' => 'tooshort']];\n");
        $none = $this->omekaPath(null);
        try {
            $fallback = FileSignature::fromOmekaPath($none)->sign('square/a.jpg', 1700000000);
            $this->assertSame($fallback, FileSignature::fromOmekaPath($commented)->sign('square/a.jpg', 1700000000));
            $this->assertSame($fallback, FileSignature::fromOmekaPath($invalid)->sign('square/a.jpg', 1700000000));
        } finally {
            $this->removeOmekaPath($commented);
            $this->removeOmekaPath($invalid);
            $this->removeOmekaPath($none);
        }
    }
}
