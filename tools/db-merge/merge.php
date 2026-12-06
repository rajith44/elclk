<?php
/**
 * ELC go-live data merge.
 *
 * Builds a production database from two local copies:
 *   --base  ausdev (OpenCart 4.1 + Journal 3; holds all design/config work, data copied up to ~Jan 2026)
 *   --old   old elc.lk (OpenCart 2.x + Journal 2; holds the up-to-date customers/orders/products)
 *   --out   the merged result (recreated from --base, then the old site's newer data is added)
 *
 * Nothing is ever written to --base or --old. Settings, Journal 3 data, layouts, modules,
 * SEO keywords of existing items, courier rates and specials of existing products are never touched.
 *
 * Usage (XAMPP PHP CLI, after both dumps are imported locally):
 *   C:/xampp/php/php.exe tools/db-merge/merge.php --old=elc_old --base=elc_ausdev --out=elc_merge
 *
 * Add --production=https://www.elc.lk/ to also switch the Sri Lanka region URL and turn
 * error display off. Add --dry-run to only print what would happen.
 */

declare(strict_types=1);

$opt = getopt('', ['old:', 'base:', 'out:', 'host::', 'user::', 'pass::', 'dry-run', 'production:']);
$OLD = $opt['old'] ?? 'elc_old';
$BASE = $opt['base'] ?? 'elc_ausdev';
$OUT = $opt['out'] ?? 'elc_merge';
$DRY = isset($opt['dry-run']);

foreach ([$OLD, $BASE, $OUT] as $name) {
	if (!preg_match('/^[a-z0-9_]+$/i', $name)) {
		fwrite(STDERR, "Bad database name: $name\n");
		exit(1);
	}
}

