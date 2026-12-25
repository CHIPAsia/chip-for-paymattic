# Threat model: CHIP for Paymattic
<!-- threat-model-format: 1 -->

## System
WordPress plugin that adds CHIP as a payment method to Paymattic Pro (WPPayForm). It runs inside the merchant's WordPress site and is wired from `chip-for-paymattic.php` into Paymattic's payment-method, settings, submission and IPN hooks.
The gateway is registered only when Paymattic Pro is active; outbound traffic goes to the CHIP API at https://gate.chip-in.asia/ and the payer completes payment on CHIP's hosted checkout.
The merchant (WordPress administrator) installs the plugin and sets a brand id and secret key, globally and optionally per form; the payer interacts only with a form and with the checkout page hosted by CHIP.
Deployment facts: a WordPress site reachable from the internet, operated for one merchant, with Paymattic Pro active (assumed); the payment callback is a public URL reachable without authentication (shown by the code); credential options live in the site's `wp_options` table and are not shared between sites (assumed).
Development files that do not ship in the WordPress.org package: `.github/` workflows, `README.md`, `composer.json`, `package.json` and dotfiles. The repository has no test suite.

## Principals
- P1 Payer / website visitor: unauthenticated visitor who submits a Paymattic form. Controls: the form's field values (name, email and any other field), which form is submitted, and return query parameters (`wppayform_payment`, `payment_method`, `submission_hash`, `type`). Trusted for: nothing; amounts and currency must come from the stored transaction.
- P2 Unauthenticated callback caller: any HTTP client that can reach the site and name a submission id; CHIP itself calls the same URL. Controls: `payment_method` and `submission_id` on the notify/callback request. Trusted for: nothing; a call may only cause a status read, never set a status itself.
- P3 CHIP payment API (remote service): the CHIP API answering over TLS with the merchant's bearer key. Controls: the purchase object returned by `GET /purchases/{id}/` (status, reference, purchase total, id, checkout_url) and the payment-method list. Trusted for: reporting the status, total and checkout URL of the purchase that the credential pair identifies; nothing outside that purchase.
- P4 WordPress administrator (merchant operator): user with `manage_options`. Controls: every CHIP setting through the CHIP Settings page (secret key, brand id, due-strict and timing, payment title, per-form overrides, reset, JSON import/export) and the same credentials via Paymattic's own payment-settings screen. Trusted for: all plugin configuration and the credentials themselves; a change affects every form on the site.
- P5 Repository maintainer / CI: contributor with push and tag rights on the GitHub repository, and holders of its secrets. Controls: code, tags and workflow files that become the published package; SVN credentials come from repository secrets. Trusted for: release content.

## Assets
- A1 Payer payment integrity: a submission marked paid without a paid CHIP purchase whose reference is this transaction, or a charge whose amount, currency or brand differs from the stored transaction.
- A2 CHIP API credentials: secret key and brand id stored in `paymattic_chip` and `wppayform_payment_settings_chip`. Disclosure lets anyone create, read and refund purchases on the merchant's CHIP account.
- A3 Paymattic records: submission and transaction rows (status, payment_total, charge_id, payment_note, confirmation URLs) and the activity log.
- A4 Site integrity: the plugin's settings option and the admin pages that render it; an unauthorised write or script there runs in the merchant's session.
- A5 Release integrity: the package published to wordpress.org matches the reviewed repository tree.

