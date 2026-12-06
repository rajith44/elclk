# ELC — order & email workflow backlog

Raised 2026-10-03 from a review of the order placement flow, the admin order
process, the order statuses and the mail layer.

**How this was produced.** Code review of `C:\xampp\htdocs\elc` plus queries against a
local copy of the `ausdev` database (dump of 2026-08-21). **No end-to-end order was
placed and no email was sent**, because that needs an admin login and a Mailtrap
login that this review could not perform. Every item is marked:

- **Confirmed** — reproduced directly against the code or the database.
- **Code review** — read in the source but not exercised at runtime; verify before fixing.

Order data in this database stops in January 2026 (apart from abandoned carts up to
July 2026), so runtime behaviour must be re-checked against production.

---

## Update 2026-10-03 — live smoke test

The mail engine on `ausdev` was switched to `smtp` with the Mailtrap sandbox host, and
a contact-form submission produced:

```
Warning: fsockopen(): Unable to connect to sandbox.smtp.mailtrap.io:2525
         (Connection refused) in .../system/library/mail/smtp.php on line 143
Error: Connection refused (111) — smtp.php line 258
  → .../extension/contact_stores/catalog/model/contact.php line 157
```

This confirms items **3**, **14**, **16** and **18** at the exact lines predicted, and
it means **`ausdev` checkout is currently broken**: with SMTP unreachable the exception
aborts `addHistory()` before the status write, so any order placed now stays at status
0. Revert the engine to `mail` until outbound SMTP works, or do not place orders on
that site.

`sandbox.smtp.mailtrap.io` is reachable on ports 2525, 587, 465 and 25 from a local
machine, so the block is on the shared host, not Mailtrap — see item 20.

---

## End-to-end test 2026-10-03 — order 194258

Created from the admin (2 × COOKIE CUTTER Rs 300 + courier Rs 450 = Rs 1,050) and
walked through every status, with Mailtrap capturing all mail. **Item 9's fix is
confirmed working** — every bridge call returned JSON instead of the gateway HTML.

| Step | Status | Notify | Customer email | Owner alert |
|---|---|---|---|---|
| Confirm (order created) | 0 | — | none | none |
| 1st history | Pending | **No** | **sent** ❌ | **sent** ❌ |
| 2nd | Processing | Yes | sent ✓ | — |
| 3rd | Shipped | **No** | none ✓ | — |
| 4th | Complete | Yes | sent ✓ | — |
| 5th | Canceled | Yes | sent ✓ | — |
| 6th | Refunded | Yes | sent ✓ | — |

Every status applied cleanly and the email bodies carry the right status name. Three
new findings came out of it — items 22, 23 and 24.

---

## P1 — blocks or corrupts the order process

### 1. Every PayHere outcome is recorded as "Pending"
**Confirmed** · `oc_setting`

```
payment_payhere_order_status_id      = 1  (Pending)   <- successful payment
payment_payhere_pending_status_id    = 1  (Pending)
payment_payhere_failed_status_id     = 1  (Pending)   <- failed
payment_payhere_canceled_status_id   = 1  (Pending)   <- cancelled
payment_payhere_chargeback_status_id = 1  (Pending)   <- chargeback
```

Paid, failed, cancelled and charged-back orders all land in the same bucket, so staff
cannot tell which orders were actually paid. Consistent with the data: Failed, Denied,
Chargeback, Refunded and Shipped have **zero** orders in the whole table.

Fix: map success → Processing, failed → Failed (10), cancelled → Canceled (7),
chargeback → Chargeback (13).

### 2. No transactional email can be delivered as configured
**Confirmed** · `oc_setting`

```
config_mail_engine        = mail              <- PHP mail(), not SMTP
config_mail_smtp_hostname = mail.hello@elc.lk <- an email address, not a host
config_email              = malindarajith@gmail.com
```

Three separate faults:

1. The engine is `mail`, so **every SMTP setting is ignored and Mailtrap receives
   nothing**. Switching the engine to `smtp` is the prerequisite for any mail test.