if ($OUT === $BASE || $OUT === $OLD) {
	fwrite(STDERR, "--out must be a different database from --base and --old\n");
	exit(1);
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli($opt['host'] ?? 'localhost', $opt['user'] ?? 'root', $opt['pass'] ?? '');
$db->set_charset('utf8mb4');
$db->query("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");

$P = 'oc_';
$report = [];

function q(string $sql): mysqli_result|bool {
	global $db, $DRY;

	if ($DRY && preg_match('/^\s*(INSERT|UPDATE|DELETE|ALTER|DROP|CREATE|REPLACE)/i', $sql)) {
		return true;
	}

	return $db->query($sql);
}

function val(string $sql): mixed {
	global $db;
	$row = $db->query($sql)->fetch_row();

	return $row ? $row[0] : null;
}

function note(string $label, mixed $value): void {
	global $report;
	$report[] = [$label, $value];
	echo str_pad($label, 58, '.') . ' ' . $value . "\n";
}

/** Column names of a table, in order. */
function cols(string $schema, string $table): array {
	global $db;
	$res = $db->query("SELECT column_name FROM information_schema.columns WHERE table_schema = '" . $db->real_escape_string($schema) . "' AND table_name = '" . $db->real_escape_string($table) . "' ORDER BY ordinal_position");
	$out = [];

	while ($r = $res->fetch_row()) {
		$out[] = $r[0];
	}

	return $out;
}

function tableExists(string $schema, string $table): bool {
	return cols($schema, $table) !== [];
}

/**
 * INSERT rows from OLD.table into OUT.table using the columns both share.
 * $override maps an OUT column to an SQL expression over alias `o` (old row).
 * $skip lists OUT columns to leave to their defaults.
 */
function copyRows(string $table, string $where, array $override = [], array $skip = [], bool $ignore = false): int {
	global $db, $OLD, $OUT, $P, $DRY;

	$t = $P . $table;
	$old_cols = cols($OLD, $t);
	$out_cols = cols($OUT, $t);

	if (!$old_cols || !$out_cols) {
		return 0;
	}

	$target = [];
	$source = [];

	foreach ($out_cols as $c) {
		if (in_array($c, $skip, true)) {
			continue;
		}

		if (array_key_exists($c, $override)) {
			$target[] = "`$c`";
			$source[] = $override[$c];
		} elseif (in_array($c, $old_cols, true)) {
			$target[] = "`$c`";
			$source[] = "o.`$c`";
		}
	}

	$count = (int)val("SELECT COUNT(*) FROM `$OLD`.`$t` o WHERE $where");

	if ($count && !$DRY) {
		$db->query("INSERT " . ($ignore ? 'IGNORE ' : '') . "INTO `$OUT`.`$t` (" . implode(',', $target) . ") SELECT " . implode(',', $source) . " FROM `$OLD`.`$t` o WHERE $where");

		return $ignore ? $db->affected_rows : $count;
	}

	return $count;
}

/** Abort if any primary key we are about to insert already exists in OUT. */
function assertNoCollision(string $table, string $pk, string $where): void {
	global $OLD, $OUT, $P;
	$t = $P . $table;
	$n = (int)val("SELECT COUNT(*) FROM `$OLD`.`$t` o JOIN `$OUT`.`$t` x ON x.`$pk` = o.`$pk` WHERE $where");

	if ($n) {
		fwrite(STDERR, "ABORT: $n rows of $t would collide on $pk. Nothing after this point was written.\n");
		exit(2);
	}
}

echo "== ELC merge: old=$OLD base=$BASE -> out=$OUT" . ($DRY ? ' (DRY RUN)' : '') . "\n\n";

// ---------------------------------------------------------------------------
// 0. Recreate OUT as an exact copy of BASE (table by table, same engine/charset).
// ---------------------------------------------------------------------------
if (!$DRY) {
	$db->query("DROP DATABASE IF EXISTS `$OUT`");
	$db->query("CREATE DATABASE `$OUT` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
	$tables = $db->query("SELECT table_name FROM information_schema.tables WHERE table_schema = '$BASE' AND table_type = 'BASE TABLE'");

	while ($r = $tables->fetch_row()) {
		$db->query("CREATE TABLE `$OUT`.`{$r[0]}` LIKE `$BASE`.`{$r[0]}`");
		$db->query("INSERT INTO `$OUT`.`{$r[0]}` SELECT * FROM `$BASE`.`{$r[0]}`");
	}
} else {
	$OUT = $BASE; // dry run reads the base copy directly
}

note('Tables copied from base', (int)val("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$OUT'"));

// ---------------------------------------------------------------------------
// 1. Orders: find where the copied data ends, drop ausdev test orders after it.
// ---------------------------------------------------------------------------
$order_cutoff = (int)val("SELECT MAX(a.order_id) FROM `$OUT`.`{$P}order` a JOIN `$OLD`.`{$P}order` o USING (order_id) WHERE o.date_added = a.date_added AND ABS(o.total - a.total) < 0.01 AND o.email = a.email");
note('Order cutoff (last order identical on both)', $order_cutoff);

$test_orders = $db->query("SELECT order_id, email, order_status_id FROM `$OUT`.`{$P}order` WHERE order_id > $order_cutoff ORDER BY order_id")->fetch_all(MYSQLI_ASSOC);
note('ausdev test orders removed', count($test_orders) . ($test_orders ? ' (#' . $test_orders[0]['order_id'] . '-#' . end($test_orders)['order_id'] . ')' : ''));

$order_tables = [];
$res = $db->query("SELECT DISTINCT table_name FROM information_schema.columns WHERE table_schema = '$OUT' AND column_name = 'order_id' AND table_name LIKE '{$P}order%'");

while ($r = $res->fetch_row()) {
	$order_tables[] = $r[0];
}

foreach ($order_tables as $t) {
	q("DELETE FROM `$OUT`.`$t` WHERE order_id > $order_cutoff");
}

// ---------------------------------------------------------------------------
// 2. Customers: restore the old password salt so existing logins work, add new customers.
// ---------------------------------------------------------------------------
if (!in_array('salt', cols($OUT, $P . 'customer'), true)) {
	q("ALTER TABLE `$OUT`.`{$P}customer` ADD `salt` VARCHAR(9) NOT NULL DEFAULT '' AFTER `password`");
}

$cust_cutoff = (int)val("SELECT MAX(customer_id) FROM `$OUT`.`{$P}customer`");
$salted = 0;

if (!$DRY) {
	$db->query("UPDATE `$OUT`.`{$P}customer` c JOIN `$OLD`.`{$P}customer` o USING (customer_id) SET c.salt = o.salt, c.password = o.password WHERE LCASE(c.email) = LCASE(o.email)");
	$salted = $db->affected_rows;
}

note('Existing customers given their old salt/password', $salted ?: (int)val("SELECT COUNT(*) FROM `$OLD`.`{$P}customer` o JOIN `$BASE`.`{$P}customer` c USING (customer_id) WHERE LCASE(c.email) = LCASE(o.email)"));

$new_cust = "o.customer_id > $cust_cutoff AND LCASE(o.email) NOT IN (SELECT LCASE(email) FROM `$OUT`.`{$P}customer`)";
assertNoCollision('customer', 'customer_id', $new_cust);
note('New customers added', copyRows('customer', $new_cust));

// Addresses: every old address not yet present.
$new_addr = "o.address_id NOT IN (SELECT address_id FROM `$OUT`.`{$P}address`) AND o.customer_id IN (SELECT customer_id FROM `$OUT`.`{$P}customer`)";
note('New addresses added', copyRows('address', $new_addr, [], ['default']));

// OpenCart 4 marks the default address on the address row instead of on the customer.
if (in_array('default', cols($OUT, $P . 'address'), true) && !$DRY) {
	$db->query("UPDATE `$OUT`.`{$P}address` a JOIN `$OLD`.`{$P}customer` o ON o.address_id = a.address_id AND o.customer_id = a.customer_id SET a.`default` = 1");
	note('Default addresses marked', $db->affected_rows);
}

// Wishlists (never copied before).
note('Wishlist items added', copyRows('customer_wishlist', "o.customer_id IN (SELECT customer_id FROM `$OUT`.`{$P}customer`) AND o.product_id IN (SELECT product_id FROM `$OLD`.`{$P}product`)", [], [], true));

// ---------------------------------------------------------------------------
// 3. Catalogue: new option values, attributes, categories, then new products.
// ---------------------------------------------------------------------------
note('New option values', copyRows('option_value', "o.option_value_id NOT IN (SELECT option_value_id FROM `$OUT`.`{$P}option_value`)"));
note('New option value names', copyRows('option_value_description', "o.option_value_id NOT IN (SELECT option_value_id FROM `$OUT`.`{$P}option_value_description`)"));
note('New attribute groups', copyRows('attribute_group', "o.attribute_group_id NOT IN (SELECT attribute_group_id FROM `$OUT`.`{$P}attribute_group`)"));
note('New attribute group names', copyRows('attribute_group_description', "o.attribute_group_id NOT IN (SELECT attribute_group_id FROM `$OUT`.`{$P}attribute_group_description`)"));
note('New attributes', copyRows('attribute', "o.attribute_id NOT IN (SELECT attribute_id FROM `$OUT`.`{$P}attribute`)"));
note('New attribute names', copyRows('attribute_description', "o.attribute_id NOT IN (SELECT attribute_id FROM `$OUT`.`{$P}attribute_description`)"));
note('New manufacturers', copyRows('manufacturer', "o.manufacturer_id NOT IN (SELECT manufacturer_id FROM `$OUT`.`{$P}manufacturer`)"));

$new_cat = "o.category_id NOT IN (SELECT category_id FROM `$OUT`.`{$P}category`)";
$new_cat_ids = array_column($db->query("SELECT category_id FROM `$OLD`.`{$P}category` o WHERE $new_cat")->fetch_all(), 0);
note('New categories', copyRows('category', $new_cat));

if ($new_cat_ids) {
	$in = implode(',', array_map('intval', $new_cat_ids));

	foreach (['category_description', 'category_path', 'category_to_store', 'category_to_layout', 'category_filter'] as $t) {
		copyRows($t, "o.category_id IN ($in)", [], [], true);
	}
}

$new_prod = "o.product_id NOT IN (SELECT product_id FROM `$OUT`.`{$P}product`)";
$new_prod_ids = array_column($db->query("SELECT product_id FROM `$OLD`.`{$P}product` o WHERE $new_prod")->fetch_all(), 0);
note('New products', count($new_prod_ids));

if ($new_prod_ids) {
	$in = implode(',', array_map('intval', $new_prod_ids));

	copyRows('product', "o.product_id IN ($in)");

	foreach (['product_description', 'product_to_category', 'product_to_store', 'product_to_layout', 'product_image', 'product_option', 'product_option_value', 'product_attribute', 'product_reward', 'product_filter'] as $t) {
		copyRows($t, "o.product_id IN ($in)", [], [], true);
	}

	copyRows('product_related', "o.product_id IN ($in) OR o.related_id IN ($in)", [], [], true);

	// OpenCart 4.1 merged specials into product_discount (special = 1, type F = fixed price).
	copyRows('product_discount', "o.product_id IN ($in)", ['type' => "'F'", 'special' => '0'], ['product_discount_id']);

	if (tableExists($OLD, $P . 'product_special')) {
		q("INSERT INTO `$OUT`.`{$P}product_discount` (product_id, customer_group_id, quantity, priority, price, type, special, date_start, date_end) SELECT o.product_id, o.customer_group_id, 1, o.priority, o.price, 'F', 1, o.date_start, o.date_end FROM `$OLD`.`{$P}product_special` o WHERE o.product_id IN ($in)");
	}
}

// SEO keywords for new products and categories (url_alias -> seo_url). A keyword
// already used on the new site gets the item id appended so it stays unique.
$seo_added = 0;

if (tableExists($OLD, $P . 'url_alias')) {
	$pairs = [];

	foreach ($new_prod_ids as $id) {
		$pairs[] = ['product_id', (int)$id];
	}

	foreach ($new_cat_ids as $id) {
		$pairs[] = ['path', (int)$id];
	}

	foreach ($pairs as [$key, $id]) {
		$query = ($key === 'path' ? 'category_id' : 'product_id') . '=' . $id;
		$kw = val("SELECT keyword FROM `$OLD`.`{$P}url_alias` WHERE query = '$query' LIMIT 1");

		if (!$kw) {
			continue;
		}

		$kw_esc = $db->real_escape_string((string)$kw);

		if ((int)val("SELECT COUNT(*) FROM `$OUT`.`{$P}seo_url` WHERE keyword = '$kw_esc'")) {
			$kw_esc = $db->real_escape_string($kw . '-' . $id);
		}

		q("INSERT INTO `$OUT`.`{$P}seo_url` (store_id, language_id, `key`, `value`, keyword, sort_order) VALUES (0, 1, '$key', '$id', '$kw_esc', 0)");
		$seo_added++;
	}
}

note('SEO keywords added', $seo_added);

// Existing products edited on the old site since the copy and untouched on ausdev:
// take the old site's product row, names/descriptions, categories and images.
// Specials and SEO keywords of existing products stay as they are on ausdev.
$since = (string)val("SELECT MAX(date_added) FROM `$BASE`.`{$P}product`");
$upd_ids = array_column($db->query("SELECT o.product_id FROM `$OLD`.`{$P}product` o JOIN `$BASE`.`{$P}product` a USING (product_id) WHERE o.date_modified > '$since' AND a.date_modified <= '$since'")->fetch_all(), 0);
note("Existing products updated (edited on old after $since)", count($upd_ids));

if ($upd_ids && !$DRY) {
	$in = implode(',', array_map('intval', $upd_ids));
	$set = [];

	foreach (cols($OUT, $P . 'product') as $c) {
		if (in_array($c, cols($OLD, $P . 'product'), true) && !in_array($c, ['product_id', 'date_added', 'viewed'], true)) {
			$set[] = "p.`$c` = o.`$c`";
		}
	}

	$db->query("UPDATE `$OUT`.`{$P}product` p JOIN `$OLD`.`{$P}product` o USING (product_id) SET " . implode(', ', $set) . " WHERE p.product_id IN ($in)");

	foreach (['product_description', 'product_to_category', 'product_image'] as $t) {
		$db->query("DELETE FROM `$OUT`.`$P$t` WHERE product_id IN ($in)");
		copyRows($t, "o.product_id IN ($in)", [], [], true);
	}
}

// Products deleted on the old site: switch off (not delete) on the new one.
$gone = (int)val("SELECT COUNT(*) FROM `$OUT`.`{$P}product` p WHERE p.status <> 0 AND p.product_id NOT IN (SELECT product_id FROM `$OLD`.`{$P}product`)");
q("UPDATE `$OUT`.`{$P}product` SET status = 0 WHERE product_id NOT IN (SELECT product_id FROM `$OLD`.`{$P}product`)");
note('Products deleted on old site, switched off', $gone);

// ---------------------------------------------------------------------------
// 4. New orders (after the cutoff) with their lines, options, totals and history.
// ---------------------------------------------------------------------------
$new_ord = "o.order_id > $order_cutoff";

foreach (['order' => 'order_id', 'order_product' => 'order_product_id', 'order_option' => 'order_option_id', 'order_total' => 'order_total_id', 'order_history' => 'order_history_id'] as $t => $pk) {
	assertNoCollision($t, $pk, $new_ord);
}

$missing_status = (int)val("SELECT COUNT(DISTINCT o.order_status_id) FROM `$OLD`.`{$P}order` o WHERE $new_ord AND o.order_status_id > 0 AND o.order_status_id NOT IN (SELECT order_status_id FROM `$OUT`.`{$P}order_status`)");

if ($missing_status) {
	fwrite(STDERR, "WARNING: $missing_status order status ids used by new orders do not exist on the new site.\n");
}

// Same JSON shape the first migration and OpenCart 4.1 use for payment/shipping method.
$method_json = static fn(string $name, string $code): string => "IF(o.`$name` = '', '', CONCAT('{\"code\":', JSON_QUOTE(IF(LOCATE('.', o.`$code`) > 0 OR o.`$code` = '', o.`$code`, CONCAT(o.`$code`, '.', o.`$code`))), ',\"name\":', JSON_QUOTE(o.`$name`), '}'))";

note('New orders added', copyRows('order', $new_ord, [
	'payment_method'      => $method_json('payment_method', 'payment_code'),
	'shipping_method'     => $method_json('shipping_method', 'shipping_code'),
	'language_code'       => "'en-gb'",
	'payment_address_id'  => '0',
	'shipping_address_id' => '0',
	'subscription_id'     => '0',
	'transaction_id'      => "''",
]));
note('  ...of which real (status > 0)', (int)val("SELECT COUNT(*) FROM `$OLD`.`{$P}order` o WHERE $new_ord AND o.order_status_id > 0"));
note('Order lines added', copyRows('order_product', $new_ord, ['master_id' => '0']));
note('Order options added', copyRows('order_option', $new_ord));
note('Order totals added', copyRows('order_total', $new_ord));
note('Order history added', copyRows('order_history', $new_ord));

// ---------------------------------------------------------------------------
// 5. Newsletter subscribers from Journal 2's list.
// ---------------------------------------------------------------------------
if (tableExists($OLD, $P . 'journal2_newsletter') && tableExists($OUT, $P . 'newsletter_subscriber')) {
	$n = (int)val("SELECT COUNT(DISTINCT LCASE(o.email)) FROM `$OLD`.`{$P}journal2_newsletter` o WHERE o.email LIKE '%@%' AND LCASE(o.email) NOT IN (SELECT LCASE(email) FROM `$OUT`.`{$P}newsletter_subscriber`)");
	q("INSERT INTO `$OUT`.`{$P}newsletter_subscriber` (email, name, status, date_added, date_modified) SELECT LEFT(LCASE(TRIM(o.email)), 96), '', 1, NOW(), NOW() FROM `$OLD`.`{$P}journal2_newsletter` o WHERE o.email LIKE '%@%' AND LCASE(o.email) NOT IN (SELECT LCASE(email) FROM `$OUT`.`{$P}newsletter_subscriber`) GROUP BY LCASE(TRIM(o.email))");
	note('Newsletter subscribers added', $n);
}

// ---------------------------------------------------------------------------
// 6. Production switches that need no secrets (--production). PayHere live keys and
//    real SMTP are entered in the admin after go-live, never stored in this script.
// ---------------------------------------------------------------------------
if (isset($opt['production'])) {
	$url = $db->real_escape_string(rtrim((string)$opt['production'], '/') . '/');
	q("UPDATE `$OUT`.`{$P}setting` SET value = '$url' WHERE store_id = 0 AND `key` = 'module_store_selector_sl_url'");
	q("UPDATE `$OUT`.`{$P}setting` SET value = '0' WHERE store_id = 0 AND `key` = 'config_error_display'");
	note('Production: Sri Lanka region URL', $url);
	note('Production: error display', 'off');
}

// ---------------------------------------------------------------------------
// 7. Sanity checks on the result.
// ---------------------------------------------------------------------------
echo "\n== Checks\n";
note('Customers / max id', val("SELECT CONCAT(COUNT(*), ' / ', MAX(customer_id)) FROM `$OUT`.`{$P}customer`") . ' (old: ' . val("SELECT CONCAT(COUNT(*), ' / ', MAX(customer_id)) FROM `$OLD`.`{$P}customer`") . ')');
note('Orders / max id', val("SELECT CONCAT(COUNT(*), ' / ', MAX(order_id)) FROM `$OUT`.`{$P}order`") . ' (old: ' . val("SELECT CONCAT(COUNT(*), ' / ', MAX(order_id)) FROM `$OLD`.`{$P}order`") . ')');
note('Products / max id', val("SELECT CONCAT(COUNT(*), ' / ', MAX(product_id)) FROM `$OUT`.`{$P}product`") . ' (old: ' . val("SELECT CONCAT(COUNT(*), ' / ', MAX(product_id)) FROM `$OLD`.`{$P}product`") . ')');
note('Order lines without an order', (int)val("SELECT COUNT(*) FROM `$OUT`.`{$P}order_product` op LEFT JOIN `$OUT`.`{$P}order` o USING (order_id) WHERE o.order_id IS NULL"));
note('New products without a description', (int)val("SELECT COUNT(*) FROM `$OUT`.`{$P}product` p LEFT JOIN `$OUT`.`{$P}product_description` d ON d.product_id = p.product_id AND d.language_id = 1 WHERE d.product_id IS NULL"));
note('Customers with empty salt (cannot use old password)', (int)val("SELECT COUNT(*) FROM `$OUT`.`{$P}customer` WHERE salt = '' AND password NOT LIKE '$%'"));
note('Journal 3 settings untouched', val("SELECT IF((SELECT COUNT(*) FROM `$OUT`.`{$P}journal3_setting`) = (SELECT COUNT(*) FROM `$BASE`.`{$P}journal3_setting`), 'yes', 'NO')"));
note('Store settings untouched', val("SELECT IF((SELECT COUNT(*) FROM `$OUT`.`{$P}setting`) = (SELECT COUNT(*) FROM `$BASE`.`{$P}setting`), 'yes', 'NO')"));

echo "\nDone.\n";
