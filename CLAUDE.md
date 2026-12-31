# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

ELC — an **OpenCart 4.1.0.3** storefront for a Sri Lankan bakery/cake business, serving two regions (Sri Lanka and Australia) from one codebase. Runs locally on XAMPP at `http://elc.local/` against MySQL database `elc` (table prefix `oc_`).

There is **no build system, no test suite, no linter, and no package manager** at the project root. PHP files are served directly by Apache. The only `package.json`/`gulpfile.js` in the tree belong to a vendored third-party extension and are not part of this project's workflow. Do not invent build or test commands.

## Commands

Everything runs through XAMPP (Apache + MySQL) with the docroot at `C:/xampp/htdocs/elc/`. There is nothing to compile — edit a `.php` or `.twig` file and reload.

```bash
php extension/<code>/install.php
```

Custom extensions are installed by a **standalone CLI installer**, not through the admin marketplace. Each `install.php` bootstraps `config.php`, opens a raw `mysqli` connection, and does the registration work itself: inserts into `oc_extension`, seeds `oc_setting` defaults, registers `oc_event` / `oc_startup` rows, creates its own tables, and grants `access`/`modify` on its route to every `oc_user_group`. Installers are idempotent (`DELETE` then `INSERT`, or `INSERT IGNORE`), so re-running is safe.

```bash
php extension/<code>/fix_permissions.php
```

Re-grants admin permissions only. Use this when an extension's settings page returns a permission error — most often after adding a new user group. Available for `stock_notify`, `store_selector`, and `contact_stores`.

Clearing caches after template or setting changes means deleting `system/storage/cache/` (gitignored) — Journal 3 also caches compiled CSS under its own storage.

`cron.php` is the entry point for scheduled jobs, dispatching to `cron/cron`.

## Architecture

Standard OpenCart 4 MVC-L (Model / View / Controller / Language) with three entry points: [index.php](index.php) → catalog, [admin/index.php](admin/index.php) → admin, and [cron.php](cron.php). Each has its own `config.php` defining `DIR_*` and `DB_*` constants.

### Journal 3 is a second application, not a skin

The commercial **Journal 3** theme (v3.2.8, licensed — see the license `.txt` at root) is the only theme and is deeply woven in. `catalog/controller/journal3/` holds ~65 controllers and `system/library/journal3/` carries its own vendored dependency tree. It owns page composition, module rendering, and much of the admin design UI. When a storefront change doesn't take effect, check whether Journal 3 is rendering that region before editing core templates. Journal 3 fires its **own event triggers** (e.g. `catalog/view/journal3/products/after`) that custom extensions hook into — core OpenCart triggers alone are often not enough.

### Extension layout and naming

Custom code lives under `extension/<code>/{admin,catalog}/{controller,model,view,language}/<type>/<name>.php`, mirroring the core tree. Namespaces are derived mechanically:

```
extension/stock_notify/catalog/controller/module/stock_notify.php
  → Opencart\Catalog\Controller\Extension\StockNotify\Module\StockNotify
```

Routes follow `extension/<code>/<type>/<name>` and, for events, `extension/<code>/<type>/<name>.<method>`. Each extension carries an `install.json` manifest (name, codename, version, author).

### Custom extensions

| Code | Type | Notes |
|---|---|---|
| `store_selector` | module + **startup** | SL↔AU region gateway. Runs on **every request** — see below. |
| `payhere` | payment | PayHere gateway (Sri Lanka), one-off and subscription, md5sig callback |
| `courier_service` | shipping | Province/city × weight rates, seeded for all 25 SL districts |
| `next_day_trishaw_delivery_rate` | shipping | Byte-identical clone of `courier_service` — see below |
| `stock_notify` | module | "Notify me when back in stock" subscriptions + admin console |
| `chatbot` | module | Product search / FAQ / order status, OpenAI fallback via `callAi()` |
| `contact_stores` | module | Contact page with AU + SL store details and maps |
| `instagram_feed` | module | Instagram Graph API feed |
| `ajax_quick_checkout` | module | Dreamvention one-page checkout; depends on `dv_dialogify`, `dv_opencart_patch`, `dv_simple_html_dom` — do not remove those |

### The store selector runs on every request

[extension/store_selector/catalog/controller/startup/store_selector.php](extension/store_selector/catalog/controller/startup/store_selector.php) is registered in `oc_startup` and executes before every controller. It resolves a region from cookie, host, or IP geolocation and **may issue a redirect**. It carries an explicit route allowlist (the gateway/select routes, `contact`, maintenance, `error/not_found`) plus a blanket skip for `api/*`.

