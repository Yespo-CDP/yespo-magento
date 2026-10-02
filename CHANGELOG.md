# Changelog

All notable changes to `Yespo_Cdp` are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [1.2.0] - 2026-10-01

Etap 3 scope: Order Sync - plus a round of Contact Sync (Etap 2) hardening from the Yespo team's
test-server feedback.

### Added

* **Order Sync** - a single `sales_order_save_after` observer queues every order create/update
  (storefront *and* admin-created) and pushes it to Yespo asynchronously via `POST /api/v1/orders`.
  Unlike the contact import this endpoint answers synchronously (`failedOrders` in the 200 body),
  so orders need no import-status polling.
* **Button-triggered historical order import**, batched to Yespo's per-request cap (1000 orders).
  It runs automatically once the contact import has fully completed - contacts first, then orders,
  then the Data sync block reports "success". `yespo.order.sync` / `yespo.order.bulk_batch` queue
  topics; a new `yespo_cdp_pending_order_resync` table records orders changed while Data sync was
  paused so they replay on re-enable.
* **`bin/magento yespo:sync:orders [--batch-size=N] [--from-date=Y-m-d]`** - the same bulk import
  as the automatic post-contacts run.
* **Order Sync configuration tab** (Stores > Configuration > Yespo CDP > Order Sync) - a
  merchant-editable Magento-status > Yespo-status mapping grid
  (`INITIALIZED` / `IN_PROGRESS` / `DELIVERED` / `CANCELLED` / `ABANDONED_SHOPPING_CART`) with
  built-in defaults (pending/pending_payment/holded/payment_review > Initialized, processing >
  In Progress, complete/closed > Delivered, canceled/fraud > Cancelled) so Enable works before
  the tab is ever visited. The grid becomes read-only once Data sync is enabled - disable, edit,
  re-enable to change it.
* **Full order payload** - `externalOrderId` = order increment ID (customer-facing number),
  `externalItemId` = numeric product ID, per-item `category` (required by Yespo), `url` and
  `imageUrl`; a configurable line collapses to the purchased child simple's ID (no parent row), a
  bundle expands to its child simple lines; custom-option and bundle-selection text is sent in both
  `items[].description` and an order-level `additionalInfo.options` rollup; plus `statusDescription`
  (the Magento status label), `shipping`, `discount`, `taxes`, and a one-line `deliveryAddress`.
  Guest orders carry no `externalCustomerId` - Yespo links them by email/phone.
* **Config-driven retry schedule shared by contacts and orders** (System Options > Advanced > Retry
  Handling) - bulk import retries after 1 > 5 > 10 min, a real-time single record after
  1 > 2 > 5 min, up to 5 attempts, on HTTP **429 and 5xx**; once attempts are exhausted the Data
  sync row goes to error with a "Try again" button.
* **Monitoring-log event codes for the sync lifecycle** - `SEND_CONTACT_*`, `SEND_CONTACTS_BULK_*`,
  `DELETE_CONTACT_*`, `DATA_SYNC_ENABLED` / `DATA_SYNC_DISABLED` / `DATA_SYNC_FAILED`,
  `SEND_ORDER_*`, `SEND_ORDERS_BULK_*`.

### Changed

* **Bulk-import retry moved off the in-process `sleep()` loop** onto a deferred `RetryQueue` plus
  the per-minute retry cron. `yespo_cdp_retry_contact_sync` cadence `*/2 * * * *` > `* * * * *`
  (relabelled "Retry Contact/Order Sync") so the 1-minute first retry is actually honoured.
* **Disable / Enable of Data sync is fully idempotent and resumes per entity** - contacts and
  orders each track their own completion; a change made while sync was paused replays on re-enable
  even when only one of the two imports had finished. The disable-confirmation dialog now promises
  a full re-export only when *both* imports were complete.