2. The SMTP hostname is an email address. Switching to `smtp` without fixing this
   makes things worse — see item 3.
3. The From address is a `gmail.com` address sent from the store's own server, so SPF
   and DMARC fail at the recipient. Order mail will be spam-foldered or rejected.
   Use an address on a domain the server is authorised to send for.

### 3. A mail failure aborts the order status change — FIXED AND VERIFIED ON SERVER
**Fixed and verified live 2026-10-03** · `catalog/controller/mail/order.php`

Server verification: with `ausdev` pointed at the blocked SMTP port 2525, order 194258
was moved to Processing. The status committed and the history row was written while the
mail failed — the change that would previously have been lost.

One consequence surfaced during that test and is now item 26: the AJAX response was not
JSON, so the admin UI never refreshed.

Reproduced with a CLI harness that boots the catalog application and calls
`addHistory()` directly. Two failure modes, both of which stranded the order:

| Mail failure | Before the fix | After |
|---|---|---|
| Unknown `config_mail_engine` (constructor throws) | `addHistory()` threw, status stayed 0 | status committed, failure logged |
| SMTP host refuses the connection (`send()` throws) | as above | status committed, failure logged |

Fix: each of the three sends now wraps **construction and send** in `try`/`catch`,
logging to `error.log` instead of propagating. The constructor is inside the `try` on
purpose — an unknown engine throws there, not in `send()`.

Verifying this needed care. A first harness reported success while the mail event was
never firing: `catalog/controller/startup/event.php` strips the leading `catalog/`
before registering, so a DB trigger of `catalog/model/checkout/order.addHistory/before`
is registered as `model/checkout/order.addHistory/before`. Registering the raw value
matches nothing. A deliberately-bogus mail engine was used as a discriminator to prove
the event fires before trusting any result — and that same prefix/dot handling is why
item 4's `stock_notify` trigger never fires.

**Still outstanding:** the `fsockopen` warning is printed before the exception is
thrown, so on a web request with `error_display` on it is still echoed into the
response. That is item 18 and needs a separate change in `system/library/mail/smtp.php`.

Original analysis below.

---

`mail/order` is bound to `catalog/model/checkout/order.addHistory/**before**`
(confirmed in `oc_event`), and the send has no `try`/`catch`. The status write and the
`oc_order_history` insert happen *after* it. An SMTP exception therefore leaves a paid
order at `order_status_id = 0`, which the admin order list hides
(`admin/model/sale/order.php` filters `order_status_id > 0`).

This is why item 2 must be fixed carefully: pointing the engine at a bad SMTP host
would convert "no emails" into "no orders".

There are already **10,446 orders at status 0** in this database. Worth checking how
many are genuine abandoned carts and how many are this failure.

### 4. Back-in-stock notifications never fire
**Confirmed** · `oc_event` rows for `stock_notify`

```
registered: admin/model/catalog/product/editProduct/before
core style: admin/model/customer/customer_approval.approveAffiliate/after
                                                 ^ dot, not slash
```

The trigger uses a slash where the dispatcher emits a dot before the method, so the
prefix match never succeeds. Restocking a product notifies nobody — and that event is
the feature's only trigger.

Note `extension/stock_notify/admin/controller/event/product.php` instantiates a
`Opencart\Catalog\...` class from the admin application, which is not autoloadable
there — so fixing the trigger alone will raise "class not found". Both need fixing
together. (**Code review** for the second part.)

### 5. Subscribers are marked notified even when the mail fails
**Code review** · `extension/stock_notify/catalog/model/module/stock_notify.php:152-153,253-255`

`$mail->send()`'s return value is discarded, then `markNotified()` runs. With the
current `mail` engine returning `false` on failure, subscribers are permanently
consumed without ever receiving an email.

---

## P2 — wrong data, silent failures, security

### 6. PayHere callback accepts unsigned requests when no secret is set — FIXED LOCALLY
**Fixed 2026-10-03, awaiting upload** ·
`extension/payhere/catalog/controller/payment/payhere.php`

