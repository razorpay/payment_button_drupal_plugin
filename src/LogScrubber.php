<?php

namespace Drupal\payment_button_drupal_plugin;

/**
 * Removes credentials from diagnostic values before they reach a logger.
 */
final class LogScrubber {

  /**
   * Scrubs strings and structured log context recursively.
   *
   * @param mixed $value
   *   A diagnostic value.
   *
   * @return mixed
   *   The value with credential fields redacted.
   */
  public static function scrub($value) {
    if (is_array($value)) {
      foreach ($value as $key => $item) {
        if (is_string($key) && preg_match('/(?:^|_)AUTHORIZATION$|(?:^|_)(?:SECRET|PASSWORD)$/i', $key)) {
          $value[$key] = '[REDACTED]';
        }
        else {
          $value[$key] = self::scrub($item);
        }
      }
      return $value;
    }

    if (is_string($value)) {
      // Cover common header and key/value representations in exception text.
      $value = preg_replace('/(\bAuthorization\s*[:=]\s*)[^\r\n,;]+/i', '$1[REDACTED]', $value);
      return preg_replace('/(\b[A-Za-z0-9_]*(?:_SECRET|_PASSWORD)\s*[:=]\s*)(?:"[^"]*"|\'[^\']*\'|[^\s,;]+)/i', '$1[REDACTED]', $value);
    }

    // Do not allow an arbitrary object to be stringified by a logger.
    return is_object($value) ? '[REDACTED]' : $value;
  }

}