* **Dropped the standalone "Address Book" setting** and its legacy `/addressbooks` API call.
* Stopped sending `marketId` on the contact payload.
* Disconnect / uninstall now also purges `yespo_cdp_pending_order_resync` alongside the contact
  retry / pending-resync / pending-delete tables. Business data already sent to Yespo is still
  never touched.
* The **Disconnect** action uses Magento's standard confirmation modal.

### Fixed

* **Order Sync P0** - `OrderMapper` never sent `item.category`, so `POST /api/v1/orders` rejected
  *every* order with `400 item.category must be specified`.
* **Onboarding no longer reports success on a real failure** - the Web-tracking row shows
  "configured" only when the site script was actually retrieved *and* saved; "Try again" re-runs
  only the failed call instead of re-POSTing an already-registered domain.
* Onboarding widget error and success messages are now visually distinct.
* `yespo:sync:customers` reports the full total and resolves `last_bulk_status` correctly.
* Stale queue consumers are recycled, and abandoned bulk-import batches self-heal, instead of
  spamming `HTTP 404 … importstatus … Cannot find import session status` after a reconnect.
* Raw-response API calls no longer force `Accept: text/plain` (they send `Accept: */*`).
* **Silent invalid-key probe with cron self-recovery** - a key revoked directly in the Yespo panel
  is caught by the status-sync cron on its own.
* Disconnect verifies its cleanup actually completed before reporting success.
* Richer error detail in the local log - transport errors, invalid-JSON response bodies, and
  non-`ApiException` throwables are all now captured with context.
* Initial key-validation errors render under the form fields; Web tracking / Web push rows are
  revealed only after the key validates.

### Known limitations

* The on-site Web Tracking script is expected to emit the *configurable* product ID for a
  configurable purchase, while Order Sync sends the child *simple*'s ID - so "one product key
  everywhere" is not yet guaranteed for configurables. To be revisited when storefront event
  tracking (a later stage) lands.
* The bulk / real-time retry intervals (1/5/10 and 1/2/5 min) follow the integration ТЗ literally;
  they are not independently validated against Yespo's actual `Retry-After` behaviour.

## [1.1.0] - 2026-09-01

Etap 2 scope: Contact Sync. Order Sync remains a separate, later stage.

### Added

* **Contact Sync block** on the existing onboarding page (Connection tab, shown once connected) -
  a "Sync now" button and a live Total/Synchronized/Successful/Failed stats table. Never a
  separate admin page: this module doesn't have, and won't have, a standalone Sync Log or Import
  Sessions grid.
* **Real-time contact sync** - a new customer registration or an update to an existing one (when
  enabled) is queued and pushed to Yespo asynchronously, so it never blocks the storefront
  request.
* **Contact delete handling** - on customer delete, either a recoverable "manual" delete or a
  permanent GDPR erase (anonymizes linked orders), selectable per store; off by default.
* **Button-triggered bulk import** of the existing customer base, batched to stay within Yespo's
  per-request limits. No local Total/Synced/Failed bookkeeping - the stats table polls Yespo's own
  `GET /api/v1/importstatus/{sessionId}` directly.
* **`bin/magento yespo:sync:customers [--batch-size=N]`** and an optional nightly cron (off by
  default) run the exact same bulk import as the "Sync now" button.
* **Frequent, capped real-time retry** - a failed real-time sync/delete retries on a short fixed
  interval (not the earlier long exponential backoff); once attempts are exhausted the internal
  retry row is deleted (never kept as a permanent log) and the failure is reported to Yespo's own
  monitoring endpoint, the same mechanism already used for onboarding steps.
* **New "Contact Sync" configuration tab** - address book, phone/address sync toggles, delete
  mode, sync-on-update, retry tuning, and the retry cron's schedule. Address Book, Custom Field
  IDs, Subscription Groups, and the Phone Attribute are live dropdowns populated from Yespo (not
  free-text), cached to avoid a live API call on every config page render.
* **Contact Fields Mapping** - an explicit allowlist pairing a Magento customer attribute with a
  numeric Yespo custom field ID, with type-aware value formatting (a field Yespo defines as `date`
  gets a date-only value, `datetime` gets a full timestamp, regardless of what the Magento
  attribute itself looks like).
