"""
scripts/build_seo.py  (HOAPH-SEO)

Writes the search/share metadata block into the <head> of every public marketing page and regenerates
sitemap.xml. Idempotent: the block sits between `<!-- seo:start -->` and `<!-- seo:end -->` and is replaced,
never duplicated. Run from anywhere:

    python scripts/build_seo.py          # rewrite pages + sitemap
    python scripts/build_seo.py --check  # exit 1 if anything would change (used by tests/test_seo_meta.php)

What each page gets: a unique <title> and description, canonical URL, favicon set, theme colour, Open Graph
and Twitter card with the 1200x630 share image, and JSON-LD. The home page carries Organization, WebSite and
SoftwareApplication; pages with a visible FAQ carry FAQPage built from that page's own accordion text (so the
markup can never promise an answer the page does not show). No review stars, ratings or prices that the page
does not state. The site's price is read from the page copy contract (PHP 5 per property per month).

Edit the PAGES table below to change copy; never hand-edit the generated block in a page.
"""
import html
import json
import os
import re
import sys

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..'))
BASE = 'https://hoaph.site'
OG_IMAGE = BASE + '/img/og/hoaph-og-default.png'
OG_ALT = 'HOA PH: dues, billing and homeowner records for Philippine HOAs. 5 pesos per property per month.'
START, END = '<!-- seo:start -->', '<!-- seo:end -->'
LASTMOD = os.environ.get('SEO_LASTMOD', '2026-12-05')

# file -> (path on the site, title, description, in_sitemap, changefreq, priority, robots)
PAGES = {
    'index.html': ('/', 'HOA Management Software for the Philippines | HOA PH',
                   'Bill dues, record payments, send statements of account and give homeowners a portal. '
                   'Built for Philippine HOAs: ₱5 per property per month, 14-day free trial, no credit card.',
                   True, 'weekly', '1.0', 'index,follow'),
    'pricing.html': ('/pricing.html', 'HOA Software Pricing: ₱5 per Property per Month | HOA PH',
                     'One plan with every feature included. ₱5 per property per month, billed monthly by QR Ph. '
                     'A 200-lot HOA pays ₱1,000. 14-day free trial, no credit card.',
                     True, 'monthly', '0.9', 'index,follow'),
    'boards.html': ('/boards.html', 'For HOA Boards and Officers | HOA PH',
                    'Replace spreadsheets and group chats with HOA management software built for Philippine '
                    'boards: automated billing and penalties, statements of account and financial reports.',
                    True, 'monthly', '0.8', 'index,follow'),
    'homeowners.html': ('/homeowners.html', 'HOA Homeowner Portal: Statement, Payment Proof, Gate Passes | HOA PH',
                        'See your statement of account, upload payment proof, request gate passes and file '
                        'maintenance requests from your phone with the HOA PH homeowner portal.',
                        True, 'monthly', '0.7', 'index,follow'),
    'about.html': ('/about.html', 'About HOA PH | Built by an HOA Officer',
                   'HOA PH was built in the Philippines by an HOA officer tired of spreadsheets, hand-encoded '
                   'ledgers and mismatched statements of account. Read why we built it.',
                   True, 'yearly', '0.5', 'index,follow'),
    'mission.html': ('/mission.html', 'Mission and Vision | HOA PH',
                     'The mission and vision behind HOA PH: an accessible, affordable and complete digital '
                     'management platform for Philippine homeowners associations.',
                     True, 'yearly', '0.4', 'index,follow'),
    'roadmap.html': ('/roadmap.html', 'Product Roadmap: What Is Live and What Is Next | HOA PH',
                     'Every HOA PH capability with its status: live, being refined or coming next. '
                     'An honest inventory of the platform.',
                     True, 'monthly', '0.6', 'index,follow'),
    'developers.html': ('/developers.html', 'HOA PH API for Developers (Early Access) | HOA PH',
                        'The HOA PH API is in early access for PropTech developers and integrators. '
                        'See the preview endpoints and request access.',
                        True, 'yearly', '0.3', 'index,follow'),
    'careers.html': ('/careers.html', 'Careers at HOA PH | Remote Work in the Philippines',
                     'Join a small, mission-driven team bringing modern tools to Philippine homeowners '
                     'associations. Remote and flexible work from anywhere in the Philippines.',
                     True, 'yearly', '0.3', 'index,follow'),
    'contact.html': ('/contact.html', 'Contact HOA PH | Questions, Demos and Partnerships',
                     'Contact HOA PH with questions, feature suggestions, custom offers or partnership '
                     'inquiries.',
                     True, 'yearly', '0.6', 'index,follow'),
    'privacy.html': ('/privacy.html', 'Privacy Statement (RA 10173) | HOA PH',
                     'How HOA PH collects, uses, shares and protects personal information under the Data '
                     'Privacy Act of 2012 (RA 10173), and how to exercise your rights.',
                     True, 'yearly', '0.3', 'index,follow'),
    'terms.html': ('/terms.html', 'Terms of Service | HOA PH',
                   'The terms for using HOA PH: subscription and billing, refunds, acceptable use, data '
                   'ownership and termination.',
                   True, 'yearly', '0.3', 'index,follow'),
    'cookies.html': ('/cookies.html', 'Cookie Policy | HOA PH',
                     'The cookies HOA PH uses on its marketing site and in the application, and how to '
                     'control or delete them.',
                     True, 'yearly', '0.2', 'index,follow'),
    # A live status board is useful to customers but not a search landing page.
    'status.html': ('/status.html', 'System Status | HOA PH',
                    'Live status of the HOA PH marketing site and the tenant application.',
                    False, 'daily', '0.1', 'noindex,follow'),
}

