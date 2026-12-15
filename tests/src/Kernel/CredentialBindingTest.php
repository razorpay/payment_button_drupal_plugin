<?php

namespace Drupal\Tests\payment_button_drupal_plugin\Kernel;

use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Session\UserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\payment_button_drupal_plugin\Controller\Payment;
use Drupal\payment_button_drupal_plugin\Exception\RazorpayCredentialsUnavailableException;
use Drupal\payment_button_drupal_plugin\SecretCrypto;
use Razorpay\Api\Api;

/**
 * Tests that Razorpay credentials are bound to the authenticated caller.
 *
 * Regression coverage for STRIX-17755 (CWE-863, confused deputy):
 * Payment::get_razorpay_api_instance() previously read a hard-coded
 * user_id = 1, so every caller operated with the site administrator's Razorpay
 * keys regardless of who they were, and per-user keys saved by any other
 * account were never read. The fix reads the current user's own credential row
 * and fails closed (throws, so callers route it through reportApiFailure())
 * when the caller is anonymous or has no usable credentials, instead of
 * falling back to another account's keys.
 *
 * Which credential row was loaded is observed by reading the private $key and
 * $secret the method sets before constructing the Razorpay Api client. The
 * tests make no outbound HTTP call: constructing the Api client only stores the
 * credentials, and every failure path throws before an Api is built.
 *
 * @group payment_button_drupal_plugin
 *
 * @coversDefaultClass \Drupal\payment_button_drupal_plugin\Controller\Payment
 */
class CredentialBindingTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'payment_button_drupal_plugin'];

  /**
   * Key id configured for the site administrator (uid 1).
   */
  const ADMIN_KEY = 'rzp_test_ADMINKEY_UID1';

  /**
   * Secret configured for the site administrator (uid 1).
   */
  const ADMIN_SECRET = 'ADMIN_SECRET_UID1';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The module declares the user_auth table in its hook_schema().
    $this->installSchema('payment_button_drupal_plugin', ['user_auth']);
  }

  /**
   * Inserts a credential row, encrypting the secret as production does.
   *
   * @param int|string $user_id
   *   The owning user id.
   * @param string $key_id
   *   The Razorpay key id.
   * @param string $secret
   *   The plaintext Razorpay secret; stored encrypted via SecretCrypto.
   */
  protected function seedCredential($user_id, $key_id, $secret): void {
    $this->seedRawCredential($user_id, $key_id, SecretCrypto::encrypt($secret));
  }

  /**
   * Inserts a credential row with the key_secret column written verbatim.
   *
   * Used to stage legacy cleartext secrets and deliberately corrupt ciphertext,
   * which must not be passed through SecretCrypto::encrypt().
   *
   * @param int|string $user_id
   *   The owning user id.
   * @param string $key_id
   *   The Razorpay key id.
   * @param string $key_secret_stored
   *   The exact bytes to store in the key_secret column.
   */
  protected function seedRawCredential($user_id, $key_id, $key_secret_stored): void {
    \Drupal::database()->insert('user_auth')->fields([
      'user_id' => $user_id,
      'key_id' => $key_id,
      'key_secret' => $key_secret_stored,
    ])->execute();
  }

  /**
   * Seeds the administrator's (uid 1) credentials.
   */
  protected function seedAdminCredential(): void {
    $this->seedCredential(1, self::ADMIN_KEY, self::ADMIN_SECRET);
  }

  /**
   * Makes a given account the current user.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account to switch to.
   */
  protected function actAs($account): void {
    $this->container->get('current_user')->setAccount($account);
  }

  /**
   * Reads a private property the controller set during the credential lookup.
   *
   * @param \Drupal\payment_button_drupal_plugin\Controller\Payment $payment
   *   The controller whose credential lookup has run.
   * @param string $name
   *   The property name ('key' or 'secret').
   *
   * @return mixed
   *   The property value.
   */
  protected function readProperty(Payment $payment, string $name) {
    $property = new \ReflectionProperty(Payment::class, $name);
    $property->setAccessible(TRUE);
    return $property->getValue($payment);
  }

  /**
   * The current user's own credential is used, not the administrator's.
   *
   * @covers ::get_razorpay_api_instance
   */
  public function testCredentialIsBoundToCurrentUser(): void {
    $this->seedAdminCredential();
    $this->seedCredential(42, 'rzp_test_USERKEY_UID42', 'user42_secret');

    $this->actAs(new UserSession(['uid' => 42]));

    $payment = new Payment();
    $api = $payment->get_razorpay_api_instance();

    $this->assertInstanceOf(Api::class, $api, 'A Razorpay Api client is returned for a user with configured credentials.');
    // Before the fix both of these would have been the administrator's values.
    $this->assertSame('rzp_test_USERKEY_UID42', $this->readProperty($payment, 'key'), 'The caller\'s own key id is loaded, not the administrator\'s.');
    $this->assertSame('user42_secret', $this->readProperty($payment, 'secret'), 'The caller\'s own secret is loaded, not the administrator\'s.');
    $this->assertNotSame(self::ADMIN_KEY, $this->readProperty($payment, 'key'), 'The administrator key is never used for a non-administrator caller.');
  }

  /**
   * The administrator (uid 1) still receives the administrator's own keys.
   *
   * @covers ::get_razorpay_api_instance
   */
  public function testAdministratorGetsOwnCredential(): void {
    $this->seedAdminCredential();

    $this->actAs(new UserSession(['uid' => 1]));

    $payment = new Payment();
    $api = $payment->get_razorpay_api_instance();

    $this->assertInstanceOf(Api::class, $api);
    $this->assertSame(self::ADMIN_KEY, $this->readProperty($payment, 'key'));
    $this->assertSame(self::ADMIN_SECRET, $this->readProperty($payment, 'secret'));
  }

  /**
   * Two users with distinct keys are isolated from one another, both ways.
   *
   * @covers ::get_razorpay_api_instance
   */
  public function testCredentialsAreIsolatedBetweenUsers(): void {
    $this->seedCredential(1, self::ADMIN_KEY, self::ADMIN_SECRET);
    $this->seedCredential(42, 'rzp_test_USERKEY_UID42', 'user42_secret');

    $this->actAs(new UserSession(['uid' => 42]));
    $as_user = new Payment();
    $as_user->get_razorpay_api_instance();
    $this->assertSame('rzp_test_USERKEY_UID42', $this->readProperty($as_user, 'key'));

    $this->actAs(new UserSession(['uid' => 1]));
    $as_admin = new Payment();
    $as_admin->get_razorpay_api_instance();
    $this->assertSame(self::ADMIN_KEY, $this->readProperty($as_admin, 'key'));
  }

  /**
   * An anonymous caller fails closed instead of using any stored credential.
   *
   * @covers ::get_razorpay_api_instance
   */
  public function testAnonymousCallerFailsClosed(): void {
    // The administrator's keys exist and would have been served pre-fix.
    $this->seedAdminCredential();

    $this->actAs(new AnonymousUserSession());

    $this->expectException(RazorpayCredentialsUnavailableException::class);
    (new Payment())->get_razorpay_api_instance();
  }

  /**
   * An authenticated caller with no credential row fails closed (no fallback).
   *
   * @covers ::get_razorpay_api_instance
   */
  public function testAuthenticatedCallerWithoutCredentialFailsClosed(): void {
    // The administrator has keys; the current user (uid 7) does not.
    $this->seedAdminCredential();

    $this->actAs(new UserSession(['uid' => 7]));

    $this->expectException(RazorpayCredentialsUnavailableException::class);
    (new Payment())->get_razorpay_api_instance();
  }

  /**
   * A row whose secret decrypts to empty is treated as unconfigured.
   *
   * @covers ::get_razorpay_api_instance
   */
  public function testEmptySecretFailsClosed(): void {
    $this->seedCredential(42, 'rzp_test_USERKEY_UID42', '');

    $this->actAs(new UserSession(['uid' => 42]));

    $this->expectException(RazorpayCredentialsUnavailableException::class);
    (new Payment())->get_razorpay_api_instance();
  }

  /**
   * A row with an empty key id is treated as unconfigured.
   *
   * @covers ::get_razorpay_api_instance
   */
  public function testEmptyKeyIdFailsClosed(): void {
    $this->seedCredential(42, '', 'user42_secret');

    $this->actAs(new UserSession(['uid' => 42]));

    $this->expectException(RazorpayCredentialsUnavailableException::class);
    (new Payment())->get_razorpay_api_instance();
  }

  /**
   * An undecryptable stored secret fails closed rather than crashing.
   *
   * A value carrying the ciphertext marker but with a corrupt payload makes
   * SecretCrypto::decrypt() throw; the controller must surface that as the
   * credentials-unavailable exception, not an unhandled error.
   *
   * @covers ::get_razorpay_api_instance
   */
  public function testUndecryptableSecretFailsClosed(): void {
    // Marked as ciphertext but too short to be a valid nonce + MAC.
    $corrupt = SecretCrypto::PREFIX . base64_encode('too-short');
    $this->seedRawCredential(42, 'rzp_test_USERKEY_UID42', $corrupt);

    $this->actAs(new UserSession(['uid' => 42]));

    $this->expectException(RazorpayCredentialsUnavailableException::class);
    (new Payment())->get_razorpay_api_instance();
  }

  /**
   * A legacy cleartext secret (pre-encryption migration) still works.
   *
   * SecretCrypto::decrypt() returns an unmarked value unchanged, so a secret
   * stored before the at-rest encryption migration must continue to load and be
   * bound to its own user.
   *
   * @covers ::get_razorpay_api_instance
   */
  public function testLegacyCleartextSecretIsUsable(): void {
    $this->seedRawCredential(42, 'rzp_test_USERKEY_UID42', 'legacy_cleartext_secret');

    $this->actAs(new UserSession(['uid' => 42]));

    $payment = new Payment();
    $api = $payment->get_razorpay_api_instance();

    $this->assertInstanceOf(Api::class, $api);
    $this->assertSame('rzp_test_USERKEY_UID42', $this->readProperty($payment, 'key'));
    $this->assertSame('legacy_cleartext_secret', $this->readProperty($payment, 'secret'));
  }

}