`$verified` now starts as `false`, the callback returns early (and logs) when no secret
is configured, and the signature conditions are stated positively so verification has
to be earned rather than merely not-disproved.

Care was needed: the original block only ever *cleared* `$verified`, so flipping the
default without rewriting the conditions would have rejected every genuine callback and
broken payments outright. The rewritten expression was checked against a simulation of
the PayHere signature:

| Case | Result |
|---|---|
| genuine callback | accepted |
| tampered amount / status / merchant id | rejected |
| **no signature at all (the attack)** | **rejected** |
| signature made with a different secret | rejected |
| subscription with a differing amount | accepted (unchanged) |

Subscriptions still skip the amount comparison — a recurring installment legitimately
differs from the order total. That remains open.

Original analysis below.

---

`$verified = true;` is the default and the signature check is wrapped in
`if ($secret)`. The admin save routine never requires the secret.

`payment_payhere_secret` **is currently set** (40 chars), so this is latent rather than
live. It becomes exploitable the moment the field is cleared — anyone could then POST
`order_id` + `status_code=2` and have the shop mark the order paid. Default `$verified`
to `false` and reject when the secret is unconfigured.

### 7. Successful PayHere payments store no transaction reference — FIXED LOCALLY, needs API keys
**Fixed 2026-10-03, awaiting upload and credentials** · uses the PayHere Retrieval API

A successful callback now looks the payment up through PayHere's Retrieval API
(`/merchant/v1/payment/search?order_id=…`, authenticated by an OAuth
`client_credentials` token from `/merchant/v1/oauth/token`), stores the returned
`payment_id` via `editTransactionId()`, and writes a history comment carrying the
method, masked card, amount and net. It also logs a warning when PayHere's own
`status` is not `RECEIVED` or its amount disagrees with the order total.

Deliberately **confirmation, not authorisation**: the md5sig check is still the gate. A
lookup that fails returns `[]` and is recorded as "no detail", never as "not paid" — a
network blip or a rate limit must not reject a real payment. Tokens are cached for just
under their lifetime because `/merchant/v1/` allows only 20 requests per 10 seconds.

**Two things are needed before this does anything:**

1. In PayHere, Settings > API Keys, create a key with the **Automated Charging API**
   permission and paste the App ID and App Secret into the payment method's new fields.
2. For live (not sandbox), email PayHere your server IP for whitelisting, and whitelist
   the domain when creating the key.

**Not yet verified against the real API** — `ausdev`'s merchant id is the placeholder
`asdasdasdasweqweqwe` and no API key exists, so only the syntax and the control flow
have been checked. Confirm with a sandbox payment once the keys are in.

Original analysis below.

---

The history comment is only built for the failure branch, and
`editTransactionId()` is never called. Every successful order gets a blank history row
and an empty `oc_order.transaction_id`, leaving staff nothing to reconcile or refund
against. Failed payments, ironically, do carry detail.

### 8. The token API is unusable
**Confirmed** · database

`oc_api_session` **does not exist** in the database, though
`catalog/model/setting/api.php` queries it on every `api/*` request carrying a token.
`oc_api_ip` also has **0 rows** while the same model requires an IP match. Any external
integration or gateway callback using token auth fails with a MySQL "table doesn't
exist" error.

### 9. Admin cannot change any order status — the store selector hijacks the order AJAX
**CONFIRMED LIVE 2026-10-03 · fix written, awaiting upload · this is the most serious item here**

Reproduced on `ausdev` against order 194257. "Add History" with status Pending and
Notify on returned:

```
sale/order.call&call=history_add&order_id=194257
→ HTTP 200, text/html, <title>Choose Your Store</title>
```

The region gateway's HTML instead of JSON. No history row was written, the status did
not change, no email was sent, and **no error was shown to the admin** — the button
simply appears to do nothing.

Cause: `admin/controller/sale/order.php` builds the Catalog instance at step 1 and only
assigns `route = api/order` at step 3, so the startup controller's `api/` bypass sees
`action_default` instead. Note `createStoreInstance()` sets the *config* value
`application` to `Catalog`, so only the PHP `APPLICATION` constant distinguishes the
two contexts.