# Extra pages (HOAPH-FEATURES / SECURITY / SWITCH / PM) are added by dropping an entry here once the file exists.
EXTRA = {}
try:
    sys.path.insert(0, os.path.dirname(__file__))
    from seo_pages_extra import EXTRA  # noqa: F401  (optional sibling module)
except ImportError:
    pass
PAGES.update(EXTRA)


def e(s):
    return html.escape(s, quote=True)


def faq_from_page(src):
    """Question/answer pairs from the page's own Bootstrap accordion (visible text only)."""
    pairs = []
    for m in re.finditer(r'<button[^>]*accordion-button[^>]*>(.*?)</button>.*?<div class="accordion-body[^"]*">(.*?)</div>',
                         src, re.S):
        q = html.unescape(re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', m.group(1)))).strip()
        a = html.unescape(re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', m.group(2)))).strip()
        if q and a:
            pairs.append((q, a))
    return pairs


def jsonld(fname, path, title, desc, src):
    graph = []
    org = {
        '@type': 'Organization', '@id': BASE + '/#organization', 'name': 'HOA PH', 'url': BASE + '/',
        'logo': BASE + '/img/brand/icon-512.png',
        'areaServed': {'@type': 'Country', 'name': 'Philippines'},
    }
    if fname == 'index.html':
        graph.append(org)
        graph.append({'@type': 'WebSite', '@id': BASE + '/#website', 'url': BASE + '/', 'name': 'HOA PH',
                      'inLanguage': 'en-PH', 'publisher': {'@id': BASE + '/#organization'}})
        graph.append({
            '@type': 'SoftwareApplication', '@id': BASE + '/#software', 'name': 'HOA PH',
            'applicationCategory': 'BusinessApplication', 'operatingSystem': 'Web',
            'description': desc, 'url': BASE + '/',
            'publisher': {'@id': BASE + '/#organization'},
            'offers': {'@type': 'Offer', 'price': '5.00', 'priceCurrency': 'PHP',
                       'description': 'Per property per month. 14-day free trial, no credit card.',
                       'url': BASE + '/pricing.html'},
        })
    else:
        graph.append({'@type': 'WebPage', '@id': BASE + path + '#webpage', 'url': BASE + path, 'name': title,
                      'description': desc, 'isPartOf': {'@id': BASE + '/#website'},
                      'inLanguage': 'en-PH'})
    faq = faq_from_page(src)
    if faq:
        graph.append({'@type': 'FAQPage', 'mainEntity': [
            {'@type': 'Question', 'name': q, 'acceptedAnswer': {'@type': 'Answer', 'text': a}} for q, a in faq]})
    return json.dumps({'@context': 'https://schema.org', '@graph': graph}, ensure_ascii=False, indent=2)


def block(fname, path, title, desc, robots, src):
    url = BASE + path
    lines = [
        START,
        f'<meta name="description" content="{e(desc)}">',
        f'<meta name="robots" content="{robots}">',
        f'<link rel="canonical" href="{url}">',
        '<meta name="theme-color" content="#065f46">',
        '<link rel="icon" href="/favicon.ico" sizes="any">',
        '<link rel="icon" type="image/png" sizes="32x32" href="/img/brand/favicon-32x32.png">',
        '<link rel="icon" type="image/png" sizes="16x16" href="/img/brand/favicon-16x16.png">',
        '<link rel="apple-touch-icon" href="/img/brand/apple-touch-icon.png">',
        '<meta property="og:type" content="website">',
        '<meta property="og:site_name" content="HOA PH">',
        '<meta property="og:locale" content="en_PH">',
        f'<meta property="og:title" content="{e(title)}">',
        f'<meta property="og:description" content="{e(desc)}">',
        f'<meta property="og:url" content="{url}">',
        f'<meta property="og:image" content="{OG_IMAGE}">',
        '<meta property="og:image:width" content="1200">',
        '<meta property="og:image:height" content="630">',
        f'<meta property="og:image:alt" content="{e(OG_ALT)}">',
        '<meta name="twitter:card" content="summary_large_image">',
        f'<meta name="twitter:title" content="{e(title)}">',
        f'<meta name="twitter:description" content="{e(desc)}">',
        f'<meta name="twitter:image" content="{OG_IMAGE}">',
        f'<meta name="twitter:image:alt" content="{e(OG_ALT)}">',
        '<script type="application/ld+json">',
        jsonld(fname, path, title, desc, src).replace('</', '<\\/'),
        '</script>',
        END,
    ]
    return '\n    '.join(lines)


def read(p):
    with open(p, 'rb') as f:
        raw = f.read()
    bom = raw.startswith(b'\xef\xbb\xbf')
    text = raw.decode('utf-8-sig')
    return text, bom


def write(p, text, bom):
    with open(p, 'wb') as f:
        f.write((b'\xef\xbb\xbf' if bom else b'') + text.encode('utf-8'))


def build_page(fname, spec):
    path, title, desc, _insm, _cf, _pr, robots = spec
    full = os.path.join(ROOT, fname)
    src, bom = read(full)
    crlf = '\r\n' in src
    text = src.replace('\r\n', '\n')
    # title
    text = re.sub(r'<title>.*?</title>', lambda m: f'<title>{e(title)}</title>', text, count=1, flags=re.S)
    blk = block(fname, path, title, desc, robots, text)
    if START in text:
        text = re.sub(re.escape(START) + r'.*?' + re.escape(END), lambda m: blk, text, count=1, flags=re.S)
    else:
        # insert right after </title>
        text = re.sub(r'(</title>)', lambda m: m.group(1) + '\n    ' + blk, text, count=1)
    if crlf:
        text = text.replace('\n', '\r\n')
    return full, src, text, bom


def sitemap():
    out = ['<?xml version="1.0" encoding="UTF-8"?>',
           '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">']
    for fname, (path, _t, _d, insm, cf, pr, _r) in PAGES.items():
        if not insm:
            continue
        out += ['  <url>', f'    <loc>{BASE}{path}</loc>', f'    <lastmod>{LASTMOD}</lastmod>',
                f'    <changefreq>{cf}</changefreq>', f'    <priority>{pr}</priority>', '  </url>']
    out.append('</urlset>')
    return '\n'.join(out) + '\n'


def main():
    check = '--check' in sys.argv
    changed = []
    for fname, spec in PAGES.items():
        if not os.path.isfile(os.path.join(ROOT, fname)):
            print('missing page', fname)
            sys.exit(2)
        full, old, new, bom = build_page(fname, spec)
        if old != new:
            changed.append(fname)
            if not check:
                write(full, new, bom)
    sm_path = os.path.join(ROOT, 'sitemap.xml')
    sm = sitemap()
    old_sm = open(sm_path, encoding='utf-8').read() if os.path.isfile(sm_path) else ''
    if old_sm != sm:
        changed.append('sitemap.xml')
        if not check:
            with open(sm_path, 'w', encoding='utf-8', newline='') as f:
                f.write(sm)
    print(('would change: ' if check else 'changed: ') + (', '.join(changed) or 'nothing'))
    if check and changed:
        sys.exit(1)


if __name__ == '__main__':
    main()
