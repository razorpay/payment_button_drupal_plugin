<?php

namespace Drupal\payment_button_drupal_plugin;

use Drupal\Core\Site\Settings;

/**
 * Encrypts and decrypts the Razorpay API secret for storage at rest.
 *
 * The secret must remain reversible because Razorpay authenticates with the
 * raw value, so it is encrypted with authenticated symmetric encryption
 * (libsodium secretbox / XSalsa20-Poly1305) rather than hashed.
 *
 * The 256-bit encryption key is derived from the site's hash_salt (HKDF-SHA256)
 * rather than stored anywhere. hash_salt is mandatory on every Drupal site,
 * unique per site, and already kept in settings.php and out of the database, so
 * no additional configuration is required. Changing hash_salt makes stored
 * secrets unreadable; they must then be re-entered from the settings page.
 */
final class SecretCrypto {

  /**
   * Marker identifying a value produced by self::encrypt().
   *
   * Lets decrypt() and the install migration tell ciphertext from any legacy
   * cleartext secret that has not been migrated yet.
   */
  const PREFIX = 'pbdp:v1:';

  /**
   * Encrypts a plaintext secret.
   *
   * @param string $plaintext
   *   The raw Razorpay API secret.
   *
   * @return string
   *   The prefixed, base64-encoded ciphertext.
   *
   * @throws \RuntimeException
   *   If sodium is unavailable or the key is missing or invalid.
   */
  public static function encrypt($plaintext) {
    $key = self::getKey();
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $cipher = sodium_crypto_secretbox((string) $plaintext, $nonce, $key);
    sodium_memzero($key);
    return self::PREFIX . base64_encode($nonce . $cipher);
  }

  /**
   * Decrypts a stored secret.
   *
   * A value without self::PREFIX is treated as a legacy cleartext secret and
   * returned unchanged, so reads keep working before the migration has run.
   *
   * @param string|null $stored
   *   The value read from storage.
   *
   * @return string|null
   *   The raw Razorpay API secret.
   *
   * @throws \RuntimeException
   *   If a prefixed value cannot be decrypted (wrong key or corrupted data).
   */
  public static function decrypt($stored) {
    if (!self::isEncrypted($stored)) {
      return $stored;
    }
    $key = self::getKey();
    $raw = base64_decode(substr($stored, strlen(self::PREFIX)), TRUE);
    if ($raw === FALSE
      || strlen($raw) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
      sodium_memzero($key);
      throw new \RuntimeException('Payment Button secret ciphertext is malformed.');
    }
    $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $cipher = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $plain = sodium_crypto_secretbox_open($cipher, $nonce, $key);
    sodium_memzero($key);
    if ($plain === FALSE) {
      throw new \RuntimeException('Payment Button secret could not be decrypted (wrong key or corrupted data).');
    }
    return $plain;
  }

  /**
   * Reports whether a value was produced by self::encrypt().
   *
   * @param mixed $value
   *   The value to inspect.
   *
   * @return bool
   *   TRUE if the value carries the ciphertext marker.
   */
  public static function isEncrypted($value) {
    return is_string($value) && strpos($value, self::PREFIX) === 0;
  }

  /**
   * Derives the encryption key from the site's hash_salt.
   *
   * @return string
   *   The raw 32-byte key.
   *
   * @throws \RuntimeException
   *   If sodium is unavailable or hash_salt is not configured.
   */
  private static function getKey() {
    if (!function_exists('sodium_crypto_secretbox')) {
      throw new \RuntimeException('The PHP sodium extension is required to store the Razorpay API secret securely.');
    }
    $salt = (string) Settings::get('hash_salt', '');
    if ($salt === '') {
      throw new \RuntimeException('Drupal hash_salt is not configured; the Payment Button encryption key cannot be derived.');
    }
    // Derive a dedicated 256-bit key so hash_salt is never used directly as the
    // encryption key.
    return hash_hkdf('sha256', $salt, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'payment_button_drupal_plugin:key_secret:v1');
  }

}
