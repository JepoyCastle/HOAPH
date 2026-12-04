<?php
declare(strict_types=1);

/**
 * tests/test_pricing_copy.php  (HOAPH-PRICING 2/3)
 *
 * The price is PHP 5.00 per property per month, with a 14-day free trial. This test keeps every page
 * a visitor or customer reads in step with that: no leftover flat fee, tier, discount or promo wording
 * anywhere, and the new wording where it matters. It also pins the Terms/Privacy version constants to
 * the effective dates printed on those pages, so a copy change cannot ship without a version bump.
 *
 * Run:  php tests/test_pricing_copy.php        (no database, no network)
 */

$root = dirname(__DIR__);
$run = $passed = 0;
$failures = [];
function check(bool $cond, string $label, string $detail = ''): void {
    global $run, $passed, $failures;
    $run++;
    if ($cond) {
        $passed++;
        echo "  ✓ $label\n";
        return;
    }
    $failures[] = $label . ($detail !== '' ? " — $detail" : '');
    echo "  ✗ $label" . ($detail !== '' ? " — $detail" : '') . "\n";
}
function read(string $path): string {
    global $root;
    $full = $root . '/' . $path;
    return is_file($full) ? (string) file_get_contents($full) : '';
}

// Every page a visitor can read, plus the screens that show prices or plan names.
$pages = array_map(fn ($p) => basename($p), glob($root . '/*.html') ?: []);
$surfaces = array_merge(
    $pages,
    ['js/saas_app.js', 'js/saas_wizard.js', 'js/admin_tools.js', 'app/js/modules/settings.js', 'app/js/modules/properties.js'],
);

echo "── 1. Old pricing language is gone from every surface\n";
$forbidden = [
    '₱349', '349/month', '₱0.70', 'first 500', 'MOST POPULAR', 'lock in your rate', 'extend access by 15',
    'Subscribing adds +15', 'Subscribe adds +15', 'SWITCH2HOAPH', 'per extra property', '₱4 per property',
    'Upgrade your plan', 'Save 20%', 'Save ₱17,250', '999,999 is the system maximum',
    'Quarterly billing saves', 'annual billing saves',
];
foreach ($surfaces as $file) {
    $text = read($file);
    if ($text === '') {
        check(false, "1.0 $file is readable");
        continue;
    }
    $hits = array_values(array_filter($forbidden, fn ($s) => stripos($text, $s) !== false));
    check($hits === [], "1.1 $file has no old pricing wording", implode(' | ', $hits));
}
$wizard = read('js/saas_wizard.js');
check(!preg_match("/planLabels\s*=|fPlanLabels\s*=|label.*'Starter'/", $wizard), '1.2 the wizard has no Starter/Professional/Enterprise badges');
check(!str_contains($wizard, 'Professional</span>') && !str_contains($wizard, 'Enterprise</span>'), '1.3 the wizard no longer marks modules with plan tiers');
check(!preg_match('/invitation(s) sent|will receive an invite|will be invited|automatically invited/', $wizard), '1.4 the wizard does not claim invitation emails are sent (launch creates accounts; people set their own password)');

echo "\n── 2. The new price is on the pages that sell\n";
$index   = read('index.html');
$pricing = read('pricing.html');
foreach (['index.html' => $index, 'pricing.html' => $pricing] as $name => $text) {
    check(str_contains($text, '₱5 per property'), "2.1 $name says ₱5 per property");
    check(stripos($text, '14-day free trial') !== false, "2.2 $name says 14-day free trial");
    check(stripos($text, 'no credit card') !== false, "2.3 $name says no credit card");
}
check(str_contains($pricing, '₱1,000'), '2.4 pricing.html gives the 200-lot example: ₱1,000 a month');
check(str_contains($pricing, 'id="comm-prop-count">200<') && str_contains($pricing, 'value="200"'), '2.5 the calculator opens on 200 properties');
check(str_contains($pricing, 'id="comm-monthly">₱1,000<') && str_contains($pricing, 'id="comm-effrate">5.00<'), '2.6 ...showing ₱1,000 and 5.00 a property before any script runs');
check(str_contains($pricing, 'PRICE_PER_PROPERTY = 5;') && !str_contains($pricing, 'FLAT_BASE_FEE') && !str_contains($pricing, 'TAIL_TIERS'), '2.7 the calculator script is flat 5 x count, no tiers');
check(!str_contains($pricing, 'id="comm-annual"'), '2.8 no annual price box');
check(!preg_match('/Migration Promo|Switching from another platform\?/', $pricing), '2.9 no migration promo section');
check(!preg_match('/Return on Investment|The Math Makes Sense/', $pricing), '2.10 the ROI table (built on the old price) is gone');
check(str_contains($index, 'How much does HOA PH cost?') && str_contains($index, 'id="faq-cost"'), '2.11 index.html has the "How much does HOA PH cost?" FAQ');
check(str_contains($index, 'href="/#register" class="btn btn-primary-custom btn-lg">Start 14-day free trial'), '2.12 the hero has a "Start 14-day free trial" button');
$saas = read('js/saas_app.js');
check(str_contains($saas, 'Start your 14-day free trial. No credit card required.'), '2.13 the register page subtitle matches');
check(str_contains(read('roadmap.html'), 'Subscription Checkout (QR Ph)'), '2.14 roadmap item 59 describes QR Ph checkout, not card-on-file');

