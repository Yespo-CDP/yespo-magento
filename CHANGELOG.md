# Changelog

Notable additions to `Yespo_Cdp`, by version.

## 1.3.3 - 2026-12-02
### Changed
- Removed hardcoded `version` from `composer.json`; version is now taken from git tags.

## 1.3.2 - 2026-12-01

Uninstall fix.

* `etc/module.xml` declares `setup_version`, so `bin/magento module:uninstall Yespo_Cdp -r` registers the module in `setup_module` and runs `Setup/Uninstall.php` (the module tables, settings, queue messages and files were left behind before).
* README: uninstall steps for Composer and `app/code` installs, and what to do when `module:uninstall` stops at "Removing code from Magento codebase".

## 1.3.1 - 2026-11-30

Refactoring, licensing, documentation and preparation for the public release.

* Refactoring and code cleanup: shorter comments, precise docblock types.
* Licensing: license notice in the file headers, `COPYING.txt` (OSL-3.0 or AFL-3.0).
* Package metadata in `composer.json`, `.gitignore`, `.gitattributes` (tests are not included in the package archive).
* README: installation from Packagist, data transfer to Yespo and remote monitoring, Yespo terms, cookie consent.

## 1.3.0 - 2026-11-01

Web Tracking.

* Frontend events (main, 404, category, product, cart pages) sent via the installed site script.
* Backend events - customer data, cart status, purchased items, add-to-wishlist - delivered via a
  dedicated queue to Yespo's tracker API.
* New "Web tracking" config tab: master switch and a toggle per event. The cart status is always sent from the server.
* Shared product-key resolver used consistently across tracking, order sync, and the product feed.

## 1.2.0 - 2026-10-01

Order Sync.

* Real-time order sync on order create/update (storefront and admin).
* Historical order import (button + CLI), running automatically after contact import completes.
* Order Sync config tab with an editable Magento > Yespo status mapping.
* Full order payload - items, categories, pricing, shipping, delivery address, guest orders.
* Shared retry schedule for contacts and orders.
* Monitoring-log event codes for the sync lifecycle.

## 1.1.0 - 2026-09-01

Contact Sync.

* Contact Sync block on the onboarding page - manual sync button and live stats.
* Real-time contact sync on customer register/update.
* Contact delete handling (manual or GDPR erase).
* Button-triggered and CLI bulk import of the existing customer base.
* Contact Sync config tab - phone attribute, delete mode.
* Disconnect extended to cover Contact Sync data.

## 1.0.0 - 2026-08-14

Initial release - onboarding, Web Tracking, Web Push.

* Guided onboarding - pick a Website, enter an API key, one-click Connect.
* Automatic site tracking script installation (CSP-safe, Full Page Cache-eligible).
* Automatic Web Push setup - domain registration and service worker.
* Self-healing status sync cron.
* Single Disconnect action covering all config, cron and files. It never deletes anything on Yespo's side.
* Monitoring and logging for onboarding steps.
* CSP allowlisting for Yespo hosts.
