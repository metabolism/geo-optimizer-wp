<?php

declare(strict_types=1);

namespace GeoOptimizer\Core\Support;

/**
 * Chiffrement symétrique AES-256-CBC des clés API à partir du sel secret du CMS hôte.
 */
final class Crypto
{
    private const CIPHER = 'aes-256-cbc';

    public static function encrypt(string $plaintext, string $secretMaterial): string
    {
        if ($plaintext === '' || $secretMaterial === '') {
            return '';
        }

        $key      = hash('sha256', $secretMaterial, true);
        $ivLength = openssl_cipher_iv_length(self::CIPHER);
        if ($ivLength === false || $ivLength <= 0) {
            return '';
        }

        $iv        = openssl_random_pseudo_bytes($ivLength);
        $encrypted = openssl_encrypt($plaintext, self::CIPHER, $key, 0, $iv);

        if ($encrypted === false) {
            return '';
        }

        return base64_encode($iv . '::' . $encrypted);
    }

    public static function decrypt(string $cipherData, string $secretMaterial): string
    {
        if ($cipherData === '' || $secretMaterial === '') {
            return '';
        }

        $decoded = base64_decode($cipherData, true);
        if ($decoded === false || !str_contains($decoded, '::')) {
            return '';
        }

        [$iv, $encrypted] = explode('::', $decoded, 2);
        $key              = hash('sha256', $secretMaterial, true);
        $decrypted        = openssl_decrypt($encrypted, self::CIPHER, $key, 0, $iv);

        return $decrypted !== false ? $decrypted : '';
    }
}
