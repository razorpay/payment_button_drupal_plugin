<?php

namespace Drupal\Tests\payment_button_drupal_plugin\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;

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
   */
  public function testPrivilegedUserReachesSettingsPage() {
    $this->drupalLogin($this->drupalCreateUser(['administer site configuration']));
    $this->drupalGet('/payment_setting');
    $code = $this->getSession()->getStatusCode();
    $this->assertSame(200, $code, "Administrator GET to /payment_setting renders (got HTTP $code).");
  }

}