Fix applied locally in `extension/store_selector/catalog/controller/startup/store_selector.php`:
bail out unless `APPLICATION === 'Catalog'`. Verified locally that the storefront
gateway still redirects when no region is chosen and loads normally once one is.
Re-test on the server after upload.

Original note below.

---

The admin→catalog bridge builds a store instance whose request has no cookies and whose
route is not yet `api/order` when the startup actions run, so the store selector's
`api/` bypass may not apply and it may issue a redirect instead of returning JSON. The
"Add History" button's only error handler is `console.log`, so this would present as
"the button does nothing".

**The order history data neither confirms nor refutes this** — this database has no
order history after January 2026, while the store selector shipped in July 2026. Test
on a live order before acting on it.

### 10. Success page is not gated on payment
**Code review** · `catalog/controller/checkout/success.php:17-29` ·
`extension/payhere/catalog/view/template/payment/payhere_pay.twig:76-78`

The success page checks only that a session order id exists, never the order's status.
The onsite PayHere widget redirects there from `onCompleted`, which fires when the
payment window closes rather than only on approval. A declined card can therefore show
"Your order has been placed" and clear the cart.

### 11. Onsite PayHere sends sandbox as a truthy string
**Code review** · `payhere_pay.twig:42`

`sandbox: "{{ sandbox ? 'true' : 'false' }}"` emits the JavaScript string `"false"` in
live mode, which is truthy. With onsite checkout enabled and test mode off, the
embedded form would run against the sandbox with live merchant credentials.

### 12. Customer custom fields are lost in the one-page checkout
**Code review** · `extension/ajax_quick_checkout/.../order.php:492` vs
`catalog/model/checkout/order.php:355`

Written with `serialize()`, read back with `json_decode()`, which yields `null`. Every
custom field captured at checkout is empty in the admin order view and in the order
email.

### 13. The one-page checkout bypasses the core order model
**Code review** · `extension/ajax_quick_checkout/.../order.php:33-153,197-321`

Raw SQL against `oc_order` instead of `addOrder()`/`editOrder()`, so no
`addOrder`/`editOrder` events fire — any analytics, ERP or courier integration hooked
to them is dead on this path. It also rewrites `date_added` on every AJAX update, which
corrupts date-ordered admin lists.

### 14. PHP errors are displayed to visitors
**Confirmed** · `config_error_display = 1`

Warnings and traces are rendered into pages and into AJAX responses, which both leaks
server paths and corrupts JSON payloads. Turn off on any public host; keep
`config_error_log` on.

---

## P3 — correctness, hygiene

### 15. `$thid` typo disables affiliate validation — FIXED LOCALLY
**Fixed 2026-10-03, awaiting upload** · `catalog/controller/api/order.php:418`

`isset($thid->request->post['affiliate_id'])` — the branch is dead, so commission
silently resolves to 0.

### 16. Contact form reports success when the email failed
**Code review** · `extension/contact_stores/catalog/model/contact.php:150-159`

The send result is discarded and `true` is returned unconditionally, and there is no
`try`/`catch`. Customers are told "message sent" for enquiries that were never
delivered — and an SMTP exception loses the message with no log of its contents.

### 17. Unused order statuses
**Confirmed** · `oc_order`

Shipped, Denied, Canceled Reversal, Failed, Refunded, Reversed, Chargeback, Expired and
Voided have zero orders. Partly a consequence of item 1. Decide which statuses the
business actually uses and remove or start using the rest — an unused status list makes
the admin dropdown misleading.

### 18. SMTP adaptor robustness
**Code review** · `system/library/mail/smtp.php`

Relevant once the engine is switched to `smtp`: `fsockopen()` is not error-suppressed
(line 143) so a warning is echoed into responses; no `QUIT` is sent and the socket
leaks on any exception (line 254); `EHLO` uses `getenv('SERVER_NAME')`, which is empty
under cron, so cron mail can be rejected while web mail works.

