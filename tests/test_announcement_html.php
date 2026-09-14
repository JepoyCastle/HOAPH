<?php
declare(strict_types=1);

require_once __DIR__ . '/test_bootstrap.php';
require_once __DIR__ . '/../app/php/modules/helpers.php';

$clean = hoa_sanitize_rich_html('<p>Hello <strong>board</strong></p>');
assert_contains('<p>Hello <strong>board</strong></p>', $clean, 'keeps basic markup');

$xss = hoa_sanitize_rich_html('<p>Hi<script>alert(1)</script></p><img src=x onerror="alert(2)">');
assert_false(str_contains($xss, '<script'), 'strips script tags');
assert_false(str_contains($xss, 'onerror'), 'strips onerror');

$jsUrl = hoa_sanitize_rich_html('<a href="javascript:alert(1)">x</a>');
assert_false(str_contains(strtolower($jsUrl), 'javascript:'), 'blocks javascript: URLs');

echo "Announcement HTML sanitizer checks passed.\n";
