<?php

namespace Drupal\payment_button_drupal_plugin\Exception;

/**
 * Thrown when usable Razorpay API credentials cannot be loaded.
 *
 * Raised when no key/secret is configured, or when the stored secret cannot be
 * decrypted (e.g. changed hash_salt, missing sodium, restored backup, corrupted
 * ciphertext). It extends \Exception so the controller's existing
 * catch (\Exception) handlers route it through reportApiFailure(), instead of a
 * later \Error (calling a method on a non-Api return value) surfacing as a
 * fatal 500.
 */
class RazorpayCredentialsUnavailableException extends \Exception {
}