### 19. `array +` instead of `array_merge` for status lists
**Confirmed — no current impact** ·
`catalog/model/checkout/order.php:800,833,926`

`config_processing_status + config_complete_status` uses PHP's array union, which drops
right-hand elements at duplicate integer keys rather than appending them.

With this store's current settings it changes nothing: processing is `["5","1","2","12","3"]`
and complete is `["5","3"]`, so both complete statuses are already present. **It becomes
a live bug the moment a complete status is set that is not also in the processing
list** — stock would not be decremented and coupons would stay reusable. Worth changing
to `array_merge` while it is cheap.

---

### 20. The host blocks outbound SMTP on 2525 — RESOLVED, use port 587
**Resolved 2026-10-03** · keep for the record

Port **587 works** on `ausdev`; 2525 is refused. The host permits outbound SMTP only on
the standard submission port, so **587 is the port to use in every environment** — do
not copy Mailtrap's default 2525 into the live store's settings.

Original finding below.

---

`ausdev` cannot open a TCP connection to `sandbox.smtp.mailtrap.io:2525` —
"Connection refused (111)", which is an active rejection rather than a timeout, the
signature of a host firewall. The same host and port are reachable from a local
machine, so Mailtrap is fine and the restriction is on the shared hosting
(`/home3/minipaba1a/`), which commonly blocks outbound SMTP to limit spam.

Options: try ports 587 and 465 (some hosts only block 25 and 2525); ask the host to
permit outbound SMTP; or run email testing against a local install, which can reach
Mailtrap.

Until this is resolved the store cannot send mail through any external provider, and
with the engine set to `smtp` it also cannot complete an order (item 3).

### 21. Front-end assets have no cache-busting parameter
**Confirmed** · 2026-10-03

`extension/contact_stores/.../contact.css` and `contact.js` are referenced without a
version query string. After the z-index fix was deployed, a browser that had already
visited the page kept serving the old files and the fix appeared not to work —
reproduced in testing. Returning customers will see stale CSS and JS after every
deployment until their cache expires.

Add a version parameter (`?v=…`) to the custom extension assets, ideally derived from
the extension version or file mtime.

### 22. "Notify Customer" is ignored on the first status change
**CONFIRMED LIVE 2026-10-03** · `catalog/controller/mail/order.php:49-51`

On order 194258 the first transition was made with Notify **off**. The admin history
records "Customer Notified: No", but Mailtrap received **two** emails — the full order
confirmation to the customer and the new-order alert to the store.

Staff therefore cannot stage an order quietly: any order moved off status 0 emails the
customer, and the audit trail says it did not. Subsequent transitions honour the flag
correctly (Shipped with Notify off sent nothing), so the fault is isolated to the
`!$order_info['order_status_id'] && $order_status_id` branch.

### 23. Every status-change email has the same subject
**Confirmed live 2026-10-03**

Processing, Complete, Canceled and Refunded all arrive as:

```
ELC, Everybodylovescupcakes - Order Update 194258
```

A customer scanning their inbox cannot tell a shipment from a cancellation or a refund
without opening each one, and four identical subjects in a row look like duplicates.
Put the new status in the subject.

### 24. The admin's internal comment is emailed to the customer verbatim
**Confirmed live 2026-10-03**

The Refunded email body contained the exact text typed into the admin comment box:

```
The comments for your order are:
Test: Refunded, notify ON
```

