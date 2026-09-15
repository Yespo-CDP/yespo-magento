# Changelog

All notable changes to `Yespo_Cdp` are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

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
