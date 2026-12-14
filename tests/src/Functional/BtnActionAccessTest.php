<?php

namespace Drupal\Tests\payment_button_drupal_plugin\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;

/**
 * Tests access control on the payment button activate/deactivate route.
 *
 * Regression coverage for STRIX-17743 (CWE-862): the
 * /btn_action/{id}/{status} route previously required only "access content",
 * accepted GET, and carried no CSRF token, so an unauthenticated visitor could
 * toggle a merchant's live Razorpay payment buttons. The hardened route must
 * reject non-POST methods, deny anonymous and unprivileged users, require a
 * valid CSRF token, and still let an authorised user through with a token.
 *
 * @group payment_button_drupal_plugin
 */
class BtnActionAccessTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   *
   * payment_button_test is a test-only helper (tests/modules) that returns a
   * CSRF-tokenised btn_action URL minted inside the browser session, which the
   * authorised-path test needs because a token minted in the PHPUnit process
   * belongs to a different session and would never validate.
   */
  protected static $modules = ['payment_button_drupal_plugin', 'payment_button_test'];

  /**
   * An arbitrary payment button id for the route parameter.
   *
   * Its real existence is irrelevant: for every denied case access is refused
   * before any Razorpay lookup, and for the allowed case the controller fails
   * closed because no credentials are configured.
   *
   * @var string
   */
  protected $buttonId = 'pl_TESTBUTTON0001';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Mirror a standard Drupal install, where the anonymous role holds
    // 'access content'. That is the only permission the pre-fix route checked,
    // so this is the configuration under which the vulnerability was
    // exploitable. Without it, the testing profile would deny anonymous users
    // for an unrelated reason and the anonymous assertions would not
    // distinguish the fixed route from the broken one.
    $this->grantPermissions(Role::load(RoleInterface::ANONYMOUS_ID), ['access content']);
  }

  /**
   * Returns a btn_action URL (optionally CSRF-tokenised).
   *
   * @param string $status
   *   The current button status carried in the path.
   * @param bool $with_token
   *   When TRUE, the URL is minted inside the browser session via the test
   *   helper module so its ?token= query parameter validates for this session.
   *   When FALSE, a plain URL without a token is returned.
   *
   * @return string
   *   An absolute URL.
   */
  protected function btnActionUrl($status, $with_token) {
    $path = '/btn_action/' . $this->buttonId . '/' . $status;
    if ($with_token) {
      // The helper endpoint runs inside the browser session and returns a CSRF
      // token that validates for that session.
      $token = trim($this->drupalGet('/payment-button-test/btn-action-token/' . $this->buttonId . '/' . $status));
      return $this->buildUrl($path, ['query' => ['token' => $token]]);
    }
    return $this->buildUrl($path);
  }

  /**
   * Posts to a URL with the test browser's session, without following
   * redirects, and returns the raw HTTP status code.
   *
   * @param string $url
   *   An absolute URL to POST to.
   *
   * @return int
   *   The HTTP status code of the immediate response.
   */
  protected function rawPost($url) {
    $client = $this->getSession()->getDriver()->getClient();
    $client->followRedirects(FALSE);
    $client->request('POST', $url);
    $code = $client->getInternalResponse()->getStatusCode();
    $client->followRedirects(TRUE);
    return $code;
  }

  /**
   * A GET request (the original attack vector) must not be accepted.
   */
  public function testGetIsRejected() {
    // The route now accepts POST only, so a GET must never reach the
    // controller. Depending on access-check ordering Drupal returns either
    // 405 (method not allowed) or 403 (forbidden); it must never be a 2xx/3xx
    // that would indicate the toggle ran.
    $this->drupalGet('/btn_action/' . $this->buttonId . '/active');
    $code = $this->getSession()->getStatusCode();
    $this->assertContains($code, [403, 405], "Anonymous GET to btn_action was rejected (got HTTP $code).");
  }

  /**
   * An anonymous POST must be denied by the permission check.
   */
  public function testAnonymousPostIsForbidden() {
    // Even with a (session-mismatched) token query present, the permission
    // check denies an anonymous visitor first.
    $code = $this->rawPost($this->buildUrl('/btn_action/' . $this->buttonId . '/active', ['query' => ['token' => 'anything']]));
    $this->assertSame(403, $code, 'Anonymous POST to btn_action is forbidden.');
  }

  /**
   * An authenticated user without the admin permission must be denied.
   */
  public function testUnprivilegedUserIsForbidden() {
    $this->drupalLogin($this->drupalCreateUser(['access content']));
    // A valid token for this session is not enough: the permission check denies
    // a user who lacks 'administer site configuration'.
    $code = $this->rawPost($this->btnActionUrl('active', TRUE));
    $this->assertSame(403, $code, 'Unprivileged authenticated POST to btn_action is forbidden.');
  }

  /**
   * A privileged user POSTing without a CSRF token must be denied.
   */
  public function testPrivilegedUserWithoutTokenIsForbidden() {
    $this->drupalLogin($this->drupalCreateUser(['administer site configuration']));
    // Deliberately omit the ?token= query parameter.
    $code = $this->rawPost($this->btnActionUrl('active', FALSE));
    $this->assertSame(403, $code, 'Privileged POST without a CSRF token is forbidden.');
  }

  /**
   * A privileged user POSTing with a valid CSRF token is allowed through to
   * the controller (which, with no credentials configured, fails closed and
   * redirects rather than returning 403).
   */
  public function testPrivilegedUserWithTokenIsAllowed() {
    // 'access content' is needed only to reach the test helper that mints the
    // token; 'administer site configuration' is what the route itself requires.
    $this->drupalLogin($this->drupalCreateUser(['administer site configuration', 'access content']));
    $code = $this->rawPost($this->btnActionUrl('active', TRUE));
    $this->assertNotSame(403, $code, 'Privileged POST with a valid CSRF token is not forbidden.');
    $this->assertNotSame(405, $code, 'Privileged POST with a valid CSRF token is accepted as a POST.');
    // The controller issues a RedirectResponse back to the button view page.
    $this->assertContains($code, [301, 302, 303, 307, 308], "Authorised POST reached the controller and redirected (got HTTP $code).");
  }

}