This is stock OpenCart behaviour, but it is not obvious from the admin UI, where the
field just reads "Comment". Staff writing an internal note ("customer disputed, refund
forced") with Notify on will send it straight to the customer. Either relabel the field
in the admin template or add a separate internal-only note.

### 25. Trishaw shipping quotes a different city than the delivery address
**Confirmed live 2026-10-03**

With the shipping address zone set to **Adampan**, the shipping methods returned:

```
Courier delivery, 1-3 working days Rate - Adampan    - Rs. 450.00   correct
Next Day Trishaw Delivery          - Akarawita  - Rs. 400.00   wrong city
```

`next_day_trishaw_delivery_rate` resolves a different city from the one on the address,
so it can quote the wrong rate. Note this extension and `courier_service` are
byte-identical clones (item 3 in the original list), yet only one resolves correctly —
worth diffing their live rate tables as well as their code.

### 26. A mail warning corrupts the admin's JSON response — FIXED LOCALLY
**Confirmed live, then fixed 2026-10-03, awaiting upload** · `fsockopen()` is now suppressed in `system/library/mail/smtp.php`; verified that no warning reaches the output while the exception is still raised, caught and logged. Turning off `config_error_display` (item 14) is still worth doing as defence in depth.

**Original finding** · `system/library/mail/smtp.php:143` + `config_error_display`

Observed while verifying item 3. With SMTP unreachable, `fsockopen()` raises a PHP
warning *before* the exception is thrown. `config_error_display` is on, so the warning
is echoed into the response:

```
<b>Warning</b>: fsockopen(): Unable to connect to sandbox.smtp.mailtrap.io:2525 …
```

The status change succeeded, but the admin's `dataType: 'json'` call could not parse
the body, so the history table never refreshed and no success message appeared. To the
operator the button looks like it did nothing — and the natural response is to click
again, adding a duplicate history row and a duplicate customer email for every retry.

Two independent fixes, both worth doing:

1. Suppress the warning at source — `@fsockopen(...)` in `system/library/mail/smtp.php`
   — so the exception is the only signal. This is part of item 18.
2. Turn off `config_error_display` on any non-local host (item 14). PHP warnings should
   never reach a response body, least of all a JSON one.

### 27. POS stock sync pointed at a dead host — FIXED LOCALLY
**Confirmed and fixed 2026-10-03** · `admin/controller/catalog/sync.php`

The hard-coded endpoint `https://api-printacake.posbill.net/api/app/stock-list` does
not resolve — `curl` returns HTTP 000. Every sync run against it has failed. The host
the previous system used, `https://printacake-api.retailmaster.lk/api/app/stock-list`,
answers with HTTP 200 and 444 KB of stock data (2,500 items, all Active).

Changes:

- Endpoint and token now read from `config_pos_sync_url` / `config_pos_sync_token`,
  seeded on load so they can be rotated without editing source. The old hard-coded
  Bearer token (the well-known jwt.io demo token) is gone from the code — note the POS
  accepts it, so it is doing no real authentication.
- `CURLOPT_TIMEOUT` was `0`, meaning no limit: an unresponsive POS would hang the admin
  request indefinitely. Now 120s with a 15s connect timeout.

**What the sync will actually do**, measured against the catalogue:

| | |
|---|---|
| POS barcodes | 2,497 |
| matching `oc_product.sku` | **1,331** |
| matching `oc_product_code.value` | 1 |

So roughly half the POS catalogue maps onto products; the remaining ~1,166 items have no
matching SKU and will be logged as skipped. The option-level path is effectively unused
in this schema — worth deciding whether the unmatched items should create products or
are simply not sold online.

### 28. Dashboard shortcut for the POS sync — ADDED LOCALLY
**Added 2026-10-03** · `admin/controller/common/dashboard.php`, `dashboard.twig`, language

A "Sync POS Stock" button now sits in the dashboard header, shown only to users with
`access` permission on `catalog/sync`. It opens the sync screen rather than firing the
run straight from the dashboard: the job covers 2,500 items and the sync page already
carries the progress UI and the run history, so a fire-and-forget button with no
feedback would be worse. Say if a one-click run is preferred.

---

## Cannot be tested without access

These need a login this review could not perform:

1. **Place a real order end to end** and watch each status transition.
2. **Confirm what Mailtrap actually receives** — nothing can arrive until item 2 is fixed.
3. **Exercise the admin status workflow** (item 9 in particular).

To unblock: point the store at the Mailtrap sandbox (Settings → Mail → Mail Engine =
SMTP, with the host, port, username and password from the Mailtrap sandbox page), then
place a test order and walk it through each status.
