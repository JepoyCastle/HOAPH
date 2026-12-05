# Platform email: the site's address is hoamsph@gmail.com

**Owner decision, 2026-12-05: the email of hoaph.site is `hoamsph@gmail.com`. Do not present `HOA PH <noreply@hoaph.site>` (or any no-reply address) as the sender.** The live platform config now has `mail_from = hoamsph@gmail.com`, so the sender named on the "Check your email" card and in the email footer is the address recipients actually see.

Everything below is an optional runbook for moving to a domain address (for example `no-reply@hoaph.site`) later, once the owner chooses a provider and wants it. Until then nothing in this file needs doing; where it says `no-reply@hoaph.site` it describes that future option, not the current sender.

Status: code is ready (HOAPH-11); platform mail goes out through the Gmail SMTP account with `hoamsph@gmail.com` as the visible From.

This file is documentation. It is not deployed.

## 1. Where things stand

| | Today |
| --- | --- |
| Platform mail transport | PHPMailer over Gmail SMTP (`smtp_*` in `/etc/hoaph-saas/config.php`) |
| Configured From | `mail_from` = `hoamsph@gmail.com` (changed from `noreply@hoaph.site` on 2026-12-05; the config backup is `/root/deploy-backups/HOAPH-MAILFROM-20261205020804`). Gmail SMTP sends as the authenticated Gmail account, so the configured and visible addresses now agree |
| DNS host for hoaph.site | Namecheap (`pdns1/pdns2.registrar-servers.com`), not Cloudflare |
| SPF (apex TXT) | `v=spf1 include:spf.efwd.registrar-servers.com ~all` (covers Namecheap email forwarding only) |
| DMARC (`_dmarc.hoaph.site`) | none |
| MX | `eforward1-5.registrar-servers.com` (Namecheap email forwarding) |
| DKIM | none for hoaph.site |

**Why Gmail SMTP cannot send as `no-reply@hoaph.site` and pass.** Gmail logs in as the Gmail account, puts that account in the envelope sender, and signs DKIM with `d=gmail.com`. If `no-reply@hoaph.site` is not a verified "Send mail as" alias, Gmail silently rewrites From back to the account, so changing the config key does nothing. If it is an alias, SPF passes only for gmail.com and DKIM only for `d=gmail.com`: neither aligns with `hoaph.site`, DMARC fails, and Gmail shows "via gmail.com". A later `p=quarantine` or `p=reject` would then junk or bounce the mail. Adding `include:_spf.google.com` to hoaph.site's SPF does not help (SPF is checked against the Gmail envelope domain), and a personal Gmail account cannot DKIM-sign for a custom domain. **Do not set `smtp_from_email` until one of the paths below is live.**

## 2. What HOAPH-11 changed (code only)

