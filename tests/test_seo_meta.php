<?php
declare(strict_types=1);

/**
 * tests/test_seo_meta.php  (HOAPH-SEO)
 *
 * Every public marketing page must carry its own title, description, canonical URL, share card, icons and
 * valid JSON-LD; sitemap.xml and robots.txt must agree with the pages on disk; and the generated head block
 * must be exactly what scripts/build_seo.py would write (so nobody hand-edits it into drift).
 *
 * Run:  php tests/test_seo_meta.php        (no database, no network)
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

$pages = array_map('basename', glob($root . '/*.html') ?: []);
sort($pages);
check(count($pages) >= 14, '0.1 the marketing pages are found', 'found ' . count($pages));

$titles = [];
$descs = [];
$canon = [];
$noindex = [];
echo "── 1. Each page's head\n";
foreach ($pages as $f) {
    $src = read($f);
    $hasBlock = str_contains($src, '<!-- seo:start -->') && str_contains($src, '<!-- seo:end -->');
    check($hasBlock, "1.0 $f has the generated SEO block");
    if (!$hasBlock) {
        continue;
    }
    check(preg_match('/<title>(.*?)<\/title>/s', $src, $m) === 1, "1.1 $f has a title");
    $title = html_entity_decode(trim($m[1] ?? ''), ENT_QUOTES);
    $len = mb_strlen($title);
    check($len >= 15 && $len <= 70, "1.2 $f title is 15-70 characters", "$len: $title");
    $titles[$title][] = $f;

    check(preg_match('/<meta name="description" content="([^"]*)"/', $src, $m) === 1, "1.3 $f has a description");
    $desc = html_entity_decode($m[1] ?? '', ENT_QUOTES);
    $dl = mb_strlen($desc);
    check($dl >= 60 && $dl <= 175, "1.4 $f description is 60-175 characters", (string) $dl);
    $descs[$desc][] = $f;

    check(preg_match('/<link rel="canonical" href="([^"]+)"/', $src, $m) === 1, "1.5 $f has a canonical URL");
    $c = $m[1] ?? '';
    $canon[$f] = $c;
    $expect = $f === 'index.html' ? 'https://hoaph.site/' : 'https://hoaph.site/' . $f;
    check($c === $expect, "1.6 $f canonical is its own absolute URL", "$c vs $expect");

    foreach (['og:title', 'og:description', 'og:url', 'og:image', 'og:image:width', 'og:image:height', 'og:image:alt', 'og:type', 'og:site_name'] as $p) {
        check(str_contains($src, "property=\"$p\""), "1.7 $f has $p");
    }
    foreach (['twitter:card', 'twitter:title', 'twitter:description', 'twitter:image'] as $p) {
        check(str_contains($src, "name=\"$p\""), "1.8 $f has $p");
    }
    check(preg_match('/<meta property="og:url" content="([^"]+)"/', $src, $m) === 1 && ($m[1] ?? '') === $c, "1.9 $f og:url matches the canonical");
    foreach (['/favicon.ico', '/img/brand/favicon-32x32.png', '/img/brand/favicon-16x16.png', '/img/brand/apple-touch-icon.png'] as $icon) {
        check(str_contains($src, 'href="' . $icon . '"') && is_file($root . $icon), "1.10 $f links $icon and the file exists");
    }
    if (preg_match('/<meta name="robots" content="([^"]+)"/', $src, $m) === 1 && str_contains($m[1], 'noindex')) {
        $noindex[] = $f;
    }

    // JSON-LD parses and has no invented ratings.
    check(preg_match('/<script type="application\/ld\+json">(.*?)<\/script>/s', $src, $m) === 1, "1.11 $f has JSON-LD");
    $json = json_decode(str_replace('<\/', '</', $m[1] ?? ''), true);
    check(is_array($json) && ($json['@context'] ?? '') === 'https://schema.org' && !empty($json['@graph']), "1.12 $f JSON-LD parses");
    $raw = (string) ($m[1] ?? '');
    check(!str_contains($raw, 'aggregateRating') && !str_contains($raw, '"review"') && !str_contains($raw, 'ratingValue'), "1.13 $f JSON-LD claims no ratings or reviews");
    // FAQPage mirrors the visible accordion exactly.
    $acc = preg_match_all('/<button[^>]*accordion-button/', $src);
    $faq = 0;
    foreach (($json['@graph'] ?? []) as $node) {
        if (($node['@type'] ?? '') === 'FAQPage') {
            $faq = count($node['mainEntity'] ?? []);
        }
    }
    check($faq === (int) $acc, "1.14 $f FAQPage has one entry per visible question", "faq=$faq visible=$acc");
}

echo "\n── 2. Titles and descriptions are unique\n";
foreach ($titles as $t => $files) {
    check(count($files) === 1, '2.1 title is unique: ' . $t, implode(', ', $files));
}
foreach ($descs as $d => $files) {
    check(count($files) === 1, '2.2 description is unique: ' . mb_substr($d, 0, 40), implode(', ', $files));
}

echo "\n── 3. Home page structured data\n";
$home = read('index.html');
preg_match('/<script type="application\/ld\+json">(.*?)<\/script>/s', $home, $m);
$j = json_decode(str_replace('<\/', '</', $m[1] ?? ''), true);
$types = array_map(fn ($n) => $n['@type'] ?? '', $j['@graph'] ?? []);
check(in_array('Organization', $types, true) && in_array('WebSite', $types, true) && in_array('SoftwareApplication', $types, true), '3.1 home has Organization, WebSite and SoftwareApplication');
$sw = array_values(array_filter($j['@graph'] ?? [], fn ($n) => ($n['@type'] ?? '') === 'SoftwareApplication'))[0] ?? [];
check(($sw['offers']['price'] ?? '') === '5.00' && ($sw['offers']['priceCurrency'] ?? '') === 'PHP', '3.2 the stated offer is 5.00 PHP (per property per month)');

echo "\n── 4. Share card, sitemap and robots\n";
$og = $root . '/img/og/hoaph-og-default.png';
$sz = is_file($og) ? getimagesize($og) : false;
check($sz !== false && $sz[0] === 1200 && $sz[1] === 630, '4.1 the share card is a 1200x630 image');
check(is_file($og) && filesize($og) < 600 * 1024, '4.2 the share card is under 600 KB', is_file($og) ? (string) filesize($og) : 'missing');
$sm = read('sitemap.xml');
$xml = @simplexml_load_string($sm);
check($xml !== false, '4.3 sitemap.xml is valid XML');
$locs = [];
if ($xml !== false) {
    foreach ($xml->url as $u) {
        $locs[] = (string) $u->loc;
    }
}
foreach ($locs as $loc) {
    $path = parse_url($loc, PHP_URL_PATH) ?: '/';
    $file = $path === '/' ? 'index.html' : ltrim($path, '/');
    check(is_file($root . '/' . $file), "4.4 sitemap URL $loc points at a real page");
    check(!in_array($file, $noindex, true), "4.5 sitemap does not list the noindex page $file");
    check(($canon[$file] ?? '') === $loc, "4.6 sitemap URL $loc equals that page's canonical");
}
foreach ($pages as $f) {
    if (in_array($f, $noindex, true)) {
        continue;
    }
    $loc = $f === 'index.html' ? 'https://hoaph.site/' : 'https://hoaph.site/' . $f;
    check(in_array($loc, $locs, true), "4.7 indexable page $f is in the sitemap");
}
check(count($locs) === count(array_unique($locs)), '4.8 sitemap has no duplicate URLs');
$robots = read('robots.txt');
check(str_contains($robots, 'Sitemap: https://hoaph.site/sitemap.xml'), '4.9 robots.txt names the sitemap');
check(!preg_match('/^Disallow:\s*\/\s*$/m', $robots), '4.10 robots.txt does not block the whole site');
check(preg_match('/^Disallow:\s*\/php\//m', $robots) === 1, '4.11 robots.txt keeps crawlers out of /php/');

echo "\n── 5. The generated block is exactly what the builder writes\n";
$py = null;
foreach (['python', 'py', 'C:\\Users\\Administrator\\AppData\\Local\\Programs\\Python\\Python313\\python.exe'] as $cand) {
    $out = [];
    $rc = 1;
    @exec(escapeshellarg($cand) . ' -I -c "print(1)" 2>&1', $out, $rc);
    if ($rc === 0) {
        $py = $cand;
        break;
    }
}
if ($py === null) {
    echo "  - (skipped) no Python on PATH, cannot run build_seo.py --check\n";
} else {
    $out = [];
    $rc = 1;
    exec(escapeshellarg($py) . ' -I ' . escapeshellarg($root . '/scripts/build_seo.py') . ' --check 2>&1', $out, $rc);
    check($rc === 0, '5.1 build_seo.py --check reports nothing to change', implode(' ', $out));
}

echo "\nResults: $passed/$run passed\n";
if ($failures) {
    echo "\nFailures:\n";
    foreach ($failures as $f) {
        echo "  ✗ $f\n";
    }
    exit(1);
}
