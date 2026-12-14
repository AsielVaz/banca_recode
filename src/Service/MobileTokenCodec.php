<?php
declare(strict_types=1);

namespace Banca\Service;

use RuntimeException;

final class MobileTokenCodec
{
    private const CIPHER = 'aes-256-cbc';
    private const IV_BYTES = 16;
    private const MAC_BYTES = 32;

    private readonly string $key;

    public function __construct(string $secret)
    {
        if (preg_match('/\A[0-9a-f]{64}\z/i', $secret) !== 1) {
            throw new RuntimeException('La llave de tokens móviles no está configurada.');
        }
        $this->key = hash('sha256', $secret, true);
    }

    public function encode(string $value): string
    {
        $iv = random_bytes(self::IV_BYTES);
        $ciphertext = openssl_encrypt($value, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $iv);
        if ($ciphertext === false) {
            throw new RuntimeException('No se pudo emitir el token móvil.');
        }
        $mac = hash_hmac('sha256', $iv . $ciphertext, $this->key, true);
        return base64_encode($iv . $mac . $ciphertext);
    }

    public function decode(string $token): ?string
    {
        if ($token === '' || strlen($token) > 256) {
            return null;
        }
        $payload = base64_decode(str_replace(' ', '+', $token), true);
        $headerSize = self::IV_BYTES + self::MAC_BYTES;
        if ($payload === false || strlen($payload) < $headerSize + self::IV_BYTES
            || (strlen($payload) - $headerSize) % self::IV_BYTES !== 0) {
            return null;
        }
        $iv = substr($payload, 0, self::IV_BYTES);
        $mac = substr($payload, self::IV_BYTES, self::MAC_BYTES);
        $ciphertext = substr($payload, $headerSize);
        if (!hash_equals(hash_hmac('sha256', $iv . $ciphertext, $this->key, true), $mac)) {
            return null;
        }
        $value = openssl_decrypt($ciphertext, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $iv);
        return $value === false ? null : $value;
    }
}
