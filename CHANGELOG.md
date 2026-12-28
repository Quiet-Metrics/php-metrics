# Changelog

All notable changes to `quiet-metrics/php-metrics` are documented here.
Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versioning: [SemVer](https://semver.org).

## [0.8.1] - 2026-12-29

### Added
- **A security policy** ([SECURITY.md](SECURITY.md)): how to report a flaw privately.

No change in the code: upgrading is safe and changes nothing in what is sent or counted.

## [0.8.0] - 2026-12-10

### Added
- **Render proof (optional).** `newProofToken()` returns a random one-time token signed with your secret key, and `proofTag($token)` the `<script>` tag to put in the page. Send the same token with the page view (`'proof' => $token`): when the visitor's browser loads the page, it sends the token back, and your dashboard shows how many page views were confirmed by a browser, next to the usual figures. Without a secret key, `newProofToken()` returns `null` and nothing changes.
- The token holds a time, a random value and a signature: no IP, no browser detail, nothing about the visitor. The tag sets no cookie and writes nothing in the browser.

### Compatibility
- Laravel and Symfony 0.8.0 require this minor version. Nothing changes for a site that does not add the tag.

## [0.7.0] - 2026-10-26

### Changed
- **Breaking: PHP 8.3 minimum** (versions below are no longer security-supported: PHP 8.1 since 31 December 2025, PHP 8.2 from 31 December 2026). On an older PHP, Composer keeps resolving 0.6.x, which keeps working. Nothing changes in what is sent or counted.
- Prefetch detection uses `str_contains()`, and the cURL fallback no longer calls `curl_close()`, a no-op since PHP 8.0 and deprecated in 8.5. Same in `examples/qm-proxy.php`.
- Development: PHPUnit 10.5 to 12. The PHPUnit 9 annotations duplicating the `#[DataProvider]` attributes are gone.

### Compatibility
- Laravel and Symfony 0.7.0 require this minor version. WordPress 0.7.0 embeds the same client.

## [0.6.0] - 2026-09-28

### Added
- **Ownership proof for the SEO crawl.** The Quiet Metrics SEO tab only crawls a site that proves it belongs to the account that declared it. `Client::siteVerificationDocument()` returns the document to serve at `Client::SITE_VERIFICATION_PATH` (`/.well-known/quietmetrics.json`): `{"site_verification":["<token>"]}`, the token being `hash_hmac('sha256', Client::SITE_VERIFICATION_CONTEXT, $secretKey)` in lowercase hex, with `SITE_VERIFICATION_CONTEXT` = `quietmetrics-site-verification:v1`. The secret key, not the public one, which can be read in the HTML of pages measured in script mode.
- New `seo_crawl` constructor option, `false` by default. The document is `null` unless it is `true` AND a secret key is set.
- `Client::serveSiteVerification()` for plain PHP sites: answers a `GET` or `HEAD` on that exact path with `Content-Type: application/json; charset=utf-8` and `Cache-Control: no-store`, and returns `true`; any other request returns `false` and outputs nothing. Neither method is part of the `Tracker` interface.

### Compatibility
- Laravel and Symfony 0.6.0 require this minor version. WordPress 0.6.0 embeds the same client. Still PHP >= 7.4.

## [0.5.0] - 2026-09-24

### Changed
- **Only what the platform reads leaves the site.** Every hit now goes through `Client::minimizeUrl()` and `Client::minimizeReferrer()` in `send()`: the page address is reduced to its origin, its path and the `utm_source`, `utm_medium`, `utm_campaign` and `ref` parameters, in their original order and encoding (`Client::FORWARDED_QUERY_PARAMS`); the referrer is reduced to its origin. A form submitted with GET, a token or an email address in the URL no longer travels to Quiet Metrics. The rule covers the context inferred from the request, manual overrides and every integration built on this client. The platform discarded all of it on arrival, so no figure changes.
- An address without a host is no longer sent: the platform rejected it with a 400.

### Added
- `QuietMetrics\Tracker` interface (`pageview()`, `event()`), implemented by `Client`. Type-hint it in application code to replace the client in tests: `Client` stays `final`.

### Compatibility
- Laravel and Symfony 0.5.0 require this minor version. WordPress 0.5.0 embeds the same client and interface.

## [0.4.0] - 2026-09-15

### Documentation
- Platform 1.8.0 now lists the top ten paths reported by events named `404`, with counts and previous-period changes. The dashboard uses the event URL's normalized path, dashboard filters and retained history; enabling tracking does not reconstruct older errors. The collection diagnostic keeps rejection and quota counts visible when collapsed.

### Added
- `Client::isHtmlPageResponse()` defines the shared automatic pageview rule: GET HTML/XHTML documents, including 4xx/5xx error pages; excludes redirects, empty responses, non-HTML content and attachments. Manual `pageview()` calls are unchanged.

### Compatibility
- Laravel and Symfony 0.4.0 require this minor version. WordPress 0.4.0 embeds the same client.
- Quiet Metrics platform 1.8.0 preserves an explicitly absent browser User-Agent in signed events and accepts signed background events without a language. Earlier platform versions may drop these events. Provide the event URL explicitly when sending outside an HTTP request.

## [0.3.0] - 2026-08-28

### Added
- **Visit continuity cookie.** The visitor fingerprint is recomputed on every hit from the subscriber network and the browser. When that network changes MID-VISIT (switching from mobile data to wifi), the fingerprint changes and the same person was counted as two unique visitors on the same day. `qm_visit` closes that: a first-party cookie of the tracked site, value `1`, sliding ten-minute window refreshed on each hit (`path=/`, `samesite=lax`, `secure` over https). It holds no identifier, its value being the same for everyone, and it is never set for someone who has opted out. Only its presence travels, as the `c` boolean of the payload.

### Changed
- `VISIT_MARKER`, `VISIT_LIFETIME` and `handleVisitRequest()` added alongside the opt-out helpers. Unlike `handleOptOutRequest()`, it does not touch `$_COOKIE`: the hit sent later must read the state as it was BEFORE this request opened the window.
- Minor version bump to 0.3.0: the bridges pin `^0.3`.

## [0.2.0] - 2026-08-28

### Added
- Opt-out marker: a visitor loading any page of the tracked site with `?qm_ignore=1` stops being counted, and `?qm_ignore=0` puts them back into measurement. The marker is a first-party `qm_ignore` cookie of that site (`path=/`, `samesite=lax`, `secure` over https, five years); it holds no identifier, is never transmitted to Quiet Metrics, and exists only to stop measurement. Nothing is sent while it is present.

### Changed
- Minor version bump to 0.2.0: the bridges pin `^0.2`, `^0.1` excluding 0.2 under 0.x.
- The published promise is now "no identification or tracking cookies" rather than "cookie-free". Nothing is stored on the visitor's device in order to measure them; the one exception is the opt-out marker, which they store themselves and which is exempt from consent as an expression of refusal.
- README: the package is on Packagist, so installing it no longer needs a VCS repository entry.

## [0.1.1] - 2026-08-27

Documentation, artwork and test harness only. The library code is unchanged since 0.1.0.

### Changed
- Banner redrawn to the current brand: product typefaces instead of two webfonts that were never part of the design system, the damped wave instead of the pre-redesign bars, and the title in ink rather than in the accent colour.
- README: the pre-Packagist install note no longer says that access to the repository is required. It is public.

### Fixed
- The test capture server no longer guesses its port, which made the producer-to-consumer contract tests fail intermittently.

## [0.1.0] - 2026-07-24

First tagged release (private beta), after a full pre-publication review.

### Added
- `Client` with `pageview()` and `event()`: cookie-free, 100% server-side hits, context inferred from the current HTTP request and overridable (`url`, `referrer`, `ip`, `ua`, `lang`, `ts`).
- Signed mode (HMAC-SHA256, `X-QM-Timestamp` / `X-QM-Signature`): the only mode where the visitor identity carried in the payload is trusted by the platform. Essential for server-side sending.
- Non-blocking transports: fire-and-forget socket, short-timeout cURL fallback; every failure silent by contract.
- First-party anti-adblock proxy example (`examples/qm-proxy.php`).
- Producer-to-consumer contract proven against the real platform ingestion (signed identity honoured, unsigned payload IP ignored, tampered body rejected).

### Fixed
- Default endpoint now `https://quietmetrics.dev/api/v1/collect`.
- Empty public key: no request is sent at all (misconfigured installs no longer fire doomed hits on every page).
