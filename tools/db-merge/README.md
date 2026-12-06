# ELC go-live data merge

`merge.php` builds the production database for www.elc.lk by taking **ausdev** (new site:
OpenCart 4.1 + Journal 3, all design and settings) and adding everything newer from the
**old elc.lk** (OpenCart 2.x + Journal 2).

It brings across: new customers and addresses, the old password salt (so existing customers
can still log in — OpenCart 4 upgrades each password on first login), new orders with
lines/options/totals/history, new products/categories/options/attributes with SEO keywords,
edits to existing products made on the old site, wishlists, and Journal 2 newsletter
subscribers. ausdev test orders after the cutoff are removed.

It never changes settings, Journal 3 data, layouts, modules, courier rates, or the specials
and SEO keywords of existing products. It only writes to the `--out` database.

## Run it

Dumps contain customer data and password hashes. Keep them outside the repo.

```bash
M=/c/xampp/mysql/bin/mysql.exe
$M -uroot -e "DROP DATABASE IF EXISTS elc_old; CREATE DATABASE elc_old CHARACTER SET utf8mb4;"
$M -uroot -e "DROP DATABASE IF EXISTS elc_ausdev; CREATE DATABASE elc_ausdev CHARACTER SET utf8mb4;"
$M -uroot --max_allowed_packet=512M elc_old    < ~/Documents/DB-elc/live.sql
$M -uroot --max_allowed_packet=512M elc_ausdev < ~/Documents/DB-elc/demo.sql

C:/xampp/php/php.exe -d memory_limit=1G tools/db-merge/merge.php \
  --old=elc_old --base=elc_ausdev --out=elc_merge --production=https://www.elc.lk/

/c/xampp/mysql/bin/mysqldump.exe -uroot --single-transaction --skip-lock-tables \
  --default-character-set=utf8mb4 --hex-blob --no-tablespaces --skip-comments \
  elc_merge > ~/Documents/DB-elc/elc_production.sql && gzip -kf ~/Documents/DB-elc/elc_production.sql
```

The script stops with `ABORT` if any id it would insert already exists. Check the
`== Checks` block at the end: customer/order/product counts should match the old site, and
both "untouched" lines should say `yes`.

## Not handled by the script

- **Product photos.** New products use images that exist only on the old server. Copy the old
  site's `image/catalog/`, `image/data/` and `image/printacake/` into the new site's `image/`
  folder **without overwriting** existing files.
- **PayHere live keys, SMTP, PayHere order statuses** — set in the new admin after import.