Link-preview and search bots (WhatsApp, Facebook, Telegram, Viber, Google, Bing ... matched by User-Agent in `isBot()`) are let through without a redirect or a region cookie (2026-12-16). Before that every shared category/product link previewed as the "Choose Your Store" page instead of the item and its `og:image`, and search engines only saw the gateway. If a new preview service shows the store chooser, add its User-Agent to that regex.

If you add a route that must be reachable before a region is chosen — a webhook, a callback, an AJAX endpoint — **add it to the `$ignore` array**, or it will be redirected to the region gateway and break.

Note: these source files were saved with doubled blank lines between every statement. That is cosmetic, not a corrupted file.

### POS inventory sync lives in core, not in an extension

[admin/controller/catalog/sync.php](admin/controller/catalog/sync.php) + [admin/model/catalog/sync.php](admin/model/catalog/sync.php) pull a stock list from an external POS (`api-printacake.posbill.net`) and update product and product-option price/quantity **matched by SKU**, writing a run log plus per-item detail rows. Its schema is [install_sync.sql](install_sync.sql), applied lazily by `checkInstall()` on first page load rather than by an installer script. The menu entry is wired into `admin/controller/common/column_left.php`.

## Core modifications — these are not upgrade-safe

Several changes live in core paths instead of `extension/`, so an OpenCart point release will overwrite them. Know about these before touching the affected files or upgrading:

