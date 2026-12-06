<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Teacher;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Personal notes on the home page, for some users only, in place of the usual greeting. They live in APP_HOME_NOTES (not declared
 * in .env: unset, there are none) as opaque entries separated by commas. Each one is a message encrypted with a key derived from
 * APP_SECRET and the username — HKDF-SHA256, then XChaCha20-Poly1305 —, so it can be neither read nor traced to its user without
 * both: an entry carries no username nor anything derived from it, and to find whose it is one must try usernames WITH the secret.
 * For a user, every entry is tried with their key; only theirs opens (the authentication tag refuses any other).
 *
 * Changing APP_SECRET silently turns them all off (they no longer open). Generated with the hidden command `app:home-note`.
 */
class HomeNotes implements ResetInterface
{
    public const int MAX_LENGTH = 280;
    public const int MAX_ENTRIES = 40;

    private const string SALT = 'atica-home-note-v1';
    private const string AD   = 'v1';
    /**
     * Every message is padded to this many bytes before being encrypted, so all the entries are the same length: room for the longest
     * message in four-byte characters (280 × 4 = 1120; sodium_pad() adds at least one byte, up to the next multiple of 1152).
     */
    private const int PADDED = 1152;

    /** @var array<string, ?string> username → its note, for the request */
    private array $memo = [];

    public function __construct(
        #[Autowire('%kernel.secret%')]
        private readonly string $secret,
        #[Autowire('%env(default::APP_HOME_NOTES)%')]
        private readonly ?string $notes,
    ) {}

    public static function available(): bool
    {
        return \function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_decrypt');
    }

    /** The note of this teacher, if one of the entries is theirs; null otherwise (and for any broken entry). */
    public function for(Teacher $teacher): ?string
    {
        $username = self::normalize($teacher->getUserIdentifier());

        return $this->memo[$username] ??= $this->find($username);
    }

    /** A new entry with $message for $username (a fresh nonce each time: the same message never gives the same entry). */
    public function encode(string $username, string $message): string
    {
        if (!self::available()) {
            throw new \RuntimeException('The sodium extension is needed.');
        }
        $message = trim($message);
        if ($message === '' || mb_strlen($message) > self::MAX_LENGTH || \strlen($message) >= self::PADDED) {
            throw new \InvalidArgumentException(\sprintf('The message must have between 1 and %d characters.', self::MAX_LENGTH));
        }

        $nonce  = random_bytes(\SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(sodium_pad($message, self::PADDED), self::AD, $nonce, $this->key(self::normalize($username)));

        return sodium_bin2base64($nonce . $cipher, \SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    public function reset(): void
    {
        $this->memo = [];
    }

    private function find(string $username): ?string
    {
        if ($this->notes === null || trim($this->notes) === '' || !self::available()) {
            return null;
        }

        $key     = $this->key($username);
        $entries = \array_slice(array_filter(array_map('trim', explode(',', $this->notes)), static fn (string $e): bool => $e !== ''), 0, self::MAX_ENTRIES);
        foreach ($entries as $entry) {
            $message = $this->open($entry, $key);
            if ($message !== null) {
                return $message;
            }
        }

        return null;
    }

    private function open(string $entry, string $key): ?string
    {
        try {
            $raw = sodium_base642bin($entry, \SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (\SodiumException) {
            return null;
        }
        $nonceLength = \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if (\strlen($raw) <= $nonceLength + \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES) {
            return null;
        }

        $padded = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($raw, $nonceLength), self::AD, substr($raw, 0, $nonceLength), $key);
        if ($padded === false) {
            return null; // not this user's (or not an entry at all)
        }
        try {
            $message = sodium_unpad($padded, self::PADDED);
        } catch (\SodiumException) {
            return null;
        }

        return mb_check_encoding($message, 'UTF-8') ? $message : null;
    }

    private function key(string $username): string
    {
        return hash_hkdf('sha256', $this->secret, \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES, $username, self::SALT);
    }

    /** The username as the key sees it: trimmed, lower case, Unicode NFC («Álvaro» and «álvaro» are the same user). */
    public static function normalize(string $username): string
    {
        $username   = mb_strtolower(trim($username));
        $normalized = \Normalizer::normalize($username, \Normalizer::FORM_C);

        return \is_string($normalized) && $normalized !== '' ? $normalized : $username;
    }
}