* **Disconnect fully covers Contact Sync** - the existing "Disable integration" action now also
  purges the Contact Sync config prefix and the internal retry queue table; business data already
  sent to Yespo is still never touched.

### Known limitations

* Yespo's bulk import status has no per-contact failure detail, only an aggregate count - a
  partially failed "Sync now" run can only be retried in full (safe, since Yespo dedupes by
  external customer ID), not row-by-row.
* A customer base larger than one bulk-import batch: only the last submitted batch's session is
  tracked for the stats table; earlier batches are fire-and-forget, each individually reported to
  the monitoring endpoint on failure.

## [1.0.0] - 2026-08-14

Initial release. Etap 1 scope: onboarding, Web Tracking, and Web Push. Contact Sync, Order Sync,
and event tracking are separate, later stages and are not included here.

### Added

* **One-click admin entry point** - the "Yespo CDP" admin menu item goes straight to the
  onboarding page (Stores > Configuration > Yespo CDP), no intermediate submenu.
* **Guided onboarding flow** - pick a Website (only shown as a dropdown when the installation has
  more than one; a single-Website install gets a hidden pre-filled value), enter a Yespo API key,
  click Connect. Key validation, domain registration, and Web Push setup run automatically, with
  live progress shown inline - no page reload needed to see the result.
* **One active connection at a time** - once connected, the Website and key become read-only;
  reconnecting a different key or Website requires Disconnect first, enforced both in the UI and
  server-side.
* **Automatic site tracking script installation** - the Yespo tracking script is rendered
  server-side as an inert tag on every storefront page and activated client-side once cookie
  consent is confirmed, keeping the page Full Page Cache-eligible and CSP-nonce safe.
* **Automatic Web Push setup** (optional) - domain registration, page script, and a
  Website-scoped Service Worker file (`push-yespo-sw-{websiteId}.js`, avoiding collisions on a
  future multi-Website install), served through a dedicated frontend router.
* **PWA Web App Manifest** at `/manifest.json`, required by Yespo for Web Push on iOS/iPadOS -
  store-URL aware, so it resolves correctly on any Website, not just the installation's default
  one.
* **Parallel, independently retried steps** - Domain and Web Push registration run at the same
  time, each with its own 5×/3s auto-retry; a Web Push failure never blocks Domain or the rest of
  onboarding.
* **Per-row error recovery** - Web tracking and Web push each show their own "Try again" +
  "Contact support" on an ordinary failure (4xx except 401, 5xx, network), retrying only that
  step.
* **Distinct handling for an invalid/revoked API key (401)** - shown with the exact required
  message and no "Try again," whether it happens on initial key entry or mid-configuration; the
  admin's only path forward is Disconnect.
* **Self-healing status sync** - a cron job (default every 30 minutes, admin-configurable)
  re-validates the key and re-checks domain/Web Push registration against Yespo, correcting the
  locally cached status (e.g. after a manual unlink in the Yespo panel) without spamming logs on
  routine no-op runs.
* **Single, complete Disconnect** - one "Disable integration" action (shared with
  `bin/magento module:uninstall -r`) clears all config, the cron schedule row, the service worker
  file, the uploaded PWA icon, and the local log file, with a best-effort remote Web Push domain
  unlink. Business data already sent to Yespo is never touched.
* **Reliability safeguards** - client-side per-endpoint rate limiting; auto-disable with a
  dedicated admin notification on an invalid key or on repeated connection failures; a cache-flush
  reminder after any change that alters the storefront script.
* **Monitoring & logging** - every onboarding step (success or failure) is reported to Yespo's own
  monitoring endpoint and mirrored to a local log file, with response bodies gated behind a debug
  flag to avoid leaking submitted values.
* **CSP allowlisting** for Yespo/eSputnik hosts, so the tracking/Web Push scripts work under a
  strict Content-Security-Policy.
