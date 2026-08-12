<?php

namespace App\Libraries;

class SecurityService
{
    /**
     * Hashes password using Argon2id (Matches FastAPI Argon2Hasher default)
     */
    public function getPasswordHash(string $password): string
    {
        return password_hash($password, PASSWORD_ARGON2ID, [
            'memory_cost' => 65536, // 64MB (Default matching FastAPI)
            'time_cost'   => 3,     // 3 iterations
            'threads'     => 4
        ]);
    }

    /**
     * Verifies a password against Argon2id OR Bcrypt hashes.
     * Checks if the hash needs to be updated to Argon2id.
     * 
     * Equivalent to FastAPI's password_hash.verify_and_update()
     * 
     * @return array [bool $isValid, string|null $newHash]
     */
    public function verifyPassword(string $plainPassword, string $hashedPassword): array
    {
        // 1. Verify password (PHP natively handles both Argon2id and Bcrypt)
        $isValid = password_verify($plainPassword, $hashedPassword);

        if (!$isValid) {
            return [false, null];
        }

        // 2. Check if hash needs rehousing to Argon2id (e.g. if legacy Bcrypt was passed)
        $newHash = null;
        if (password_needs_rehash($hashedPassword, PASSWORD_ARGON2ID)) {
            $newHash = $this->getPasswordHash($plainPassword);
        }

        return [true, $newHash];
    }
}