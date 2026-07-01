<?php
declare(strict_types=1);

/**
 * Subscriber registry — loaded once at boot from api.php.
 *
 * Each subscriber file is responsible for registering its own listeners
 * via EventBus::on(). Files MUST be pure registration code; they MUST NOT
 * perform any DB work at load time. Subscribers MUST be re-entrant and
 * idempotent (at-least-once delivery).
 */

require_once __DIR__ . '/modules/subscribers/accounting_subscribers.php';
require_once __DIR__ . '/modules/subscribers/arrears_subscribers.php';
