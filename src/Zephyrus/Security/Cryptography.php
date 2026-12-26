<?php

declare(strict_types=1);

namespace Zephyrus\Security;

use Zephyrus\FileSystem\SafePath;

/** Static helpers over libsodium: XChaCha20-Poly1305 encryption, Argon2id password hashing, BLAKE2b digests. */
final class Cryptography
{
    public const int ENCRYPTION_KEY_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES;

    private const int NONCE_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;

    /**
     * Encrypts with XChaCha20-Poly1305 under a fresh random nonce, which the base64url result carries.
     *
     * @param string $key 32 raw bytes, from generateEncryptionKey() or decodeKey().
     * @param string $context Authenticated, but neither secret nor stored: decrypt() needs the same string.
     *
     * @throws CryptographyException If the key is invalid or encryption fails.
     */
    public static function encrypt(
        #[\SensitiveParameter] string $plaintext,
        #[\SensitiveParameter] string $key,
        string $context = '',
    ): string {
        self::validateEncryptionKey($key);

        $nonce = random_bytes(self::NONCE_BYTES);

        try {
            $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
                $plaintext,
                $context,
                $nonce,
                $key,
            );
        } catch (\SodiumException $e) {
            throw CryptographyException::encryptionFailed($e);
        }

        return self::base64urlEncode($nonce . $ciphertext);
    }

    /**
     * Decrypts the output of encrypt(), given the same key and context.
     *
     * @throws CryptographyException If the key, the payload or the context is wrong, or the ciphertext was altered.
     */
    public static function decrypt(
        #[\SensitiveParameter] string $encoded,
        #[\SensitiveParameter] string $key,
        string $context = '',
    ): string {
        self::validateEncryptionKey($key);

        $decoded = self::base64urlDecode($encoded);
        if ($decoded === false || strlen($decoded) < self::NONCE_BYTES + 1) {
            throw CryptographyException::invalidPayload('Ciphertext is too short or malformed.');
        }

        $nonce = substr($decoded, 0, self::NONCE_BYTES);
        $ciphertext = substr($decoded, self::NONCE_BYTES);

        try {
            $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                $ciphertext,
                $context,
                $nonce,
                $key,
            );
        } catch (\SodiumException $e) {
            throw CryptographyException::decryptionFailed($e);
        }

        if ($plaintext === false) {
            throw CryptographyException::decryptionFailed();
        }

        return $plaintext;
    }

    /**
     * Hashes a password with Argon2id at the interactive limits.
     * Changing or losing the pepper invalidates every hash made with it.
     *
     * @param string|null $pepper Secret kept outside the database, prepended with no separator: use a fixed length.
     *
     * @throws CryptographyException If hashing fails.
     */
    public static function hashPassword(
        #[\SensitiveParameter] string $password,
        #[\SensitiveParameter] ?string $pepper = null,
    ): string {
        $input = $pepper !== null ? $pepper . $password : $password;

        try {
            $hash = sodium_crypto_pwhash_str(
                $input,
                SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE,
                SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE,
            );
        } catch (\SodiumException $e) {
            throw CryptographyException::hashFailed('Password hashing failed.', $e);
        }

        return $hash;
    }

    /** Checks a password against a hash from hashPassword(), with the same pepper; false when the hash is malformed. */
    public static function verifyPassword(
        #[\SensitiveParameter] string $password,
        #[\SensitiveParameter] string $hash,
        #[\SensitiveParameter] ?string $pepper = null,
    ): bool {
        $input = $pepper !== null ? $pepper . $password : $password;

        try {
            return sodium_crypto_pwhash_str_verify($hash, $input);
        } catch (\SodiumException) {
            return false;
        }
    }

    /** Whether a hash was made with other parameters or cannot be parsed. */
    public static function needsRehash(#[\SensitiveParameter] string $hash): bool
    {
        try {
            return sodium_crypto_pwhash_str_needs_rehash(
                $hash,
                SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE,
                SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE,
            );
        } catch (\SodiumException) {
            return true;
        }
    }

    /**
     * Returns the hex BLAKE2b digest of $data, keyed when $key is given.
     *
     * @param string|null $key 16 to 64 bytes; an empty string is refused, null is the unkeyed hash.
     * @param int $length Digest size in bytes, 16 to 64.
     *
     * @throws CryptographyException If the key or the length is out of range.
     */
    public static function hash(
        #[\SensitiveParameter] string $data,
        #[\SensitiveParameter] ?string $key = null,
        int $length = SODIUM_CRYPTO_GENERICHASH_BYTES,
    ): string {
        self::validateHashKey($key);

        try {
            $hash = sodium_crypto_generichash($data, $key ?? '', $length);
        } catch (\SodiumException $e) {
            throw CryptographyException::hashFailed('BLAKE2b hashing failed.', $e);
        }

        return sodium_bin2hex($hash);
    }

    /**
     * Returns the digest of a file, read in chunks, with the $key and $length rules of hash().
     *
     * @throws CryptographyException If the file is missing or unreadable, or the key or the length is out of range.
     */
    public static function hashFile(
        string $path,
        #[\SensitiveParameter] ?string $key = null,
        int $length = SODIUM_CRYPTO_GENERICHASH_BYTES,
    ): string {
        self::validateHashKey($key);

        if (!SafePath::isFile($path) || !SafePath::isReadable($path)) {
            throw CryptographyException::hashFailed(sprintf('File not found or not readable: %s', $path));
        }

        try {
            $state = sodium_crypto_generichash_init($key ?? '', $length);

            $handle = fopen($path, 'rb');
            if ($handle === false) {
                throw CryptographyException::hashFailed(sprintf('Unable to open file: %s', $path));
            }

            try {
                while (!feof($handle)) {
                    $chunk = fread($handle, 8192);
                    if ($chunk === false) {
                        break;
                    }
                    sodium_crypto_generichash_update($state, $chunk);
                }
            } finally {
                fclose($handle);
            }

            $hash = sodium_crypto_generichash_final($state, $length);
        } catch (\SodiumException $e) {
            throw CryptographyException::hashFailed('BLAKE2b file hashing failed.', $e);
        }

        return sodium_bin2hex($hash);
    }

    /**
     * Returns a secure random string of A-Z, a-z, 0-9, "-" and "_".
     *
     * @throws CryptographyException If $length is below 1.
     */
    public static function randomString(int $length): string
    {
        if ($length < 1) {
            throw CryptographyException::invalidArgument('Length must be at least 1.');
        }

        /** @var int<1, max> $bytesNeeded */
        $bytesNeeded = (int) ceil($length * 3 / 4) + 1;
        $raw = random_bytes($bytesNeeded);

        return substr(self::base64urlEncode($raw), 0, $length);
    }

    /**
     * Returns cryptographically secure random bytes.
     *
     * @throws CryptographyException If $length is below 1.
     */
    public static function randomBytes(int $length): string
    {
        if ($length < 1) {
            throw CryptographyException::invalidArgument('Length must be at least 1.');
        }

        return random_bytes($length);
    }

    /**
     * Returns a secure random hex string of $length characters, 4 bits each.
     *
     * @throws CryptographyException If $length is below 1.
     */
    public static function randomHex(int $length): string
    {
        if ($length < 1) {
            throw CryptographyException::invalidArgument('Length must be at least 1.');
        }

        /** @var int<1, max> $bytesNeeded */
        $bytesNeeded = (int) ceil($length / 2);
        return substr(bin2hex(random_bytes($bytesNeeded)), 0, $length);
    }

    /** Returns a secure random integer from $min to $max, both included; $min above $max raises a ValueError. */
    public static function randomInt(int $min, int $max): int
    {
        return random_int($min, $max);
    }

    /** Returns a new random key for encrypt(), as 32 raw bytes; encodeKey() gives the form to store. */
    public static function generateEncryptionKey(): string
    {
        return sodium_crypto_aead_xchacha20poly1305_ietf_keygen();
    }

    /**
     * Returns a new Ed25519 signing key pair, hex-encoded.
     *
     * @return array{publicKey: string, secretKey: string}
     */
    public static function generateSigningKeyPair(): array
    {
        $keypair = sodium_crypto_sign_keypair();

        return [
            'publicKey' => sodium_bin2hex(sodium_crypto_sign_publickey($keypair)),
            'secretKey' => sodium_bin2hex(sodium_crypto_sign_secretkey($keypair)),
        ];
    }

    /** Encodes a raw key as base64url, to keep in the environment and never in the repository. */
    public static function encodeKey(#[\SensitiveParameter] string $key): string
    {
        return self::base64urlEncode($key);
    }

    /**
     * Decodes an encryption key from base64url, refusing a wrong length and the all-zero key.
     *
     * @throws CryptographyException If the value is not base64url or not a valid encryption key.
     */
    public static function decodeKey(#[\SensitiveParameter] string $encoded): string
    {
        $key = self::base64urlDecode($encoded);
        if ($key === false) {
            throw CryptographyException::invalidKey('Unable to decode key (invalid base64url).');
        }

        self::validateEncryptionKey($key);

        return $key;
    }

    /** hash_equals(), not ===, keeps the all-zero check constant-time. */
    private static function validateEncryptionKey(#[\SensitiveParameter] string $key): void
    {
        if (strlen($key) !== self::ENCRYPTION_KEY_BYTES) {
            throw CryptographyException::invalidKey(sprintf(
                'Key must be exactly %d bytes, got %d.',
                self::ENCRYPTION_KEY_BYTES,
                strlen($key),
            ));
        }

        if (hash_equals(str_repeat("\0", self::ENCRYPTION_KEY_BYTES), $key)) {
            throw CryptographyException::invalidKey(
                'The all-zero key is refused; it is what an unset or mis-decoded configuration value produces.',
            );
        }
    }

    /** libsodium reads an empty key as no key, and would return an unkeyed digest that looks like a MAC. */
    private static function validateHashKey(#[\SensitiveParameter] ?string $key): void
    {
        if ($key === null) {
            return;
        }

        $length = strlen($key);
        if ($length < SODIUM_CRYPTO_GENERICHASH_KEYBYTES_MIN || $length > SODIUM_CRYPTO_GENERICHASH_KEYBYTES_MAX) {
            throw CryptographyException::invalidKey(sprintf(
                'Hash key must be between %d and %d bytes, got %d. Pass null for an unkeyed hash.',
                SODIUM_CRYPTO_GENERICHASH_KEYBYTES_MIN,
                SODIUM_CRYPTO_GENERICHASH_KEYBYTES_MAX,
                $length,
            ));
        }
    }

    private static function base64urlEncode(#[\SensitiveParameter] string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64urlDecode(#[\SensitiveParameter] string $data): string|false
    {
        $padded = str_pad(strtr($data, '-_', '+/'), (int) (ceil(strlen($data) / 4) * 4), '=');
        return base64_decode($padded, true);
    }
}