## Wanted
- W1 A submission or transaction moved to paid, or its amount altered, by a principal below P4 without a CHIP purchase whose reference is the transaction. Where: S1, S2, S4. Why: direct payment fraud. (assumed)
- W2 A purchase created for an amount, currency, brand or credential pair other than the stored transaction and the resolved form settings (price from submitted fields, another form's credentials reused). Where: S1, S4. Why: undercharging or charging another account. (assumed)
- W3 The secret key or brand id read, exported or overwritten by a principal without `manage_options`. Where: S3. Why: account takeover at CHIP. (assumed)
- W4 Script or markup from settings input, import or the payment title persisted or reflected in admin or form output. Where: S3, S1. Why: admin-session compromise. (assumed)
- W5 A CHIP API request sent to a host other than the configured base, with TLS verification off, or the credential sent anywhere other than the CHIP API. Where: S4. Why: credential exfiltration. (assumed)
- W6 A release or tag workflow that exposes a secret or publishes files outside the reviewed tree. Where: S5. Why: supply-chain compromise of every site. (assumed)
- W7 A callback or return request that changes state without reaching CHIP, or leaves a submission's lock held so later callbacks cannot complete. Where: S2. Why: false paid state and stuck orders. (assumed)

## Not wanted

## Validation
- V1 A payment-integrity finding names the request (URL and parameters, or form fields), the principal that sends it, the handler path, and where the status or amount check is passed or bypassed. (assumed)
- V2 A callback finding shows both the request the attacker sends and the CHIP API response the code relies on, including the `reference` comparison and the lock handling. (assumed)
- V3 A settings or credential finding names the capability or nonce check that is missing or that the attacker already satisfies, and the option key read or written. (assumed)
- V4 A release finding names the workflow, its trigger event, and the secret or file at issue; it is shown by reading the workflow, not by running it. (assumed)
- V5 There is no test or harness for security properties in this repository and the review executes nothing; a finding is supported by the named handler and its callees. (assumed)

## Surfaces
### S1 Checkout start and payer return
- paths: `includes/class-processor.php`, `includes/class-element.php`
- reached by: P1, P4
- input: submitted form field values, form id, and the return query parameters (`wppayform_payment`, `payment_method`, `submission_hash`, `type`).
- invariants:
  - I1 Purchase price, currency and reference come from the stored Paymattic transaction, never from submitted field values. Enforced: `includes/class-processor.php` `handle_purchase`, `is_form_currency_supported`.
  - I2 A form's own credential pair is used when that form's customization switch is on, otherwise the global pair; API clients are cached per credential pair. Enforced: `includes/class-processor.php` `get_settings`; `includes/class-api.php` `get_instance`.
  - I3 No purchase id from CHIP means no state change and a 422 JSON error; `charge_id` is stored only from the CHIP response. Enforced: `includes/class-processor.php` `handle_purchase`.
  - I4 The payer is sent only to the `checkout_url` CHIP returned (through `esc_url`), and the after-payment URL is built server-side from the form's confirmation settings. Enforced: `includes/class-processor.php` `handle_purchase`, `redirect`, `getSuccessURL`.
  - I5 A subscription submission is refused rather than turned into a one-off charge. Enforced: `includes/class-processor.php` `validate_subscription`.
  - I6 A return request must carry the submission's own `submission_hash` before the handler redirects or reads the purchase. Enforced: `includes/class-processor.php` `redirect`.
- sinks: outbound purchase creation carrying the merchant bearer key; `wp_send_json_success` / `wp_send_json_error`; `wp_redirect`; transaction and submission writes.

### S2 Payment status callback and return verification
- paths: `includes/class-processor.php`
- reached by: P1, P2, P3
- input: `payment_method`, `submission_id` from the callback request, and the purchase fetched from the CHIP API.
- invariants:
  - I1 The caller is not trusted for state: only `payment_method=chip` with an integer `submission_id` is handled, and every status write is gated by a fresh CHIP purchase read. Enforced: `includes/class-processor.php` `callback`, `success_callback`.
  - I2 No status change happens unless the CHIP purchase `reference` equals the Paymattic transaction id. Enforced: `includes/class-processor.php` `success_callback`, `redirect`.
  - I3 A transaction is set paid only when CHIP reports `paid`, `cleared` or `settled`; it is set failed only on a terminal failure (`cancelled`, `error`, `expired`) and never when already paid; unpaid/intermediate statuses leave the record unchanged. Enforced: `includes/class-processor.php` `success_callback`, `redirect`, `handlePaid`, `handleFailed`.
  - I4 Both status handlers act only on transactions whose `payment_method` is `chip`. Enforced: `includes/class-processor.php` `handlePaid`, `handleFailed`.
  - I5 Concurrent callbacks for one submission are serialised by a MySQL named lock held across read-decide-write and released in a `finally` block; a lock result other than 1 is treated as busy. Enforced: `includes/class-processor.php` `success_callback`, `redirect`, `acquire_payment_lock`, `release_payment_lock`.
  - I6 Values written to the transaction and submission come from the sanitised CHIP response, not from the callback request. Enforced: `includes/class-processor.php` `handlePaid`.
  - I7 An already-paid transaction skips the outbound CHIP read, a failed CHIP read answers retryable 503, and callback hits are throttled with an atomic per-submission per-minute counter. Enforced: `includes/class-processor.php` `success_callback`, `callback_rate_allowed`.
- sinks: transaction status, payment_total, charge_id and payment_note updates; submission payment_status update; `wppayform/form_payment_success` actions; activity log; payer redirect.

### S3 Admin settings page and CHIP settings screens
- paths: `includes/class-chip-ff-settings-page.php`, `includes/class-chip-ff-settings.php`, `includes/admin/*.php`, `includes/class-settings.php`, `includes/chip-ff-functions.php`, `includes/assets/**`
- reached by: P4, and Paymattic's authenticated admin REST routes
- input: POST `paymattic_chip[...]` field values, `chip_ff_transient[reset|reset_section|section]`, `chip_ff_import_data` JSON, GET `action=chip-ff-export&unique=..&nonce=..`, and the credential pair sent to Paymattic's save and verify routes.
- invariants:
  - I1 Every settings write requires a valid `chip_ff_options_nonce` nonce and `current_user_can(manage_options)`; otherwise the request returns without writing. Enforced: `includes/class-chip-ff-settings-page.php` `maybe_save`.
  - I2 Only ids in the page's registered field map are written; each value is sanitised by its field callback or `wp_kses_post(_deep)`, and a value failing its `validate` callback reverts to the stored value. Enforced: `includes/class-chip-ff-settings-page.php` `sanitize_and_validate`.
  - I3 Reset, per-section reset and JSON import go through the same field map and the same nonce and capability gate; a non-array or empty JSON import is rejected with an error notice. Enforced: `includes/class-chip-ff-settings-page.php` `maybe_save`.
  - I4 Export requires `chip_ff_backup_nonce`, a `unique` equal to the page's slug, and the page capability before the option JSON is streamed. Enforced: `includes/class-chip-ff-settings-page.php` `export_options`.
  - I5 The page and its export action are registered only for the `manage_options` capability, and the page renders only after the capability check. Enforced: `includes/class-chip-ff-settings.php` `createOptions`; `includes/class-chip-ff-settings-page.php` `add_admin_menu`, `render`.
  - I6 Every value echoed into the settings markup is escaped with `esc_attr`, `esc_html`, `esc_url`, `esc_textarea` or `wp_kses_post`. Enforced: `includes/class-chip-ff-settings-page.php` `render`, `render_field`, `render_field_control`, `attributes`.
  - I7 Paymattic's own payment-settings screen refuses to save an empty secret key or brand id, and the verify filter only reads CHIP and returns a status. Enforced: `includes/class-settings.php` `validateSettings`; `includes/class-processor.php` `verify_keys`.
  - I8 Paymattic Pro's save/verify routes are registered under `AdminPolicy` (`AccessControl::hasEndPointPermission` capability checks) on authenticated admin REST routes. Verified in WPPayForm Pro `src/Routes/api.php` and `src/GateWays/PaymentController.php` (reviewed on wptest, not vendored here).
- sinks: `update_option('paymattic_chip')`; option export download; admin markup output; outbound credential check.

### S4 CHIP API client
- paths: `includes/class-api.php`
- reached by: P3, P4, and P1/P2 indirectly through S1 and S2
- input: credential pair from settings; purchase id, currency and language from callers; JSON responses from the CHIP API.
- invariants:
  - I1 Every request goes to the constant `PYMTC_CHIP_ROOT_URL` api/v1 base with `Authorization: Bearer <secret key>`; no caller-supplied host or full URL is used. Enforced: `includes/class-api.php` `call`, `request`; `chip-for-paymattic.php` `define`.
  - I2 A transport error, a non-2xx status, unparseable JSON or a body carrying `errors` is returned as `null` (failure), never as a successful result. Enforced: `includes/class-api.php` `request`, `call`.
  - I3 TLS verification is on by default and turned off only by the site's `paymattic_chip_sslverify` filter. Enforced: `includes/class-api.php` `request`.
  - I4 Credential pairs are never mixed: one instance exists per `secret_key|brand_id` pair. Enforced: `includes/class-api.php` `get_instance`.
- sinks: HTTP requests carrying the bearer secret key; decoded response handed to payment logic.

### S5 Repository release pipeline
- paths: `.github/workflows/*.yml`, `.gitattributes`
- reached by: P5
- input: repository content and tags, commit messages, manual dispatch, and repository secrets.
- invariants:
  - I1 Workflows that use SVN credentials run only on a version-tag push (`paymattic-upload-v*`) or on `workflow_dispatch`, never on `pull_request`. Enforced: `.github/workflows/paymattic.upload.yml`, `.github/workflows/paymattic.release.yml`.
  - I2 SVN credentials come only from GitHub repository secrets and are not written into repository files. Enforced: `.github/workflows/paymattic.upload.yml`, `.github/workflows/paymattic.release.yml`.
  - I3 The uploaded tag directory is built with an explicit exclude list that drops dotfiles (including VCS metadata) and the dev manifests `composer.json`, `package.json`, `README.md`; the upload aborts when the tag already exists in SVN. Enforced: `.github/workflows/paymattic.upload.yml`.
  - I4 The published version is derived from the tag ref, and the release workflow only syncs `readme.txt` from the newest SVN tag. Enforced: `.github/workflows/paymattic.upload.yml`, `.github/workflows/paymattic.release.yml`.
  - I5 Every `uses:` reference is pinned to a full commit SHA, the PHPCompatibility tooling is pinned to exact versions, and the WP-CLI PHAR is downloaded from a pinned release with SHA-256 verification. Enforced: `.github/workflows/*.yml`.
  - I6 SVN certificate validation stays on, checkouts are anonymous, and commit passwords arrive on stdin rather than argv. Enforced: `.github/workflows/paymattic.upload.yml`, `.github/workflows/paymattic.release.yml`.
- sinks: SVN commit to wordpress.org; published plugin files; GitHub secrets.

### S6 Plugin lifecycle: bootstrap, activation, uninstall
- paths: `chip-for-paymattic.php`, `uninstall.php`
- reached by: P4, P5, and WordPress itself
- input: install, activate and delete actions from the site's plugin administration, and the plugin files themselves.
- invariants:
  - I1 Every PHP entry file exits unless `ABSPATH` is defined; `uninstall.php` exits unless `WP_UNINSTALL_PLUGIN` is defined. Enforced: `chip-for-paymattic.php`, `uninstall.php`.
  - I2 Gateway classes and hooks are instantiated only when `WPPayFormPro` and its `BasePaymentMethod` exist; without Paymattic Pro the plugin registers only its settings framework. Enforced: `chip-for-paymattic.php` `load_chip_for_paymattic_csf`.
  - I3 Uninstall removes only the plugin's own option names and deletes no submissions, transactions or Paymattic settings. Enforced: `uninstall.php`.
- sinks: option deletion; hook registration on every page load.

## Global invariants
- G1 No request-supplied host, scheme or full URL reaches `wp_remote_request`; all outbound calls use the constant CHIP base URL and the stored credential pair. Enforced: `chip-for-paymattic.php` `define`; `includes/class-api.php` `request`.
- G2 The secret key and brand id are rendered only inside the capability-gated settings page and its export, and appear in no front-end output. Enforced: `includes/class-chip-ff-settings-page.php` `render_field_control`, `export_options`.
