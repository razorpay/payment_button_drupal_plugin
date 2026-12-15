<?php

namespace Drupal\Tests\payment_button_drupal_plugin\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;

/**
 * Tests access control on the payment button read and settings routes.
 *
 * Regression coverage for STRIX-17784 (CWE-862, unauthenticated disclosure of
 * merchant sales/revenue data) and STRIX-17726 (CWE-862, missing authorization
 * on the payment_setting form allowing unauthenticated database writes). All
 * four routes previously required only "access content", which the anonymous
 * role holds in a standard Drupal install, so an unauthenticated visitor could
 * read a merchant's Razorpay sales data and write credential rows. The hardened
 * routes must deny anonymous and unprivileged users, and still let an authorised
 * administrator through.
 *
 * @group payment_button_drupal_plugin
 */
class RouteAccessTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['payment_button_drupal_plugin'];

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
   * The paths guarded by STRIX-17784 / STRIX-17726, keyed by a readable label.
   *
   * @var string[]
   */
  protected function guardedPaths() {
    return [
      'button_json' => '/button_json',
      'payment_buttons' => '/payment_buttons',
      'button_view_page' => '/button_view_page/' . $this->buttonId,
      'payment_setting' => '/payment_setting',
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Mirror a standard Drupal install, where the anonymous role holds
    // 'access content'. That is the only permission the pre-fix routes checked,
    // so this is the configuration under which the vulnerability was
    // exploitable. Without it, the testing profile would deny anonymous users
    // for an unrelated reason and the anonymous assertions would not
    // distinguish the fixed routes from the broken ones.
    $this->grantPermissions(Role::load(RoleInterface::ANONYMOUS_ID), ['access content']);
  }

  /**
   * An anonymous visitor must be denied on every guarded route.
   */
  public function testAnonymousIsForbidden() {
    foreach ($this->guardedPaths() as $label => $path) {
      $this->drupalGet($path);
      $code = $this->getSession()->getStatusCode();
      $this->assertSame(403, $code, "Anonymous GET to $label ($path) is forbidden (got HTTP $code).");
    }
  }

  /**
   * An authenticated user without the admin permission must be denied.
   */
  public function testUnprivilegedUserIsForbidden() {
    $this->drupalLogin($this->drupalCreateUser(['access content']));
    foreach ($this->guardedPaths() as $label => $path) {
      $this->drupalGet($path);
      $code = $this->getSession()->getStatusCode();
      $this->assertSame(403, $code, "Unprivileged GET to $label ($path) is forbidden (got HTTP $code).");
    }
  }

  /**
   * A privileged administrator is granted access to every guarded route.
   *
   * This asserts the authorization decision itself via the access manager,
   * rather than rendering each controller, so the check is not entangled with
   * controller-body behaviour (e.g. the empty-state rendering of the Razorpay
   * list/view pages when no API credentials are configured). The route map is:
   *   - content             -> /button_json
   *   - razorpay_buttons_page -> /payment_buttons
   *   - button_page         -> /button_view_page/{id}
   *   - payment_setting     -> /payment_setting
   */
  public function testPrivilegedUserIsGranted() {
    $admin = $this->drupalCreateUser(['administer site configuration']);
    $access_manager = $this->container->get('access_manager');
    $routes = [
      'payment_button_drupal_plugin.content' => [],
      'payment_button_drupal_plugin.razorpay_buttons_page' => [],
      'payment_button_drupal_plugin.button_page' => ['id' => $this->buttonId],
      'payment_button_drupal_plugin.payment_setting' => [],
    ];
    // A user without the admin permission, to prove the grant assertion is
    // meaningful: checkNamedRoute must discriminate, not blanket-allow.
    $unprivileged = $this->drupalCreateUser(['access content']);
    foreach ($routes as $name => $params) {
      $this->assertTrue(
        $access_manager->checkNamedRoute($name, $params, $admin),
        "Administrator is granted access to $name."
      );
      $this->assertFalse(
        $access_manager->checkNamedRoute($name, $params, $unprivileged),
        "A user without 'administer site configuration' is denied $name."
      );
    }
  }

  /**
   * An administrator actually receives a working page on a guarded route.
   *
   * The payment_setting form renders without touching the Razorpay API, so it
   * is a clean end-to-end proof that the tightened permission does not lock the
   * legitimate administrator out.
   */
  public function testPrivilegedUserReachesSettingsPage() {
    $this->drupalLogin($this->drupalCreateUser(['administer site configuration']));
    $this->drupalGet('/payment_setting');
    $code = $this->getSession()->getStatusCode();
    $this->assertSame(200, $code, "Administrator GET to /payment_setting renders (got HTTP $code).");
  }

}