echo "\n── 3. Terms and Privacy match the price, and their versions track their dates\n";
$terms   = read('terms.html');
$privacy = read('privacy.html');
check(str_contains($terms, '₱5 per property per month'), '3.1 Terms §3 states ₱5 per property per month');
check(str_contains($terms, 'no minimum fee') && str_contains($terms, 'no limit on the number of properties'), '3.2 ...with no minimum and no cap');
check(str_contains($terms, 'by QR Ph') && !str_contains($terms, 'credit/debit cards'), '3.3 payment is QR Ph (the only live method)');
check(str_contains($terms, 'within 15 days after the trial ends'), '3.4 the 15-day grace after the trial is stated');
check(!str_contains($terms, 'annual') && !str_contains($terms, '20% discount'), '3.5 no annual plan or discount');
check(str_contains($privacy, 'Google (Gmail)'), '3.6 Privacy lists Google (Gmail SMTP) as the email processor');
check(str_contains($privacy, 'IP address and browser (user agent)') && str_contains($privacy, 'one-way hashes'), '3.7 Privacy covers the consent record and the hashed rate-limit data');

preg_match('/Effective Date: ([A-Za-z]+) (\d+), (\d{4})/', $terms, $t);
preg_match('/Effective Date: ([A-Za-z]+) (\d+), (\d{4})/', $privacy, $p);
$months = ['January' => 1, 'February' => 2, 'March' => 3, 'April' => 4, 'May' => 5, 'June' => 6, 'July' => 7, 'August' => 8, 'September' => 9, 'October' => 10, 'November' => 11, 'December' => 12];
$ver = fn (array $m) => $m ? sprintf('%d.%02d', (int) $m[3], $months[$m[1]] ?? 0) : '';
$auth   = read('php/modules/saas_auth.php');
$wizphp = read('php/modules/saas_wizard.php');
preg_match("/const SAAS_TERMS_VERSION\s*=\s*'([^']+)'/", $auth, $tv);
preg_match("/const SAAS_PRIVACY_VERSION\s*=\s*'([^']+)'/", $auth, $pv);
preg_match("/const SAAS_WIZARD_TERMS_VERSION\s*=\s*'([^']+)'/", $wizphp, $wv);
preg_match("/wiz\.termsVersion \|\| '([^']+)'/", $wizard, $wj);
check(($tv[1] ?? '') === $ver($t), '3.8 SAAS_TERMS_VERSION matches the Terms effective date', ($tv[1] ?? '?') . ' vs ' . $ver($t));
check(($pv[1] ?? '') === $ver($p), '3.9 SAAS_PRIVACY_VERSION matches the Privacy effective date', ($pv[1] ?? '?') . ' vs ' . $ver($p));
check(($wv[1] ?? '') === ($tv[1] ?? 'x'), '3.10 the wizard step-10 terms version matches the sign-up one', ($wv[1] ?? '?') . ' vs ' . ($tv[1] ?? '?'));
check(($wj[1] ?? '') === ($tv[1] ?? 'x'), '3.11 the wizard JS fallback matches too', ($wj[1] ?? '?') . ' vs ' . ($tv[1] ?? '?'));

echo "\n── 4. The tenant app does not push anyone to upgrade a plan that does not exist\n";
foreach (['app/php/modules/properties.php', 'app/php/modules/settings.php', 'app/js/modules/properties.js'] as $f) {
    $text = read($f);
    check(!preg_match('/upgrade your plan|upgrade to (professional|enterprise)/i', $text), "4.1 $f does not say \"upgrade your plan\"");
}
check(preg_match("/hoaph-sw-v4-(\d{8})[a-z]/", read('app/sw.js'), $sw) === 1 && preg_match("/sw\.js\?v=(\d{8})[a-z]/", read('app/js/app.js'), $reg) === 1 && ($sw[1] ?? '') === ($reg[1] ?? 'x'),
    '4.2 the service worker version and its registration were bumped together');

echo "\nResults: $passed/$run passed\n";
if ($failures) {
    echo "\nFailures:\n";
    foreach ($failures as $f) {
        echo "  ✗ $f\n";
    }
    exit(1);
}
