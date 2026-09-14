<?php
declare(strict_types=1);

/**
 * Compatibility shim. Canonical PDF generators live in modules/pdf_generators.php
 * so officer API and portal_api cannot drift.
 */
require_once __DIR__ . '/modules/pdf_generators.php';