One module, `php/modules/saas_mail.php`, now builds and sends every platform email: verification, password reset, email change, platform-admin reset, the contact form, and the linked-HOA notice. Messages are branded HTML plus plain text, UTF-8, with a 15 s SMTP timeout (PHPMailer's default is 300 s), `Auto-Submitted: auto-generated`, no X-Mailer, and the expiry shown in Philippine time.

New optional keys in `/etc/hoaph-saas/config.php` (none are required; with none set the From is unchanged):

| Key | Meaning | Falls back to |
| --- | --- | --- |
| `smtp_from_email` | visible From address | `mail_from`, then `smtp_user` |
| `smtp_from_name` | visible From name | `mail_from_name`, then `HOA PH` |
| `support_email` | Reply-To and the "write to us" address | `mail_from`, then `smtp_user` |
| `contact_form_to` | where the contact form is delivered | `support_email`, `mail_from`, `smtp_user` |
| `admin_email` | internal notices (linked-HOA requests) | `support_email`, `mail_from`, `smtp_user` |
| `smtp_timeout` | seconds, 3-60 | 15 |
| `mail_transport` | `smtp` or `log` (build only, send nothing) | `smtp` |
| `mail_footer_company`, `mail_footer_address` | printed in the footer only when set | not shown |

A no-reply address is fine as `mail_from` in a future domain setup (the live value is now `hoamsph@gmail.com`): it may be the visible From, but Reply-To, the contact-form destination and internal notices skip no-reply addresses and fall back to `smtp_user`, so they always reach a real mailbox. If no real mailbox is known the email still sends, with no Reply-To, and the contact form refuses to run rather than deliver nowhere.

## 3. Choose how to send

| Option | Good for | Cost / catch |
| --- | --- | --- |
| **A1 Brevo** | largest free daily quota (about 300 a day at the time of writing); plain SMTP relay | DMARC aligns through DKIM only; its SMTP login looks like an address, so `smtp_from_email` MUST be set explicitly |
| **A2 Resend** | quickest setup; SPF and DKIM both align through a `send.` subdomain | small free tier (about 100 a day at the time of writing); SMTP user is the literal word `resend` |
| **A3 Amazon SES (ap-southeast-1)** | cheapest at volume, nearest region | needs an AWS account and a production-access request before it can mail outside addresses |
| **B Google Workspace** | also gives real `@hoaph.site` mailboxes (support@, hello@) | paid per seat |
| **C Postfix + OpenDKIM on the VPS** | no third party | new-IP reputation, needs outbound port 25 and a PTR record. Not recommended as the main path |

Recommendation: A2 Resend now (or A3 SES if tenant fallback mail will also use it). Sending volume to size the plan for: platform account mail is tiny; the large stream is HOA-to-homeowner mail on the shared fallback (section 5).

## 4. DNS records

All records are added by the owner in **Namecheap → Domain List → hoaph.site → Manage → Advanced DNS**. In the *Host* field enter only the part before `.hoaph.site` (`@` for the apex). There must be **exactly one** `v=spf1` TXT record per name: merge includes into the existing one, never add a second.

Every provider shows the exact values after you add `hoaph.site` as a sending domain; the shapes are:

**A1 Brevo**
- TXT, host `@`: `brevo-code:<value Brevo shows>`
- two CNAMEs, hosts `brevo1._domainkey` and `brevo2._domainkey`, targets as Brevo shows (older accounts get one `mail._domainkey` TXT instead)
- optional: add `include:spf.brevo.com` to the apex SPF
- config: `smtp_host smtp-relay.brevo.com`, `smtp_port 587`, `smtp_secure tls`, `smtp_user` = the Brevo SMTP login, `smtp_pass` = the SMTP key

**A2 Resend**
- TXT, host `resend._domainkey`: `p=<key Resend shows>`
- MX, host `send`: priority 10 → `feedback-smtp.<region>.amazonses.com`
- TXT, host `send`: `v=spf1 include:amazonses.com ~all`
- config: `smtp_host smtp.resend.com`, `smtp_port 465` + `smtp_secure ssl` (or 587 + tls), `smtp_user resend`, `smtp_pass` = the API key

**A3 Amazon SES**
- three CNAMEs: `<token>._domainkey` → `<token>.dkim.amazonses.com`
- custom MAIL FROM `mail.hoaph.site`: MX 10 → `feedback-smtp.ap-southeast-1.amazonses.com` and TXT `v=spf1 include:amazonses.com ~all`
- request production access
- config: `smtp_host email-smtp.ap-southeast-1.amazonaws.com`, port 587, tls, the SES SMTP credentials

**B Google Workspace**
- TXT `google-site-verification=<value>`; MX `smtp.google.com` priority 1 (or the set Google shows)
- apex SPF `v=spf1 include:_spf.google.com ~all` — this **replaces** the current Namecheap SPF, so Namecheap email forwarding stops authenticating; pick one
- TXT host `google._domainkey` with the 2048-bit key from the Admin console, then Start authentication
- send through `smtp-relay.gmail.com:587` with the VPS IP allowed, or as a Workspace user; add `no-reply@hoaph.site` as an alias

**C Postfix + OpenDKIM:** A record `mail` → the VPS IP (not proxied), a PTR for that IP → `mail.hoaph.site` (set at the VPS provider), apex SPF `v=spf1 ip4:<VPS IP> ~all`, TXT `<selector>._domainkey` = `v=DKIM1; k=rsa; p=<2048-bit public key>`.

**DMARC (all options)** — start in monitoring mode:

| Type | Host | Value |
| --- | --- | --- |
| TXT | `_dmarc` | `v=DMARC1; p=none; rua=mailto:{{PLACEHOLDER: DMARC report mailbox on hoaph.site}}` |

A `rua` address on a different domain (for example a gmail.com address) is ignored unless that domain publishes an authorisation record. The easiest fix is a free `dmarc@hoaph.site` address through **Namecheap email forwarding**, which the domain already uses. After 2-4 weeks of clean reports move to `p=quarantine; pct=25`, then `pct=100`, then `p=reject`. Moving past `p=none` before the reports are clean will junk legitimate mail.

Also turn **off** open and click tracking at the provider: it rewrites the verification link through a tracking domain.

## 5. Cutover, in this order

1. **Before touching the platform SMTP settings, fix the tenant fallback.** Every HOA that has not configured its own SMTP sends through the platform account (`get_effective_smtp_settings`, `app/php/modules/email.php`). About 15 callers do `setFrom($settings['smtp_user'], …)`, which throws for a relay login that is not an address (`resend`), and `portal_api.php`, `guard_api.php` have the same pattern (portal and guard OTP stop). The fallback must return a From-safe address (`smtp_from_email`) and a Reply-To (the HOA's contact email), and `setFrom` must reset the envelope sender. This is tracked as follow-up work; it has not shipped.
2. Add the provider's DNS records; wait until the provider shows the domain **Verified**.
3. Back up the config: `cp -a /etc/hoaph-saas/config.php /root/deploy-backups/hoaph-11-config-<timestamp>/` (keep the folder root-only).
4. Set `smtp_from_email` (`no-reply@hoaph.site`), `smtp_from_name` (`HOA PH`), `support_email`; replace `smtp_host/port/secure/user/pass` with the provider's values. PHP re-reads the file on every request; no Apache reload is needed.
5. Run `scripts/send_test_platform_email.php --to=<your inbox> --template=verification` (copy it to `/opt/hoaph-saas/bin/` first), then `reset`. In Gmail choose **Show original** and expect: From `HOA PH <no-reply@hoaph.site>`, SPF **PASS**, DKIM **PASS** with `d=hoaph.site`, DMARC **PASS**, no "via gmail.com".
6. Test tenant mail from a QA tenant to an inbox you own.
7. Add the new provider to the processors list in `privacy.html` (RA 10173 requires naming it); Google is already an undisclosed processor today.

**Rollback:** restore the backed-up `config.php`. The code works with either config; the DNS records can stay.

## 6. Placeholders for the owner

- {{PLACEHOLDER: sending provider choice}}
- {{PLACEHOLDER: support mailbox}} (Reply-To; the already-published Gmail address can stay until a domain mailbox exists)
- {{PLACEHOLDER: DMARC report mailbox}}
- {{PLACEHOLDER: registered business name}} and {{PLACEHOLDER: business address}} for the email footer (left out of emails until supplied)
- {{PLACEHOLDER: ops alert inbox}} (`admin_email`)
