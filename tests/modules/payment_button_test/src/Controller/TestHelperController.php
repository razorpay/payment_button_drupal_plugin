<?php

namespace Drupal\payment_button_test\Controller;

use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Test-only helper controller.
 *
 * Returns a CSRF token for the hardened btn_action route, computed inside the
 * test browser's own session. This lets a functional test exercise the
 * authorised path with a token that validates for that session.
 *
 * The token is generated directly with the csrf_token service (rather than by
 * building the URL) because the outbound CSRF route processor emits a
 * render-time placeholder, not a usable token, when a URL is cast to a string
 * outside the render pipeline. The value passed here, "btn_action/{id}/{status}",
 * is exactly the internal path that \Drupal\Core\Access\CsrfAccessCheck
 * validates the token against.
 */
class TestHelperController extends ControllerBase {

  /**
   * Returns the CSRF token for the btn_action route as plain text.
   *
   * @param string $id
   *   The payment button id.
   * @param string $status
   *   The current button status.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   The token string as the response body.
   */
  public function btnActionToken($id, $status) {
    $token = \Drupal::csrfToken()->get('btn_action/' . $id . '/' . $status);
    return new Response($token, 200, ['Content-Type' => 'text/plain']);
  }

}
