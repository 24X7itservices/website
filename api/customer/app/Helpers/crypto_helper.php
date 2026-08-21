<?php

use App\Libraries\CryptoService;

if (! function_exists('decrypt_form_data')) {
    /**
     * Decrypts incoming request payloads safely across all envelope variations.
     *
     * @param array|string|null $payload The raw incoming request JSON
     * @return array|false Returns the decrypted associative array or false on failure
     */
    function decrypt_form_data($payload)
    {
        if (empty($payload)) {
            return false;
        }

        // If string payload was received, decode it first
        if (is_string($payload)) {
            $decoded = json_decode($payload, true);
            if (is_array($decoded)) {
                $payload = $decoded;
            } else {
                return false;
            }
        }

        if (!is_array($payload)) {
            return false;
        }

        // Extract container: could be inside 'formData' or directly in the root array
        $target = isset($payload['formData']) && is_array($payload['formData']) 
            ? $payload['formData'] 
            : $payload;

        // Resolve cipher text, iv, and tag keys
        $ciphertext = $target['userData'] ?? ($target['result'] ?? ($target['ciphertext'] ?? ''));
        $iv         = $target['iv'] ?? '';
        $tag        = $target['tag'] ?? '';

        // Check if required parameters exist before calling decrypt
        if (empty($ciphertext) || empty($iv) || empty($tag)) {
            // If formData is already a plain JSON string, decode and return it
            if (isset($payload['formData']) && is_string($payload['formData'])) {
                $parsed = json_decode($payload['formData'], true);
                if (is_array($parsed)) {
                    return $parsed;
                }
            }
            return false;
        }

        $crypto = new CryptoService();
        $decryptedRawText = $crypto->decrypt($ciphertext, $iv, $tag);

        if ($decryptedRawText === false || $decryptedRawText === null || $decryptedRawText === '') {
            return false;
        }

        // Parse decrypted JSON string back to PHP associative array
        $cleanData = json_decode($decryptedRawText, true);

        // Fallback for double-stringified / escaped JSON strings
        if (!is_array($cleanData)) {
            $cleanData = json_decode(trim($decryptedRawText, '"'), true);
        }

        return is_array($cleanData) ? $cleanData : false;
    }
}