- `system/helper/watermark.php` — **new file**, applies configured watermarks to uploaded images
- `admin/controller/setting/setting.php` + its language/template — watermark settings UI
- `admin/controller/common/filemanager.php` — watermark hooks
- `admin/controller/common/column_left.php` — POS sync menu entry
- `admin/controller/catalog/sync.php` + `admin/model/catalog/sync.php` — the POS sync feature
- `system/framework.php` — the error handler honours `@`/`error_reporting()` and, with error display off, only logs notices/warnings instead of redirecting the whole page to `error.html` (a libpng warning while resizing a PNG was taking down category/search pages on the live site)
- `system/config/default.php` + `system/config/admin.php` — `error_display` is `false`: the framework handler runs before `startup/error` applies the admin setting, so anything raised early (e.g. by a startup) was printed into pages and AJAX JSON
- `system/library/cart/cart.php` — casts `option` / `variant` / `override` to string before `json_decode()`; products migrated from the old site have `variant = NULL`, and the PHP 8.1 deprecation was being printed into the add-to-cart JSON
- `system/library/cart/cart.php`, `catalog/controller/journal3/price.php`, `catalog/controller/product/product.php` — **old-site pricing rule** (ported from the old OC3 site's `system/library/cart/cart.php` and `catalog/controller/journal2/ajax.php`, now in `public_html/backup/` on the server): when the selected options' prices add up to more than zero, that sum *is* the unit price and the base price is ignored; a special is applied as the same percentage off it. ~570 products store e.g. base 350, 25g `+350`, 200g `+2600`, and POS sync writes full prices into option values. Stock OpenCart adds base + option, which double-charged order 194973
- `extension/opencart/catalog/model/shipping/free.php` (+ `checkout/coupon.php` controller/language, `catalog/model/marketing/coupon.php`) — **client rule (2026-12-09): a coupon and the free-shipping offer don't combine.** While a valid coupon is in the session the Free Shipping method is not quoted; sale prices and quantity discounts still apply with a coupon. Applying a coupon on the cart page clears the chosen shipping method; quick checkout re-quotes shipping on `cart/update/after` by itself
- `system/library/journal3/url.php` (vendored Journal 3) — category links in Journal menus/sliders/buttons now use the **full category path** (`141_202`) from `oc_category_path`, because SEO keywords are stored against the full path; with a bare id they rendered as `?path=202`
- `admin/controller/common/dashboard.php` — the "Important Security Notification" popup is no longer loaded on the dashboard: the live host keeps `system/storage/` in the web root (blocked by `.htaccess`, 403) and the admin folder named `admin/`, so it showed on every login
- `catalog/controller/api/journal3/newsletter.php` + `catalog/view/theme/journal3/template/journal3/module/newsletter_subscribed_email.twig` (vendored Journal 3) + new `catalog/language/en-gb/journal3/newsletter_welcome.php` — **new newsletter subscribers get a welcome email with the `10ELC` coupon** (subject, copy, coupon terms and image paths are in the language file; update the terms there if the coupon in Marketing > Coupons changes). Sent only when the Journal newsletter module has "subscribed email" on, which all of them do. The template falls back to Journal's plain message if the strings are missing
- `catalog/controller/journal3/event/product.php` + `catalog/controller/journal3/price.php` (vendored Journal 3) + `catalog/language/en-gb/product/product.php` (`text_stock_count`) — with **Display Stock** on (turned on 2026-12-11) the product page stock badge reads "14 in stock" instead of a bare number, both on load and when an option changes
- `catalog/controller/mail/order.php` (`alert()` + new `formatAddress()`) + `catalog/view/template/mail/order_alert.twig` + `catalog/language/en-gb/mail/order_alert.php` — the store's **new-order alert email** now uses the customer order email's layout (logo, order details, customer name/email/phone, addresses, products with price, totals) plus an "Open order in the admin panel" button
- `admin/controller/catalog/product.php` + `admin/model/catalog/product.php` + `product.twig` / `product_list.twig` + language — the admin product list has a sortable **SKU column** and a **SKU filter** (`getSkuFilter()`, contains match, also finds option value barcodes), for finding the POS barcodes stored in `oc_product.sku`. The product form has an **SKU field** under Model on the Data tab (`editSku()`, 2026-12-24); stock 4.1 dropped it in favour of Product Codes, so the migrated barcodes could not be edited. Saving also skips the SEO keyword checks when the keyword is unchanged: ~630 migrated keywords contain `( )` or similar and blocked every save of those products. A **blank SEO keyword is created from the product name** on save (`createKeyword()`, 2026-12-24), with `-2`, `-3`... when taken; a copy gets its keyword the first time it is saved, so from its new name. The **name filter and product autocompletes** (`getNameFilter()`, 2026-12-21) match every typed word anywhere in the name, in any order, instead of only names starting with the exact text
- `system/library/cart/cart.php` (`hasShipping()` + new `getNoShippingCount()`), `catalog/model/checkout/shipping_method.php`, `extension/ajax_quick_checkout/catalog/{model/ajax_quick_checkout/method.php,controller/ajax_quick_checkout/shipping_method.php}` + `catalog/language/en-gb/checkout/shipping_method.php` (`text_pickup_only`) — **client rule (2026-12-13): products with "Requires Shipping" off are pickup-only.** ~63 products (sugar shapes, DIY kits, cake boxes, cream…) carry that flag from the old site; the checkout used to skip the delivery step for them, so orders had no shipping method (order 195000). Now a cart holding any of them still shows the delivery step, quotes **only Store Pickup**, and shows a "Your cart contains N product(s) that cannot be shipped" notice
- `admin/controller/sale/order.php` — the order list sorts by `o.date_added` (newest received first) by default instead of `o.order_id`, because ids are not in time order after the old-site orders were merged in
- `catalog/controller/product/product.php` + `catalog/view/theme/journal3/template/product/product.twig` (vendored Journal 3) + `catalog/language/en-gb/product/product.php` (`text_option_stock`, `text_option_out_of_stock`) — **client rule (2026-12-16): every option value is shown with its stock.** Stock OpenCart dropped a value with Subtract Stock on and quantity 0; now it stays in the select/radio/checkbox list labelled "Out of stock" and `disabled`. In-stock values show "N in stock" when Display Stock is on; values with Subtract Stock off show no label
- `admin/model/catalog/category.php` (`editCategory()`) — **child category SEO keywords are no longer mangled on save (2026-12-16).** Stock OpenCart rebuilt each child keyword by cutting strlen(old parent keyword)+1 characters off its front, assuming it started with `<parent>/`; migrated keywords did not, so saving category 5 left ten of its subcategories sharing `Edible_Sprinkles_icing_decorations/` (every link opened the parent) and one as `.../er-toppers`. Now the prefix is stripped only when it is really there, and a child left with nothing gets no keyword (it links by `?path=`). The live keywords were repaired by hand the same day (backup table `oc_seo_url_bak_20261216`). The storefront resolves each URL segment on its own (`keyword = seg OR keyword LIKE '%/seg'`), so a category's **last** keyword segment must be unique store-wide, and Journal 3 caches its menus in `system/storage/cache/journal3.module.*_menu.*` — clear those after changing category keywords
- `catalog/controller/startup/seo_url.php` — trims slashes off `_route_` (the ausdev server passes `/en-gb/...`, which 404s every SEO URL without this); also links `common/home` as the bare site root (`https://www.elc.lk/`) and 301s old `/en-gb?route=common/home` links there
- `admin/controller/catalog/product.php` (`getStatuses()`) + `admin/model/catalog/product.php` + `product.twig` / `product_list.twig` / `product_form.twig` + language — **product statuses from the old site (2026-12-21):** 1 Enabled, 0 Disabled, 3 New, 4 Printed Cake, 5 Out of Stock; only 1 shows on the storefront. The product form has a status dropdown (stock OpenCart's on/off switch turned 3/4/5 into 1 on every save) and the list filters by status and badges anything not enabled. **Copying a product gives the copy status New**, with all barcodes cleared (product and option SKUs), because POS sync skips a barcode used twice
- `catalog/model/journal3/filter.php` (vendored Journal 3; `getSearchWords()`, `getSearchLike()`) — **storefront search**: this query, not the core product model, produces the search page and the suggestions. Every typed word must be in the name or the tags; singular/plural and mold/mould, color/colour, silicon/silicone count as the same word; products with all the words in the name come first unless the customer picks a sort order. On 2026-12-31 all live product tags were rewritten once: item types in plural (cutters, molds, moulds), duplicates removed, ordered type > theme > material > colour > size > brand > codes, wrong "letter" tags removed from 33 stamps/cutters (previous tags: table `oc_product_tag_bak_20261231`)

When adding new functionality, prefer an `extension/` module with `oc_event` hooks over another core edit.

## Known issues worth fixing

- **PayHere callback (fixed).** [payhere.php](extension/payhere/catalog/controller/payment/payhere.php) now rejects by default: no secret means every callback is refused, and success needs a matching md5sig, merchant ID and amount. Its route `extension/payhere/payment/payhere.callback` must stay in the store selector's `$ignore` list, because PayHere's server posts without a region cookie and would otherwise be redirected to the gateway, leaving paid orders unconfirmed. Since 2026-12-12 the pay form also sends shipping/tax/fee totals as their own line items (PayHere's payment notice listed only the products), and a declined or cancelled attempt on an order with no status yet is only logged instead of setting Failed/Canceled — that first status counts as "order placed" and sent order emails saying Failed.
- **POS sync token (fixed 2026-12-11).** The endpoint and Bearer token live in `oc_setting` (`config_pos_sync_url`, `config_pos_sync_token`). The token defaulted to empty, so every sync got HTTP 401 and logged "Invalid API response". The POS Sync page now has a token field (`catalog/sync.saveSettings`); the URL is not editable there because ModSecurity blocks POSTs containing `://`. A 401/403 is now reported as a token problem. Products are matched on `oc_product.sku` (where the migrated barcodes live) as well as `oc_product_code`/`model`; a barcode shared by several products is skipped and logged, and negative POS stock is written as 0. Option values (100g / 200g sizes are separate POS items) have their own `oc_product_option_value.sku` (column added by `checkInstall()`, entered in the product form's option value dialog); the sync updates those values' stock and "+" price and sets the product's quantity to the total of its barcoded values. When a size's barcode is on several products and only one of them is enabled, the enabled one is updated. since 2026-12-16 an option value whose stock is 0 is still listed on the product page, marked "Out of stock" and disabled (stock OpenCart hid it), so a product whose sizes have no barcode shows every size as out of stock rather than an empty list
- **`courier_service` and `next_day_trishaw_delivery_rate` are the same extension twice.** Diffing them with names normalised yields zero substantive delta across ~770 lines, identical schemas, identical seed rates. Any fix to one must be mirrored to the other until they are merged into one rate-table-driven extension.
- **Tracked files that shouldn't be.** `system/storage/logs/error.log` (live errors with full server paths), `DB/elc.zip` (a 44MB SQL dump), and ~10 extension build `.zip`s are committed. `.gitignore` covers only `system/storage/cache/` and `image/`.
- **Production hardening not applied.** `system/storage/` sits inside the web root, `.htaccess.txt` is still unrenamed (so SEO URLs and directory protections are inactive), and the admin directory is still `admin/`. Fine on localhost; all three need attention before a live deploy.

## Conventions

Match OpenCart core style, which the custom extensions already follow: tabs for indentation, PHPDoc blocks with `@param`/`@return` on public methods, typed signatures and return types, plain namespaced classes. Never interpolate request data into SQL — use `$this->db->escape()`, or `real_escape_string()` in the standalone installers, which is the pattern already used there.

All user-facing strings go through language files (`$_['key']` arrays) rather than being hardcoded in controllers or templates.

Git history uses one commit per feature with short lowercase subjects (`store-selector`, `pos-sync`, `notify-me-buttton`).
