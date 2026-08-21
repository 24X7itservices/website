<?php

namespace App\Libraries;

class CryptoService
{
    private $binaryKey;

    public function __construct()
    {
        // Fetch hex key from .env or fallback
        $hexKey = env('encryption.key', '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef');
        
        // Convert to 32-byte binary key
        $this->binaryKey = hex2bin($hexKey);
    }

    public function encrypt($plaintext)
    {
        if (empty($plaintext)) {
            return false;
        }

        $iv = openssl_random_pseudo_bytes(12);
        $tag = "";
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $this->binaryKey, OPENSSL_RAW_DATA, $iv, $tag);
        
        if ($ciphertext === false) {
            return false;
        }

        return [
            'result' => base64_encode($ciphertext),
            'iv'     => base64_encode($iv),
            'tag'    => base64_encode($tag)
        ];
    }

    public function decrypt($ciphertextB64, $ivB64, $tagB64)
    {
        // Guard against empty inputs
        if (empty($ciphertextB64) || empty($ivB64) || empty($tagB64)) {
            return false;
        }

        $ciphertext = base64_decode($ciphertextB64);
        $iv         = base64_decode($ivB64);
        $tag        = base64_decode($tagB64);

        // Guard against invalid base64 decode or empty byte arrays
        if ($ciphertext === false || $iv === false || $tag === false || strlen($iv) === 0 || strlen($tag) === 0) {
            return false;
        }

        $decrypted = openssl_decrypt($ciphertext, 'aes-256-gcm', $this->binaryKey, OPENSSL_RAW_DATA, $iv, $tag);

        return $decrypted !== false ? $decrypted : false;
    }
}