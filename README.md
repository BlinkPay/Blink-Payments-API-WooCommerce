![BlinkPay](https://raw.githubusercontent.com/BlinkPay/Blink-Payments-API-WooCommerce/master/.wordpress-org/banner-1544x500.png)

# BlinkPay NZ for WooCommerce
[![CI](https://github.com/BlinkPay/Blink-Payments-API-WooCommerce/actions/workflows/build.yml/badge.svg)](https://github.com/BlinkPay/Blink-Payments-API-WooCommerce/actions/workflows/build.yml)
[![Security Rating](https://sonarcloud.io/api/project_badges/measure?project=blinkpay-nz-for-woocommerce&metric=security_rating)](https://sonarcloud.io/summary/new_code?id=blinkpay-nz-for-woocommerce)
[![Vulnerabilities](https://sonarcloud.io/api/project_badges/measure?project=blinkpay-nz-for-woocommerce&metric=vulnerabilities)](https://sonarcloud.io/summary/new_code?id=blinkpay-nz-for-woocommerce)
[![Snyk security](https://img.shields.io/badge/Snyk_security-monitored-9043C6)](https://app.snyk.io/org/blinkpay-zw9/project/28d2d784-5631-4a01-913f-41cf9aeb7c1b)

Accept New Zealand bank payments in WooCommerce through [BlinkPay](https://www.blinkpay.co.nz) open banking:

- **Blink PayNow** — one-off payments at checkout, via quick payments.
- **Refunds** — card payments are refunded through the card network in full or in part; bank payments show the customer's account number on the order screen (fetched live, never stored) for a manual bank transfer.

Customers are sent to BlinkPay's hosted gateway, choose their bank — or card, when card payments are enabled for the BlinkPay merchant account — and authorise the payment. Card is where BlinkPay surcharging applies.

## Requirements

- WordPress 6.0+ with WP-Cron enabled (used to confirm slow payments)
- WooCommerce 7.0+ (classic and block-based checkout are both supported)
- PHP 7.4+
- Store currency set to **NZD**
- BlinkPay merchant credentials (client ID and client secret) — [sign up at merchants.blinkpay.co.nz](https://merchants.blinkpay.co.nz) to get them. Sandbox and production credentials are separate.

The plugin talks to BlinkPay through the official [Blink Debit PHP SDK](https://github.com/BlinkPay/Blink-Payments-API-Client-PHP), which ships inside the release zip; sites need no Composer step. HTTP still goes through the WordPress HTTP API rather than cURL, so proxy constants, `http_request_*` filters and your site's CA bundle all apply as before.

## Installation

1. Download `blinkpay-nz-for-woocommerce.zip` from the latest [GitHub release](../../releases) — it is built by CI and unpacks to the plugin's canonical `blinkpay-nz-for-woocommerce/` directory.
2. In WordPress admin, go to **Plugins → Add New → Upload Plugin**, upload the ZIP and activate it.
3. Go to **WooCommerce → Settings → Payments → BlinkPay**.
4. Enter your **client ID** and **client secret**, leave **Sandbox mode** ticked, and enable the gateway.
5. Copy the **Callback URL** shown in the settings and register it in the BlinkPay client portal under **Settings → API** for the **sandbox** environment. Redirect URIs must be whitelisted before payments can be created, and each environment keeps its own whitelist.
6. Place a test order. Sandbox payments never move real money.
7. When you are ready to go live, replace the credentials with your production pair, untick **Sandbox mode**, and register the callback URL for the **production** environment.

### Keeping the client secret out of the database (recommended)

Instead of saving credentials in the settings screen, define them in `wp-config.php`; constants take precedence over saved settings:

```php
define( 'BLINKPAY_CLIENT_ID', 'your-client-id' );
define( 'BLINKPAY_CLIENT_SECRET', 'your-client-secret' );
```

## How it works

### Payments

1. At checkout the plugin creates a **quick payment** with the gateway flow and redirects the customer to BlinkPay's hosted gateway.
2. The customer picks their bank and authorises the payment.
3. Back on your site, the plugin retrieves the quick payment — the first retrieval is what initiates the debit — and polls briefly for the outcome.
4. `AcceptedSettlementCompleted` marks the order **Processing/Completed**; a rejected consent or payment marks it **Failed**; anything still in flight parks the order **On hold** and WP-Cron re-checks it — every minute at first, backing off to every 2 hours — for up to 36 hours, so a payment that settles overnight completes automatically.

The return redirect alone is never treated as proof of payment — the outcome is always confirmed through the API, as the gateway contract requires.

Orders still awaiting an outcome are protected from WooCommerce's unpaid-order cancellation (`wc_cancel_unpaid_orders()`), whose default 60-minute stock-hold window is narrower than the check schedule: the first unresolved deferred check parks the order **On hold**, and the `woocommerce_cancel_unpaid_order` filter keeps the sweep off orders whose checks remain. Should a payment still settle after its order was cancelled — an admin cancelling manually, say — the order is parked **On hold** with a prominent note rather than the payment being discarded silently.

A retried checkout — the order-pay link stays live while an order is pending — confirms the order's existing quick payment through the API before creating anything: a live or settling debit blocks a second creation, a settled one completes the order, and a fresh quick payment is only created once the previous attempt is confirmed terminal with no money moved.

Before completing, the paid amount is verified against the order total — the quick payment payload is filterable by third-party code, so the gateway checks what it was actually paid. A completed payment whose amount differs from the order total in either direction parks the order **On hold** with a note naming both amounts (flagged once, not per poll). What the customer was actually charged is recorded on the order: with surcharging enabled for the merchant account, Blink adds the surcharge on the hosted gateway (the customer sees and authorises the combined amount there), and the plugin stores `total_charge` and `surcharge` as metadata with a reconciliation note.

### Access tokens

The SDK requests an OAuth2 `client_credentials` token and the plugin caches it in a transient scoped to the environment and client ID, reused until five minutes before its one-hour expiry, at which point the next request fetches a fresh one. A `401` (for example after a credential rotation) busts the cache and retries once. The granted scopes are kept in an option rather than a transient, so they outlive the token they arrived with.

The SDK also retries a rate-limited (`429`) request, honouring a short `Retry-After`, and retries a `5xx` or network failure only where the request can be safely replayed — any `GET`, or a `POST` carrying an idempotency key. Every request carries a `request-id` and `x-correlation-id`, so BlinkPay support can trace a payment end to end. The `User-Agent` of every request, including the token request, also names the plugin version and the site's home URL, so support can find a store's traffic; a home URL the SDK does not accept, such as one whose domain name is stored in Unicode rather than Punycode (`xn--`) form, is left out, with a note in the debug log when that is enabled.

### Refunds

How the payment settled — its `accepted_reason`, recorded when the payment completes — decides the refund path.

A card payment (`card_network_accepted`) is refunded with a money-moving type — `full_refund` when the whole order total is refunded and no surcharge was recorded, `partial_refund` (carrying the exact amount) otherwise — and both carry the configured PCR. Each refund carries an idempotency key, reused while the attempt is unresolved so a retry after a lost response is replayed by BlinkPay rather than refunding twice, and discarded once the refund exists so a genuinely different refund creates a new one. Refunds also run under the plugin's per-order lock, so a second submission is refused while one is in flight. A `201` from the refunds API does not mean the money has moved, so the plugin retrieves the refund and acts on its status: `failed` rejects the WooCommerce refund outright, `completed` is recorded as done, and anything else is noted with what the merchant must still do — authorise the refund from their own bank when the response carries a `consent_redirect`, or verify it completes in the merchant portal.

A bank payment (`source_bank_payment_sent`, or an order from before the reason was recorded) uses the `account_number` refund type, which **does not move money**. The bank account number the customer paid from is shown in the **BlinkPay manual refunds** panel on the order screen so you can transfer the refund from your own bank — the panel fetches the number live from the BlinkPay API each time it renders, so the number is displayed but deliberately never stored in WordPress (it is also available in the BlinkPay merchant portal). The private order note carries the refund reference and points at the panel, and a customer-visible note says the refund will arrive by bank transfer, so the outstanding obligation is not buried in a private note.

WooCommerce's own **Refund manually** button is hidden on BlinkPay orders and, more to the point, a manual money-carrying refund is rejected server-side — it would record money as returned without BlinkPay involvement — so every refund goes through **Refund via BlinkPay** (zero-amount restock-only corrections are still allowed). Refund support is advertised from the scopes in the last token grant (`create:refund` and `view:refund`, retained in a hashed `wc_blinkpay_scopes_*` option), so merchants whose credentials lack them never see a Refund button they cannot use; while the grant is unknown the button is offered, and a 403 names the missing permissions.

## Order metadata reference

| Meta key | Meaning |
|---|---|
| `_blinkpay_quick_payment_id` | Quick payment ID for the order |
| `_blinkpay_payment_id` | BlinkPay payment ID (also set as the order's transaction ID) |
| `_blinkpay_accepted_reason` | How the payment settled (`source_bank_payment_sent` or `card_network_accepted`); selects the refund path |
| `_blinkpay_total_charge` | The amount actually charged to the customer (`total_charge`, order total plus any surcharge) |
| `_blinkpay_surcharge` | The surcharge Blink applied on the hosted gateway, when there was one |
| `_blinkpay_amount_mismatch_flagged` | Set when a completed payment reported an amount that differs from the order total — or reported none — so the flag is noted once |
| `_blinkpay_settled_after_cancellation` | Set when the payment settled after the order had already been cancelled, so the warning is raised once and the parked order stays parked |
| `_blinkpay_status_checks` | How many deferred status checks have run; spaces the polling schedule and ends it after 36 hours |
| `_blinkpay_lock_retries` | Consecutive deferred checks that found the order locked by another operation; cleared by any check that runs |
| `_blinkpay_manual_refunds` | The account-number refunds owed by manual bank transfer (refund ID and amount only — the account number is fetched live, never stored) |
| `_blinkpay_idempotency_*` | Idempotency keys, scoped to the current payment attempt and discarded once bound to a payment |

## Extensibility

- `wc_blinkpay_quick_payment_payload` — filter the quick payment request body.
- `wc_blinkpay_icon` — filter the checkout logo URL (defaults to the bundled BlinkPay logo).

## Troubleshooting

- **The gateway does not appear at checkout** — check the store currency is NZD and both credentials are set.
- **Every payment fails with "We could not start your BlinkPay payment"** — the site's callback URL is probably not whitelisted. Copy the **Callback URL** from the gateway settings and register it in the BlinkPay client portal under **Settings → API** for the environment in use; sandbox and production each keep their own whitelist. The notes on the failed order name the exact error.
- **Orders stay on hold** — bank settlement is asynchronous, and an evening payment may not settle until the following morning; WP-Cron re-checks it on a backing-off schedule for up to 36 hours and completes the order automatically once the payment settles. If your host disables WP-Cron, trigger it from a real cron job. Only if the checks are exhausted after 36 hours should you verify the payment in the BlinkPay merchant portal and update the order manually.
- **Debug logging** — enable it in the gateway settings, then read **WooCommerce → Status → Logs** (source `blinkpay`). Credentials and tokens are never written to the log.

## Security notes

- The client secret is stored in the WordPress options table unless you use the `wp-config.php` constants above.
- The plugin never stores bank account details; the customer authorises directly with their bank, and an account-number refund shows the customer's account number on the order screen by fetching it live from the BlinkPay API rather than copying it into WordPress, so it never lands in order notes, exports or database backups.
- The customer identifier sent to BlinkPay is a SHA-256 hash — of the WooCommerce customer ID for registered customers, of the billing email for guests, and omitted entirely when neither exists. Hashing keeps the raw value out of the request, but it is not anonymisation: a hash of a known email address can be matched back to that address.

## Development

### Local WordPress

`.wp-env.json` describes a disposable WordPress site (latest core, WooCommerce and Plugin Check) with this repository mounted as a plugin. It needs Docker and Node.

```sh
npx @wordpress/env start    # http://localhost:8888, admin / password
npx @wordpress/env stop     # `destroy` also wipes the database
```

### Tests

`composer test` runs both gates CI enforces — the unit suite and Plugin Check — so a release-blocking finding surfaces locally rather than in CI. It needs Docker, because Plugin Check needs a WordPress install.

```sh
composer install && composer test
```

The PHPUnit suite in `tests/` runs against WordPress stubs, so on its own it needs no WordPress installation and no Docker — only PHP 7.4+ and Composer (on macOS: `brew install php composer`):

```sh
composer test:unit

# or without a local PHP:
docker run --rm -v "$PWD":/app -w /app composer:2 sh -c "composer install && composer test:unit"
```

### Plugin Check

[Plugin Check](https://wordpress.org/plugins/plugin-check/) is the tool the WordPress.org review team runs against submissions, and the `wordpress-org` release job is gated on it. `composer test` covers it; to run it alone:

```sh
composer test:plugin-check
```

That builds the plugin, starts wp-env, checks the built tree and — unlike `wp plugin check`, which exits 0 even when it reports errors — exits non-zero if anything is found. The manual equivalent, for reference:

Check the built tree rather than the repository root, as CI does: the zip is what the review team receives, and it contains the bundled SDK under `vendor/` but none of the development files. Build it, point wp-env at it with a local `.wp-env.override.json`, then check it:

```sh
.github/build-plugin.sh

cat > .wp-env.override.json <<'JSON'
{
	"plugins": [
		"https://downloads.wordpress.org/plugin/woocommerce.latest-stable.zip",
		"https://downloads.wordpress.org/plugin/plugin-check.latest-stable.zip",
		"./build/blinkpay-nz-for-woocommerce"
	]
}
JSON

npx @wordpress/env start
npx @wordpress/env run cli wp plugin check blinkpay-nz-for-woocommerce
```

No `--slug` is needed this way, because the built directory already carries the plugin's canonical name; checking the repository root instead needs `--slug=blinkpay-nz-for-woocommerce` or every translated string is reported as a text-domain mismatch. A clean run prints `Success: Checks complete. No errors found.`

`.wp-env.override.json` is local only — git-ignored and excluded from the build — so delete it when you are done. Re-run `npx @wordpress/env start` after each rebuild if the mount goes stale.

### Releasing

CI lints every PHP file on PHP 7.4–8.4, runs the unit tests on PHP 7.4 and 8.4, and builds `blinkpay-nz-for-woocommerce.zip` on every push. Pushing a bare semver tag also attaches the zip to a GitHub release and publishes the same build to the [WordPress.org plugin directory](https://wordpress.org/plugins/blinkpay-nz-for-woocommerce/):

1. Bump `Version` and `WC tested up to` in `blinkpay-nz-for-woocommerce.php`, `WC_BLINKPAY_VERSION` in the same file, and `Stable tag`, `Tested up to` and the changelog in `readme.txt`. `Version`, `WC_BLINKPAY_VERSION`, `Stable tag` and the git tag must all carry the same version number — WordPress serves the zip named by `Stable tag`, `WC_BLINKPAY_VERSION` cache-busts the enqueued scripts, and the tag names the GitHub release, so a mismatch ships stale code or assets.
2. Run Plugin Check and place a sandbox test order.
3. `git tag -a 1.2.0 -m "1.2.0" && git push origin 1.2.0`

The WordPress.org step checks out `https://plugins.svn.wordpress.org/blinkpay-nz-for-woocommerce/`, replaces `trunk` with the built plugin directory, copies `.wordpress-org/` (banner and icon) to `assets`, tags the version and commits once. It refuses to run if `Version`, `WC_BLINKPAY_VERSION` or `Stable tag` disagree with the git tag. It authenticates with the `SVN_USERNAME` and `SVN_PASSWORD` repository secrets — the WordPress.org account that owns the plugin and a dedicated SVN password generated in that account's settings, never the login password. Every SVN commit rebuilds every version's zip on WordPress.org, so releases go through this step only; never commit to SVN by hand between releases.

## Licence

MIT.
